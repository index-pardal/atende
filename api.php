<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/tickets.php';
require_once __DIR__ . '/rds.php';
$sessionUser = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reply(array $data, int $code = 200): never { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }
try {
    $pdo = db();
    $myId = (int)$sessionUser['id'];
    $admin = is_admin_user($sessionUser);
    $tech = actor_is_tech($sessionUser);

    // ---------- Leitura ----------
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if ($admin) remember_site_url();
        $people = array_values(array_map(static fn($u) => ['id'=>'u'.$u['id'],'name'=>$u['name'],'role'=>$u['role'],'team'=>$u['team'],'canTechnician'=>(bool)$u['can_technician'],'canAdmin'=>(bool)$u['can_admin']], active_users($pdo)));
        $stmt = $pdo->prepare($tech ? 'SELECT payload FROM app_tickets ORDER BY id' : 'SELECT payload FROM app_tickets WHERE owner_user_id=? ORDER BY id');
        $stmt->execute($tech ? [] : [$myId]);
        $allAttachments = ticket_attachments($pdo); // uma consulta só para a lista inteira
        $tickets = array_map(static fn($r) => ticket_for_viewer($pdo, json_decode($r['payload'], true) ?: [], $tech, $allAttachments), $stmt->fetchAll());
        $loaded = ticket_settings($pdo);
        $announcements = json_decode(state_raw($pdo, 'announcements') ?? '[]', true) ?: [];
        if (!$admin) $announcements = array_values(array_filter($announcements, static fn($a) => !empty($a['published'])));
        $pending = $admin ? (int)$pdo->query('SELECT COUNT(*) FROM app_users WHERE pending_approval=1')->fetchColumn() : 0;
        reply(['userId'=>'u'.$myId,'people'=>$people,'tickets'=>$tickets,'settings'=>$loaded['settings'],'settingsHash'=>$loaded['hash'],'announcements'=>$announcements,'pendingCount'=>$pending,'csrf'=>csrf_token()]);
    }

    // ---------- Gravação ----------
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') reply(['error'=>'Método não permitido.'],405);
    $csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($csrf === '' || empty($_SESSION['csrf']) || !hash_equals((string)$_SESSION['csrf'],$csrf)) reply(['error'=>'Sessão expirada. Atualize a página e tente novamente.'],403);
    $input = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($input)) reply(['error'=>'Dados inválidos.'],400);
    $action = (string)($input['action'] ?? '');

    if ($action === 'create') {
        try {
            $incoming = is_array($input['ticket'] ?? null) ? $input['ticket'] : [];
            // "derrubar o usuário x.y" / "me derruba": abre o chamado e manda o agente fazer o logoff
            $rdsLogin = null;
            if (rds_enabled() && ($rds = rds_parse((string)($incoming['title'] ?? '') . "\n" . (string)($incoming['description'] ?? ''))) !== null) {
                $candidate = $rds['login'] ?? ($rds['self'] ? rds_login_of($sessionUser) : null);
                if ($candidate && !rds_pending($pdo, $candidate) && rds_check($pdo, $sessionUser, $candidate) === null) $rdsLogin = $candidate;
            }
            $t = ticket_create($pdo, $sessionUser, $incoming, $rdsLogin === null);
            if ($rdsLogin !== null) {
                rds_queue($pdo, $sessionUser, $rdsLogin, (string)$t['id'], null);
                $t = ticket_find($pdo, (string)$t['id']) ?? $t;
                unset($t['_owner_id']);
            }
        } catch (InvalidArgumentException $e) {
            reply(['error'=>$e->getMessage()],400);
        }
        reply(['ok'=>true,'clientId'=>(string)($incoming['id'] ?? ''),'ticket'=>ticket_for_viewer($pdo, $t, $tech)]);
    }

    if ($action === 'update') {
        $result = ticket_update($pdo, $sessionUser, (string)($input['id'] ?? ''),
            is_array($input['changes'] ?? null) ? $input['changes'] : [],
            is_array($input['base'] ?? null) ? $input['base'] : [],
            is_array($input['addHistory'] ?? null) ? $input['addHistory'] : []);
        if ($result['status'] === 'gone') reply(['error'=>'Este chamado não existe mais. Ele pode ter sido excluído.','gone'=>true],404);
        if ($result['status'] === 'forbidden') reply(['error'=>'Você não tem acesso a este chamado.'],403);
        if ($result['status'] === 'conflict') {
            $fields = implode(', ', array_map(static fn($f) => TICKET_FIELD_LABELS[$f] ?? $f, $result['conflicts']));
            reply(['error'=>"Outra pessoa alterou este chamado enquanto você editava ({$fields}). Os dados foram atualizados: confira e salve de novo.",'conflict'=>true,'ticket'=>ticket_for_viewer($pdo, $result['ticket'], $tech)],409);
        }
        reply(['ok'=>true,'ticket'=>ticket_for_viewer($pdo, $result['ticket'], $tech)]);
    }

    if ($action === 'settings') {
        if (!$admin) reply(['error'=>'Apenas administradores podem alterar as configurações.'],403);
        if (!is_array($input['settings'] ?? null)) reply(['error'=>'Dados inválidos.'],400);
        $pdo->beginTransaction();
        $current = state_raw($pdo, 'settings', true);
        if (sha1($current ?? '') !== (string)($input['baseHash'] ?? '')) {
            $pdo->rollBack();
            $fresh = ticket_settings($pdo);
            reply(['error'=>'Outro administrador alterou as configurações. Recarregamos a versão atual: refaça sua alteração.','conflict'=>true,'settings'=>$fresh['settings'],'settingsHash'=>$fresh['hash']],409);
        }
        $json = state_set($pdo, 'settings', $input['settings']);
        $pdo->commit();
        reply(['ok'=>true,'settingsHash'=>sha1($json)]);
    }

    if ($action === 'announcement') {
        if (!$admin) reply(['error'=>'Apenas administradores podem alterar comunicados.'],403);
        $item = is_array($input['item'] ?? null) ? $input['item'] : null;
        if (!$item || !preg_match('/^notice-[0-9a-z-]{1,40}$/', (string)($item['id'] ?? ''))) reply(['error'=>'Dados inválidos.'],400);
        $clean = ['id'=>(string)$item['id'],'title'=>mb_substr((string)($item['title'] ?? ''),0,100),'message'=>mb_substr((string)($item['message'] ?? ''),0,800),'impact'=>in_array($item['impact'] ?? '', ['low','medium','high'], true) ? $item['impact'] : 'low','published'=>!empty($item['published']),'updatedAt'=>now_iso(),'updatedBy'=>'u'.$myId,'updatedByName'=>(string)$sessionUser['name']];
        $pdo->beginTransaction();
        $list = json_decode(state_raw($pdo, 'announcements', true) ?? '[]', true) ?: [];
        $found = false;
        foreach ($list as &$a) if (($a['id'] ?? '') === $clean['id']) { $a = array_merge($a, $clean); $found = true; }
        unset($a);
        if (!$found) $list[] = $clean + ['createdAt'=>$clean['updatedAt'],'createdBy'=>'u'.$myId];
        state_set($pdo, 'announcements', $list);
        $pdo->commit();
        reply(['ok'=>true,'announcements'=>$list]);
    }

    reply(['error'=>'Ação desconhecida. Atualize a página (Ctrl+F5) para carregar a versão nova do painel.'],400);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    reply(['error'=>'Não foi possível salvar no banco. Confira a conexão e tente novamente.'],500);
}
