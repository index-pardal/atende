<?php
declare(strict_types=1);
// Regras de chamados usadas pelo painel (api.php) e pelo WhatsApp (whatsapp.php).
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/wa.php';

const TICKET_STATUSES = ['Novo','Em triagem','Em atendimento','Aguardando colaborador','Aguardando terceiro','Resolvido'];
const TICKET_PRIORITIES = ['Crítica','Alta','Média','Baixa'];
const HISTORY_KINDS = ['created','status','comment','priority','assignment','attachment'];
const TICKET_FIELD_LABELS = ['title'=>'título','description'=>'descrição','category'=>'categoria','priority'=>'prioridade','location'=>'local','assignee'=>'técnico','status'=>'status','diagnosis'=>'diagnóstico','solution'=>'solução','minutes'=>'tempo gasto'];
const ATTACHMENT_TYPES = [
    'image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp',
    'application/pdf'=>'pdf','text/plain'=>'txt','application/msword'=>'doc',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx',
    'application/vnd.ms-excel'=>'xls','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'=>'xlsx',
];

function now_iso(): string { return gmdate('Y-m-d\TH:i:s\Z'); }
function json_text(mixed $value): string { return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function user_key_id(string $key): ?int { return preg_match('/^u(\d+)$/', $key, $m) ? (int)$m[1] : null; }
function same_value(mixed $a, mixed $b): bool {
    $norm = static fn($v) => $v === null ? '' : (is_scalar($v) ? (string)$v : json_text($v));
    return $norm($a) === $norm($b);
}
function actor_is_tech(array $u): bool { return ($u['role'] ?? '') === 'Técnico de TI' || is_admin_user($u) || !empty($u['can_technician']); }
function row_is_technician(array $u): bool { return ($u['role'] ?? '') === 'Técnico de TI' || (int)($u['can_technician'] ?? 0) === 1; }

function default_ticket_settings(): array
{
    return ['slaPauseCollaborator'=>true,'slaPauseThirdParty'=>false,'notifyNewTicket'=>false,'slaRules'=>['Crítica'=>['first'=>1,'resolve'=>4],'Alta'=>['first'=>4,'resolve'=>12],'Média'=>['first'=>8,'resolve'=>32],'Baixa'=>['first'=>16,'resolve'=>72]],'slaCategoryRules'=>[],'categoryPriority'=>['Hardware'=>'Alta','Software'=>'Média','Acesso'=>'Média','Rede'=>'Alta','Telefonia'=>'Média','Outro'=>'Média'],'categories'=>['Hardware','Software','Acesso','Rede','Telefonia','Outro']];
}
function state_raw(PDO $pdo, string $key, bool $lock = false): ?string
{
    $s = $pdo->prepare('SELECT state_value FROM app_state WHERE state_key=?' . ($lock ? ' FOR UPDATE' : ''));
    $s->execute([$key]);
    $v = $s->fetchColumn();
    return $v === false ? null : (string)$v;
}
function state_set(PDO $pdo, string $key, mixed $value): string
{
    $json = json_text($value);
    $pdo->prepare('INSERT INTO app_state (state_key,state_value) VALUES (?,?) ON DUPLICATE KEY UPDATE state_value=VALUES(state_value)')->execute([$key, $json]);
    return $json;
}
function ticket_settings(PDO $pdo): array
{
    $raw = state_raw($pdo, 'settings');
    $settings = $raw === null ? default_ticket_settings() : (json_decode($raw, true) ?: default_ticket_settings());
    return ['settings' => $settings, 'hash' => sha1($raw ?? '')];
}

/** Pessoas ativas indexadas por id (com e-mail e WhatsApp, só para uso no servidor). */
function active_users(PDO $pdo, bool $refresh = false): array
{
    static $cache = null;
    if ($cache === null || $refresh) {
        $cache = [];
        foreach ($pdo->query('SELECT id,name,email,whatsapp,whatsapp_notify,role,team,can_technician,can_admin FROM app_users WHERE active=1 ORDER BY name')->fetchAll() as $u) $cache[(int)$u['id']] = $u;
    }
    return $cache;
}

/** Anexos agrupados por chamado: [código => [anexo, ...]]. Com $code, só os desse chamado. */
function ticket_attachments(PDO $pdo, ?string $code = null): array
{
    $sql = 'SELECT ticket_code,attachment_id AS id,file_name AS name,mime_type AS type,file_size AS size FROM app_attachments' . ($code !== null ? ' WHERE ticket_code=?' : '') . ' ORDER BY uploaded_at';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($code !== null ? [$code] : []);
    $out = [];
    foreach ($stmt->fetchAll() as $a) {
        $c = (string)$a['ticket_code'];
        unset($a['ticket_code']);
        $a['size'] = (int)$a['size'];
        $out[$c][] = $a;
    }
    return $out;
}

/** $attachments: resultado de ticket_attachments() já carregado (evita uma consulta por chamado na lista). */
function ticket_for_viewer(PDO $pdo, array $ticket, bool $tech, ?array $attachments = null): array
{
    $code = (string)($ticket['id'] ?? '');
    $attachments ??= ticket_attachments($pdo, $code);
    $legacy = array_values(array_filter($ticket['attachments'] ?? [], static fn($a) => is_array($a) && empty($a['id'])));
    $stored = $attachments[$code] ?? [];
    $ticket['attachments'] = $stored ?: $legacy;
    if (!$tech) {
        $ticket['history'] = array_values(array_filter($ticket['history'] ?? [], static fn($h) => ($h['public'] ?? true) !== false));
        unset($ticket['diagnosis']);
    }
    return $ticket;
}

function ticket_find(PDO $pdo, string $code): ?array
{
    $stmt = $pdo->prepare('SELECT owner_user_id,payload FROM app_tickets WHERE ticket_code=? LIMIT 1');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) return null;
    $t = json_decode((string)$row['payload'], true) ?: [];
    $t['_owner_id'] = (int)$row['owner_user_id'];
    return $t;
}

