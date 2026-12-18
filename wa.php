<?php
declare(strict_types=1);
// Integração com a plataforma oficial do WhatsApp (Meta Cloud API).
require_once __DIR__ . '/db.php';

const WA_WINDOW_SECONDS = 23 * 3600 + 30 * 60; // margem dentro das 24h de conversa aberta

function wa_setting(string $key, string $default = ''): string
{
    return (string)(setting_get($key) ?? $default);
}

/** "Só mensagens gratuitas": nunca envia o modelo pago (ligado por padrão). */
function wa_free_only(): bool
{
    return wa_setting('wa_free_only', '1') === '1';
}

function wa_enabled(): bool
{
    return wa_setting('wa_enabled') === '1' && wa_setting('wa_phone_number_id') !== '' && wa_setting('wa_token') !== '';
}

/** Normaliza um celular para o formato do WhatsApp (só dígitos, com código do país). Aceita "(11) 98888-7777". */
function wa_normalize_phone(string $raw): ?string
{
    $digits = preg_replace('/\D/', '', $raw);
    $digits = ltrim($digits, '0');
    if (strlen($digits) === 10 || strlen($digits) === 11) $digits = '55' . $digits; // número brasileiro sem +55
    return strlen($digits) >= 12 && strlen($digits) <= 15 ? $digits : null;
}

/** No Brasil, o WhatsApp às vezes identifica o celular sem o nono dígito. Gera as duas formas. */
function wa_phone_variants(string $digits): array
{
    $variants = [$digits];
    if (str_starts_with($digits, '55')) {
        if (strlen($digits) === 13 && $digits[4] === '9') $variants[] = substr($digits, 0, 4) . substr($digits, 5);
        if (strlen($digits) === 12) $variants[] = substr($digits, 0, 4) . '9' . substr($digits, 4);
    }
    return $variants;
}

/** Lê o campo "whatsapp" do formulário. Devolve [número normalizado ou null, erro ou null]. */
function read_whatsapp_field(PDO $pdo, ?int $exceptId, bool $revealOwner = true): array
{
    $raw = trim((string)($_POST['whatsapp'] ?? ''));
    if ($raw === '') return [null, null];
    $phone = wa_normalize_phone($raw);
    if (!$phone) return [null, 'WhatsApp inválido. Use DDD + número, por exemplo (11) 98888-7777.'];
    $variants = wa_phone_variants($phone);
    $in = implode(',', array_fill(0, count($variants), '?'));
    $stmt = $pdo->prepare("SELECT name FROM app_users WHERE whatsapp IN ($in) AND id<>?");
    $stmt->execute([...$variants, (int)$exceptId]);
    $other = $stmt->fetchColumn();
    if (!$other) return [$phone, null];
    return [null, $revealOwner ? "Esse WhatsApp já está na conta de {$other}." : 'Esse WhatsApp já está cadastrado em outra conta. Se o número é seu, fale com a TI.'];
}

function format_phone(?string $digits): string
{
    if (!$digits) return '';
    return preg_match('/^55(\d{2})(\d{4,5})(\d{4})$/', $digits, $m) ? "({$m[1]}) {$m[2]}-{$m[3]}" : '+' . $digits;
}

function wa_user_by_phone(PDO $pdo, string $phone): ?array
{
    $variants = wa_phone_variants($phone);
    $in = implode(',', array_fill(0, count($variants), '?'));
    $stmt = $pdo->prepare("SELECT id,name,username,email,whatsapp,role,team,can_technician,can_admin FROM app_users WHERE active=1 AND whatsapp IN ($in) LIMIT 1");
    $stmt->execute($variants);
    return $stmt->fetch() ?: null;
}

function wa_window_open(PDO $pdo, string $phone): bool
{
    $variants = wa_phone_variants($phone);
    $in = implode(',', array_fill(0, count($variants), '?'));
    $stmt = $pdo->prepare("SELECT MAX(last_inbound_at) FROM app_wa_contacts WHERE phone IN ($in)");
    $stmt->execute($variants);
    return (int)$stmt->fetchColumn() > time() - WA_WINDOW_SECONDS;
}

