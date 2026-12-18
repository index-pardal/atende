<?php
declare(strict_types=1);
// WhatsApp dos colaboradores (solicitantes): abrir chamado, ver os próprios chamados, responder e mandar fotos.
// Chamado por whatsapp.php quando a mensagem vem de uma conta que não é de técnico.
require_once __DIR__ . '/tickets.php';
require_once __DIR__ . '/rds.php';
require_once __DIR__ . '/ia.php';

const WA_REQ_GREETINGS = ['oi', 'ola', 'olá', 'oie', 'bom dia', 'boa tarde', 'boa noite', 'menu', 'ajuda', 'inicio', 'início', 'help', '?', 'opa', 'eai', 'e ai', 'e aí', 'oii', 'oiii', 'ok', 'obrigado', 'obrigada', 'valeu', 'tchau'];
const WA_REQ_MAX_MEDIA = 5;

function wa_req_enabled(): bool
{
    return wa_setting('wa_requesters', '1') === '1';
}

const WA_REQ_IDLE = 240;            // conversa parada há 4 minutos no meio de uma pergunta é encerrada
const WA_REQ_WAITING = ['r_desc', 'r_cat', 'r_loc', 'r_conf', 'r_rds', 'r_com']; // estados em que o bot espera uma resposta

/**
 * Encerra (com aviso) as conversas de colaboradores paradas há mais de 4 minutos no meio de uma pergunta.
 * Roda a cada busca do agente RDS (10 s) e a cada aviso que a Meta manda ao webhook.
 */
function wa_req_close_idle(PDO $pdo): void
{
    if (!wa_enabled()) return;
    $in = implode(',', array_fill(0, count(WA_REQ_WAITING), '?'));
    $stmt = $pdo->prepare("SELECT phone,state,state_ticket,state_at FROM app_wa_contacts WHERE state IN ($in) AND state_at<? LIMIT 20");
    $stmt->execute([...WA_REQ_WAITING, time() - WA_REQ_IDLE]);
    foreach ($stmt->fetchAll() as $c) {
        // só quem conseguir limpar avisa (evita aviso duplicado e não atropela uma mensagem que acabou de chegar)
        $upd = $pdo->prepare('UPDATE app_wa_contacts SET state=NULL, state_ticket=NULL, state_data=NULL, state_at=? WHERE phone=? AND state=? AND state_at=?');
        $upd->execute([time(), $c['phone'], $c['state'], $c['state_at']]);
        if ($upd->rowCount() !== 1) continue;
        $extra = match ((string)$c['state']) {
            'r_rds' => ' Nada foi derrubado.',
            'r_com' => ' Para responder o chamado ' . $c['state_ticket'] . ', é só responder à mensagem dele.',
            default => ' Nenhum chamado foi aberto.',
        };
        wa_send_text($pdo, (string)$c['phone'], '⏱️ Como não houve contato por 4 minutos, o atendimento foi encerrado.' . $extra . "\n\nQuando precisar, é só mandar uma mensagem.");
    }
}

/** Rascunho/pedido pendente da conversa: pergunta em aberto vale 4 minutos; o chamado recém-aberto (para responder), 1 hora. */
function wa_req_state(PDO $pdo, string $phone): array
{
    $stmt = $pdo->prepare('SELECT state,state_ticket,state_data,state_at FROM app_wa_contacts WHERE phone=?');
    $stmt->execute([$phone]);
    $row = $stmt->fetch() ?: [];
    $limit = in_array($row['state'] ?? null, WA_REQ_WAITING, true) ? WA_REQ_IDLE : 3600;
    if ((int)($row['state_at'] ?? 0) <= time() - $limit || empty($row['state']) || !str_starts_with((string)$row['state'], 'r_')) return ['state' => null, 'ticket' => null, 'data' => []];
    return ['state' => (string)$row['state'], 'ticket' => $row['state_ticket'] ? (string)$row['state_ticket'] : null, 'data' => json_decode((string)($row['state_data'] ?? ''), true) ?: []];
}

function wa_req_save(PDO $pdo, string $phone, ?string $state, array $data = [], ?string $ticket = null): void
{
    $pdo->prepare('UPDATE app_wa_contacts SET state=?, state_ticket=?, state_data=?, state_at=? WHERE phone=?')
        ->execute([$state, $ticket, $state ? json_text($data) : null, time(), $phone]);
}

function wa_req_first(array $user): string
{
    return explode(' ', trim((string)$user['name']))[0] ?: 'tudo bem';
}

function wa_req_plain(string $s): string
{
    $s = mb_strtolower(trim($s));
    return strtr($s, ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);
}

function wa_req_menu(PDO $pdo, string $phone, array $user, string $headline = ''): void
{
    $text = ($headline !== '' ? $headline : 'Olá, ' . wa_req_first($user) . '! 👋 Aqui é a Central de TI.')
        . "\n\nPara abrir um chamado, é só *descrever o problema numa mensagem* (pode mandar foto também).\n\n*Ou responda com o número:*\n"
        . wa_numbered([1 => 'Abrir chamado', 2 => 'Meus chamados']);
    wa_req_save($pdo, $phone, 'r_menu');
    wa_send_buttons($pdo, $phone, $text, ['r:abrir' => 'Abrir chamado', 'r:meus' => 'Meus chamados']);
}