/** Abre um chamado. Lança InvalidArgumentException com mensagem para o usuário se os dados forem inválidos. */
function ticket_create(PDO $pdo, array $actor, array $incoming, bool $notify = true): array
{
    $users = active_users($pdo);
    $myId = (int)$actor['id'];
    $myName = (string)$actor['name'];
    $tech = actor_is_tech($actor);
    $clientId = (string)($incoming['id'] ?? '');
    if (!preg_match('/^AT-[A-Z0-9-]{6,36}$/', $clientId)) throw new InvalidArgumentException('Dados do chamado inválidos.');
    $ownerId = user_key_id((string)($incoming['owner'] ?? ''));
    if (!$tech || !$ownerId || !isset($users[$ownerId])) $ownerId = $myId;
    $title = trim(mb_substr((string)($incoming['title'] ?? ''), 0, 640));
    $description = trim(mb_substr((string)($incoming['description'] ?? ''), 0, 16000));
    if ($title === '' || $description === '') throw new InvalidArgumentException('Preencha o título e a descrição.');
    $settings = ticket_settings($pdo)['settings'];
    $category = mb_substr((string)($incoming['category'] ?? 'Outro'), 0, 80);
    $priority = $settings['categoryPriority'][$category] ?? 'Média';
    if ($tech && in_array($incoming['priority'] ?? '', TICKET_PRIORITIES, true)) $priority = $incoming['priority'];
    $now = now_iso();
    $ownerName = (string)($users[$ownerId]['name'] ?? $myName);
    $t = ['id'=>$clientId,'title'=>$title,'description'=>$description,'category'=>$category,'priority'=>$priority,'location'=>mb_substr((string)($incoming['location'] ?? ''),0,200),'owner'=>'u'.$ownerId,'openedBy'=>'u'.$myId,'assignee'=>null,'status'=>'Novo','createdAt'=>$now,'updatedAt'=>$now,'firstResponseAt'=>null,'diagnosis'=>'','solution'=>'','minutes'=>0,'attachments'=>[],
        'history'=>[['kind'=>'created','user'=>$myName,'at'=>$now,'text'=>$ownerId === $myId ? 'Chamado aberto.' : "Chamado aberto por {$myName} para {$ownerName}.",'public'=>true]]];
    $pdo->beginTransaction();
    $pdo->prepare('INSERT INTO app_tickets (ticket_code,owner_user_id,payload) VALUES (?,?,?)')->execute([$clientId,$ownerId,json_text($t)]);
    $rowId = (int)$pdo->lastInsertId();
    $t['id'] = str_pad((string)$rowId, 4, '0', STR_PAD_LEFT);
    $pdo->prepare('UPDATE app_tickets SET ticket_code=?,payload=? WHERE id=?')->execute([$t['id'],json_text($t),$rowId]);
    $pdo->commit();
    if ($notify) ticket_notify_created($pdo, $actor, $t, $ownerId, $settings);
    return $t;
}

