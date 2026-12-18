<?php
declare(strict_types=1);
// Endereço que a Meta chama a cada mensagem recebida no WhatsApp (webhook).
require __DIR__ . '/db.php';
require __DIR__ . '/tickets.php';
require __DIR__ . '/wa_solicitante.php';
require_once __DIR__ . '/rds.php';
require_once __DIR__ . '/ia.php';

$pdo = db();

// 1) Verificação inicial feita pela Meta ao cadastrar o webhook
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $token = wa_setting('wa_verify_token');
    if (($_GET['hub_mode'] ?? '') === 'subscribe' && $token !== '' && hash_equals($token, (string)($_GET['hub_verify_token'] ?? ''))) {
        header('Content-Type: text/plain');
        echo (string)($_GET['hub_challenge'] ?? '');
        exit;
    }
    http_response_code(403);
    exit('Acesso negado.');
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

// 2) Só aceita mensagens assinadas pela Meta (chave secreta do aplicativo)
$raw = (string)file_get_contents('php://input');
$secret = wa_setting('wa_app_secret');
$signature = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
if ($secret === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $signature)) {
    // Registra a recusa (no máximo 20 por hora, para não lotar a tabela) — assim dá para ver se a Meta chamou e foi barrada.
    try {
        $recent = (int)$pdo->query("SELECT COUNT(*) FROM app_wa_hooks WHERE result LIKE 'RECUSADA%' AND at > " . (time() - 3600))->fetchColumn();
        if ($recent < 20) {
            $peek = json_decode($raw, true);
            $msg = $peek['entry'][0]['changes'][0]['value']['messages'][0] ?? [];
            $pdo->prepare('INSERT INTO app_wa_hooks (at,ms,phone,info,result) VALUES (?,0,?,?,?)')->execute([
                time(),
                mb_substr(preg_replace('/\D/', '', (string)($msg['from'] ?? '')), 0, 20),
                mb_substr(($msg['type'] ?? 'sem mensagem') . ': ' . (string)($msg['text']['body'] ?? ''), 0, 250),
                $secret === '' ? 'RECUSADA: chave secreta do app não configurada' : ($signature === '' ? 'RECUSADA: chamada sem assinatura' : 'RECUSADA: assinatura não confere'),
            ]);
        }
    } catch (Throwable $e) {
    }
    http_response_code(403);
    exit('Assinatura inválida.');
}
setting_set('wa_last_webhook', (string)time());
$data = json_decode($raw, true) ?: [];

// 3) Responde "ok" à Meta já, e só depois processa. Se a resposta demora, a Meta reenvia a mensagem,
//    e a cópia reenviada seria descartada como repetida — a conversa "travava".
ignore_user_abort(true);
@set_time_limit(120);
@ini_set('zlib.output_compression', '0');
http_response_code(200);
header('Content-Type: text/plain');
header('Content-Length: 2');
header('Connection: close');
echo 'ok';
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
elseif (function_exists('litespeed_finish_request')) litespeed_finish_request();
else { while (ob_get_level() > 0) ob_end_flush(); flush(); }

if (random_int(1, 50) === 1) $pdo->exec('DELETE FROM app_wa_hooks WHERE at < ' . (time() - 30 * 86400));
$GLOBALS['wa_hook'] = null;
register_shutdown_function(static function () use ($pdo): void {
    $hook = $GLOBALS['wa_hook'] ?? null;
    if (!$hook) return;
    $err = error_get_last();
    $why = $err ? mb_substr($err['message'] . ' (' . basename((string)$err['file']) . ':' . $err['line'] . ')', 0, 220) : 'sem detalhes';
    try {
        $pdo->prepare('UPDATE app_wa_hooks SET result=?, ms=? WHERE id=?')->execute(['INTERROMPIDA: ' . $why, (int)((microtime(true) - $hook['t']) * 1000), $hook['id']]);
        setting_set('wa_last_error', date('d/m/Y H:i') . ' — processamento interrompido: ' . $why);
    } catch (Throwable $e) {
    }
});