function wa_req_ask_comment(PDO $pdo, string $phone, array $user, string $code): void
{
    if (!wa_req_own_ticket($pdo, $user, $code)) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code} entre os seus."); return; }
    wa_req_save($pdo, $phone, 'r_com', [], $code);
    wa_send_text($pdo, $phone, "Escreva a mensagem para a TI sobre o chamado {$code} (ou mande uma foto):", $code);
}

/** Resposta só com um número, conforme a última pergunta do bot. Devolve false quando o número deve ser tratado como texto comum. */
function wa_req_number(PDO $pdo, string $phone, array $user, int $n, ?string $state, array $data, ?string $ticket, ?string $contextTicket): bool
{
    if ($state === 'r_com') $state = 'r_tk'; // número sozinho não vira mensagem para a TI
    if ($contextTicket && wa_req_own_ticket($pdo, $user, $contextTicket)) { $state = 'r_tk'; $ticket = $contextTicket; }
    switch ($state) {
        case 'r_cat':
            $cats = wa_req_categories($pdo);
            if (!isset($cats[$n - 1])) { wa_req_ask_category($pdo, $phone, $data, "Não há a opção {$n}."); return true; }
            $data['category'] = $cats[$n - 1];
            wa_req_after_category($pdo, $phone, $user, $data);
            return true;
        case 'r_loc':
            if ($n !== 1 || trim((string)($user['team'] ?? '')) === '') return false; // "2" pode ser a sala
            $data['location'] = mb_substr(trim((string)$user['team']), 0, 200);
            wa_req_confirm($pdo, $phone, $data);
            return true;
        case 'r_conf':
            if ($n === 1) { wa_req_create($pdo, $phone, $user, $data); return true; }
            if ($n === 2) { wa_req_save($pdo, $phone, 'r_desc', ['desc' => '', 'media' => $data['media'] ?? []]); wa_send_text($pdo, $phone, 'Tudo bem. Descreva o problema de novo em uma mensagem (as fotos já enviadas continuam no rascunho).'); return true; }
            if ($n === 3) { wa_req_save($pdo, $phone, null); wa_req_menu($pdo, $phone, $user, 'Ok, chamado cancelado. Nada foi aberto.'); return true; }
            if ($n === 4) { wa_req_ask_category($pdo, $phone, $data); return true; }
            wa_req_confirm($pdo, $phone, $data);
            return true;
        case 'r_pick':
            $codes = $data['codes'] ?? [];
            if (isset($codes[$n - 1])) wa_req_show($pdo, $phone, $user, (string)$codes[$n - 1]);
            else wa_send_text($pdo, $phone, "Não há a linha {$n} na lista. Responda com um dos números da lista.");
            return true;
        case 'r_tk':
            if ($ticket && $n === 1) { wa_req_ask_comment($pdo, $phone, $user, $ticket); return true; }
            if ($n === 2) { wa_req_list($pdo, $phone, $user); return true; }
            if ($ticket && $n === 3) { wa_req_show($pdo, $phone, $user, $ticket); return true; }
            break;
        default:
            if ($n === 1) { wa_req_start($pdo, $phone, $user); return true; }
            if ($n === 2) { wa_req_list($pdo, $phone, $user); return true; }
    }
    wa_req_menu($pdo, $phone, $user, "Não há a opção {$n}.");
    return true;
}

/** Começa um chamado novo. $text e $media podem já trazer a descrição. */
function wa_req_start(PDO $pdo, string $phone, array $user, string $text = '', array $media = []): void
{
    $data = ['desc' => trim($text), 'media' => $media];
    if ($data['desc'] === '') {
        wa_req_save($pdo, $phone, 'r_desc', $data);
        wa_send_text($pdo, $phone, "📝 Descreva o problema em uma mensagem: o que aconteceu, em qual equipamento ou sistema, e se aparece alguma mensagem de erro.\n\n" . (gemini_enabled() ? 'Se preferir, mande um *áudio* falando. ' : '') . "Pode mandar foto da tela também. Para desistir, escreva *cancelar*.");
        return;
    }
    wa_req_classify($pdo, $phone, $user, $data);
}

/**
 * Com a descrição em mãos: a IA escolhe título, tipo e local e o robô vai direto à confirmação.
 * Sem IA (desligada, limite do mês, erro), segue o caminho de sempre: pergunta o tipo e o local.
 */