function wa_log(PDO $pdo, string $direction, string $phone, ?string $waId, ?string $ticket, string $body): bool
{
    $stmt = $pdo->prepare('INSERT IGNORE INTO app_wa_messages (wa_message_id,direction,phone,ticket_code,body) VALUES (?,?,?,?,?)');
    $stmt->execute([$waId, $direction, $phone, $ticket, mb_substr($body, 0, 4000)]);
    return $stmt->rowCount() === 1;
}

function wa_api_url(string $path): string
{
    $base = rtrim(wa_setting('wa_api_base', 'https://graph.facebook.com'), '/');
    return $base . '/' . wa_setting('wa_api_version', 'v25.0') . '/' . ltrim($path, '/');
}

/** Chamada HTTP à API do WhatsApp. Retorna a resposta decodificada ou null (o erro fica em wa_last_error). */
function wa_request(string $method, string $url, ?array $payload = null, bool $raw = false): mixed
{
    $headers = ['Authorization: Bearer ' . wa_setting('wa_token')];
    $content = null;
    if ($payload !== null) { $headers[] = 'Content-Type: application/json'; $content = json_encode($payload, JSON_UNESCAPED_UNICODE); }
    $ch = curl_init($url);
    if ($content !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $content);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 4]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($body === false || $code >= 400) {
        $detail = $error;
        if (is_string($body) && ($json = json_decode($body, true)) && isset($json['error']['message'])) $detail = $json['error']['message'];
        setting_set('wa_last_error', date('d/m/Y H:i') . " — erro {$code}: " . mb_substr((string)$detail, 0, 300));
        return null;
    }
    return $raw ? $body : (json_decode((string)$body, true) ?: []);
}

function wa_send(PDO $pdo, string $to, array $message, ?string $ticket, string $logText): bool
{
    if (!wa_enabled()) return false;
    $payload = ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to] + $message;
    $result = wa_request('POST', wa_api_url(wa_setting('wa_phone_number_id') . '/messages'), $payload);
    if (!$result) return false;
    wa_log($pdo, 'out', $to, (string)($result['messages'][0]['id'] ?? ''), $ticket, $logText);
    return true;
}

function wa_send_text(PDO $pdo, string $to, string $text, ?string $ticket = null): bool
{
    return wa_send($pdo, $to, ['type' => 'text', 'text' => ['body' => mb_substr($text, 0, 4000), 'preview_url' => false]], $ticket, $text);
}

/** Mensagem com até 3 botões. $buttons = [id => título (até 20 caracteres)]. */
function wa_send_buttons(PDO $pdo, string $to, string $text, array $buttons, ?string $ticket = null): bool
{
    $list = [];
    foreach (array_slice($buttons, 0, 3, true) as $id => $title) $list[] = ['type' => 'reply', 'reply' => ['id' => (string)$id, 'title' => mb_substr($title, 0, 20)]];
    if (!$list) return wa_send_text($pdo, $to, $text, $ticket);
    return wa_send($pdo, $to, ['type' => 'interactive', 'interactive' => ['type' => 'button', 'body' => ['text' => mb_substr($text, 0, 1024)], 'action' => ['buttons' => $list]]], $ticket, $text);
}

/** Lista de opções (até 10). $rows = [id => título (até 24 caracteres)]. */
function wa_send_list(PDO $pdo, string $to, string $text, string $buttonLabel, array $rows, ?string $ticket = null): bool
{
    $list = [];
    foreach (array_slice($rows, 0, 10, true) as $id => $title) $list[] = ['id' => (string)$id, 'title' => mb_substr($title, 0, 24)];
    return wa_send($pdo, $to, ['type' => 'interactive', 'interactive' => ['type' => 'list', 'body' => ['text' => mb_substr($text, 0, 1024)], 'action' => ['button' => mb_substr($buttonLabel, 0, 20), 'sections' => [['title' => 'Opções', 'rows' => $list]]]]], $ticket, $text);
}