foreach ($data['entry'] ?? [] as $entry) {
    foreach ($entry['changes'] ?? [] as $change) {
        $value = $change['value'] ?? [];
        foreach ($value['statuses'] ?? [] as $status) {
            if (($status['status'] ?? '') === 'failed') {
                $err = $status['errors'][0] ?? [];
                setting_set('wa_last_error', date('d/m/Y H:i') . ' — mensagem para ' . ($status['recipient_id'] ?? '?') . ' não entregue: ' . mb_substr((string)($err['error_data']['details'] ?? $err['title'] ?? $err['message'] ?? 'erro desconhecido'), 0, 250));
            }
        }
        foreach ($value['messages'] ?? [] as $message) {
            $type = (string)($message['type'] ?? '');
            $info = $type . ': ' . match ($type) {
                'text' => (string)($message['text']['body'] ?? ''),
                'interactive' => (string)($message['interactive']['button_reply']['title'] ?? $message['interactive']['list_reply']['title'] ?? '') . ' [' . (string)($message['interactive']['button_reply']['id'] ?? $message['interactive']['list_reply']['id'] ?? '') . ']',
                'button' => (string)($message['button']['text'] ?? '') . ' [' . (string)($message['button']['payload'] ?? '') . ']',
                default => (string)($message[$type]['caption'] ?? ''),
            };
            $pdo->prepare('INSERT INTO app_wa_hooks (at,phone,wa_id,info) VALUES (?,?,?,?)')
                ->execute([time(), mb_substr(preg_replace('/\D/', '', (string)($message['from'] ?? '')), 0, 20), mb_substr((string)($message['id'] ?? ''), 0, 120), mb_substr($info, 0, 250)]);
            $GLOBALS['wa_hook'] = ['id' => (int)$pdo->lastInsertId(), 't' => microtime(true)];
            $GLOBALS['wa_hook_note'] = 'ok';
            try {
                rds_expire($pdo);
                wa_handle_message($pdo, $message);
            } catch (Throwable $e) {
                $GLOBALS['wa_hook_note'] = 'ERRO: ' . mb_substr($e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')', 0, 230);
                setting_set('wa_last_error', date('d/m/Y H:i') . ' — ' . mb_substr($e->getMessage(), 0, 300));
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
            $pdo->prepare('UPDATE app_wa_hooks SET result=?, ms=? WHERE id=?')
                ->execute([$GLOBALS['wa_hook_note'], (int)((microtime(true) - $GLOBALS['wa_hook']['t']) * 1000), $GLOBALS['wa_hook']['id']]);
            $GLOBALS['wa_hook'] = null;
        }
    }
}
try { wa_req_close_idle($pdo); } catch (Throwable) {} // conversas paradas há 4 min (depois das mensagens novas, para não encerrar quem acabou de responder)
exit;

// ---------- Tratamento das mensagens ----------

function wa_help(): string
{
    return "*Atende — Central de TI*\n*Responda com o número:*\n"
        . wa_numbered([1 => 'Minha fila', 2 => 'Chamados sem responsável']) . "\n\n"
        . "Para ver um chamado, mande só o número dele.\n\n"
        . "_Atalhos (troque N pelo número do chamado):_ *N assumir* · *N sua mensagem* · *N interno: texto* · *N resolvido: solução* · *N status aguardando terceiro*\n\n"
        . (rds_enabled() ? "Sistema remoto travado? *derrube o joao.silva* faz o logoff da pessoa e abre o chamado (pode mandar vários de uma vez).\n\n" : '')
        . "Você também pode *responder direto* à mensagem de um chamado, ou mandar uma *foto* respondendo a ela (ou com o número na legenda).";
}

function wa_set_state(PDO $pdo, string $phone, ?string $state, ?string $ticket, ?array $data = null): void
{
    $pdo->prepare('UPDATE app_wa_contacts SET state=?, state_ticket=?, state_data=?, state_at=? WHERE phone=?')->execute([$state, $ticket, $data !== null ? json_text($data) : null, time(), $phone]);
}

function wa_send_help(PDO $pdo, string $phone, string $headline = ''): void
{
    wa_set_state($pdo, $phone, 'menu', null);
    wa_send_text($pdo, $phone, ($headline !== '' ? $headline . "\n\n" : '') . wa_help());
}

function wa_ask_comment(PDO $pdo, string $phone, string $code, bool $internal): void
{
    wa_set_state($pdo, $phone, $internal ? 'note' : 'comment', $code);
    wa_send_text($pdo, $phone, $internal
        ? "Escreva a nota interna do chamado {$code} (só a TI vê). Para desistir, escreva *cancelar*."
        : "Escreva a resposta para o solicitante do chamado {$code}.\n(Para uma nota só da TI, comece com *interno:*. Para desistir, escreva *cancelar*.)", $code);
}

function wa_ask_status(PDO $pdo, string $phone, string $code, string $prefix = ''): void
{
    wa_set_state($pdo, $phone, 'status', $code);
    $numbers = [];
    foreach (array_values(TICKET_STATUSES) as $i => $s) $numbers[$i + 1] = $s;
    wa_send_list($pdo, $phone, ($prefix !== '' ? $prefix . "\n\n" : '') . "Novo status do chamado {$code}? *Responda com o número:*\n" . wa_numbered($numbers),
        'Escolher status', array_combine(array_map(static fn($s) => "setstatus:{$code}:{$s}", TICKET_STATUSES), TICKET_STATUSES), $code);
}

/** Resposta só com um número (1, 2, 3...), conforme a última mensagem que o bot mandou. */
function wa_handle_number(PDO $pdo, string $phone, array $user, int $n, ?string $state, ?string $stateTicket, array $stateData, ?string $contextTicket): void
{
    if ($n === 0) { wa_send_help($pdo, $phone); return; }
    if ($state === 'rds_lote' && !$contextTicket) {
        if ($n === 1) wa_rds_batch_go($pdo, $phone, $user, $stateData);
        elseif ($n === 2) { wa_set_state($pdo, $phone, null, null); wa_send_text($pdo, $phone, 'Ok, não derrubei ninguém.'); }
        else wa_send_text($pdo, $phone, "Não há a opção {$n}. Responda *1* para derrubar todos ou *2* para cancelar.");
        return;
    }
    if ($state === 'rds_pick' && $stateTicket && (!$contextTicket || $contextTicket === $stateTicket)) {
        $logins = $stateData['logins'] ?? [];
        wa_set_state($pdo, $phone, null, null);
        $all = !empty($stateData['todos']);
        if (isset($logins[$n - 1])) wa_rds_pick($pdo, $phone, $user, $stateTicket, (string)$logins[$n - 1], $stateData);
        elseif ($all && $n === count($logins) + 1) wa_rds_pick_all($pdo, $phone, $user, $stateTicket, $stateData);
        elseif ($n === count($logins) + ($all ? 2 : 1)) wa_send_text($pdo, $phone, "Ok, não derrubei ninguém. O chamado {$stateTicket} ficou aberto.", $stateTicket);
        else { wa_set_state($pdo, $phone, 'rds_pick', $stateTicket, $stateData); wa_send_text($pdo, $phone, "Não há a opção {$n}. Responda com um dos números da lista.", $stateTicket); }
        return;
    }
    if (!$contextTicket && $state === 'status' && $stateTicket) {
        $statuses = array_values(TICKET_STATUSES);
        if (isset($statuses[$n - 1])) { wa_set_state($pdo, $phone, null, null); wa_set_status($pdo, $phone, $user, $stateTicket, $statuses[$n - 1]); }
        else wa_ask_status($pdo, $phone, $stateTicket, "Não há a opção {$n}.");
        return;
    }
    if (!$contextTicket && $state === 'pick') {
        $codes = $stateData['codes'] ?? [];
        if (isset($codes[$n - 1])) wa_reply_ticket($pdo, $phone, $user, (string)$codes[$n - 1], '');
        else wa_send_text($pdo, $phone, "Não há a linha {$n} na lista. Responda com um dos números da lista, ou *0* para o menu.");
        return;
    }
    $code = $contextTicket ?: ($state === 'ticket' ? $stateTicket : null);
    if ($code) {
        if (!ticket_find($pdo, $code)) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code}."); return; }
        match ($n) {
            1 => wa_assign($pdo, $phone, $user, $code),
            2 => wa_ask_comment($pdo, $phone, $code, false),
            3 => wa_ask_comment($pdo, $phone, $code, true),
            4 => (function () use ($pdo, $phone, $user, $code) { wa_set_state($pdo, $phone, null, null); wa_resolve($pdo, $phone, $user, $code, ''); })(),
            5 => wa_ask_status($pdo, $phone, $code),
            default => wa_send_text($pdo, $phone, "Não há a opção {$n}. Para o chamado {$code}:\n" . wa_numbered(WA_TECH_ACTIONS) . "\n0️⃣ Menu", $code),
        };
        return;
    }
    if ($n === 1) { wa_list_tickets($pdo, $phone, $user, false); return; }
    if ($n === 2) { wa_list_tickets($pdo, $phone, $user, true); return; }
    wa_send_help($pdo, $phone, "Não há a opção {$n}.");
}

function wa_rds_tech(PDO $pdo, string $phone, array $user, array $rds, string $text): void
{
    $many = array_values(array_unique($rds['logins'] ?? []));
    if (count($many) > 1) { wa_rds_batch_ask($pdo, $phone, $user, $many, $text); return; }
    $login = $rds['login'] ?? ($rds['self'] ? rds_login_of($user) : null);
    if (!$login) { wa_send_text($pdo, $phone, 'Qual usuário derrubar? Mande o login de rede, ex.: *derrube o joao.silva*'); return; }
    if ($pending = rds_pending($pdo, $login)) { wa_send_text($pdo, $phone, "Já há um pedido em andamento para {$login} (chamado {$pending}). A resposta chega em instantes.", $pending); return; }
    if ($why = rds_check($pdo, $user, $login)) { wa_send_text($pdo, $phone, '⚠️ ' . $why); return; }
    $t = rds_open($pdo, $user, $login, 'pelo WhatsApp', $phone, $text);
    wa_send_text($pdo, $phone, "⏳ Derrubando *{$login}*… (chamado {$t['id']}). Respondo em alguns segundos."
        . (rds_agent_online() ? '' : "\n⚠️ O servidor interno não dá sinal há mais de 1 minuto. Se não responder em 3 minutos, o chamado fica aberto para a TI."), (string)$t['id']);
}