function wa_req_classify(PDO $pdo, string $phone, array $user, array $data, string $prefix = ''): void
{
    $cats = wa_req_categories($pdo);
    $ia = ia_blocked() === null ? ia_req_triage($pdo, $user, (string)$data['desc'], $cats) : null;
    if ($ia && !$ia['problema']) {
        wa_req_save($pdo, $phone, 'r_desc', ['desc' => '', 'media' => $data['media'] ?? []]);
        wa_send_text($pdo, $phone, "Não entendi qual é o problema. 🤔 Pode descrever em uma mensagem o que aconteceu, em qual equipamento ou sistema?\n\n(Para desistir, escreva *cancelar*.)");
        return;
    }
    if (!$ia || $ia['categoria'] === '') { wa_req_ask_category($pdo, $phone, $data, $prefix); return; }
    $data['category'] = $ia['categoria'];
    if ($ia['titulo'] !== '') $data['title'] = $ia['titulo'];
    $data['ia'] = 1;
    $local = $ia['local'] !== '' ? $ia['local'] : trim((string)($user['team'] ?? ''));
    if ($local === '') { wa_req_ask_location($pdo, $phone, $user, $data); return; }
    $data['location'] = mb_substr($local, 0, 200);
    wa_req_confirm($pdo, $phone, $data);
}

function wa_req_categories(PDO $pdo): array
{
    $cats = ticket_settings($pdo)['settings']['categories'] ?? [];
    $cats = array_values(array_filter(array_map('strval', is_array($cats) ? $cats : []), static fn($c) => trim($c) !== ''));
    return array_slice($cats ?: ['Hardware', 'Software', 'Acesso', 'Rede', 'Telefonia', 'Outro'], 0, 10);
}

function wa_req_ask_category(PDO $pdo, string $phone, array $data, string $prefix = ''): void
{
    wa_req_save($pdo, $phone, 'r_cat', $data);
    $rows = [];
    $numbers = [];
    foreach (wa_req_categories($pdo) as $i => $c) { $rows["r:cat:{$i}"] = $c; $numbers[$i + 1] = $c; }
    wa_send_list($pdo, $phone, ($prefix !== '' ? $prefix . "\n\n" : '') . "Que tipo de problema é esse? *Responda com o número:*\n" . wa_numbered($numbers), 'Escolher tipo', $rows);
}

function wa_req_after_category(PDO $pdo, string $phone, array $user, array $data): void
{
    if (trim((string)($data['location'] ?? '')) !== '') { wa_req_confirm($pdo, $phone, $data); return; }
    wa_req_ask_location($pdo, $phone, $user, $data);
}

function wa_req_ask_location(PDO $pdo, string $phone, array $user, array $data): void
{
    wa_req_save($pdo, $phone, 'r_loc', $data);
    $team = trim((string)($user['team'] ?? ''));
    $text = '📍 Onde você está? Escreva o setor, a sala ou a unidade.';
    if ($team !== '') { wa_send_buttons($pdo, $phone, $text . "\n\nOu responda *1* para usar: {$team}", ['r:loc:team' => mb_strimwidth($team, 0, 20, '…')]); return; }
    wa_send_text($pdo, $phone, $text);
}

function wa_req_title(string $desc): string
{
    $line = trim(preg_split('/\R/u', $desc)[0] ?? $desc);
    if (preg_match('/^(.{12,}?[.!?])(\s|$)/u', $line, $m)) $line = $m[1];
    $line = rtrim(mb_strimwidth($line, 0, 80, '…'), ' .');
    return mb_strtoupper(mb_substr($line, 0, 1)) . mb_substr($line, 1);
}

function wa_req_ticket_title(array $data): string
{
    $t = trim((string)($data['title'] ?? ''));
    return $t !== '' ? $t : wa_req_title((string)$data['desc']);
}

function wa_req_confirm(PDO $pdo, string $phone, array $data): void
{
    wa_req_save($pdo, $phone, 'r_conf', $data);
    $files = count($data['media'] ?? []);
    $text = "*Confira o chamado:*\n\n*" . wa_req_ticket_title($data) . "*\n" . mb_strimwidth((string)$data['desc'], 0, 600, '…')
        . "\n\nTipo: {$data['category']}\nLocal: " . ($data['location'] !== '' ? $data['location'] : '—')
        . ($files ? "\nAnexos: {$files} arquivo(s)" : '') . "\n\nEstá certo? *Responda com o número:*\n" . wa_numbered([1 => 'Confirmar', 2 => 'Corrigir a descrição', 3 => 'Cancelar', 4 => 'Mudar o tipo']);
    wa_send_buttons($pdo, $phone, $text, ['r:ok' => 'Confirmar', 'r:corrigir' => 'Corrigir', 'r:cancelar' => 'Cancelar']);
}