/** Modelo aprovado pela Meta, usado quando a conversa de 24h está fechada. */
function wa_send_template(PDO $pdo, string $to, string $ticket, string $summary): bool
{
    if (wa_free_only()) return false; // o modelo é a única mensagem que a Meta cobra
    $clean = static fn(string $s) => trim(preg_replace('/\s+/u', ' ', $s));
    $components = [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $ticket], ['type' => 'text', 'text' => mb_substr($clean($summary), 0, 200)]]]];
    if (wa_setting('wa_template_button', '1') === '1') $components[] = ['type' => 'button', 'sub_type' => 'quick_reply', 'index' => '0', 'parameters' => [['type' => 'payload', 'payload' => 'ver:' . $ticket]]];
    return wa_send($pdo, $to, ['type' => 'template', 'template' => ['name' => wa_setting('wa_template_name', 'atende_aviso'), 'language' => ['code' => wa_setting('wa_template_lang', 'pt_BR')], 'components' => $components]], $ticket, "[modelo] {$ticket}: {$summary}");
}

function wa_download_media(string $mediaId): ?array
{
    $info = wa_request('GET', wa_api_url(rawurlencode($mediaId)));
    if (!$info || empty($info['url'])) return null;
    $bytes = wa_request('GET', (string)$info['url'], null, true);
    return is_string($bytes) ? ['bytes' => $bytes, 'mime' => (string)($info['mime_type'] ?? '')] : null;
}

function wa_format_date(?string $iso): string
{
    if (!$iso) return '—';
    try { return (new DateTime($iso))->setTimezone(new DateTimeZone('America/Sao_Paulo'))->format('d/m H:i'); } catch (Throwable $e) { return '—'; }
}

/** Resumo do chamado para o WhatsApp do técnico. */
function wa_ticket_card(PDO $pdo, array $t): string
{
    $users = active_users($pdo);
    $name = static fn(?string $key) => ($id = user_key_id((string)$key)) && isset($users[$id]) ? (string)$users[$id]['name'] : null;
    $ownerId = user_key_id((string)($t['owner'] ?? ''));
    $owner = $name($t['owner'] ?? null) ?? '—';
    $team = $ownerId && !empty($users[$ownerId]['team']) ? ' (' . $users[$ownerId]['team'] . ')' : '';
    $lines = ["*Chamado {$t['id']}* · {$t['priority']} · {$t['category']}", '*' . ($t['title'] ?? '') . '*', mb_strimwidth((string)($t['description'] ?? ''), 0, 400, '…'), '',
        "Solicitante: {$owner}{$team}"];
    if (!empty($t['location'])) $lines[] = "Local: {$t['location']}";
    $lines[] = "Status: {$t['status']}";
    $lines[] = 'Técnico: ' . ($name($t['assignee'] ?? null) ?? 'sem responsável');
    $lines[] = 'Aberto em: ' . wa_format_date($t['createdAt'] ?? null);
    $last = null;
    foreach (array_reverse($t['history'] ?? []) as $h) if (($h['kind'] ?? '') === 'comment') { $last = $h; break; }
    if ($last) $lines[] = "\nÚltimo comentário" . (($last['public'] ?? true) === false ? ' (interno)' : '') . " de {$last['user']}: “" . mb_strimwidth((string)$last['text'], 0, 200, '…') . '”';
    return implode("\n", $lines);
}

/** "1️⃣ Opção" por linha. $labels = [número => texto]. */
function wa_numbered(array $labels): string
{
    $out = [];
    foreach ($labels as $n => $label) $out[] = ((int)$n === 10 ? '🔟' : $n . "\u{FE0F}\u{20E3}") . ' ' . $label;
    return implode("\n", $out);
}

/** Junta o corpo e as opções numeradas sem passar do limite do WhatsApp (as opções nunca são cortadas). */
function wa_fit(string $body, string $tail, int $max = 1024): string
{
    $room = $max - mb_strlen($tail) - 1;
    return (mb_strlen($body) > $room ? mb_substr($body, 0, max(0, $room - 1)) . '…' : $body) . $tail;
}

const WA_TECH_ACTIONS = [1 => 'Assumir', 2 => 'Responder ao solicitante', 3 => 'Nota interna (só TI)', 4 => 'Resolver', 5 => 'Mudar status'];
const WA_REQ_TICKET_ACTIONS = [1 => 'Responder à TI', 2 => 'Meus chamados', 3 => 'Ver o chamado'];