/** Vários usuários na mesma mensagem: separa os que dá para derrubar e pede confirmação antes de pôr todos na fila. */
function wa_rds_batch_ask(PDO $pdo, string $phone, array $user, array $logins, string $text, bool $alwaysConfirm = false): void
{
    [$ok, $skipped] = wa_rds_batch_filter($pdo, $user, $logins);
    $skipText = $skipped ? "\n\nFora da lista:\n" . implode("\n", array_map(static fn($l, $why) => "• {$l}: {$why}", array_keys($skipped), $skipped)) : '';
    if (!$ok) { wa_send_text($pdo, $phone, '⚠️ Não dá para derrubar nenhum deles automaticamente.' . $skipText); return; }
    if (count($ok) === 1 && !$alwaysConfirm) {
        if ($skipText !== '') wa_send_text($pdo, $phone, 'Só um dos usuários pode ser derrubado automaticamente.' . $skipText);
        wa_rds_tech($pdo, $phone, $user, ['login' => $ok[0], 'logins' => [$ok[0]], 'self' => false], $text);
        return;
    }
    wa_set_state($pdo, $phone, 'rds_lote', null, ['logins' => $ok, 'text' => mb_substr($text, 0, 500)]);
    wa_send_buttons($pdo, $phone, 'Vou derrubar *' . count($ok) . ' ' . (count($ok) === 1 ? 'usuário' : 'usuários') . "* no sistema remoto:\n" . implode("\n", array_map(static fn($l) => "• {$l}", $ok)) . $skipText
        . "\n\n⚠️ O que não foi salvo nos programas do RemoteApp será perdido.\n\n*Responda com o número:*\n" . wa_numbered([1 => 'Sim, derrubar todos', 2 => 'Cancelar']),
        ['rdslote:sim' => 'Sim, derrubar todos', 'rdslote:nao' => 'Cancelar']);
}

/** [logins que podem ir para a fila, [login => motivo de ficar de fora]] */
function wa_rds_batch_filter(PDO $pdo, array $user, array $logins): array
{
    $ok = [];
    $skipped = [];
    foreach ($logins as $l) {
        $l = strtolower(trim((string)$l));
        if ($l === '' || in_array($l, $ok, true) || isset($skipped[$l])) continue;
        if (count($ok) >= RDS_BATCH_MAX) { $skipped[$l] = 'limite de ' . RDS_BATCH_MAX . ' por vez'; continue; }
        if ($pending = rds_pending($pdo, $l)) { $skipped[$l] = "já em andamento (chamado {$pending})"; continue; }
        if ($why = rds_check($pdo, $user, $l)) { $skipped[$l] = rtrim($why, '.'); continue; }
        $ok[] = $l;
    }
    return [$ok, $skipped];
}

/** Confirmou o lote: abre um chamado só e põe todos na fila. */
function wa_rds_batch_go(PDO $pdo, string $phone, array $user, array $stateData): void
{
    wa_set_state($pdo, $phone, null, null);
    [$ok, $skipped] = wa_rds_batch_filter($pdo, $user, $stateData['logins'] ?? []);
    if (!$ok) { wa_send_text($pdo, $phone, '⚠️ Nenhum dos usuários pode mais ser derrubado (já em andamento ou bloqueado).'); return; }
    if (count($ok) === 1) { wa_rds_tech($pdo, $phone, $user, ['login' => $ok[0], 'logins' => [$ok[0]], 'self' => false], (string)($stateData['text'] ?? '')); return; }
    $t = rds_open_batch($pdo, $user, $ok, 'pelo WhatsApp', $phone, (string)($stateData['text'] ?? ''));
    wa_send_text($pdo, $phone, '⏳ Derrubando *' . count($ok) . ' usuários*… (chamado ' . $t['id'] . '). Mando o resumo aqui quando terminar.'
        . ($skipped ? "\nFicaram de fora: " . implode(', ', array_keys($skipped)) . '.' : '')
        . (rds_agent_online() ? '' : "\n⚠️ O servidor interno não dá sinal há mais de 1 minuto. Se não responder em 3 minutos, o chamado fica aberto para a TI."), (string)$t['id']);
}

/** "Derrubar todos os parecidos" no resumo do lote. */
function wa_rds_pick_all(PDO $pdo, string $phone, array $user, string $code, array $stateData): void
{
    wa_set_state($pdo, $phone, null, null);
    $done = [];
    $errors = [];
    foreach ($stateData['logins'] ?? [] as $login) {
        $why = rds_retry($pdo, $user, $code, (string)($stateData['wrongs'][$login] ?? ''), (string)$login, $phone);
        if ($why) $errors[] = "{$login}: {$why}"; else $done[] = (string)$login;
    }
    if (!$stateData) { wa_send_text($pdo, $phone, 'Essa opção expirou.', $code); return; }
    wa_send_text($pdo, $phone, ($done ? '⏳ Derrubando ' . implode(', ', array_map(static fn($l) => "*{$l}*", $done)) . "… (chamado {$code}). Mando o resumo quando terminar." : '')
        . ($errors ? "\n⚠️ " . implode("\n⚠️ ", $errors) : ''), $code);
}

/** Técnico escolheu um login parecido ("grazielle.araujo" no lugar de "grazieli.araujo"): derruba esse, no mesmo chamado. */
function wa_rds_pick(PDO $pdo, string $phone, array $user, string $code, string $login, array $stateData): void
{
    wa_set_state($pdo, $phone, null, null);
    if (!in_array($login, $stateData['logins'] ?? [], true)) { wa_send_text($pdo, $phone, 'Essa opção expirou. Mande de novo: *derrube o nome.sobrenome*', $code); return; }
    if ($why = rds_retry($pdo, $user, $code, (string)($stateData['wrongs'][$login] ?? $stateData['wrong'] ?? ''), $login, $phone)) { wa_send_text($pdo, $phone, '⚠️ ' . $why, $code); return; }
    wa_send_text($pdo, $phone, "⏳ Derrubando *{$login}*… (chamado {$code}). Respondo em alguns segundos.", $code);
}