function wa_req_create(PDO $pdo, string $phone, array $user, array $data): void
{
    try {
        $t = ticket_create($pdo, $user, ['id' => 'AT-WA' . strtoupper(bin2hex(random_bytes(6))), 'title' => wa_req_ticket_title($data), 'description' => (string)$data['desc'] . "\n\n(Aberto pelo WhatsApp" . (!empty($data['ia']) ? '; título e tipo sugeridos pela IA' : '') . ')', 'category' => (string)$data['category'], 'location' => (string)$data['location']]);
    } catch (InvalidArgumentException $e) {
        wa_req_save($pdo, $phone, null);
        wa_send_text($pdo, $phone, 'Não consegui abrir o chamado: ' . $e->getMessage() . ' Tente de novo.');
        return;
    }
    wa_req_save($pdo, $phone, null);
    $failed = 0;
    foreach (array_slice($data['media'] ?? [], 0, WA_REQ_MAX_MEDIA) as $media) {
        $file = wa_download_media((string)($media['id'] ?? ''));
        try {
            if (!$file) throw new RuntimeException('download');
            ticket_store_attachment($pdo, $user, (string)$t['id'], $file['bytes'], (string)($media['name'] ?? ('foto-whatsapp-' . date('Ymd-His') . '.jpg')));
        } catch (RuntimeException $e) {
            $failed++;
        }
    }
    wa_send_buttons($pdo, $phone, "✅ *Chamado {$t['id']} aberto!*\n{$t['title']}\n\nA equipe de TI já foi avisada. As respostas do técnico chegam aqui.\n\nPara mandar mais informação ou foto, *responda a esta mensagem*." . ($failed ? "\n\n⚠️ {$failed} anexo(s) não puderam ser salvos. Mande de novo respondendo a esta mensagem." : '')
        . "\n\n*Ou responda com o número:*\n" . wa_numbered(WA_REQ_TICKET_ACTIONS),
        ["r:ver:{$t['id']}" => 'Ver chamado', 'r:meus' => 'Meus chamados'], (string)$t['id']);
    wa_req_save($pdo, $phone, 'r_tk', [], (string)$t['id']);
}

/**
 * Pedido de derrubar que não dá para fazer sozinho: abre direto o chamado para a TI (sem o menu de tipo/local)
 * e explica o motivo.
 */
function wa_req_rds_ticket(PDO $pdo, string $phone, array $user, ?string $login, string $text, string $why, string $note = ''): void
{
    wa_send_text($pdo, $phone, '⚠️ ' . $why . ' Vou abrir o chamado para a TI derrubar.');
    $cats = wa_req_categories($pdo);
    $category = in_array('Acesso', $cats, true) ? 'Acesso' : (string)end($cats);
    $desc = 'Derrubar a sessão do sistema remoto' . ($login ? " do usuário {$login}" : '') . ".\n\nMensagem: " . trim($text)
        . ($note !== '' ? "\n\n" . $note : '');
    wa_req_create($pdo, $phone, $user, ['desc' => $desc, 'category' => $category, 'location' => mb_substr(trim((string)($user['team'] ?? '')), 0, 200), 'media' => []]);
}

/** Pedido para derrubar a sessão. Devolve false só quando a mensagem não é um pedido claro (segue como conversa comum). */
function wa_req_rds(PDO $pdo, string $phone, array $user, array $rds, string $text): bool
{
    $mine = rds_login_of($user);
    $login = $rds['login'] ?? ($rds['self'] ? $mine : null);
    if (!$login && !$rds['self']) return false; // "derruba" sem dizer quem: trata como conversa comum
    if (!rds_enabled()) { wa_req_rds_ticket($pdo, $phone, $user, $login, $text, 'A derrubada automática está desligada no momento.'); return true; }
    if (!$mine) {
        wa_req_rds_ticket($pdo, $phone, $user, $login, $text, 'Sua conta no Atende ainda não tem o usuário de rede cadastrado, então não consigo confirmar que a sessão é sua.',
            'Para o colaborador conseguir derrubar sozinho pelo WhatsApp, preencha o "Usuário de rede" na conta dele (Usuários → Editar).');
        return true;
    }
    if (!$login) $login = $mine;
    if ($login !== $mine) { wa_req_rds_ticket($pdo, $phone, $user, $login, $text, "Pelo WhatsApp você só pode derrubar a sua própria sessão ({$mine})."); return true; }
    if ($pending = rds_pending($pdo, $login)) { wa_send_text($pdo, $phone, "Já estou derrubando sua sessão (chamado {$pending}). Te aviso aqui em instantes.", $pending); return true; }
    if ($why = rds_check($pdo, $user, $login)) { wa_req_rds_ticket($pdo, $phone, $user, $login, $text, $why); return true; }
    wa_req_save($pdo, $phone, 'r_rds', ['login' => $login, 'text' => mb_substr($text, 0, 500)]);
    wa_send_buttons($pdo, $phone, "Vou *derrubar a sua sessão* ({$login}) no sistema remoto (RC, Topcon e os outros programas do RemoteApp).\n\n⚠️ O que não foi salvo nesses programas será perdido.\n\nPosso derrubar? *Responda com o número:*\n"
        . wa_numbered([1 => 'Sim, derrubar', 2 => 'Cancelar']), ['r:rdsok' => 'Sim, derrubar', 'r:cancelar' => 'Cancelar']);
    return true;
}