/**
 * Aplica alterações a um chamado como $actor.
 * $base = valores que a pessoa via quando começou a editar (para detectar conflito); null = sem checagem (WhatsApp).
 * Retorna ['status' => ok|conflict|gone|forbidden, 'ticket' => ..., 'conflicts' => [...]].
 */
function ticket_update(PDO $pdo, array $actor, string $code, array $changes, ?array $base, array $addHistory, bool $notify = true): array
{
    $users = active_users($pdo);
    $myId = (int)$actor['id'];
    $myName = (string)$actor['name'];
    $tech = actor_is_tech($actor);
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT id,owner_user_id,payload FROM app_tickets WHERE ticket_code=? FOR UPDATE');
    $stmt->execute([$code]);
    $row = $stmt->fetch();
    if (!$row) { $pdo->rollBack(); return ['status'=>'gone']; }
    if (!$tech && (int)$row['owner_user_id'] !== $myId) { $pdo->rollBack(); return ['status'=>'forbidden']; }
    $t = json_decode((string)$row['payload'], true) ?: [];
    $old = $t;
    $allowed = $tech ? ['title','description','category','priority','location','assignee','status','diagnosis','solution','minutes'] : ['title','description','location'];
    $conflicts = [];
    foreach ($changes as $field => $value) {
        if (!in_array($field, $allowed, true)) continue;
        $value = match ($field) {
            'title' => trim(mb_substr((string)$value, 0, 640)),
            'description', 'diagnosis', 'solution' => mb_substr((string)$value, 0, 16000),
            'location' => mb_substr((string)$value, 0, 200),
            'category' => mb_substr((string)$value, 0, 80),
            'minutes' => max(0, min(100000, (int)$value)),
            'status' => in_array($value, TICKET_STATUSES, true) ? $value : ($t['status'] ?? 'Novo'),
            'priority' => in_array($value, TICKET_PRIORITIES, true) ? $value : ($t['priority'] ?? 'Média'),
            'assignee' => ($value && ($aid = user_key_id((string)$value)) && isset($users[$aid]) && row_is_technician($users[$aid])) ? 'u'.$aid : null,
        };
        if (same_value($t[$field] ?? null, $value)) continue;
        if ($base !== null && array_key_exists($field, $base) && !same_value($t[$field] ?? null, $base[$field])) { $conflicts[] = $field; continue; }
        $t[$field] = $value;
    }
    if ($conflicts) { $pdo->rollBack(); return ['status'=>'conflict','ticket'=>$old,'conflicts'=>$conflicts]; }
    $now = now_iso();
    $newComments = [];
    foreach (array_slice($addHistory, 0, 10) as $h) {
        if (!is_array($h)) continue;
        $text = trim(mb_substr((string)($h['text'] ?? ''), 0, 16000));
        $kind = in_array($h['kind'] ?? '', HISTORY_KINDS, true) ? $h['kind'] : 'comment';
        if ($text === '' || (!$tech && !in_array($kind, ['comment','attachment'], true))) continue;
        $public = $tech ? (($h['public'] ?? true) !== false) : true;
        $t['history'][] = ['kind'=>$kind,'user'=>$myName,'at'=>$now,'text'=>$text,'public'=>$public];
        if ($kind === 'comment' && $public) $newComments[] = $text;
    }
    if ($tech && empty($t['firstResponseAt']) && ($t['status'] ?? 'Novo') !== 'Novo') $t['firstResponseAt'] = $now;
    $t['updatedAt'] = $now;
    $pdo->prepare('UPDATE app_tickets SET payload=? WHERE id=?')->execute([json_text($t), (int)$row['id']]);
    $pdo->commit();
    if ($notify) ticket_notify_update($pdo, $actor, $old, $t, (int)$row['owner_user_id'], $newComments);
    return ['status'=>'ok','ticket'=>$t];
}

/** Caminho do arquivo de um anexo, ou null se o nome gravado não tem o formato esperado. */
function attachment_path(string $diskName): ?string
{
    return preg_match('/^[a-f0-9]{64}\.(' . implode('|', array_unique(ATTACHMENT_TYPES)) . ')$/', $diskName) ? __DIR__ . '/private_uploads/' . $diskName : null;
}

/** Apaga do disco os arquivos de anexos já removidos do banco. */
function delete_attachment_files(array $diskNames): void
{
    foreach ($diskNames as $file) {
        $path = attachment_path((string)$file);
        if ($path !== null && is_file($path)) @unlink($path);
    }
}