function wa_find_status(string $text): ?string
{
    $plain = static fn(string $s) => strtolower(strtr($s, ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c','Á'=>'a','É'=>'e','Í'=>'i','Ó'=>'o','Ú'=>'u','Ç'=>'c']));
    $needle = $plain(trim($text));
    if ($needle === '') return null;
    foreach (TICKET_STATUSES as $s) if ($plain($s) === $needle) return $s;
    $aliases = ['triagem'=>'Em triagem','atendimento'=>'Em atendimento','andamento'=>'Em atendimento','colaborador'=>'Aguardando colaborador','usuario'=>'Aguardando colaborador','solicitante'=>'Aguardando colaborador','terceiro'=>'Aguardando terceiro','fornecedor'=>'Aguardando terceiro','peca'=>'Aguardando terceiro','resolvido'=>'Resolvido','fechado'=>'Resolvido','novo'=>'Novo','reabrir'=>'Em atendimento'];
    foreach ($aliases as $word => $status) if (str_contains($needle, $word)) return $status;
    return null;
}

function wa_reply_ticket(PDO $pdo, string $phone, array $user, string $code, string $headline): void
{
    $t = ticket_find($pdo, $code);
    if (!$t) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code}."); return; }
    wa_send_buttons($pdo, $phone, wa_tech_ticket_text($pdo, $t, $headline), wa_ticket_buttons($t, (int)$user['id']), $code);
    wa_set_state($pdo, $phone, 'ticket', (string)$t['id']);
}

function wa_apply(PDO $pdo, string $phone, array $user, string $code, array $changes, array $history, string $done): void
{
    $result = ticket_update($pdo, $user, $code, $changes, null, $history);
    if ($result['status'] === 'gone') { wa_send_text($pdo, $phone, "O chamado {$code} não existe mais."); return; }
    if ($result['status'] !== 'ok') { wa_send_text($pdo, $phone, "Não foi possível alterar o chamado {$code}."); return; }
    wa_reply_ticket($pdo, $phone, $user, $code, $done);
}

function wa_comment(PDO $pdo, string $phone, array $user, string $code, string $text): void
{
    $internal = (bool)preg_match('/^\s*(interno|interna|nota)\b\s*:?\s*/iu', $text, $m);
    if ($internal) $text = mb_substr($text, mb_strlen($m[0]));
    $text = trim($text);
    if ($text === '') { wa_send_text($pdo, $phone, 'A mensagem está vazia.'); return; }
    wa_apply($pdo, $phone, $user, $code, [], [['kind'=>'comment','text'=>$text,'public'=>!$internal]],
        $internal ? "📝 Nota interna registrada no chamado {$code}." : "✅ Resposta enviada ao solicitante do chamado {$code}.");
}

function wa_resolve(PDO $pdo, string $phone, array $user, string $code, string $solution): void
{
    $solution = trim($solution);
    if ($solution === '') { wa_set_state($pdo, $phone, 'solve', $code); wa_send_text($pdo, $phone, "Escreva a solução do chamado {$code}:", $code); return; }
    $t = ticket_find($pdo, $code);
    $history = [['kind'=>'status','text'=>'Status alterado para Resolvido.'], ['kind'=>'status','text'=>"Solução registrada: {$solution}"]];
    $changes = ['status'=>'Resolvido','solution'=>$solution];
    if ($t && empty($t['assignee'])) $changes['assignee'] = 'u' . $user['id'];
    wa_apply($pdo, $phone, $user, $code, $changes, $history, "✅ Chamado {$code} resolvido. O solicitante foi avisado.");
}

function wa_assign(PDO $pdo, string $phone, array $user, string $code): void
{
    $t = ticket_find($pdo, $code);
    if (!$t) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code}."); return; }
    if (($t['assignee'] ?? null) === 'u' . $user['id']) { wa_reply_ticket($pdo, $phone, $user, $code, "Este chamado já é seu."); return; }
    $changes = ['assignee' => 'u' . $user['id']];
    $text = "Chamado assumido por {$user['name']}.";
    if (($t['status'] ?? '') === 'Novo') { $changes['status'] = 'Em triagem'; $text = "Chamado assumido por {$user['name']}. Status alterado para Em triagem."; }
    wa_apply($pdo, $phone, $user, $code, $changes, [['kind'=>isset($changes['status']) ? 'status' : 'assignment','text'=>$text]], "👍 Você assumiu o chamado {$code}.");
}

function wa_set_status(PDO $pdo, string $phone, array $user, string $code, string $status): void
{
    if ($status === 'Resolvido') { wa_resolve($pdo, $phone, $user, $code, ''); return; }
    wa_apply($pdo, $phone, $user, $code, ['status'=>$status], [['kind'=>'status','text'=>"Status alterado para {$status}."]], "🔄 Status do chamado {$code}: {$status}.");
}

function wa_list_tickets(PDO $pdo, string $phone, array $user, bool $onlyNew): void
{
    $rows = [];
    foreach ($pdo->query('SELECT payload FROM app_tickets ORDER BY id DESC')->fetchAll(PDO::FETCH_COLUMN) as $payload) {
        $t = json_decode((string)$payload, true) ?: [];
        if (($t['status'] ?? '') === 'Resolvido') continue;
        if ($onlyNew ? !empty($t['assignee']) : ($t['assignee'] ?? null) !== 'u' . $user['id']) continue;
        $rows[] = $t;
    }
    if (!$rows) { wa_send_text($pdo, $phone, $onlyNew ? 'Nenhum chamado sem responsável. 🎉' : 'Você não tem chamados em aberto. 🎉'); return; }
    $rank = array_flip(TICKET_PRIORITIES);
    usort($rows, static fn($a, $b) => ($rank[$a['priority']] ?? 9) <=> ($rank[$b['priority']] ?? 9) ?: strcmp((string)$a['createdAt'], (string)$b['createdAt']));
    $options = [];
    $codes = [];
    foreach (array_slice($rows, 0, 10) as $t) { $options['ver:' . $t['id']] = $t['id'] . ' · ' . $t['priority']; $codes[] = (string)$t['id']; }
    $text = ($onlyNew ? '*Chamados sem responsável*' : '*Seus chamados em aberto*') . "\n";
    foreach (array_slice($rows, 0, 10) as $i => $t) $text .= "\n" . wa_numbered([$i + 1 => "*{$t['id']}* ({$t['priority']}, {$t['status']}) — " . mb_strimwidth((string)$t['title'], 0, 45, '…')]);
    if (count($rows) > 10) $text .= "\n\n…e mais " . (count($rows) - 10) . ' no painel.';
    $text .= "\n\n*Responda com o número da linha* para abrir o chamado (0 = menu).";
    wa_set_state($pdo, $phone, 'pick', null, ['codes' => $codes]);
    wa_send_list($pdo, $phone, $text, 'Abrir chamado', $options);
}

/**
 * Resposta automática de ausência (WhatsApp Business da pessoa): "Não estou disponível no momento", "Mensagem automática",
 * "Estou fora do escritório", "Retorno assim que possível". Só frases típicas de ausência, para não descartar pedidos reais.
 */