function wa_req_rds_go(PDO $pdo, string $phone, array $user, array $data): void
{
    $login = (string)($data['login'] ?? '');
    wa_req_save($pdo, $phone, null);
    if ($pending = rds_pending($pdo, $login)) { wa_send_text($pdo, $phone, "Já estou derrubando sua sessão (chamado {$pending}). Te aviso aqui em instantes.", $pending); return; }
    if ($why = rds_check($pdo, $user, $login)) { wa_send_text($pdo, $phone, '⚠️ ' . $why); return; }
    $t = rds_open($pdo, $user, $login, 'pelo WhatsApp', $phone, (string)($data['text'] ?? ''));
    wa_send_text($pdo, $phone, "⏳ Derrubando sua sessão… (chamado {$t['id']}). Te aviso aqui em alguns segundos.", (string)$t['id']);
}

/** Chamado do próprio solicitante, ou null. */
function wa_req_own_ticket(PDO $pdo, array $user, string $code): ?array
{
    $t = ticket_find($pdo, $code);
    return $t && (int)$t['_owner_id'] === (int)$user['id'] ? $t : null;
}

function wa_req_list(PDO $pdo, string $phone, array $user): void
{
    $stmt = $pdo->prepare('SELECT payload FROM app_tickets WHERE owner_user_id=? ORDER BY id DESC LIMIT 200');
    $stmt->execute([(int)$user['id']]);
    $open = [];
    $done = [];
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $payload) {
        $t = json_decode((string)$payload, true) ?: [];
        if (($t['status'] ?? '') === 'Resolvido') $done[] = $t; else $open[] = $t;
    }
    $rows = array_slice(array_merge($open, array_slice($done, 0, 3)), 0, 10);
    if (!$rows) { wa_req_menu($pdo, $phone, $user, 'Você ainda não tem chamados.'); return; }
    $text = '*Seus chamados*' . ($open ? '' : "\nNenhum em aberto. 🎉 Os últimos resolvidos:") . "\n";
    $options = [];
    $codes = [];
    foreach ($rows as $i => $t) {
        $text .= "\n" . wa_numbered([$i + 1 => "*{$t['id']}* ({$t['status']}) — " . mb_strimwidth((string)$t['title'], 0, 45, '…')]);
        $options["r:ver:{$t['id']}"] = mb_strimwidth("{$t['id']} · {$t['status']}", 0, 24, '…');
        $codes[] = (string)$t['id'];
    }
    if (count($open) > 10) $text .= "\n\n…e mais " . (count($open) - 10) . ' em aberto no site.';
    $text .= "\n\n*Responda com o número da linha* para ver o chamado.";
    wa_req_save($pdo, $phone, 'r_pick', ['codes' => $codes]);
    wa_send_list($pdo, $phone, $text, 'Ver chamado', $options);
}

function wa_req_show(PDO $pdo, string $phone, array $user, string $code, string $headline = ''): void
{
    $t = wa_req_own_ticket($pdo, $user, $code);
    if (!$t) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code} entre os seus."); return; }
    $users = active_users($pdo);
    $techId = user_key_id((string)($t['assignee'] ?? ''));
    $lines = [($headline !== '' ? $headline . "\n\n" : '') . "*Chamado {$t['id']}* · {$t['category']}", '*' . $t['title'] . '*', '', "Status: *{$t['status']}*",
        'Técnico: ' . ($techId && isset($users[$techId]) ? $users[$techId]['name'] : 'aguardando a TI assumir'), 'Aberto em: ' . wa_format_date($t['createdAt'] ?? null)];
    if (($t['status'] ?? '') === 'Resolvido' && !empty($t['solution'])) $lines[] = "\nSolução: " . mb_strimwidth((string)$t['solution'], 0, 400, '…');
    foreach (array_reverse($t['history'] ?? []) as $h) {
        if (($h['kind'] ?? '') === 'comment' && ($h['public'] ?? true) !== false) { $lines[] = "\nÚltima mensagem de {$h['user']}: “" . mb_strimwidth((string)$h['text'], 0, 300, '…') . '”'; break; }
    }
    $lines[] = "\nPara falar com a TI sobre este chamado, *responda a esta mensagem*.";
    wa_send_buttons($pdo, $phone, wa_fit(implode("\n", $lines), "\n\n*Ou responda com o número:*\n" . wa_numbered([1 => WA_REQ_TICKET_ACTIONS[1], 2 => WA_REQ_TICKET_ACTIONS[2]])), ["r:com:{$t['id']}" => 'Responder', 'r:meus' => 'Meus chamados'], (string)$t['id']);
    wa_req_save($pdo, $phone, 'r_tk', [], (string)$t['id']);
}

