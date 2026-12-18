<?php
declare(strict_types=1);
// "Derrubar" (logoff) a sessão de alguém no sistema remoto (RDS/RemoteApp).
// O site só enfileira o pedido; quem faz o logoff é o agente instalado num servidor interno
// (agente-rds/agente-rds.ps1), que busca a fila em rds_agente.php e devolve o resultado.
require_once __DIR__ . '/tickets.php';

const RDS_QUEUE_TIMEOUT = 180;   // pedido sem agente por 3 min → fica para a TI
const RDS_EXEC_TIMEOUT = 300;    // agente pegou e não respondeu em 5 min → fica para a TI
const RDS_SELF_PER_HOUR = 3;     // colaborador: no máximo 3 por hora
const RDS_DEFAULT_PROTECTED = 'administrador, administrator, admin, guest, convidado, krbtgt';

function rds_enabled(): bool
{
    return setting_get('rds_enabled', '0') === '1' && setting_get('rds_agent_token', '') !== '';
}

const RDS_QUERY_VERSION = 2;     // versão do agente que sabe listar as sessões
const RDS_QUERY_TIMEOUT = 90;    // consulta sem resposta em 90 s → avisa quem pediu

/** O agente instalado sabe responder "quem está logado"? */
function rds_agent_can_query(): bool
{
    return (int)setting_get('rds_agent_version', '1') >= RDS_QUERY_VERSION;
}

/**
 * Técnico pergunta quem está logado ("quantos raul tem online?"). Põe a consulta na fila do agente.
 * $term: nome ou parte do login (vazio = todos). Devolve o motivo de não poder, ou null.
 */
function rds_query_open(PDO $pdo, array $actor, string $term, ?string $replyPhone): ?string
{
    if (!rds_enabled()) return 'A integração com o servidor interno está desligada no Atende.';
    if (!actor_is_tech($actor)) return 'Só a equipe de TI pode consultar quem está logado.';
    if (!rds_agent_can_query()) return 'O agente do servidor interno ainda é a versão antiga e não sabe listar as sessões. Ele precisa ser atualizado.';
    $term = rds_query_term($term);
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM app_rds_queries WHERE requested_by=? AND created_at>?");
    $stmt->execute([(int)$actor['id'], time() - 3600]);
    if ((int)$stmt->fetchColumn() >= 30) return 'Muitas consultas na última hora. Aguarde um pouco.';
    $pdo->prepare('INSERT INTO app_rds_queries (term,requested_by,reply_phone,created_at) VALUES (?,?,?,?)')
        ->execute([$term, (int)$actor['id'], $replyPhone, time()]);
    return null;
}

/** Termo da busca só com letras, números, ponto, hífen e sublinhado (minúsculo, sem acento). */
function rds_query_term(string $term): string
{
    return mb_substr((string)preg_replace('/[^a-z0-9._-]/', '', str_replace(' ', '.', trim(rds_plain($term)))), 0, 40);
}

/**
 * Resposta do agente: $sessoes = ['usuario|HOST|Ativo', ...] de todos os hosts verificados; $semResposta = hosts não verificados.
 * Filtra pelo termo e manda a lista a quem pediu.
 */