function wa_is_auto_reply(string $text): bool
{
    $p = strtr(mb_strtolower($text), ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);
    $p = preg_replace('/[*_~]/', '', $p);
    return (bool)preg_match('/\b(mensagem|resposta) automatica\b|\bnao (estou|estamos) disponive(l|is)\b.*\b(contato|deix\w* (sua |uma )?(msg|mensage\w*|recado)|retorn\w*|ligu\w*|ligar)\b|\b(estou|estamos) (ausente|fora do (escritorio|expediente|horario))|\bfora do (horario|expediente) de (atendimento|trabalho)\b|\b(retorno|retornarei|responderei|respondo) (assim que|o mais breve|em breve)|\bno momento nao (posso|consigo) (atender|responder)\b|\bem (ferias|viagem) ate\b/u', $p);
}

function wa_handle_message(PDO $pdo, array $m): void
{
    $phone = preg_replace('/\D/', '', (string)($m['from'] ?? ''));
    $waId = (string)($m['id'] ?? '');
    if ($phone === '' || $waId === '') return;
    $type = (string)($m['type'] ?? '');
    $summary = $type === 'text' ? (string)($m['text']['body'] ?? '') : "[{$type}]";
    if (!wa_log($pdo, 'in', $phone, $waId, null, $summary)) { $GLOBALS['wa_hook_note'] = 'repetida pela Meta (ignorada)'; return; } // a Meta reenviou uma mensagem já tratada
    $pdo->prepare('INSERT INTO app_wa_contacts (phone,last_inbound_at) VALUES (?,?) ON DUPLICATE KEY UPDATE last_inbound_at=VALUES(last_inbound_at)')->execute([$phone, time()]);

    $contextTicket = null;
    if (!empty($m['context']['id'])) {
        $q = $pdo->prepare('SELECT ticket_code FROM app_wa_messages WHERE wa_message_id=? LIMIT 1');
        $q->execute([(string)$m['context']['id']]);
        $contextTicket = $q->fetchColumn() ?: null;
    }
    // Resposta automática do WhatsApp da pessoa (ausência, fora do horário): não é pedido nem resposta a chamado
    if ($type === 'text' && wa_is_auto_reply((string)($m['text']['body'] ?? ''))) {
        $GLOBALS['wa_hook_note'] = 'ignorada (resposta automática)';
        return;
    }

    $user = wa_user_by_phone($pdo, $phone);
    if (!$user) {
        $signup = wa_req_enabled() && signup_enabled() && site_url() !== null
            ? "\n\nSe você trabalha na empresa, crie sua conta e cadastre este número para abrir chamados por aqui:\n" . site_url() . '/cadastro.php' . "\n\nJá tem conta? Peça à TI para incluir este WhatsApp nela."
            : ' Peça ao administrador de TI para cadastrar seu WhatsApp na sua conta.';
        wa_send_text($pdo, $phone, 'Olá! Este número ainda não está cadastrado no Atende, a Central de TI.' . $signup);
        return;
    }
    // Áudio (ditado): vira texto e segue como se a pessoa tivesse escrito
    if ($type === 'audio') {
        if (gemini_enabled()) wa_send_text($pdo, $phone, '🎤 Verificando o áudio…');
        $said = null;
        if (gemini_enabled() && ($file = wa_download_media((string)($m['audio']['id'] ?? '')))) $said = ia_transcribe($file['bytes'], (string)($m['audio']['mime_type'] ?? $file['mime']));
        if ($said === null || $said === '') {
            $GLOBALS['wa_hook_note'] = $said === '' ? 'ok (áudio sem fala)' : (gemini_enabled() ? 'ERRO ao transcrever o áudio' : 'ok (áudio: ditado desligado)');
            wa_send_text($pdo, $phone, $said === '' ? '🎤 Não consegui ouvir nada nesse áudio. Pode mandar de novo ou escrever?' : '🎤 Não consegui entender o áudio agora. Pode escrever a mensagem?');
            return;
        }
        $GLOBALS['wa_hook_note'] = 'ok (áudio: ' . mb_strimwidth($said, 0, 60, '…') . ')';
        wa_send_text($pdo, $phone, "🎤 Entendi: _{$said}_");
        $m['type'] = 'text';
        $m['text'] = ['body' => $said];
        unset($m['audio']);
        $type = 'text';
    }

    if (!actor_is_tech($user)) {
        if (wa_req_enabled()) wa_req_handle($pdo, $phone, $user, $m, $contextTicket);
        else wa_send_text($pdo, $phone, 'Olá! Por enquanto o WhatsApp do Atende atende só a equipe de TI. Abra seu chamado pelo site: ' . link_to('app.php'));
        return;
    }
    $stmt = $pdo->prepare('SELECT state,state_ticket,state_data,state_at FROM app_wa_contacts WHERE phone=?');
    $stmt->execute([$phone]);
    $contact = $stmt->fetch() ?: [];
    $state = ((int)($contact['state_at'] ?? 0) > time() - 3600) ? ($contact['state'] ?? null) : null; // pedido pendente vale 1 hora
    if ($state !== null && str_starts_with((string)$state, 'r_')) $state = null; // rascunho de colaborador (conta virou técnico)
    $stateTicket = $state && $contact['state_ticket'] !== null ? (string)$contact['state_ticket'] : null;
    $stateData = $state ? (json_decode((string)($contact['state_data'] ?? ''), true) ?: []) : [];

    // Botões e listas
    $action = match ($type) {
        'interactive' => (string)($m['interactive']['button_reply']['id'] ?? $m['interactive']['list_reply']['id'] ?? ''),
        'button' => (string)($m['button']['payload'] ?? ''),
        default => '',
    };
    if ($action === 'rdslote:sim' || $action === 'rdslote:nao') {
        if ($state !== 'rds_lote') { wa_send_text($pdo, $phone, 'Esse pedido expirou. Mande de novo os usuários para derrubar.'); return; }
        if ($action === 'rdslote:sim') wa_rds_batch_go($pdo, $phone, $user, $stateData);
        else { wa_set_state($pdo, $phone, null, null); wa_send_text($pdo, $phone, 'Ok, não derrubei ninguém.'); }
        return;
    }
    if ($action !== '' && preg_match('/^([a-z]+):(\d{4,})(?::(.+))?$/', $action, $a)) {
        [, $verb, $code] = $a;
        wa_set_state($pdo, $phone, null, null);
        match ($verb) {
            'assumir' => wa_assign($pdo, $phone, $user, $code),
            'comentar' => wa_ask_comment($pdo, $phone, $code, false),
            'resolver' => wa_resolve($pdo, $phone, $user, $code, ''),
            'status' => wa_ask_status($pdo, $phone, $code),
            'setstatus' => in_array($a[3] ?? '', TICKET_STATUSES, true) ? wa_set_status($pdo, $phone, $user, $code, $a[3]) : null,
            'rdsok' => wa_rds_pick($pdo, $phone, $user, $code, (string)($a[3] ?? ''), $state === 'rds_pick' && $stateTicket === $code ? $stateData : []),
            'rdstodos' => wa_rds_pick_all($pdo, $phone, $user, $code, $state === 'rds_pick' && $stateTicket === $code ? $stateData : []),
            'rdsno' => wa_send_text($pdo, $phone, "Ok, não derrubei ninguém. O chamado {$code} ficou aberto.", $code),
            default => wa_reply_ticket($pdo, $phone, $user, $code, ''),
        };
        return;
    }

    // Fotos e documentos
    if (in_array($type, ['image', 'document'], true)) {
        $media = $m[$type];
        $caption = trim((string)($media['caption'] ?? ''));
        $code = preg_match('/\b(\d{4,})\b/', $caption, $c) ? $c[1] : ($contextTicket ?: $stateTicket);
        if ($code && ticket_find($pdo, $code)) { wa_tech_attach($pdo, $phone, $user, $code, $media, trim(preg_replace('/\b' . $code . '\b/', '', $caption))); return; }
        // Foto sem chamado: a IA olha a foto e o robô faz o que a legenda pede (ou pergunta o que fazer)
        $seen = $type === 'image' ? wa_photo_read($pdo, $waId, $media, $caption, true) : null;
        $anexar = 'Para anexar, envie a foto *respondendo à mensagem do chamado* ou com o número do chamado na legenda.';
        if (!$seen) { wa_send_text($pdo, $phone, $anexar); return; }
        if (!$seen['relevante'] && $caption === '') { wa_send_text($pdo, $phone, '📷 Não vi nada de TI nessa foto. ' . $anexar); return; }
        $photo = ['media' => ['id' => (string)($media['id'] ?? ''), 'filename' => (string)($media['filename'] ?? '')], 'desc' => $seen['relevante'] ? $seen['descricao'] : ''];
        if ($caption !== '') {
            if (wa_ia_tech($pdo, $phone, $user, $caption, $state, $stateTicket, $contextTicket, $photo)) return;
            wa_send_text($pdo, $phone, $anexar);
            return;
        }
        wa_set_state($pdo, $phone, 'foto', null, $photo);
        wa_send_text($pdo, $phone, "📷 Vi na foto: _{$seen['descricao']}_\n\nO que faço com ela? Ex.: *abre um chamado para o RH*, ou mande o número do chamado para anexar (ex.: *0029*). Para deixar pra lá, escreva *cancelar*.");
        return;
    }

    if ($type !== 'text') { wa_send_help($pdo, $phone, 'Por enquanto entendo texto, fotos e documentos.'); return; }
    $text = trim((string)($m['text']['body'] ?? ''));
    $lower = mb_strtolower($text);

    if (in_array($lower, ['ajuda', 'menu', 'oi', 'olá', 'ola', 'comandos', '?'], true)) { wa_send_help($pdo, $phone, 'Olá, ' . explode(' ', (string)$user['name'])[0] . '! 👋'); return; }
    if ($lower === 'cancelar') { wa_set_state($pdo, $phone, null, null); wa_send_text($pdo, $phone, 'Ok, cancelado.'); return; }

    // Resposta à pergunta "O que faço com a foto?"
    if ($state === 'foto' && !empty($stateData['media']['id'])) {
        wa_set_state($pdo, $phone, null, null);
        if (preg_match('/^#?(\d{4,})\b[\s:,.-]*(.*)$/su', $text, $p)) { wa_tech_attach($pdo, $phone, $user, $p[1], $stateData['media'], trim($p[2])); return; }
        if (wa_ia_tech($pdo, $phone, $user, $text, null, null, $contextTicket, $stateData)) return;
        wa_send_text($pdo, $phone, 'Não entendi o que fazer com a foto. Mande a foto de novo com o número do chamado na legenda.');
        return;
    }
    if (in_array($lower, ['fila', 'minha fila', 'meus chamados', 'meus'], true)) { wa_list_tickets($pdo, $phone, $user, false); return; }
    if (in_array($lower, ['novos', 'novo', 'sem responsável', 'sem responsavel'], true)) { wa_list_tickets($pdo, $phone, $user, true); return; }

    // Só um número curto (1, 2, 3...): opção da última mensagem do bot
    // (mesmo no meio de "Responder": um número sozinho nunca vira mensagem para o solicitante)
    if (preg_match('/^\s*(\d{1,2})\s*[.)]?\s*$/u', $text, $d)) {
        if (in_array($state, ['comment', 'note', 'solve'], true)) { $state = $stateTicket ? 'ticket' : null; wa_set_state($pdo, $phone, $state, $stateTicket); }
        wa_handle_number($pdo, $phone, $user, (int)$d[1], $state, $stateTicket, $stateData, $contextTicket);
        return;
    }

    // "0012 ..." — comando com número do chamado
    if (preg_match('/^#?(\d{4,})\b[\s:,.-]*(.*)$/su', $text, $p)) {
        $code = $p[1];
        $rest = trim($p[2]);
        wa_set_state($pdo, $phone, null, null);
        if (!ticket_find($pdo, $code)) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code}."); return; }
        if ($rest === '' || preg_match('/^(ver|detalhes)$/iu', $rest)) { wa_reply_ticket($pdo, $phone, $user, $code, ''); return; }
        if (preg_match('/^assum/iu', $rest)) { wa_assign($pdo, $phone, $user, $code); return; }
        if (preg_match('/^(resolvid[oa]|resolver|solu[cç][aã]o)\b\s*:?\s*(.*)$/isu', $rest, $r)) { wa_resolve($pdo, $phone, $user, $code, $r[2]); return; }
        if (preg_match('/^status\s*:?\s*(.+)$/iu', $rest, $s)) {
            $status = wa_find_status($s[1]);
            if ($status) wa_set_status($pdo, $phone, $user, $code, $status);
            else wa_send_list($pdo, $phone, "Não reconheci esse status. Escolha o novo status do chamado {$code}:", 'Escolher status', array_combine(array_map(static fn($st) => "setstatus:{$code}:{$st}", TICKET_STATUSES), TICKET_STATUSES), $code);
            return;
        }
        wa_comment($pdo, $phone, $user, $code, $rest);
        return;
    }

    // "sim" / "não" para o login parecido sugerido na derrubada
    if ($state === 'rds_lote') {
        $plain = rds_plain($text);
        if (preg_match('/^(sim|s|pode|ok|confirm\w*|derruba\w*)\b/u', $plain)) { wa_rds_batch_go($pdo, $phone, $user, $stateData); return; }
        if (preg_match('/^(nao|n|cancela\w*|deixa)\b/u', $plain)) { wa_set_state($pdo, $phone, null, null); wa_send_text($pdo, $phone, 'Ok, não derrubei ninguém.'); return; }
    }
    if ($state === 'rds_pick' && $stateTicket) {
        $plain = rds_plain($text);
        if (!empty($stateData['todos']) && preg_match('/\b(todos|todas)\b/u', $plain)) { wa_rds_pick_all($pdo, $phone, $user, $stateTicket, $stateData); return; }
        $logins = $stateData['logins'] ?? [];
        if (count($logins) === 1 && preg_match('/^(sim|s|pode|isso|ok|derruba\w*|esse|essa)\b/u', $plain)) { wa_rds_pick($pdo, $phone, $user, $stateTicket, (string)$logins[0], $stateData); return; }
        if (preg_match('/^(nao|n|cancela\w*|deixa)\b/u', $plain)) { wa_set_state($pdo, $phone, null, null); wa_send_text($pdo, $phone, "Ok, não derrubei ninguém. O chamado {$stateTicket} ficou aberto.", $stateTicket); return; }
        foreach ($logins as $l) if (str_contains($plain, (string)$l)) { wa_rds_pick($pdo, $phone, $user, $stateTicket, (string)$l, $stateData); return; }
    }

    // Escolha do status escrita por extenso ("em atendimento", "aguardando terceiro")
    if ($state === 'status' && $stateTicket && ($status = wa_find_status($text)) !== null) { wa_set_state($pdo, $phone, null, null); wa_set_status($pdo, $phone, $user, $stateTicket, $status); return; }

    // Respostas a um pedido pendente ("Responder" / "Resolver")
    if ($state === 'comment' && $stateTicket) { wa_set_state($pdo, $phone, null, null); wa_comment($pdo, $phone, $user, $stateTicket, $text); return; }
    if ($state === 'note' && $stateTicket) { wa_set_state($pdo, $phone, null, null); wa_comment($pdo, $phone, $user, $stateTicket, 'interno: ' . $text); return; }
    if ($state === 'solve' && $stateTicket) { wa_set_state($pdo, $phone, null, null); wa_resolve($pdo, $phone, $user, $stateTicket, $text); return; }

    // "derrube o joao.silva": logoff da pessoa no sistema remoto (RDS)
    if (($rds = rds_parse($text)) !== null) {
        if ($rds['login'] === null && !$rds['self'] && wa_ia_tech($pdo, $phone, $user, $text, $state, $stateTicket, $contextTicket)) return;
        wa_rds_tech($pdo, $phone, $user, $rds, $text);
        return;
    }

    // Pedido com verbo de ação ("muda o 0029 para em atendimento", "abre um chamado..."): a IA decide.
    // Vale também na resposta direta a um chamado, para "muda para em atendimento" não ir como mensagem ao solicitante.
    if (preg_match('/\b(mud\w*|pass[ae]\w*|coloc\w*|bot[ae]\w*|resolv\w*|fech\w*|encerr\w*|respond\w*|avis\w*|diz|diga|fal[ae]\w*|anot\w*|abr[ae]|abrir|cri[ae]\w*|reabr\w*|transfer\w*)\b/u', $lower)
        && !($contextTicket && preg_match('/^(resolvid[oa]|resolver|solu[cç][aã]o|assum)/iu', $text))
        && wa_ia_tech($pdo, $phone, $user, $text, $state, $stateTicket, $contextTicket)) return;

    // Resposta direta a uma mensagem de chamado
    if ($contextTicket) {
        if (preg_match('/^(resolvid[oa]|resolver|solu[cç][aã]o)\b\s*:?\s*(.*)$/isu', $text, $r)) { wa_resolve($pdo, $phone, $user, $contextTicket, $r[2]); return; }
        if (preg_match('/^assum/iu', $text)) { wa_assign($pdo, $phone, $user, $contextTicket); return; }
        wa_comment($pdo, $phone, $user, $contextTicket, $text);
        return;
    }

    // Frases curtas: "ver chamado 0012", "o que é o 0012?", "assumir o 0012", "quais os novos?"
    if (count(preg_split('/\s+/', $lower)) <= 8) {
        if (preg_match_all('/\b(\d{4,})\b/', $text, $nums) === 1) {
            $code = $nums[1][0];
            if (!ticket_find($pdo, $code)) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code}."); return; }
            if (preg_match('/\bassum/iu', $lower)) wa_assign($pdo, $phone, $user, $code);
            else wa_reply_ticket($pdo, $phone, $user, $code, '');
            return;
        }
        if (preg_match('/\bnovos?\b|sem respons/u', $lower)) { wa_list_tickets($pdo, $phone, $user, true); return; }
        if (preg_match('/\bfila\b|\bmeus\b|\bminhas?\b|\babertos\b/u', $lower)) { wa_list_tickets($pdo, $phone, $user, false); return; }
    }

    // Nada das regras fixas serviu: a IA tenta entender o pedido
    if (wa_ia_tech($pdo, $phone, $user, $text, $state, $stateTicket, $contextTicket)) return;
    wa_send_help($pdo, $phone, 'Não entendi. 🤔');
}