function wa_req_comment(PDO $pdo, string $phone, array $user, string $code, string $text): void
{
    $text = trim($text);
    if ($text === '') { wa_send_text($pdo, $phone, 'A mensagem está vazia.'); return; }
    if (!wa_req_own_ticket($pdo, $user, $code)) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code} entre os seus."); return; }
    $result = ticket_update($pdo, $user, $code, [], null, [['kind' => 'comment', 'text' => $text]]);
    if ($result['status'] !== 'ok') { wa_send_text($pdo, $phone, "Não foi possível enviar a mensagem no chamado {$code}."); return; }
    wa_send_text($pdo, $phone, "✅ Mensagem registrada no chamado {$code}. A TI vai ver no painel.", $code);
}

function wa_req_attach(PDO $pdo, string $phone, array $user, string $code, array $media, string $caption): void
{
    if (!wa_req_own_ticket($pdo, $user, $code)) { wa_send_text($pdo, $phone, "Não encontrei o chamado {$code} entre os seus."); return; }
    $file = wa_download_media((string)($media['id'] ?? ''));
    if (!$file) { wa_send_text($pdo, $phone, 'Não consegui baixar o arquivo. Tente enviar de novo.'); return; }
    try {
        $saved = ticket_store_attachment($pdo, $user, $code, $file['bytes'], (string)($media['name'] ?? ('foto-whatsapp-' . date('Ymd-His') . '.jpg')));
    } catch (RuntimeException $e) {
        wa_send_text($pdo, $phone, $e->getMessage());
        return;
    }
    if ($caption !== '') { wa_req_comment($pdo, $phone, $user, $code, $caption); return; }
    wa_send_text($pdo, $phone, "📎 Arquivo anexado ao chamado {$code}: {$saved['name']}", $code);
}

/**
 * A IA olha a foto recebida (só fotos; documentos não). Devolve ['relevante'=>bool,'descricao'=>string]
 * ou null quando a IA não pôde ler (desligada, limite do mês, erro): aí o robô segue como antes.
 * A descrição entra no histórico da conversa no lugar de "[image]", para a IA ter o contexto depois.
 */
function wa_photo_read(PDO $pdo, string $waId, array $media, string $caption, bool $tech): ?array
{
    if (ia_blocked() !== null || empty($media['id'])) return null;
    $file = wa_download_media((string)$media['id']);
    if (!$file) return null;
    $seen = ia_read_image($file['bytes'], (string)($file['mime'] ?: ($media['mime_type'] ?? '')), $caption, $tech);
    if (!$seen) { $GLOBALS['wa_hook_note'] = 'ok (foto: IA não leu)'; return null; }
    $GLOBALS['wa_hook_note'] = 'ok (foto: ' . ($seen['relevante'] ? mb_strimwidth($seen['descricao'], 0, 60, '…') : 'sem relação com TI') . ')';
    if ($waId !== '') {
        $pdo->prepare('UPDATE app_wa_messages SET body=? WHERE wa_message_id=? AND direction=?')
            ->execute([mb_substr('[foto' . ($caption !== '' ? ': ' . $caption : '') . '] ' . ($seen['relevante'] ? 'Na foto: ' . $seen['descricao'] : '(sem relação com TI)'), 0, 3000), $waId, 'in']);
    }
    return $seen;
}

/** Texto da descrição do chamado que veio da foto. */
function wa_photo_desc(array $seen): string
{
    return '📷 Na foto (lida pela IA): ' . $seen['descricao'];
}