/**
 * Guarda um arquivo como anexo do chamado (site e WhatsApp). Confira antes se $actor pode ver o chamado.
 * Devolve ['id','name','type','size'] ou lança RuntimeException (código 404, 413, 415 ou 500) com a mensagem para a pessoa.
 */
function attachment_store(PDO $pdo, array $actor, string $code, string $bytes, string $fileName, int $maxBytes): array
{
    $ticket = ticket_find($pdo, $code);
    if (!$ticket) throw new RuntimeException('Chamado não encontrado.', 404);
    $mb = (int)round($maxBytes / 1048576);
    if (strlen($bytes) < 1 || strlen($bytes) > $maxBytes) throw new RuntimeException("Cada anexo deve ter no máximo {$mb} MB.", 413);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if (!is_string($mime) || !isset(ATTACHMENT_TYPES[$mime])) throw new RuntimeException('Tipo de arquivo não permitido. Envie foto, PDF, Word, Excel ou TXT.', 415);
    $name = preg_replace('/[\x00-\x1F\x7F\/\\\\]/u', '', $fileName) ?: 'anexo.' . ATTACHMENT_TYPES[$mime];
    $name = mb_strcut($name, 0, 180, 'UTF-8');
    $dir = __DIR__ . '/private_uploads';
    if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Não foi possível preparar o armazenamento de anexos.', 500);
    if (!is_file($dir . '/.htaccess') && file_put_contents($dir . '/.htaccess', "Require all denied\n") === false) throw new RuntimeException('Não foi possível proteger a pasta de anexos na hospedagem.', 500);
    if (!is_file($dir . '/index.html')) file_put_contents($dir . '/index.html', '');
    $diskName = bin2hex(random_bytes(32)) . '.' . ATTACHMENT_TYPES[$mime];
    if (file_put_contents($dir . '/' . $diskName, $bytes) === false) throw new RuntimeException('Não foi possível guardar o arquivo na hospedagem.', 500);
    $id = bin2hex(random_bytes(24));
    try {
        $pdo->prepare('INSERT INTO app_attachments (attachment_id,ticket_code,owner_user_id,uploaded_by,file_name,mime_type,file_size,disk_name) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$id, $code, $ticket['_owner_id'], (int)$actor['id'], $name, $mime, strlen($bytes), $diskName]);
    } catch (Throwable $e) {
        @unlink($dir . '/' . $diskName);
        throw new RuntimeException('Não foi possível registrar o anexo no chamado.', 500);
    }
    return ['id' => $id, 'name' => $name, 'type' => $mime, 'size' => strlen($bytes)];
}

/** Anexo recebido pelo WhatsApp (até 5 MB): guarda e registra no histórico. Lança RuntimeException. */
function ticket_store_attachment(PDO $pdo, array $actor, string $code, string $bytes, string $fileName): array
{
    $saved = attachment_store($pdo, $actor, $code, $bytes, $fileName, 5 * 1024 * 1024);
    ticket_update($pdo, $actor, $code, [], null, [['kind'=>'attachment','text'=>"Anexo adicionado pelo WhatsApp: {$saved['name']}",'public'=>true]]);
    return $saved;
}

/** Depois de excluir chamados: as mensagens antigas do WhatsApp deixam de apontar para eles (o número pode ser reaproveitado). */
function forget_wa_ticket_links(PDO $pdo, ?string $code = null): void
{
    if ($code === null) $pdo->exec('UPDATE app_wa_messages SET ticket_code=NULL WHERE ticket_code IS NOT NULL');
    else $pdo->prepare('UPDATE app_wa_messages SET ticket_code=NULL WHERE ticket_code=?')->execute([$code]);
}

// ---------- Avisos (e-mail e WhatsApp) ----------

function ticket_notify_created(PDO $pdo, array $actor, array $t, int $ownerId, array $settings): void
{
    $users = active_users($pdo);
    $myId = (int)$actor['id'];
    $ownerName = (string)($users[$ownerId]['name'] ?? $actor['name']);
    if (!empty($users[$ownerId]['email'])) {
        send_mail((string)$users[$ownerId]['email'], "Chamado {$t['id']} recebido — {$t['title']}", 'Olá, ' . explode(' ', $ownerName)[0] . ".\n\nRecebemos o chamado {$t['id']}: {$t['title']}.\nA equipe de TI vai analisar e você receberá um e-mail a cada atualização.\n\nAcompanhe em: " . link_to('app.php'));
    }
    foreach ($users as $uid => $u) {
        if ($uid === $myId || !row_is_technician($u)) continue;
        if (!empty($settings['notifyNewTicket']) && !empty($u['email'])) {
            send_mail((string)$u['email'], "Novo chamado {$t['id']} — {$t['title']}", 'Olá, ' . explode(' ', (string)$u['name'])[0] . ".\n\nNovo chamado {$t['id']} aberto por {$ownerName} ({$t['category']}, prioridade {$t['priority']}):\n{$t['title']}\n\n" . mb_substr((string)$t['description'], 0, 600) . "\n\nAcompanhe em: " . link_to('app.php'));
        }
        if (wa_setting('wa_notify_new', '1') === '1') wa_notify_tech($pdo, $u, $t, "Novo chamado aberto por {$ownerName}");
    }
}

function ticket_notify_update(PDO $pdo, array $actor, array $old, array $t, int $ownerId, array $newComments): void
{
    $users = active_users($pdo);
    $myId = (int)$actor['id'];
    $myName = (string)$actor['name'];
    $mails = [];
    $queue = static function (?int $userId, string $subject, string $text) use (&$mails, $users, $myId): void {
        if (!$userId || $userId === $myId || empty($users[$userId]['email'])) return;
        $email = (string)$users[$userId]['email'];
        $mails[$email] ??= ['subject' => $subject, 'name' => (string)$users[$userId]['name'], 'lines' => []];
        $mails[$email]['lines'][] = $text;
    };
    $label = "Chamado {$t['id']} — " . ($t['title'] ?? '');
    $ownerWa = []; // avisos ao solicitante pelo WhatsApp
    if (($old['status'] ?? '') !== ($t['status'] ?? '')) {
        $line = "O status do chamado {$t['id']} ({$t['title']}) mudou para: {$t['status']}.";
        $waLine = "Status: *{$t['status']}*";
        if ($t['status'] === 'Resolvido' && !empty($t['solution'])) { $line .= "\nSolução: {$t['solution']}"; $waLine .= "\nSolução: " . mb_strimwidth((string)$t['solution'], 0, 400, '…'); }
        if ($t['status'] === 'Aguardando colaborador') { $line .= "\nA equipe de TI está aguardando uma resposta sua. Abra o chamado para responder."; $waLine .= "\nA TI está aguardando uma resposta sua."; }
        $queue($ownerId, $label, $line);
        $ownerWa[] = $waLine;
    }
    $assigneeId = user_key_id((string)($t['assignee'] ?? ''));
    foreach ($newComments as $comment) {
        if ($myId !== $ownerId) { $queue($ownerId, $label, "{$myName} escreveu no chamado {$t['id']}:\n“{$comment}”"); $ownerWa[] = "{$myName} escreveu:\n“" . mb_strimwidth($comment, 0, 700, '…') . '”'; }
        else {
            $queue($assigneeId, $label, "{$myName} (solicitante) escreveu no chamado {$t['id']}:\n“{$comment}”");
            if ($assigneeId && $assigneeId !== $myId && isset($users[$assigneeId])) wa_notify_tech($pdo, $users[$assigneeId], $t, "{$myName} (solicitante) respondeu: “" . mb_substr($comment, 0, 300) . '”');
        }
    }
    if (($old['assignee'] ?? null) !== ($t['assignee'] ?? null) && $assigneeId) {
        if (isset($users[$assigneeId])) $ownerWa[] = "👤 Técnico responsável: *{$users[$assigneeId]['name']}*";
        $queue($assigneeId, "Chamado {$t['id']} atribuído a você", "O chamado {$t['id']} ({$t['title']}, prioridade {$t['priority']}) foi atribuído a você por {$myName}.");
        if ($assigneeId !== $myId && isset($users[$assigneeId])) wa_notify_tech($pdo, $users[$assigneeId], $t, "Chamado atribuído a você por {$myName}");
    }
    if ($ownerWa && $myId !== $ownerId && isset($users[$ownerId])) wa_notify_owner($pdo, $users[$ownerId], $t, $ownerWa);
    foreach ($mails as $email => $m) {
        send_mail($email, $m['subject'], 'Olá, ' . explode(' ', $m['name'])[0] . ".\n\n" . implode("\n\n", $m['lines']) . "\n\nAcompanhe em: " . link_to('app.php'));
    }
}