/** Anexa ao chamado a foto ou o documento recebido; $rest (texto que veio junto) vai como mensagem no chamado. */
function wa_tech_attach(PDO $pdo, string $phone, array $user, string $code, array $media, string $rest): void
{
    if (!ticket_find($pdo, $code)) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code}."); return; }
    $file = wa_download_media((string)($media['id'] ?? ''));
    if (!$file) { wa_send_text($pdo, $phone, 'Não consegui baixar o arquivo. Tente enviar de novo.'); return; }
    $name = trim((string)($media['filename'] ?? '')) ?: ('foto-whatsapp-' . date('Ymd-His') . '.jpg');
    try {
        $saved = ticket_store_attachment($pdo, $user, $code, $file['bytes'], $name);
    } catch (RuntimeException $e) {
        wa_send_text($pdo, $phone, $e->getMessage());
        return;
    }
    if ($rest !== '') wa_comment($pdo, $phone, $user, $code, $rest);
    else wa_send_text($pdo, $phone, "📎 Arquivo anexado ao chamado {$code}: {$saved['name']}", $code);
}

/**
 * Executa o que a IA entendeu da mensagem do técnico. Devolve false se a IA não estiver disponível ou não entendeu.
 * $photo: foto que veio junto (['media'=>['id','filename'], 'desc'=>o que a IA viu]); é anexada ao chamado da ação.
 */