/** Ponto de entrada: mensagem de um colaborador cadastrado. */
function wa_req_handle(PDO $pdo, string $phone, array $user, array $m, ?string $contextTicket): void
{
    $type = (string)($m['type'] ?? '');
    $st = wa_req_state($pdo, $phone);
    $state = $st['state'];
    $data = $st['data'];

    // Botões, listas e o botão "Abrir" do modelo de aviso
    $action = match ($type) {
        'interactive' => (string)($m['interactive']['button_reply']['id'] ?? $m['interactive']['list_reply']['id'] ?? ''),
        'button' => (string)($m['button']['payload'] ?? ''),
        default => '',
    };
    if ($action !== '') {
        if (preg_match('/^ver:(\d{4,})$/', $action, $a)) $action = 'r:ver:' . $a[1];
        $parts = explode(':', $action, 3);
        $verb = ($parts[0] ?? '') === 'r' ? ($parts[1] ?? '') : '';
        $arg = (string)($parts[2] ?? '');
        switch ($verb) {
            case 'abrir': wa_req_start($pdo, $phone, $user); return;
            case 'meus': wa_req_save($pdo, $phone, null); wa_req_list($pdo, $phone, $user); return;
            case 'ver': wa_req_save($pdo, $phone, null); wa_req_show($pdo, $phone, $user, $arg); return;
            case 'com': wa_req_ask_comment($pdo, $phone, $user, $arg); return;
            case 'cat':
                $cats = wa_req_categories($pdo);
                if ($state !== 'r_cat' || !isset($cats[(int)$arg])) break;
                $data['category'] = $cats[(int)$arg];
                wa_req_after_category($pdo, $phone, $user, $data);
                return;
            case 'loc':
                if ($state !== 'r_loc') break;
                $data['location'] = mb_substr(trim((string)($user['team'] ?? '')), 0, 200);
                wa_req_confirm($pdo, $phone, $data);
                return;
            case 'ok':
                if ($state !== 'r_conf') break;
                wa_req_create($pdo, $phone, $user, $data);
                return;
            case 'corrigir':
                if ($state !== 'r_conf') break;
                wa_req_save($pdo, $phone, 'r_desc', ['desc' => '', 'media' => $data['media'] ?? []]);
                wa_send_text($pdo, $phone, 'Tudo bem. Descreva o problema de novo em uma mensagem (as fotos já enviadas continuam no rascunho).');
                return;
            case 'rdsok':
                if ($state !== 'r_rds') break;
                wa_req_rds_go($pdo, $phone, $user, $data);
                return;
            case 'cancelar':
                wa_req_save($pdo, $phone, null);
                wa_req_menu($pdo, $phone, $user, 'Ok, chamado cancelado. Nada foi aberto.');
                return;
        }
        wa_req_save($pdo, $phone, null);
        wa_req_menu($pdo, $phone, $user, 'Esse botão é de uma conversa antiga.');
        return;
    }

    // Fotos e documentos
    if (in_array($type, ['image', 'document'], true)) {
        $media = $m[$type] ?? [];
        $caption = trim((string)($media['caption'] ?? ''));
        $item = ['id' => (string)($media['id'] ?? ''), 'name' => (string)($media['filename'] ?? ('foto-whatsapp-' . date('Ymd-His') . '.jpg'))];
        $waId = (string)($m['id'] ?? '');
        if (in_array($state, ['r_desc', 'r_cat', 'r_loc', 'r_conf'], true)) {
            if (count($data['media'] ?? []) >= WA_REQ_MAX_MEDIA) { wa_send_text($pdo, $phone, 'Limite de ' . WA_REQ_MAX_MEDIA . ' anexos por chamado. Mande os outros depois, respondendo à mensagem do chamado.'); return; }
            if ($state === 'r_desc') {
                // Ainda sem descrição: a IA olha a foto e, se for de TI, ela vira a descrição (como o áudio vira texto)
                $seen = $type === 'image' ? wa_photo_read($pdo, $waId, $media, $caption, false) : null;
                if ($seen && !$seen['relevante'] && $caption === '') {
                    wa_send_text($pdo, $phone, '📷 Recebi a foto, mas não vi nela um problema de TI, então não guardei. Descreva o problema em uma mensagem (ou mande a foto da tela com o erro). Para desistir, escreva *cancelar*.');
                    return;
                }
                $data['media'][] = $item;
                $desc = implode("\n\n", array_filter([$caption, $seen && $seen['relevante'] ? wa_photo_desc($seen) : '']));
                if ($desc !== '') { $data['desc'] = $desc; wa_req_classify($pdo, $phone, $user, $data, '📎 Recebido.'); return; }
                wa_req_save($pdo, $phone, $state, $data);
                wa_send_text($pdo, $phone, '📎 Recebido. Vai junto com o chamado. Agora descreva o problema em uma mensagem.');
                return;
            }
            $data['media'][] = $item;
            if ($caption !== '') $data['desc'] = trim(($data['desc'] ?? '') . "\n" . $caption);
            wa_req_save($pdo, $phone, $state, $data);
            wa_send_text($pdo, $phone, '📎 Recebido. Vai junto com o chamado.' . ($state === 'r_desc' ? ' Agora descreva o problema em uma mensagem.' : ''));
            return;
        }
        $code = (in_array($state, ['r_com', 'r_tk'], true) ? $st['ticket'] : null) ?: $contextTicket;
        if ($code) { wa_req_save($pdo, $phone, null); wa_req_attach($pdo, $phone, $user, $code, $item, $caption); return; }
        // Foto solta: começa um chamado novo com ela. A IA diz se é de TI e descreve o que viu.
        $seen = $type === 'image' ? wa_photo_read($pdo, $waId, $media, $caption, false) : null;
        if ($seen && !$seen['relevante'] && $caption === '') {
            wa_req_menu($pdo, $phone, $user, '📷 Recebi a foto, mas não vi nela um pedido de TI. Se precisar de ajuda, descreva o problema em uma mensagem.');
            return;
        }
        wa_req_start($pdo, $phone, $user, implode("\n\n", array_filter([$caption, $seen && $seen['relevante'] ? wa_photo_desc($seen) : ''])), [$item]);
        return;
    }

    if ($type !== 'text') { wa_send_text($pdo, $phone, 'Por enquanto entendo texto, fotos e documentos. Descreva o problema numa mensagem para abrir um chamado.'); return; }
    $text = trim((string)($m['text']['body'] ?? ''));
    $plain = wa_req_plain($text);

    if (in_array($plain, ['cancelar', 'cancela', 'sair', 'parar'], true)) { wa_req_save($pdo, $phone, null); wa_req_menu($pdo, $phone, $user, $state ? 'Ok, cancelado. Nada foi aberto.' : ''); return; }
    if (in_array($plain, ['meus', 'meus chamados', 'chamados', 'status', 'meu chamado', 'acompanhar'], true)) { wa_req_save($pdo, $phone, null); wa_req_list($pdo, $phone, $user); return; }

    // Confirmação para derrubar a própria sessão no sistema remoto
    if ($state === 'r_rds') {
        if (in_array($plain, ['1', 'sim', 's', 'confirmar', 'confirmo', 'pode', 'ok', 'isso', 'derrubar', 'sim, derrubar'], true)) { wa_req_rds_go($pdo, $phone, $user, $data); return; }
        if (in_array($plain, ['2', 'nao', 'n'], true)) { wa_req_save($pdo, $phone, null); wa_req_menu($pdo, $phone, $user, 'Ok, não derrubei nada.'); return; }
        wa_req_save($pdo, $phone, null); // escreveu outra coisa: segue como mensagem comum
        $state = null;
    }
    // "me derruba", "derrubar meu usuário": logoff da própria sessão (com confirmação).
    // Vale em qualquer passo: o pedido de derrubar descarta o rascunho de chamado que estiver aberto.
    if (($rds = rds_parse($text)) !== null && wa_req_rds($pdo, $phone, $user, $rds, $text)) return;

    // Só um número curto (1, 2, 3...): opção da última pergunta do bot
    if (preg_match('/^\s*(\d{1,2})\s*[.)]?\s*$/u', $text, $d) && $state !== 'r_desc'
        && wa_req_number($pdo, $phone, $user, (int)$d[1], $state, $data, $st['ticket'], $contextTicket)) return;

    // Passos do chamado em andamento
    if ($state === 'r_desc') {
        if (mb_strlen($text) < 4 || in_array($plain, WA_REQ_GREETINGS, true)) { wa_send_text($pdo, $phone, 'Conte um pouco mais sobre o problema, por favor. (Ou escreva *cancelar*.)'); return; }
        $data['desc'] = $text;
        wa_req_classify($pdo, $phone, $user, $data);
        return;
    }
    if ($state === 'r_cat') {
        foreach (wa_req_categories($pdo) as $c) if (wa_req_plain($c) === $plain) { $data['category'] = $c; wa_req_after_category($pdo, $phone, $user, $data); return; }
        wa_req_ask_category($pdo, $phone, $data, 'Toque em *Escolher tipo* e selecione uma opção. Se não souber, escolha *Outro*.');
        return;
    }
    if ($state === 'r_loc') {
        $data['location'] = mb_substr($text, 0, 200);
        wa_req_confirm($pdo, $phone, $data);
        return;
    }
    if ($state === 'r_conf') {
        if (in_array($plain, ['sim', 's', 'confirmar', 'confirmo', 'ok', 'pode abrir', 'certo', 'isso'], true)) { wa_req_create($pdo, $phone, $user, $data); return; }
        if (in_array($plain, ['nao', 'n', 'corrigir'], true)) { wa_req_save($pdo, $phone, 'r_desc', ['desc' => '', 'media' => $data['media'] ?? []]); wa_send_text($pdo, $phone, 'Tudo bem. Descreva o problema de novo em uma mensagem.'); return; }
        $data['desc'] = trim(($data['desc'] ?? '') . "\n" . $text); // complemento da descrição
        wa_req_confirm($pdo, $phone, $data);
        return;
    }
    if ($state === 'r_com' && $st['ticket']) { wa_req_save($pdo, $phone, null); wa_req_comment($pdo, $phone, $user, $st['ticket'], $text); return; }

    // Resposta direta a uma mensagem de chamado
    if ($contextTicket && wa_req_own_ticket($pdo, $user, $contextTicket)) { wa_req_comment($pdo, $phone, $user, $contextTicket, $text); return; }

    // "0012" sozinho: ver o chamado
    if (preg_match('/^#?(\d{4,})$/', $text, $c)) { wa_req_show($pdo, $phone, $user, $c[1]); return; }
    // Pergunta curta sobre um chamado: "ver chamado 0012", "como está o 0012?"
    if (preg_match_all('/\b(\d{4,})\b/', $text, $nums) === 1 && count(preg_split('/\s+/', $plain)) <= 8
        && preg_match('/\b(ver|veja|mostra\w*|chamado|status|andamento|situacao|detalhes?|como (esta|ta)|o que|qual)\b/', $plain)) {
        wa_req_show($pdo, $phone, $user, $nums[1][0]);
        return;
    }

    if (in_array($plain, ['obrigado', 'obrigada', 'valeu', 'obg', 'vlw', 'brigado', 'tchau', 'ok', 'blz', 'beleza'], true)) { wa_send_text($pdo, $phone, 'Por nada! Se precisar, é só mandar mensagem. 😉'); return; }
    if (in_array($plain, WA_REQ_GREETINGS, true) || mb_strlen($text) < 12) { wa_req_menu($pdo, $phone, $user); return; }

    // Texto livre: já é a descrição do problema
    wa_req_start($pdo, $phone, $user, $text);
}