function rds_query_finish(PDO $pdo, int $id, array $sessoes, string $semResposta): void
{
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("SELECT * FROM app_rds_queries WHERE id=? AND status IN ('fila','exec') FOR UPDATE");
    $stmt->execute([$id]);
    $q = $stmt->fetch();
    if (!$q) { $pdo->rollBack(); return; }
    $pdo->prepare("UPDATE app_rds_queries SET status='feito', done_at=? WHERE id=?")->execute([time(), $id]);
    $pdo->commit();

    $term = (string)$q['term'];
    $parts = array_values(array_filter(explode('.', $term), static fn($p) => $p !== ''));
    $found = [];
    foreach ($sessoes as $entry) {
        [$u, $host, $estado] = array_pad(explode('|', (string)$entry, 3), 3, '');
        $u = strtolower(trim($u));
        if ($u === '' || !rds_valid_login($u)) continue;
        $plain = rds_plain($u);
        $match = $term === '' || str_contains($plain, $term);
        if (!$match && $parts) { $match = true; foreach ($parts as $p) if (!str_contains($plain, $p)) { $match = false; break; } } // "raul siriano" acha raul.siriano
        if (!$match && $term !== '' && count($parts) === 1) { // nome parecido: "rauls" ~ "raul"
            foreach (explode('.', rds_fuzzy_key($u)) as $piece) if (strlen($piece) >= 3 && levenshtein($piece, rds_fuzzy_key($term)) <= 1) { $match = true; break; }
        }
        if (!$match) continue;
        $host = preg_replace('/[^A-Za-z0-9._-]/', '', $host);
        $disc = preg_match('/^disc/i', $estado) ? 'desconectada' : 'ativa';
        $found[$u . '|' . $host] = "• *{$u}* — {$host} ({$disc})";
    }
    ksort($found);
    $n = count($found);
    $label = $term === '' ? 'no sistema remoto' : "com “{$term}”";
    $miss = trim($semResposta) !== '' ? "\n\n⚠️ Não verificado em: {$semResposta}." : '';
    $text = $n === 0
        ? "🔎 Ninguém {$label} logado agora." . $miss
        : "🔎 *{$n}* " . ($n === 1 ? 'sessão' : 'sessões') . " {$label} agora:\n" . implode("\n", array_slice($found, 0, 40)) . ($n > 40 ? "\n…e mais " . ($n - 40) . '.' : '') . $miss
            . "\n\nPara derrubar, mande: *derrube o login* (ex.: *derrube " . explode('|', (string)array_key_first($found))[0] . '*).';
    $phone = (string)($q['reply_phone'] ?? '');
    if ($phone !== '') wa_send_text($pdo, $phone, $text);
}

/** Consultas que o agente não respondeu a tempo. */
function rds_query_expire(PDO $pdo): void
{
    $stmt = $pdo->prepare("SELECT * FROM app_rds_queries WHERE status IN ('fila','exec') AND created_at<? LIMIT 20");
    $stmt->execute([time() - RDS_QUERY_TIMEOUT]);
    foreach ($stmt->fetchAll() as $q) {
        $up = $pdo->prepare("UPDATE app_rds_queries SET status='erro', done_at=? WHERE id=? AND status IN ('fila','exec')");
        $up->execute([time(), (int)$q['id']]);
        if ($up->rowCount() === 1 && !empty($q['reply_phone'])) {
            wa_send_text($pdo, (string)$q['reply_phone'], '⚠️ O servidor interno não respondeu a consulta de quem está logado. Tente de novo em instantes.');
        }
    }
}

const RDS_BATCH_MAX = 20;

/** Domínios de e-mail cujo começo (antes do @) é o login de rede. */
function rds_domains(): array
{
    return array_values(array_filter(preg_split('/[\s,;]+/', strtolower((string)setting_get('rds_domains', 'exemplo.com.br'))) ?: []));
}

function rds_protected(): array
{
    return array_values(array_filter(preg_split('/[\s,;]+/', strtolower((string)setting_get('rds_protected', RDS_DEFAULT_PROTECTED))) ?: []));
}

function rds_valid_login(string $login): bool
{
    return (bool)preg_match('/^[a-z0-9][a-z0-9._-]{1,39}$/', $login);
}

/** Login de rede de uma conta do Atende: o campo "Usuário de rede" da conta, senão o e-mail da empresa; ou null. */
function rds_login_of(array $user): ?string
{
    if (!array_key_exists('ad_login', $user) && !empty($user['id'])) {
        try {
            $stmt = db()->prepare('SELECT ad_login FROM app_users WHERE id=?');
            $stmt->execute([(int)$user['id']]);
            $user['ad_login'] = $stmt->fetchColumn() ?: null;
        } catch (PDOException) {
            $user['ad_login'] = null; // coluna ainda não criada
        }
    }
    $ad = strtolower(trim((string)($user['ad_login'] ?? '')));
    if ($ad !== '' && rds_valid_login($ad)) return $ad;
    $email = strtolower(trim((string)($user['email'] ?? '')));
    if (!str_contains($email, '@')) return null;
    [$local, $domain] = explode('@', $email, 2);
    return in_array($domain, rds_domains(), true) && rds_valid_login($local) ? $local : null;
}