function wa_ia_tech(PDO $pdo, string $phone, array $user, string $text, ?string $state, ?string $stateTicket, ?string $contextTicket, ?array $photo = null): bool
{
    if (ia_blocked() !== null) return false;
    $iaText = $photo ? $text . "\n\n[Foto enviada pelo técnico junto com esta mensagem" . ($photo['desc'] !== '' ? '. Na foto: ' . $photo['desc'] : '') . ']' : $text;
    $ia = ia_tech_interpret($pdo, $user, $phone, $iaText, $state, $stateTicket, $contextTicket);
    if (!$ia) return false;
    $GLOBALS['wa_hook_note'] = 'ok (IA: ' . $ia['acao'] . ($ia['chamado'] !== '' ? ' ' . $ia['chamado'] : '') . ($photo ? ', com foto' : '') . ')';
    $code = $ia['chamado'];
    $needTicket = in_array($ia['acao'], ['mudar_status', 'responder_solicitante', 'nota_interna', 'resolver', 'assumir', 'ver_chamado'], true);
    if ($needTicket && ($code === '' || !ticket_find($pdo, $code))) {
        if ($photo) wa_set_state($pdo, $phone, 'foto', null, $photo); // a foto continua esperando o número do chamado
        wa_send_text($pdo, $phone, $code === '' ? 'De qual chamado? Mande o número (ex.: *0029*).' : "Não encontrei o chamado {$code}.");
        return true;
    }
    wa_set_state($pdo, $phone, null, null);
    // Foto junto de uma ação sobre um chamado existente: anexa nele antes de executar a ação
    if ($photo && $needTicket && in_array($ia['acao'], ['mudar_status', 'responder_solicitante', 'nota_interna', 'resolver', 'assumir'], true)) {
        $file = wa_download_media((string)$photo['media']['id']);
        try { if ($file) ticket_store_attachment($pdo, $user, $code, $file['bytes'], trim((string)$photo['media']['filename']) ?: ('foto-whatsapp-' . date('Ymd-His') . '.jpg')); } catch (RuntimeException $e) { /* a ação segue mesmo sem o anexo */ }
    }
    switch ($ia['acao']) {
        case 'abrir_chamado':
            $users = active_users($pdo);
            $owner = '';
            foreach ($users as $u) if ($ia['solicitante'] !== '' && $u['name'] === $ia['solicitante']) { $owner = 'u' . $u['id']; break; }
            $title = $ia['titulo'] !== '' ? mb_strimwidth($ia['titulo'], 0, 80, '…') : mb_strimwidth($text, 0, 80, '…');
            $desc = ($ia['descricao'] !== '' ? $ia['descricao'] : $text)
                . ($photo && $photo['desc'] !== '' ? "\n\n" . wa_photo_desc(['descricao' => $photo['desc']]) : '') . "

(Aberto pelo WhatsApp. Mensagem: “" . mb_substr($text, 0, 500) . '”)';
            try {
                $t = ticket_create($pdo, $user, ['id' => 'AT-IA' . strtoupper(bin2hex(random_bytes(6))), 'title' => $title, 'description' => $desc,
                    'category' => $ia['categoria'] !== '' ? $ia['categoria'] : 'Outro', 'priority' => $ia['prioridade'], 'location' => $ia['local'], 'owner' => $owner]);
            } catch (InvalidArgumentException $e) {
                wa_send_text($pdo, $phone, 'Não consegui abrir o chamado: ' . $e->getMessage());
                return true;
            }
            $anexo = '';
            if ($photo) {
                $file = wa_download_media((string)$photo['media']['id']);
                try {
                    if (!$file) throw new RuntimeException('download');
                    ticket_store_attachment($pdo, $user, (string)$t['id'], $file['bytes'], trim((string)$photo['media']['filename']) ?: ('foto-whatsapp-' . date('Ymd-His') . '.jpg'));
                    $anexo = ' com a foto anexada';
                } catch (RuntimeException $e) {
                    $anexo = ' (⚠️ a foto não pôde ser anexada; mande de novo com o número na legenda)';
                }
            }
            wa_reply_ticket($pdo, $phone, $user, (string)$t['id'], "✅ Chamado {$t['id']} aberto" . ($owner !== '' && $owner !== 'u' . $user['id'] ? " para {$ia['solicitante']}" : '') . $anexo . '.');
            return true;
        case 'mudar_status':
            if ($ia['status'] === '') { wa_ask_status($pdo, $phone, $code); return true; }
            wa_set_status($pdo, $phone, $user, $code, $ia['status']);
            return true;
        case 'responder_solicitante':
            if ($contextTicket === $code) { wa_comment($pdo, $phone, $user, $code, $text); return true; } // resposta direta: vai como ele escreveu
            if ($ia['texto'] === '') { wa_ask_comment($pdo, $phone, $code, false); return true; }
            wa_comment($pdo, $phone, $user, $code, $ia['texto']);
            return true;
        case 'nota_interna':
            if ($ia['texto'] === '') { wa_ask_comment($pdo, $phone, $code, true); return true; }
            wa_comment($pdo, $phone, $user, $code, 'interno: ' . $ia['texto']);
            return true;
        case 'resolver': wa_resolve($pdo, $phone, $user, $code, $ia['texto']); return true;
        case 'assumir': wa_assign($pdo, $phone, $user, $code); return true;
        case 'ver_chamado': wa_reply_ticket($pdo, $phone, $user, $code, ''); return true;
        case 'minha_fila': wa_list_tickets($pdo, $phone, $user, false); return true;
        case 'sem_responsavel': wa_list_tickets($pdo, $phone, $user, true); return true;
        case 'derrubar_sessao':
            $logins = array_values(array_unique(array_filter(array_map(static fn($l) => rds_plain(trim($l)), preg_split('/[\s,;]+/', strtolower($ia['login'])) ?: []), static fn($l) => rds_valid_login($l) && str_contains($l, '.')))); // só nome.sobrenome: a IA não chuta login
            if ($photo) {
                // Com foto: só logins que estão de fato na mensagem ou na foto (a IA não inventa) e sempre com confirmação
                $seenText = rds_plain($text . ' ' . $photo['desc']);
                $logins = array_values(array_filter($logins, static fn($l) => str_contains($seenText, $l)));
                if (!$logins) { wa_send_text($pdo, $phone, 'Não consegui ler os logins na foto. Mande os nomes por escrito, ex.: *derrube o joao.silva e a maria.silva*'); return true; }
                wa_rds_batch_ask($pdo, $phone, $user, $logins, $text . ' [foto]', true);
                return true;
            }
            if (!$logins) { wa_send_text($pdo, $phone, 'Qual usuário derrubar? Mande o login de rede, ex.: *derrube o joao.silva*'); return true; }
            wa_rds_tech($pdo, $phone, $user, ['login' => $logins[0], 'logins' => $logins, 'self' => false], $text);
            return true;
        case 'consultar_sessoes':
            $term = rds_query_term($ia['login']);
            if ($why = rds_query_open($pdo, $user, $term, $phone)) { wa_send_text($pdo, $phone, '⚠️ ' . $why); return true; }
            wa_send_text($pdo, $phone, '🔎 Consultando quem está logado' . ($term !== '' ? " com “{$term}”" : '') . '… Respondo em alguns segundos.'
                . (rds_agent_online() ? '' : "\n⚠️ O servidor interno não dá sinal há mais de 1 minuto."));
            return true;
        case 'ignorar':
            $GLOBALS['wa_hook_note'] = 'ignorada pela IA (resposta automática)';
            return true;
        case 'perguntar':
            if ($ia['resposta'] === '') return false;
            if ($photo) wa_set_state($pdo, $phone, 'foto', null, $photo); // a foto continua esperando o que fazer
            elseif ($state !== null && $stateTicket) wa_set_state($pdo, $phone, $state, $stateTicket); // continua esperando o mesmo pedido
            wa_send_text($pdo, $phone, '🤖 ' . $ia['resposta'], $stateTicket ?: null);
            return true;
    }
    return false;
}