/** Texto do chamado para o técnico, com as ações numeradas. */
function wa_tech_ticket_text(PDO $pdo, array $t, string $headline = ''): string
{
    return wa_fit(($headline !== '' ? $headline . "\n\n" : '') . wa_ticket_card($pdo, $t), "\n\n*Responda com o número:*\n" . wa_numbered(WA_TECH_ACTIONS) . "\n0️⃣ Menu");
}

/** Deixa a conversa "parada" num chamado, para o número respondido valer para ele. Não atrapalha quem está no meio de um texto. */
function wa_offer_ticket(PDO $pdo, string $phone, string $state, string $code, array $free): void
{
    $in = implode(',', array_fill(0, count($free), '?'));
    $pdo->prepare("UPDATE app_wa_contacts SET state=?, state_ticket=?, state_data=NULL, state_at=? WHERE phone=? AND (state IS NULL OR state_at < ? OR state IN ($in))")
        ->execute(array_merge([$state, $code, time(), $phone, time() - 3600], $free));
}

function wa_ticket_buttons(array $t, int $techId): array
{
    $id = $t['id'];
    if (empty($t['assignee'])) return ["assumir:$id" => 'Assumir', "comentar:$id" => 'Responder', "status:$id" => 'Mudar status'];
    if (($t['status'] ?? '') === 'Resolvido') return ["comentar:$id" => 'Responder', "status:$id" => 'Reabrir / status'];
    return ["comentar:$id" => 'Responder', "resolver:$id" => 'Resolver', "status:$id" => 'Mudar status'];
}

/** Avisa o solicitante (colaborador) sobre o andamento do chamado dele. Fora das 24h usa o mesmo modelo aprovado dos técnicos. */
function wa_notify_owner(PDO $pdo, array $user, array $t, array $lines): void
{
    if (!$lines || !wa_enabled() || wa_setting('wa_requesters', '1') !== '1' || empty($user['whatsapp']) || (int)($user['whatsapp_notify'] ?? 1) !== 1 || row_is_technician($user) || is_admin_user($user)) return;
    $phone = (string)$user['whatsapp'];
    $code = (string)$t['id'];
    try {
        if (wa_window_open($pdo, $phone)) {
            wa_send_buttons($pdo, $phone, wa_fit("🔔 *Chamado {$code}* — " . ($t['title'] ?? '') . "\n\n" . implode("\n\n", $lines), "\n\nResponda com o número:\n" . wa_numbered(WA_REQ_TICKET_ACTIONS)), ["r:com:{$code}" => 'Responder', "r:ver:{$code}" => 'Ver chamado'], $code);
            wa_offer_ticket($pdo, $phone, 'r_tk', $code, ['r_menu', 'r_pick', 'r_tk']);
        } else {
            $first = trim((string)preg_replace('/\s+/u', ' ', str_replace('*', '', $lines[0])));
            wa_send_template($pdo, $phone, $code, mb_strimwidth($first . ' — ' . ($t['title'] ?? ''), 0, 200, '…'));
        }
    } catch (Throwable $e) {
        setting_set('wa_last_error', date('d/m/Y H:i') . ' — ' . mb_substr($e->getMessage(), 0, 300));
    }
}

/** Avisa um técnico sobre um chamado: mensagem com botões se a conversa estiver aberta, ou modelo aprovado se não. */
function wa_notify_tech(PDO $pdo, array $user, array $t, string $headline): void
{
    if (!wa_enabled() || empty($user['whatsapp']) || (int)($user['whatsapp_notify'] ?? 1) !== 1 || !row_is_technician($user)) return;
    $phone = (string)$user['whatsapp'];
    try {
        if (wa_window_open($pdo, $phone)) {
            wa_send_buttons($pdo, $phone, wa_tech_ticket_text($pdo, $t, "🔔 {$headline}"), wa_ticket_buttons($t, (int)$user['id']), (string)$t['id']);
            wa_offer_ticket($pdo, $phone, 'ticket', (string)$t['id'], ['menu', 'pick', 'ticket']);
        } else {
            wa_send_template($pdo, $phone, (string)$t['id'], $headline . ' — ' . ($t['title'] ?? ''));
        }
    } catch (Throwable $e) {
        setting_set('wa_last_error', date('d/m/Y H:i') . ' — ' . mb_substr($e->getMessage(), 0, 300));
    }
}