/** Conta ativa do Atende cujo login de rede é $login (para ser a dona do chamado). */
function rds_user_by_login(PDO $pdo, string $login): ?array
{
    try {
        $stmt = $pdo->prepare('SELECT id,name,email,whatsapp,role,team,can_technician,can_admin FROM app_users WHERE active=1 AND ad_login=? LIMIT 1');
        $stmt->execute([$login]);
        if ($u = $stmt->fetch()) return $u;
    } catch (PDOException) {
    }
    foreach (rds_domains() as $domain) {
        $stmt = $pdo->prepare('SELECT id,name,email,whatsapp,role,team,can_technician,can_admin FROM app_users WHERE active=1 AND email=? LIMIT 1');
        $stmt->execute([$login . '@' . $domain]);
        if ($u = $stmt->fetch()) return $u;
    }
    return null;
}

function rds_plain(string $s): string
{
    $s = mb_strtolower($s);
    return strtr($s, ['á'=>'a','à'=>'a','ã'=>'a','â'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);
}

/**
 * Reconhece um pedido de derrubar: "derrube o joao.silva", "derraba o x.y", "me derruba",
 * "fazer logoff do usuário x.y", "desloga a maria.silva".
 * Retorna null se não é pedido; ['login' => 'x.y'|null, 'self' => bool] se é.
 * Só formas de pedido (derruba/derrube/derrubar...), não relatos ("derrubei", "caiu", "derrubou").
 */
function rds_parse(string $text): ?array
{
    $plain = rds_plain(trim($text));
    if (!preg_match('/\b(derr[ua]b(a|e|ar|em|ue|ando)|deslog(a|ar|ue|uem|e)|(fazer|faz|faca|da|de|dar)\s+(o\s+|um\s+)?log\s?off|logoff|log\s?out)\b/u', $plain)) return null;
    $plain = preg_replace('/([a-z0-9])\s+ponto\s+([a-z0-9])/u', '$1.$2', $plain); // áudio: "joao ponto silva"
    $logins = [];
    // aceita EMPRESA\x.y e x.y@dominio; pega todos os logins da mensagem (derrubada em lote)
    if (preg_match_all('/(?:[a-z0-9-]+\\\\)?\b([a-z0-9][a-z0-9_-]*\.[a-z0-9][a-z0-9._-]*)(@[a-z0-9.-]+)?/u', $plain, $all, PREG_SET_ORDER)) {
        foreach ($all as $m) {
            $candidate = rtrim($m[1], '.');
            if (rds_valid_login($candidate) && !preg_match('/\.(com|br|net|org)$/', $candidate) && !in_array($candidate, $logins, true)) $logins[] = $candidate;
        }
    }
    $login = $logins[0] ?? null;
    $self = $login === null && (bool)preg_match('/\b(me|meu|minha|eu|mim)\b/u', $plain);
    return ['login' => $login, 'logins' => $logins, 'self' => $self];
}

/** Por que não dá para derrubar automaticamente (mensagem para quem pediu), ou null se pode. */
function rds_check(PDO $pdo, array $actor, string $login): ?string
{
    if (!rds_enabled()) return 'A derrubada automática está desligada no Atende.';
    if (!rds_valid_login($login)) return "“{$login}” não parece um usuário de rede (ex.: joao.silva).";
    if (in_array($login, rds_protected(), true) || str_starts_with($login, 'svc')) return "O usuário {$login} é protegido e não pode ser derrubado automaticamente.";
    if (!actor_is_tech($actor)) {
        if (rds_login_of($actor) !== $login) return 'Pelo WhatsApp e pelo site você só pode derrubar a sua própria sessão.';
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM app_rds_jobs WHERE ad_user=? AND created_at>?');
        $stmt->execute([$login, time() - 3600]);
        if ((int)$stmt->fetchColumn() >= RDS_SELF_PER_HOUR) return 'Você já pediu ' . RDS_SELF_PER_HOUR . ' vezes na última hora. Para não perder mais trabalho, a TI vai olhar o que está travando.';
    }
    return null;
}

/** Pedido já na fila ou em execução para esse login (código do chamado), ou null. */
function rds_pending(PDO $pdo, string $login): ?string
{
    $stmt = $pdo->prepare("SELECT ticket_code FROM app_rds_jobs WHERE ad_user=? AND status IN ('fila','exec') ORDER BY id DESC LIMIT 1");
    $stmt->execute([$login]);
    return ($c = $stmt->fetchColumn()) !== false ? (string)$c : null;
}

/** Ator usado nas alterações automáticas do chamado. */
function rds_system_actor(): array
{
    return ['id' => 0, 'name' => 'Atende (automático)', 'role' => 'Técnico de TI', 'can_technician' => 1];
}

/** Dados do chamado de "derrubar". O dono é a pessoa derrubada, se tiver conta; senão quem pediu. */
function rds_ticket_data(PDO $pdo, array $actor, string $login, string $origin, string $originalText = ''): array
{
    $owner = rds_user_by_login($pdo, $login);
    $settings = ticket_settings($pdo)['settings'];
    $cats = $settings['categories'] ?? [];
    $category = in_array('Acesso', $cats, true) ? 'Acesso' : (in_array('Software', $cats, true) ? 'Software' : 'Outro');
    $desc = "Pedido para derrubar (fazer logoff) a sessão de {$login} no sistema remoto (RDS/RemoteApp).\nPedido por {$actor['name']} {$origin}."
        . ($originalText !== '' ? "\n\nMensagem: “" . mb_substr($originalText, 0, 500) . '”' : '');
    return ['id' => 'AT-RDS' . strtoupper(bin2hex(random_bytes(6))), 'title' => "Derrubar sessão do sistema remoto: {$login}", 'description' => $desc,
        'category' => $category, 'location' => '', 'owner' => $owner ? 'u' . $owner['id'] : ''];
}

/** Coloca o pedido na fila do agente para o chamado $code. */
function rds_queue(PDO $pdo, array $actor, string $login, string $code, ?string $replyPhone, ?string $batch = null): void
{
    $pdo->prepare('INSERT INTO app_rds_jobs (ticket_code,ad_user,requested_by,reply_phone,created_at,batch) VALUES (?,?,?,?,?,?)')
        ->execute([$code, $login, (int)$actor['id'], $replyPhone, time(), $batch]);
    if ($batch !== null) return; // no lote, o histórico ganha uma linha só (rds_open_batch)
    ticket_update($pdo, rds_system_actor(), $code, [], null, [['kind' => 'status', 'text' => "Pedido enviado ao servidor interno para derrubar a sessão de {$login}.", 'public' => true]], false);
}

/** Abre o chamado e enfileira. Retorna o chamado criado. Chame rds_check antes. */
function rds_open(PDO $pdo, array $actor, string $login, string $origin, ?string $replyPhone, string $originalText = ''): array
{
    $t = ticket_create($pdo, $actor, rds_ticket_data($pdo, $actor, $login, $origin, $originalText), false);
    rds_queue($pdo, $actor, $login, (string)$t['id'], $replyPhone);
    return $t;
}

/** Forma para comparar logins parecidos: sem acento, y→i, w→v, k→c, ph→f, letras repetidas viram uma (grazielle → graziele). */
function rds_fuzzy_key(string $s): string
{
    $s = str_replace('ph', 'f', strtr(rds_plain($s), ['y' => 'i', 'w' => 'v', 'k' => 'c']));
    return (string)preg_replace('/(.)\1+/', '$1', $s);
}

/**
 * Logins logados parecidos com $login (até 2, do mais parecido), para quando o nome exato não foi achado.
 * $logados = ['usuario|HOST', ...] como o agente devolve. Retorna [login => 'HOST', ...].
 */
function rds_similar(string $login, array $logados): array
{
    $key = rds_fuzzy_key($login);
    $parts = explode('.', $key);
    $found = [];
    foreach ($logados as $entry) {
        [$u, $host] = array_pad(explode('|', (string)$entry, 2), 2, '');
        $u = strtolower(trim($u));
        if ($u === '' || $u === $login || !rds_valid_login($u) || isset($found[$u])) continue;
        if (in_array($u, rds_protected(), true) || str_starts_with($u, 'svc')) continue;
        $other = rds_fuzzy_key($u);
        $compare = strlen($u) >= 20 ? substr($key, 0, strlen($other)) : $key; // o quser corta nomes em 20 letras
        $distance = levenshtein($compare, $other);
        $otherParts = explode('.', $other);
        $sameLast = count($parts) > 1 && count($otherParts) > 1 && end($parts) === end($otherParts) && levenshtein($parts[0], $otherParts[0]) <= 2;
        if ($distance <= (strlen($key) >= 10 ? 3 : 2) || $sameLast) $found[$u] = [$distance, preg_replace('/[^A-Za-z0-9._-]/', '', $host)];
    }
    uasort($found, static fn($a, $b) => $a[0] <=> $b[0]);
    return array_map(static fn($f) => (string)$f[1], array_slice($found, 0, 2, true));
}

/** Técnico escolheu um dos logins parecidos: põe o pedido de novo na fila, no mesmo chamado. */
function rds_retry(PDO $pdo, array $actor, string $code, string $wrong, string $login, ?string $replyPhone): ?string
{
    if ($pending = rds_pending($pdo, $login)) return "Já há um pedido em andamento para {$login} (chamado {$pending}).";
    if ($why = rds_check($pdo, $actor, $login)) return $why;
    ticket_update($pdo, $actor, $code, [], null, [['kind' => 'comment', 'text' => "Login corrigido de {$wrong} para {$login} (nome parecido encontrado logado).", 'public' => false]], false);
    // No lote, o pedido corrigido entra no mesmo lote (novo resumo quando terminar) e o errado deixa de contar como pendente
    $stmt = $pdo->prepare("SELECT batch FROM app_rds_jobs WHERE ticket_code=? AND ad_user=? AND batch IS NOT NULL ORDER BY id DESC LIMIT 1");
    $stmt->execute([$code, $wrong]);
    $batch = $stmt->fetchColumn() ?: null;
    if ($batch !== null) $pdo->prepare("UPDATE app_rds_jobs SET status='corrigido' WHERE batch=? AND ad_user=?")->execute([$batch, $wrong]);
    rds_queue($pdo, $actor, $login, $code, $replyPhone, $batch);
    return null;
}

/** Abre um chamado só para derrubar várias pessoas e põe todas na fila. Chame rds_check em cada login antes. */
function rds_open_batch(PDO $pdo, array $actor, array $logins, string $origin, ?string $replyPhone, string $originalText = ''): array
{
    $settings = ticket_settings($pdo)['settings'];
    $cats = $settings['categories'] ?? [];
    $category = in_array('Acesso', $cats, true) ? 'Acesso' : (in_array('Software', $cats, true) ? 'Software' : 'Outro');
    $n = count($logins);
    $desc = "Pedido para derrubar (fazer logoff) a sessão de {$n} usuários no sistema remoto (RDS/RemoteApp):\n- " . implode("\n- ", $logins)
        . "\nPedido por {$actor['name']} {$origin}." . ($originalText !== '' ? "\n\nMensagem: “" . mb_substr($originalText, 0, 500) . '”' : '');
    $t = ticket_create($pdo, $actor, ['id' => 'AT-RDS' . strtoupper(bin2hex(random_bytes(6))), 'title' => "Derrubar sessões do sistema remoto: {$n} usuários",
        'description' => $desc, 'category' => $category, 'location' => '', 'owner' => ''], false);
    $code = (string)$t['id'];
    foreach ($logins as $login) rds_queue($pdo, $actor, $login, $code, $replyPhone, $code);
    ticket_update($pdo, rds_system_actor(), $code, [], null, [['kind' => 'status', 'text' => "Pedido enviado ao servidor interno para derrubar {$n} sessões: " . implode(', ', $logins) . '.', 'public' => true]], false);
    return $t;
}

/** Uma pessoa do lote terminou. Quando todas terminarem, manda um resumo só e resolve o chamado se deu tudo certo. */
function rds_batch_step(PDO $pdo, array $job, string $outcome, string $details, array $logados): void
{
    $login = (string)$job['ad_user'];
    $batch = (string)$job['batch'];
    if ($outcome !== 'ok' && ($similar = rds_similar($login, $logados))) {
        $first = (string)array_key_first($similar);
        $pdo->prepare('UPDATE app_rds_jobs SET suggest=? WHERE id=?')->execute([$first . '|' . $similar[$first], (int)$job['id']]);
    }
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM app_rds_jobs WHERE batch=? AND status IN ('fila','exec')");
    $stmt->execute([$batch]);
    if ((int)$stmt->fetchColumn() > 0) return;
    $stmt = $pdo->prepare("SELECT * FROM app_rds_jobs WHERE batch=? AND summarized=0 AND status NOT IN ('fila','exec','corrigido') ORDER BY id");
    $stmt->execute([$batch]);
    $rows = $stmt->fetchAll();
    if (!$rows) return;
    $ids = implode(',', array_map(static fn($r) => (int)$r['id'], $rows));
    if ($pdo->exec("UPDATE app_rds_jobs SET summarized=1 WHERE summarized=0 AND id IN ($ids)") === 0) return; // outro processo já resumiu

    $lines = [];
    $suggest = [];
    $failed = 0;
    foreach ($rows as $r) {
        $u = (string)$r['ad_user'];
        $d = trim((string)$r['result']);
        if ($r['suggest'] !== '') {
            [$s, $h] = array_pad(explode('|', (string)$r['suggest'], 2), 2, '');
            $suggest[$s] = ['wrong' => $u, 'host' => $h];
            $lines[] = "🔎 {$u}: não estava logado; parecido: {$s}" . ($h !== '' ? " ({$h})" : '');
        } elseif ($r['status'] === 'ok') $lines[] = "✅ {$u}" . ($d !== '' ? " ({$d})" : '');
        elseif ($r['status'] === 'nenhuma') $lines[] = "ℹ️ {$u}: não estava logado";
        else { $lines[] = "⚠️ {$u}: " . ($d !== '' ? $d : 'falhou'); $failed++; }
    }
    // Resolve só quando todas as pessoas do lote (incluindo rodadas anteriores) terminaram bem e não há sugestão esperando resposta
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM app_rds_jobs WHERE batch=? AND (status NOT IN ('ok','nenhuma','corrigido') OR (suggest<>'' AND status<>'corrigido'))");
    $stmt->execute([$batch]);
    $resolved = (int)$stmt->fetchColumn() === 0;

    $system = rds_system_actor();
    $plain = implode("\n", $lines);
    $t = ticket_find($pdo, $batch);
    if ($t && $resolved) {
        $solution = "Derrubada em lote concluída:\n{$plain}";
        ticket_update($pdo, $system, $batch, ['status' => 'Resolvido', 'solution' => $solution], null,
            [['kind' => 'status', 'text' => 'Status alterado para Resolvido.'], ['kind' => 'status', 'text' => "Solução registrada: {$solution}"]], false);
    } elseif ($t) {
        ticket_update($pdo, $system, $batch, [], null, [['kind' => 'comment', 'text' => "Resultado da derrubada em lote:\n{$plain}" . ($failed ? "\nFazer as que falharam pelo Gerenciador do Servidor." : ''), 'public' => false]], false);
        if ($failed) foreach (active_users($pdo) as $uid => $u) {
            if (row_is_technician($u) && $uid !== (int)$job['requested_by']) wa_notify_tech($pdo, $u, ticket_find($pdo, $batch) ?? $t, "⚠️ Falhou a derrubada de {$failed} usuário(s) do lote");
        }
    }

    $phone = (string)($job['reply_phone'] ?? '');
    if ($phone === '') return;
    $text = "📋 *Derrubada em lote* (chamado {$batch})\n{$plain}\n\n" . ($resolved ? 'Chamado resolvido.' : 'O chamado ficou aberto.');
    if (!$suggest) { wa_send_text($pdo, $phone, $text, $batch); return; }
    $logins = array_keys($suggest);
    $options = [];
    $buttons = [];
    foreach ($logins as $i => $s) { $options[$i + 1] = "Derrubar *{$s}*"; $buttons["rdsok:{$batch}:{$s}"] = $s; }
    $all = count($logins) > 1;
    if ($all) { $options[count($logins) + 1] = 'Derrubar todos os parecidos'; $buttons["rdstodos:{$batch}"] = 'Todos os parecidos'; }
    $options[count($options) + 1] = 'Não derrubar';
    $buttons["rdsno:{$batch}"] = 'Não derrubar';
    $pdo->prepare('UPDATE app_wa_contacts SET state=?, state_ticket=?, state_data=?, state_at=? WHERE phone=?')
        ->execute(['rds_pick', $batch, json_text(['logins' => $logins, 'wrongs' => array_map(static fn($v) => $v['wrong'], $suggest), 'todos' => $all]), time(), $phone]);
    $text .= "\n\n*Responda com o número:*\n" . wa_numbered($options);
    if (count($buttons) <= 3) wa_send_buttons($pdo, $phone, $text, $buttons, $batch);
    else wa_send_text($pdo, $phone, $text, $batch);
}

/**
 * Resultado do agente. $outcome: ok (derrubou), nenhuma (não havia sessão), erro.
 * ok/nenhuma resolvem o chamado; erro deixa aberto e avisa os técnicos.
 * $logados (quem estava logado, quando o login exato não foi achado) serve para sugerir nomes parecidos.
 */
function rds_finish(PDO $pdo, int $jobId, string $outcome, string $details, array $logados = []): void
{
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("SELECT * FROM app_rds_jobs WHERE id=? AND status IN ('fila','exec') FOR UPDATE");
    $stmt->execute([$jobId]);
    $job = $stmt->fetch();
    if (!$job) { $pdo->rollBack(); return; }
    $outcome = in_array($outcome, ['ok', 'nenhuma', 'erro'], true) ? $outcome : 'erro';
    $details = trim(mb_substr($details, 0, 450));
    $pdo->prepare('UPDATE app_rds_jobs SET status=?, result=?, done_at=? WHERE id=?')->execute([$outcome, $details, time(), $jobId]);
    $pdo->commit();
    if (!empty($job['batch'])) { $job['result'] = $details; rds_batch_step($pdo, $job, $outcome, $details, $logados); return; }

    $code = (string)$job['ticket_code'];
    $login = (string)$job['ad_user'];
    $t = ticket_find($pdo, $code);
    $phone = (string)($job['reply_phone'] ?? '');
    $requester = active_users($pdo)[(int)$job['requested_by']] ?? [];
    $selfRequest = rds_login_of($requester) === $login && !actor_is_tech($requester);// colaborador pedindo a própria sessão (texto da resposta); a TI sempre recebe o texto técnico
    $ownerAsked = $t && (int)$t['_owner_id'] === (int)$job['requested_by'];      // dono do chamado é quem pediu (já recebe a resposta)
    $system = rds_system_actor();

    // Não achou o login exato, mas há alguém logado com nome parecido (grazieli → grazielle): pergunta antes de derrubar.
    $similar = ($outcome !== 'ok' && !$selfRequest && $t) ? rds_similar($login, $logados) : [];
    if ($similar) {
        $list = implode(', ', array_map(static fn($u, $h) => $h !== '' ? "{$u} ({$h})" : $u, array_keys($similar), $similar));
        ticket_update($pdo, $system, $code, [], null, [['kind' => 'comment', 'text' => "{$login} não estava logado. Logado com nome parecido: {$list}." . ($details !== '' ? " ({$details})" : ''), 'public' => false]], false);
        if ($phone !== '') {
            $logins = array_keys($similar);
            $options = [];
            $buttons = [];
            foreach ($logins as $i => $u) { $options[$i + 1] = "Derrubar *{$u}*" . ($similar[$u] !== '' ? " ({$similar[$u]})" : ''); $buttons["rdsok:{$code}:{$u}"] = $u; }
            $options[count($logins) + 1] = 'Não derrubar';
            $buttons["rdsno:{$code}"] = 'Não derrubar';
            $pdo->prepare('UPDATE app_wa_contacts SET state=?, state_ticket=?, state_data=?, state_at=? WHERE phone=?')
                ->execute(['rds_pick', $code, json_text(['logins' => $logins, 'wrong' => $login]), time(), $phone]);
            wa_send_buttons($pdo, $phone, "🔎 Não achei *{$login}* logado, mas achei " . (count($logins) > 1 ? 'nomes parecidos' : 'um nome parecido') . " (chamado {$code}).\n*Responda com o número:*\n" . wa_numbered($options), $buttons, $code);
            return;
        }
        $outcome = 'erro'; // pedido pelo site: fica aberto para a TI conferir o nome
        $details = trim($details . ($details !== '' ? '; ' : '') . "nome parecido logado: {$list}");
    }

    $where = $details !== '' ? " ({$details})" : '';
    if ($t && $outcome !== 'erro') {
        $solution = $outcome === 'ok'
            ? "Sessão de {$login} derrubada automaticamente{$where}. Pode abrir o sistema de novo."
            : "Não havia sessão aberta de {$login} nos servidores{$where}. Pode abrir o sistema normalmente.";
        ticket_update($pdo, $system, $code, ['status' => 'Resolvido', 'solution' => $solution],
            null, [['kind' => 'status', 'text' => 'Status alterado para Resolvido.'], ['kind' => 'status', 'text' => "Solução registrada: {$solution}"]],
            !($ownerAsked && $phone !== '')); // quem pediu pelo WhatsApp recebe a resposta abaixo; o dono, se for outra pessoa, o aviso normal de resolvido
    } elseif ($t) {
        ticket_update($pdo, $system, $code, [], null, [['kind' => 'comment', 'text' => "Não foi possível derrubar automaticamente: {$details}. Fazer pelo Gerenciador do Servidor.", 'public' => false]], false);
        foreach (active_users($pdo) as $uid => $u) {
            if (row_is_technician($u) && $uid !== (int)$job['requested_by']) wa_notify_tech($pdo, $u, ticket_find($pdo, $code) ?? $t, "⚠️ Falhou a derrubada automática de {$login}");
        }
    }

    if ($phone === '') return;
    $text = match ($outcome) {
        'ok' => $selfRequest
            ? "✅ *Pronto!* Sua sessão foi encerrada{$where}.\nPode abrir o sistema de novo. O chamado {$code} foi resolvido."
            : "✅ *{$login}* derrubado{$where}. Chamado {$code} resolvido.",
        'nenhuma' => $selfRequest
            ? "ℹ️ Não encontrei nenhuma sessão sua aberta nos servidores. Pode abrir o sistema normalmente. Se continuar travando, responda a esta mensagem."
            : "ℹ️ Não havia sessão aberta de *{$login}*{$where}. Chamado {$code} resolvido.",
        default => $selfRequest
            ? "⚠️ Não consegui derrubar sua sessão automaticamente. O chamado {$code} ficou aberto e a TI já foi avisada."
            : "⚠️ Falhou a derrubada de *{$login}*: {$details}\nO chamado {$code} ficou aberto.",
    };
    wa_send_text($pdo, $phone, $text, $code);
}

/** Pedidos parados (agente desligado ou travado) viram erro e ficam para a TI. */
function rds_expire(PDO $pdo): void
{
    $stmt = $pdo->prepare("SELECT id,status FROM app_rds_jobs WHERE (status='fila' AND created_at<?) OR (status='exec' AND picked_at<?) LIMIT 20");
    $stmt->execute([time() - RDS_QUEUE_TIMEOUT, time() - RDS_EXEC_TIMEOUT]);
    foreach ($stmt->fetchAll() as $j) {
        rds_finish($pdo, (int)$j['id'], 'erro', $j['status'] === 'fila' ? 'o servidor interno (agente) não buscou o pedido; ele pode estar desligado' : 'o agente não devolveu o resultado');
    }
    rds_query_expire($pdo);
}

/** "Agente conectado" se buscou a fila no último minuto. */
function rds_agent_online(): bool
{
    return (int)setting_get('rds_last_poll', '0') > time() - 60;
}
