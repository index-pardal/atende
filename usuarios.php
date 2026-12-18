<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/tickets.php';
require_once __DIR__ . '/rds.php';
require_once __DIR__ . '/ia.php';
$admin = require_admin();
$pdo = db();
remember_site_url();
$roles = ['Colaborador', 'Técnico de TI', 'Administrador'];
$error = '';
$message = '';

function role_flags(string $role): array
{
    $canTechnician = $role === 'Técnico de TI' || ($role === 'Administrador' && isset($_POST['admin_is_technician']));
    $canAdmin = $role === 'Administrador' || ($role === 'Técnico de TI' && isset($_POST['technician_is_admin']));
    return [$canTechnician, $canAdmin];
}

function read_email_field(): array
{
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    if ($email === '') return [null, null];
    return valid_email($email) ? [$email, null] : [null, 'O e-mail informado não é válido.'];
}


if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if (!valid_csrf()) {
        $error = 'A sessão expirou. Atualize a página e tente novamente.';
    } elseif ($action === 'delete_all_tickets') {
        if (($_POST['confirmation'] ?? '') !== 'APAGAR TODOS') {
            $error = 'Digite APAGAR TODOS exatamente para confirmar a exclusão.';
        } else {
            $files = $pdo->query('SELECT disk_name FROM app_attachments')->fetchAll(PDO::FETCH_COLUMN);
            $pdo->beginTransaction();
            try {
                $pdo->exec('DELETE FROM app_attachments');
                $deletedTickets = $pdo->exec('DELETE FROM app_tickets');
                forget_wa_ticket_links($pdo);
                $pdo->commit();
                delete_attachment_files($files);
                $message = number_format((int)$deletedTickets, 0, ',', '.') . ' chamado(s) e seus anexos foram excluídos.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $error = 'Não foi possível excluir os chamados. Nenhum registro foi confirmado como apagado.';
            }
        }
    } elseif ($action === 'set_shared_password') {
        $password = (string)($_POST['shared_password'] ?? '');
        $confirm = (string)($_POST['shared_password_confirm'] ?? '');
        $replaceOwn = isset($_POST['replace_own']);
        if ($password === '') $error = 'Digite a senha padrão.';
        elseif ($password !== $confirm) $error = 'As duas senhas não são iguais.';
        else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $pdo->beginTransaction();
            setting_set('shared_password_hash', $hash);
            $sql = "UPDATE app_users SET password_hash=?,must_change_password=0,own_password=0 WHERE role='Colaborador' AND can_admin=0 AND can_technician=0 AND pending_approval=0" . ($replaceOwn ? '' : ' AND own_password=0');
            $stmt = $pdo->prepare($sql);
            $stmt->execute([$hash]);
            $count = $stmt->rowCount();
            $pdo->commit();
            $message = "Senha padrão salva e aplicada a {$count} conta(s) de colaboradores." . ($replaceOwn ? '' : ' Quem já tinha trocado a própria senha não foi alterado.') . ' Técnicos e administradores mantêm a senha própria.';
        }
    } elseif ($action === 'create_user') {
        $name = trim((string)($_POST['name'] ?? ''));
        $username = strtolower(trim((string)($_POST['username'] ?? '')));
        $team = trim((string)($_POST['team'] ?? ''));
        $role = (string)($_POST['role'] ?? '');
        [$canTechnician, $canAdmin] = role_flags($role);
        [$email, $emailError] = read_email_field();
        [$whatsapp, $waError] = read_whatsapp_field($pdo, null);
        [$chapa, $chapaError] = read_chapa_field($pdo, null);
        $defaultHash = shared_password_hash();
        if (!$defaultHash) $error = 'Defina a senha padrão compartilhada antes de criar contas.';
        elseif ($emailError) $error = $emailError;
        elseif ($waError) $error = $waError;
        elseif ($chapaError) $error = $chapaError;
        elseif ($name === '' || !preg_match('/^[a-z0-9._-]{3,60}$/', $username) || !in_array($role, $roles, true)) $error = 'Confira nome, usuário (3 a 60 caracteres: letras, números, ponto, hífen) e perfil.';
        else {
            try {
                $stmt = $pdo->prepare('INSERT INTO app_users (name,username,email,whatsapp,chapa,role,team,password_hash,must_change_password,own_password,can_technician,can_admin) VALUES (?,?,?,?,?,?,?,?,?,0,?,?)');
                $stmt->execute([$name, $username, $email, $whatsapp, $chapa, $role, $team, $defaultHash, ($canAdmin || $canTechnician) ? 1 : 0, (int)$canTechnician, (int)$canAdmin]);
                $_SESSION['created_user'] = ['name' => $name, 'username' => $username, 'admin' => $canAdmin || $canTechnician];
                header('Location: usuarios.php?criado=1');
                exit;
            } catch (PDOException $e) {
                $error = $e->getCode() === '23000' ? 'Esse nome de usuário, e-mail ou chapa já está em uso.' : 'Não foi possível criar a conta.';
            }
        }
    } elseif ($action === 'update_user') {
        $id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $name = trim((string)($_POST['name'] ?? ''));
        $username = strtolower(trim((string)($_POST['username'] ?? '')));
        $team = trim((string)($_POST['team'] ?? ''));
        $role = (string)($_POST['role'] ?? '');
        [$canTechnician, $canAdmin] = role_flags($role);
        [$email, $emailError] = read_email_field();
        [$whatsapp, $waError] = read_whatsapp_field($pdo, $id ?: null);
        [$chapa, $chapaError] = read_chapa_field($pdo, $id ?: null);
        if ($chapaError) $waError = $waError ?? $chapaError;
        $waNotify = isset($_POST['whatsapp_notify']) ? 1 : 0;
        $adLogin = strtolower(trim((string)preg_replace('/^.*[\\\\]/', '', (string)($_POST['ad_login'] ?? '')))); // aceita EMPRESA\x.y
        if ($adLogin !== '' && !rds_valid_login($adLogin)) $waError = $waError ?? 'Usuário de rede inválido (ex.: joao.silva).';
        $active = (string)($_POST['active'] ?? '');
        $newPassword = (string)($_POST['new_password'] ?? '');
        $isSelf = (int)$admin['id'] === (int)$id;
        if ($waError) $emailError = $emailError ?? $waError;
        if (!$id || $name === '' || mb_strlen($name) > 120 || mb_strlen($team) > 120 || !preg_match('/^[a-z0-9._-]{3,60}$/', $username) || !in_array($role, $roles, true) || !in_array($active, ['0','1'], true)) {
            $error = 'Confira nome, login, perfil, equipe e situação da conta.';
        } elseif ($emailError) {
            $error = $emailError;
        } elseif ($isSelf && $active !== '1') {
            $error = 'Não é possível desativar a própria conta de administrador enquanto estiver conectado.';
        } elseif ($isSelf && !$canAdmin) {
            $error = 'Não é possível remover a sua própria permissão de administrador enquanto estiver conectado.';
        } elseif ($newPassword !== '' && ($problem = password_problem($newPassword, $canAdmin || $canTechnician))) {
            $error = $problem;
        } else {
            try {
                $stmt = $pdo->prepare('UPDATE app_users SET name=?,username=?,email=?,whatsapp=?,chapa=?,whatsapp_notify=?,ad_login=?,role=?,team=?,active=?,can_technician=?,can_admin=? WHERE id=?');
                $stmt->execute([$name,$username,$email,$whatsapp,$chapa,$waNotify,$adLogin !== '' ? $adLogin : null,$role,$team,(int)$active,(int)$canTechnician,(int)$canAdmin,(int)$id]);
                if ($newPassword !== '') {
                    // Senha de técnico ou administrador definida por outra pessoa precisa ser trocada no próximo login.
                    $stmt = $pdo->prepare('UPDATE app_users SET password_hash=?,own_password=1,must_change_password=? WHERE id=?');
                    $stmt->execute([password_hash($newPassword, PASSWORD_DEFAULT), (($canAdmin || $canTechnician) && !$isSelf) ? 1 : 0, (int)$id]);
                }
                header('Location: usuarios.php?salvo=1');
                exit;
            } catch (PDOException $e) {
                $error = $e->getCode() === '23000' ? 'Esse nome de usuário, e-mail ou chapa já está em uso.' : 'Não foi possível atualizar a conta.';
            }
        }
    } elseif ($action === 'approve_user' || $action === 'reject_user') {
        $id = filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $stmt = $pdo->prepare('SELECT id,name,email FROM app_users WHERE id=? AND pending_approval=1');
        $stmt->execute([(int)$id]);
        $pending = $stmt->fetch();
        if (!$pending) {
            $error = 'Esse cadastro não está mais pendente.';
        } elseif ($action === 'reject_user') {
            $pdo->prepare('DELETE FROM app_users WHERE id=? AND pending_approval=1')->execute([(int)$pending['id']]);
            $message = 'Cadastro de ' . $pending['name'] . ' recusado e removido.';
        } else {
            $role = (string)($_POST['role'] ?? 'Colaborador');
            if (!in_array($role, $roles, true)) $role = 'Colaborador';
            [$canTechnician, $canAdmin] = role_flags($role);
            $team = trim((string)($_POST['team'] ?? ''));
            $pdo->prepare('UPDATE app_users SET active=1,pending_approval=0,role=?,team=?,can_technician=?,can_admin=? WHERE id=?')
                ->execute([$role, mb_substr($team, 0, 120), (int)$canTechnician, (int)$canAdmin, (int)$pending['id']]);
            $first = explode(' ', (string)$pending['name'])[0];
            $mailed = send_mail((string)$pending['email'], 'Sua conta no Atende foi aprovada', "Olá, {$first}!\n\nSeu cadastro na Central de TI foi aprovado.\nEntre com o seu e-mail ({$pending['email']}) e a senha que você escolheu:\n\n" . link_to('login.php') . "\n\nEsqueceu a senha? Use “Esqueci minha senha” na tela de login.");
            $message = 'Cadastro de ' . $pending['name'] . ' aprovado.' . ($mailed ? ' A pessoa recebeu um e-mail avisando.' : ' Não foi possível enviar o e-mail de aviso; avise a pessoa.');
        }
    } elseif ($action === 'mail_settings') {
        $url = rtrim(trim((string)($_POST['site_url'] ?? '')), '/');
        $from = strtolower(trim((string)($_POST['mail_from'] ?? '')));
        if (!preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._~/-]*)?$#i', $url)) $error = 'Informe o endereço do site completo, por exemplo https://chamados.suaempresa.com.br';
        elseif ($from !== '' && !valid_email($from)) $error = 'O remetente precisa ser um e-mail válido (ou deixe vazio).';
        else {
            setting_set('site_url', $url);
            setting_set('mail_from', $from);
            setting_set('signup_enabled', isset($_POST['signup_enabled']) ? '1' : '0');
            setting_set('signup_auto_domains', implode(', ', array_unique(array_filter(array_map(static fn($d) => ltrim($d, '@'), preg_split('/[\s,;]+/', strtolower((string)($_POST['signup_auto_domains'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: []), static fn($d) => (bool)preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $d)))));
            $message = 'Configurações de e-mail e cadastro salvas.';
        }
    } elseif ($action === 'wa_settings') {
        $phoneId = preg_replace('/\D/', '', (string)($_POST['wa_phone_number_id'] ?? ''));
        $version = preg_replace('/\s+/', '', (string)($_POST['wa_api_version'] ?? ''));
        if (preg_match('/^v?(\d{1,2})(?:\.(\d))?$/i', $version, $vm)) $version = 'v' . $vm[1] . '.' . ($vm[2] ?? '0');
        $template = trim((string)($_POST['wa_template_name'] ?? 'atende_aviso'));
        $lang = trim((string)($_POST['wa_template_lang'] ?? 'pt_BR'));
        if (!preg_match('/^v\d{1,2}\.\d$/', $version)) $error = 'Versão da API no formato v25.0.';
        elseif (!preg_match('/^[a-z0-9_]{1,512}$/', $template)) $error = 'O nome do modelo usa só letras minúsculas, números e _.';
        elseif (!preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $lang)) $error = 'Idioma do modelo no formato pt_BR.';
        else {
            setting_set('wa_enabled', isset($_POST['wa_enabled']) ? '1' : '0');
            setting_set('wa_phone_number_id', $phoneId);
            setting_set('wa_api_version', $version);
            setting_set('wa_template_name', $template);
            setting_set('wa_template_lang', $lang);
            setting_set('wa_template_button', isset($_POST['wa_template_button']) ? '1' : '0');
            setting_set('wa_notify_new', isset($_POST['wa_notify_new']) ? '1' : '0');
            setting_set('wa_requesters', isset($_POST['wa_requesters']) ? '1' : '0');
            setting_set('wa_free_only', isset($_POST['wa_free_only']) ? '1' : '0');
            if (trim((string)($_POST['wa_token'] ?? '')) !== '') setting_set('wa_token', trim((string)$_POST['wa_token']));
            if (trim((string)($_POST['wa_app_secret'] ?? '')) !== '') setting_set('wa_app_secret', trim((string)$_POST['wa_app_secret']));
            setting_set('wa_last_error', '');
            $message = 'Configurações do WhatsApp salvas.' . (isset($_POST['wa_enabled']) && !wa_enabled() ? ' Atenção: falta o Phone number ID ou o token para os avisos funcionarem.' : '');
        }
    } elseif ($action === 'ia_settings') {
        setting_set('ia_enabled', isset($_POST['ia_enabled']) ? '1' : '0');
        $limit = str_replace(',', '.', trim((string)($_POST['ia_limit_usd'] ?? '5')));
        setting_set('ia_limit_usd', is_numeric($limit) && (float)$limit >= 0 ? sprintf('%.2f', (float)$limit) : '5.00');
        $key = trim((string)($_POST['ia_api_key'] ?? ''));
        $gkey = trim((string)($_POST['gemini_api_key'] ?? ''));
        if ($key !== '' && !str_starts_with($key, 'sk-ant-')) $error = 'A chave da Anthropic começa com sk-ant-. Confira e cole de novo.';
        elseif ($gkey !== '' && !preg_match('/^[\x21-\x7E]{20,300}$/', $gkey)) $error = 'A chave do Google Gemini parece incompleta. Confira e cole de novo.';
        else {
            if ($key !== '') setting_set('ia_api_key', $key);
            if ($gkey !== '') setting_set('gemini_api_key', $gkey);
            if (isset($_POST['gemini_remove'])) setting_set('gemini_api_key', '');
            setting_set('gemini_last_error', '');
            setting_set('ia_last_error', '');
            $message = 'Configurações da IA salvas.' . (isset($_POST['ia_enabled']) && setting_get('ia_api_key', '') === '' ? ' Atenção: falta colar a chave da API.' : '');
        }
    } elseif ($action === 'ia_test') {
        if ($why = ia_blocked()) $error = 'A IA não pode ser usada: ' . $why . '.';
        else {
            $t0 = microtime(true);
            $r = ia_tech_interpret($pdo, $admin, '', 'abre um chamado para a impressora do RH que não liga', null, null, null);
            $secs = number_format(microtime(true) - $t0, 1, ',', '.');
            if ($r) $message = "IA funcionando ({$secs} s). Teste “abre um chamado para a impressora do RH que não liga” → ação: {$r['acao']}; título: {$r['titulo']}; categoria: {$r['categoria']}. Nenhum chamado foi aberto.";
            else $error = 'A IA não respondeu: ' . (setting_get('ia_last_error', '') ?: 'sem detalhes.');
        }
    } elseif ($action === 'rds_settings') {
        $domains = implode(', ', array_unique(array_filter(array_map(static fn($d) => ltrim($d, '@'), preg_split('/[\s,;]+/', strtolower((string)($_POST['rds_domains'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: []), static fn($d) => (bool)preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $d))));
        $protected = implode(', ', array_unique(array_filter(preg_split('/[\s,;]+/', strtolower((string)($_POST['rds_protected'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [], 'rds_valid_login')));
        setting_set('rds_enabled', isset($_POST['rds_enabled']) ? '1' : '0');
        setting_set('rds_domains', $domains);
        setting_set('rds_protected', $protected);
        $message = 'Configurações de derrubar sessão salvas.' . (isset($_POST['rds_enabled']) && setting_get('rds_agent_token', '') === '' ? ' Atenção: gere o token do agente para começar a funcionar.' : '');
    } elseif ($action === 'rds_new_token') {
        $newToken = bin2hex(random_bytes(24));
        setting_set('rds_agent_token', $newToken);
        $message = 'Novo token do agente (copie agora; ele não será mostrado de novo): ' . $newToken . ' — o agente antigo para de funcionar até receber este token.';
    } elseif ($action === 'wa_test') {
        $stmt = $pdo->prepare('SELECT whatsapp FROM app_users WHERE id=?');
        $stmt->execute([(int)$admin['id']]);
        $myPhone = (string)$stmt->fetchColumn();
        if (!wa_enabled()) $error = 'Ative o WhatsApp e preencha o Phone number ID e o token primeiro.';
        elseif ($myPhone === '') $error = 'Cadastre o seu WhatsApp na sua conta (botão Editar) para receber o teste.';
        elseif (wa_free_only() && !wa_window_open($pdo, $myPhone)) $error = '“Só mensagens gratuitas” está ligado e a sua conversa de 24 h com o número do Atende está fechada. Mande um oi para o número e teste de novo.';
        else {
            $sent = wa_window_open($pdo, $myPhone)
                ? wa_send_text($pdo, $myPhone, '✅ Teste do Atende: o envio pelo WhatsApp está funcionando. Mande *ajuda* para ver os comandos.')
                : wa_send_template($pdo, $myPhone, 'TESTE', 'mensagem de teste do Atende');
            if ($sent) $message = 'Mensagem de teste enviada para ' . format_phone($myPhone) . '. Se não chegar em 1 minuto, veja o “Último erro” abaixo.';
            else $error = 'A Meta recusou o envio: ' . (setting_get('wa_last_error') ?: 'sem detalhes.');
        }
    } elseif ($action === 'toggle_active' || $action === 'reset_password') {
        $id = (int)filter_var($_POST['user_id'] ?? null, FILTER_VALIDATE_INT);
        $stmt = $pdo->prepare('SELECT id,name,role,active,can_admin,can_technician FROM app_users WHERE id=? AND pending_approval=0');
        $stmt->execute([$id]);
        $target = $stmt->fetch();
        if (!$target) {
            $error = 'Conta não encontrada.';
        } elseif ($action === 'toggle_active') {
            if ($id === (int)$admin['id']) $error = 'Não é possível desativar a própria conta enquanto estiver conectado.';
            else {
                $newActive = (int)$target['active'] === 1 ? 0 : 1;
                $pdo->prepare('UPDATE app_users SET active=? WHERE id=?')->execute([$newActive, $id]);
                $message = 'Conta de ' . $target['name'] . ($newActive ? ' reativada.' : ' desativada. A pessoa não consegue mais entrar.');
            }
        } else {
            $defaultHash = shared_password_hash();
            if (needs_own_password($target)) $error = 'Técnicos e administradores não usam a senha padrão. Defina uma senha nova em Editar.';
            elseif (!$defaultHash) $error = 'Defina a senha padrão compartilhada primeiro.';
            else {
                $pdo->prepare('UPDATE app_users SET password_hash=?,own_password=0,must_change_password=0 WHERE id=?')->execute([$defaultHash, $id]);
                $message = 'A senha de ' . $target['name'] . ' voltou a ser a senha padrão compartilhada.';
            }
        }
    } elseif ($action === 'test_mail') {
        if (empty($admin['email'])) $error = 'Cadastre o seu e-mail na sua conta (botão Editar) para receber o teste.';
        else $message = send_mail((string)$admin['email'], 'Teste de e-mail — Atende', "Se você recebeu esta mensagem, o envio de e-mails do Atende está funcionando.")
            ? 'E-mail de teste enviado para ' . $admin['email'] . '. Confira também a caixa de spam.'
            : 'A hospedagem recusou o envio. Confira se o remetente é um e-mail do seu domínio.';
    }
}

$created = null;
if (($_GET['criado'] ?? '') === '1' && !empty($_SESSION['created_user'])) {
    $created = $_SESSION['created_user'];
    unset($_SESSION['created_user']);
}
$hasDefault = (bool)shared_password_hash();
$users = $pdo->query('SELECT id,name,username,email,whatsapp,whatsapp_notify,ad_login,chapa,role,team,active,can_technician,can_admin,own_password,last_login_at FROM app_users WHERE pending_approval=0 ORDER BY name')->fetchAll();
$pendingUsers = $pdo->query('SELECT id,name,email,whatsapp,chapa,team,created_at FROM app_users WHERE pending_approval=1 ORDER BY created_at')->fetchAll();
$hasTicketTable = (bool)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='app_tickets'")->fetchColumn();
$ticketCount = $hasTicketTable ? (int)$pdo->query('SELECT COUNT(*) FROM app_tickets')->fetchColumn() : 0;
$ticketsByUser = $hasTicketTable ? $pdo->query('SELECT owner_user_id,COUNT(*) FROM app_tickets GROUP BY owner_user_id')->fetchAll(PDO::FETCH_KEY_PAIR) : [];
$teams = array_values(array_unique(array_filter(array_map(static fn($u) => trim((string)$u['team']), $users))));
sort($teams, SORT_NATURAL | SORT_FLAG_CASE);
$stats = ['total' => count($users), 'ativas' => 0, 'inativas' => 0, 'tecnicos' => 0, 'admins' => 0, 'semcontato' => 0, 'nunca' => 0];
foreach ($users as $u) {
    $stats[(int)$u['active'] === 1 ? 'ativas' : 'inativas']++;
    if ((int)$u['can_technician'] === 1 || $u['role'] === 'Técnico de TI') $stats['tecnicos']++;
    if (is_admin_user($u)) $stats['admins']++;
    if (empty($u['email']) && empty($u['whatsapp'])) $stats['semcontato']++;
    if (empty($u['last_login_at'])) $stats['nunca']++;
}
$ago = static function (?int $ts): string {
    if (!$ts) return 'nunca entrou';
    $d = time() - $ts;
    if ($d < 3600) return 'agora há pouco';
    if ($d < 86400) return 'há ' . intdiv($d, 3600) . ' h';
    if ($d < 86400 * 30) return 'há ' . intdiv($d, 86400) . ' dia' . (intdiv($d, 86400) > 1 ? 's' : '');
    return date('d/m/Y', $ts);
};
$initials = static function (string $name): string {
    $parts = preg_split('/\s+/', trim($name)) ?: [''];
    $first = mb_substr($parts[0], 0, 1);
    $last = count($parts) > 1 ? mb_substr(end($parts), 0, 1) : mb_substr($parts[0], 1, 1);
    return mb_strtoupper($first . $last);
};
$editUser = null;
if (isset($_GET['editar']) && ctype_digit((string)$_GET['editar'])) {
    $stmt = $pdo->prepare('SELECT id,name,username,email,whatsapp,whatsapp_notify,ad_login,chapa,role,team,active,can_technician,can_admin FROM app_users WHERE id=? AND pending_approval=0 LIMIT 1');
    $stmt->execute([(int)$_GET['editar']]);
    $editUser = $stmt->fetch() ?: null;
}
$roleOptions = static function (string $selected = 'Colaborador') use ($roles): string {
    $out = '';
    foreach ($roles as $role) $out .= '<option value="' . h($role) . '"' . ($role === $selected ? ' selected' : '') . '>' . h($role) . '</option>';
    return $out;
};
$csrf = '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';

// ---- dados para a tela ----
if (wa_setting('wa_verify_token') === '') setting_set('wa_verify_token', bin2hex(random_bytes(16)));
$waLastHook = (int)wa_setting('wa_last_webhook', '0');
$waKeep = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'wa_settings' && $error !== '';
$wf = static fn(string $k, string $d = '') => $waKeep ? (string)($_POST[$k] ?? '') : wa_setting($k, $d);
$wc = static fn(string $k, string $d = '0') => $waKeep ? isset($_POST[$k]) : wa_setting($k, $d) === '1';
try { $waHooks = $pdo->query('SELECT at,ms,phone,info,result FROM app_wa_hooks ORDER BY id DESC LIMIT 30')->fetchAll(); } catch (Throwable $e) { $waHooks = []; }
$rdsJobs = $pdo->query('SELECT * FROM app_rds_jobs ORDER BY id DESC LIMIT 15')->fetchAll();
$rdsPoll = (int)setting_get('rds_last_poll', '0');
$siteBase = site_url() ?? current_request_base_url();
$waOn = wa_enabled();
$waErr = wa_setting('wa_last_error');
$iaWhy = ia_blocked();
$iaOn = $iaWhy === null;
$iaCost = ia_month_cost();
$iaLimit = ia_limit();
$iaPct = $iaLimit > 0 ? min(100, (int)round($iaCost / $iaLimit * 100)) : 100;
$iaCalls = (int)(setting_get('ia_month_calls', '') === ia_month_key() ? setting_get('ia_calls', '0') : 0);
$rdsSet = setting_get('rds_enabled', '0') === '1';
$rdsState = !$rdsSet ? 'off' : (!rds_enabled() ? 'warn' : (rds_agent_online() ? 'on' : 'bad'));
$pw = ['padrao' => 0, 'propria' => 0];
foreach ($users as $u) if (!needs_own_password($u) && (int)$u['active'] === 1) $pw[(int)$u['own_password'] === 1 ? 'propria' : 'padrao']++;
$postAction = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string)($_POST['action'] ?? '') : '';
$tabOf = ['delete_all_tickets' => 'manutencao', 'set_shared_password' => 'senha', 'approve_user' => 'pendentes', 'reject_user' => 'pendentes', 'mail_settings' => 'email', 'test_mail' => 'email', 'wa_settings' => 'whatsapp', 'wa_test' => 'whatsapp', 'ia_settings' => 'ia', 'ia_test' => 'ia', 'rds_settings' => 'rds', 'rds_new_token' => 'rds'];
$tab = $tabOf[$postAction] ?? 'contas';
$openCreate = $postAction === 'create_user' && $error !== '';
$cv = static fn(string $k): string => $openCreate ? h((string)($_POST[$k] ?? '')) : '';
$dot = static fn(string $s): string => '<span class="dot ' . $s . '"></span>';
$nav = [
    'Pessoas' => [
        'contas' => ['◉', 'Contas', '<span class="n-count">' . count($users) . '</span>'],
        'pendentes' => ['✓', 'Aprovações', $pendingUsers ? '<span class="n-count hot">' . count($pendingUsers) . '</span>' : ''],
    ],
    'Acesso' => [
        'senha' => ['⚿', 'Senha padrão', $hasDefault ? '' : $dot('warn')],
        'email' => ['✉', 'E-mail e cadastro', ''],
    ],
    'Integrações' => [
        'whatsapp' => ['☏', 'WhatsApp', $dot($waOn ? 'on' : 'off')],
        'ia' => ['✦', 'IA (Claude)', $dot($iaOn ? 'on' : 'off')],
        'rds' => ['⏻', 'Derrubar sessão', $dot($rdsState)],
    ],
    'Sistema' => [
        'manutencao' => ['⌫', 'Manutenção', ''],
    ],
];
$copy = static fn(string $v): string => '<div class="copy-row"><code title="' . h($v) . '">' . h($v) . '</code><button type="button" class="btn btn-sm" data-copy="' . h($v) . '">Copiar</button></div>';
$sw = static fn(string $name, bool $on, string $label, string $hint = ''): string => '<label class="sw-row"><input type="checkbox" class="sw" name="' . $name . '"' . ($on ? ' checked' : '') . '><span>' . $label . ($hint !== '' ? '<small>' . $hint . '</small>' : '') . '</span></label>';
?><!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="default"><meta name="apple-mobile-web-app-title" content="Atende"><meta name="theme-color" content="#ffffff"><link rel="manifest" href="manifest.json"><link rel="apple-touch-icon" href="icones/apple-touch-icon.png"><link rel="icon" type="image/png" sizes="32x32" href="icones/favicon-32.png"><title>Administração — Atende</title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin><link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@600;700;800&display=swap" rel="stylesheet">
<script>document.documentElement.className='js'</script>
<style>
:root{--ink:#0b1213;--muted:#7f8e92;--y:#f2b700;--y2:#d9a200;--ysoft:#fff6d6;--ytext:#6b4e00;--line:#e8edef;--bg:#f6f8f8;--ok:#39866c;--oksoft:#eaf5ef;--bad:#c4524d;--badsoft:#fff0ef;--shadow:0 10px 30px #1e41430c}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:16px 'DM Sans',Arial,sans-serif}a{color:#8a6200}h1,h2,h3{font-family:Manrope,'DM Sans',sans-serif;margin:0}p{margin:0}
.side{position:fixed;inset:0 auto 0 0;width:248px;background:#fff;border-right:1px solid var(--line);padding:22px 14px 14px;display:flex;flex-direction:column;z-index:10;overflow-y:auto}
.logo{display:block;margin:0 8px 18px}.logo img{height:52px;width:auto;display:block}
.n-group{font-size:11.5px;color:#a0abad;letter-spacing:1.1px;font-weight:700;margin:16px 11px 6px;text-transform:uppercase}
.side nav{display:grid;gap:2px}.n-item{display:flex;align-items:center;gap:11px;padding:10px 11px;border-radius:9px;color:#5f7176;text-decoration:none;font-size:15px}.n-item:hover{background:#f7f9f9;color:var(--ink)}.n-item.on{background:var(--ysoft);color:var(--ytext);font-weight:700}
.n-ic{width:18px;text-align:center;color:#91a0a4;font-size:15px}.n-item.on .n-ic{color:#8a6200}
.n-count{margin-left:auto;background:#eef2f3;color:#5f7176;border-radius:20px;padding:1px 8px;font-size:12.5px;font-weight:600}.n-count.hot{background:var(--y);color:#0b1213;font-weight:700}
.dot{margin-left:auto;width:8px;height:8px;border-radius:50%;background:#c7d0d1;flex:0 0 8px}.dot.on{background:#39866c;box-shadow:0 0 0 3px #39866c22}.dot.warn{background:#e2a14d}.dot.bad{background:#d05a54;box-shadow:0 0 0 3px #d05a5422}
.side-foot{margin-top:auto;border-top:1px solid var(--line);padding:14px 4px 0;display:flex;align-items:center;gap:10px}.side-foot strong{font-size:14px;display:block}.side-foot small{color:#8a999c;font-size:12.5px}
.me{width:34px;height:34px;border-radius:50%;background:var(--ysoft);color:var(--ytext);display:grid;place-items:center;font-weight:700;font-size:13px;flex:0 0 34px}
.top{position:sticky;top:0;z-index:8;margin-left:248px;height:62px;background:#fffffff0;backdrop-filter:blur(8px);border-bottom:1px solid var(--line);display:flex;align-items:center;justify-content:space-between;padding:0 34px;gap:12px}
.crumb{font-size:15px;color:#89979b}.crumb span{padding:0 9px;color:#c5cdcf}.crumb strong{color:#384c52;font-weight:600}.crumb a{color:inherit;text-decoration:none}.crumb a:hover{color:#8a6200;text-decoration:underline}.m-logo{display:none}
.top-acts{display:flex;gap:8px;align-items:center}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:7px;border:1px solid var(--line);background:#fff;color:#40545a;border-radius:8px;padding:9px 14px;font:600 14.5px 'DM Sans',Arial,sans-serif;cursor:pointer;text-decoration:none;white-space:nowrap;margin:0}.btn:hover{border-color:#cfd9da;background:#fcfefe}
.btn-p{background:var(--y);border-color:var(--y);color:#0b1213}.btn-p:hover{background:var(--y2);border-color:var(--y2)}.btn-d{background:var(--bad);border-color:var(--bad);color:#fff}.btn-d:hover{background:#aa4540;border-color:#aa4540}.btn:disabled{opacity:.45;cursor:not-allowed}.btn-sm{padding:6px 10px;font-size:13px}.btn-q{border-color:transparent;background:none}
.main{margin-left:248px}.content{max-width:1180px;margin:auto;padding:28px 34px 70px}
.page-head{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;margin-bottom:20px}.eyebrow{font-size:12.5px;color:#8a6200;font-weight:700;letter-spacing:.8px;text-transform:uppercase;margin-bottom:6px}.page-head h1{font-size:27px;letter-spacing:-.6px}.sub-h{color:var(--muted);font-size:15px;margin-top:6px!important;max-width:720px;line-height:1.5}
.panel{background:#fff;border:1px solid var(--line);border-radius:12px;box-shadow:var(--shadow);padding:22px;margin-bottom:16px}.panel h2{font-size:16.5px}.lead{color:var(--muted);font-size:14px;line-height:1.55;margin:5px 0 4px!important}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}.sec-t{font:700 12px 'DM Sans',sans-serif;color:#91a0a3;letter-spacing:.8px;text-transform:uppercase;margin:22px 0 2px;padding-top:16px;border-top:1px solid #eff2f3}
.js .tab:not(.on){display:none}
.flash{padding:12px 15px;border-radius:10px;margin:0 0 16px;font-size:14.5px;line-height:1.5;border:1px solid;border-left-width:4px;word-break:break-word}.flash.ok{background:var(--oksoft);border-color:#cfe6da;border-left-color:var(--ok);color:#24563f}.flash.err{background:var(--badsoft);border-color:#f0cfcc;border-left-color:var(--bad);color:#8f2f2a}.flash.warn{background:#fff9e6;border-color:#fbe8a6;border-left-color:var(--y);color:#5c4a1a}
.field{margin-top:14px}.field>label{display:block;font-size:13px;font-weight:700;color:#53666b;margin-bottom:6px}
input:not([type=checkbox]):not([type=hidden]),select{width:100%;border:1px solid #e2e9ea;border-radius:8px;padding:10px 11px;font:15px 'DM Sans',Arial,sans-serif;color:#2f444a;background:#fff;outline:0}input:focus,select:focus{border-color:var(--y)!important;box-shadow:0 0 0 3px #fdf0c2}
.hint{display:block;color:#8a989c;font-size:13px;line-height:1.5;margin-top:5px}
.sw-row{display:flex;align-items:flex-start;gap:12px;padding:12px 0;border-top:1px solid #eff2f3;cursor:pointer;font-size:14.5px;color:#34484e;line-height:1.45}.sw-row:first-child{border-top:0}.sw-row small{display:block;color:#8a989c;font-size:13px;margin-top:2px}.sw-list{margin-top:8px}
input.sw{appearance:none;-webkit-appearance:none;flex:0 0 36px;width:36px;height:20px;border-radius:20px;background:#c7d0d1;position:relative;cursor:pointer;margin:1px 0 0;transition:.2s}input.sw:before{content:"";position:absolute;width:14px;height:14px;left:3px;top:3px;background:#fff;border-radius:50%;transition:.2s;box-shadow:0 1px 2px #0003}input.sw:checked{background:var(--y)}input.sw:checked:before{transform:translateX(16px)}input.sw:focus-visible{outline:0;box-shadow:0 0 0 3px #fdf0c2}
.form-foot{display:flex;gap:8px;justify-content:flex-end;align-items:center;margin-top:18px;padding-top:16px;border-top:1px solid #eff2f3;flex-wrap:wrap}.form-foot .left{margin-right:auto}
.state{display:flex;align-items:center;gap:14px;padding:16px 18px;border-radius:12px;border:1px solid var(--line);background:#fff;margin-bottom:16px;box-shadow:var(--shadow)}.state-ic{width:44px;height:44px;border-radius:12px;display:grid;place-items:center;font-size:20px;flex:0 0 44px;background:#eef2f3;color:#7f8e92}.state.on .state-ic{background:var(--oksoft);color:var(--ok)}.state.warn .state-ic{background:#fff5e0;color:#a8701f}.state.bad .state-ic{background:var(--badsoft);color:var(--bad)}
.state strong{display:block;font:700 16px Manrope,sans-serif}.state .meta{color:var(--muted);font-size:13.5px;margin-top:3px;line-height:1.55}.state .err-line{color:#8f2f2a;font-size:13px;margin-top:6px;background:var(--badsoft);padding:6px 9px;border-radius:7px;word-break:break-word}.state-body{min-width:0;flex:1}
.meter{height:7px;background:#e8eeee;border-radius:7px;overflow:hidden;margin:9px 0 2px;max-width:360px}.meter span{display:block;height:100%;background:var(--ok);border-radius:7px}.meter.warn span{background:#e2a14d}.meter.bad span{background:#d05a54}
.copy-row{display:flex;align-items:center;gap:8px;border:1px solid #e2e9ea;border-radius:8px;padding:5px 5px 5px 12px;background:#fbfcfc;margin-top:6px}.copy-row code{flex:1;min-width:0;font:13px ui-monospace,Consolas,monospace;color:#34484e;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.steps{margin:12px 0 0;padding:0;list-style:none;counter-reset:s}.steps li{counter-increment:s;position:relative;padding:0 0 14px 34px;font-size:14px;color:#4c5f64;line-height:1.5}.steps li:before{content:counter(s);position:absolute;left:0;top:0;width:22px;height:22px;border-radius:50%;background:var(--ysoft);color:var(--ytext);font-weight:700;font-size:12px;display:grid;place-items:center}
.log-wrap{overflow-x:auto;border:1px solid var(--line);border-radius:10px;margin-top:12px}.log{width:100%;border-collapse:collapse;font-size:13.5px}.log th{text-align:left;font-size:11.5px;text-transform:uppercase;letter-spacing:.5px;color:#91a0a3;padding:9px 11px;background:#fbfcfc;border-bottom:1px solid var(--line);white-space:nowrap}.log td{padding:9px 11px;border-bottom:1px solid #f0f3f3;color:#4c5f64;vertical-align:top}.log tr:last-child td{border-bottom:0}.log .nw{white-space:nowrap}.log .r{text-align:right}
.empty-big{text-align:center;padding:34px 16px;color:var(--muted);font-size:14.5px;line-height:1.55}.empty-big b{display:grid;place-items:center;width:52px;height:52px;margin:0 auto 12px;border-radius:50%;background:var(--oksoft);color:var(--ok);font-size:22px}
.pend{display:flex;gap:14px;padding:18px 0;border-top:1px solid #eff2f3}.pend:first-child{border-top:0;padding-top:2px}.pend-b{flex:1;min-width:0}.pend-meta{color:var(--muted);font-size:13.5px;margin-top:3px!important;line-height:1.5}.pend-form{display:grid;grid-template-columns:210px 1fr auto auto;gap:8px;align-items:end;margin-top:12px}.pend-form label{display:block;font-size:12.5px;font-weight:700;color:#53666b;margin-bottom:5px}
.danger-zone{border-color:#f0cfcc}.big-num{font:800 34px Manrope,sans-serif;letter-spacing:-1px}
/* contas */
.stats{display:grid;grid-template-columns:repeat(6,1fr);gap:12px;margin-bottom:16px}.stat{margin:0;background:#fff;border:1px solid var(--line);border-radius:11px;box-shadow:var(--shadow);padding:13px 14px;text-align:left;cursor:pointer;font:inherit;color:#7f8e92;font-size:13.5px}.stat b{display:block;font:700 26px Manrope,sans-serif;color:var(--ink);letter-spacing:-.6px;margin-top:6px}.stat:hover{border-color:#e9d48a}.stat.sel{border-color:var(--y);background:#fffcf0;box-shadow:0 0 0 3px #fdf0c2}.stat.ok b{color:var(--ok)}.stat.off b{color:var(--bad)}.stat.warn-s b{color:#a8701f}
.tbl-panel{padding:0;overflow:visible}.toolbar{display:grid;grid-template-columns:2fr repeat(4,1fr);gap:8px;padding:16px 16px 0}.toolbar input,.toolbar select{padding:9px 10px;font-size:14px}.acc-count{color:#8a989c;font-size:13px;margin:12px 16px 4px!important}
.acc-table{width:100%;border-collapse:collapse;font-size:14px}.acc-table th{text-align:left;font-size:11.5px;text-transform:uppercase;letter-spacing:.5px;color:#91a0a3;font-weight:700;padding:10px 8px;background:#fbfcfc;border-top:1px solid var(--line);border-bottom:1px solid var(--line);white-space:nowrap}.acc-table th:first-child,.acc-table td:first-child{padding-left:16px}.acc-table th:last-child,.acc-table td:last-child{padding-right:14px}.acc-table td{padding:11px 8px;border-bottom:1px solid #f0f3f3;vertical-align:middle;color:#34484e}.acc-table tbody tr:last-child td{border-bottom:0}.acc-table tbody tr:hover{background:#fcfdfd}.acc-table .num{text-align:right}
tr.is-off td{color:#9aa6a9}tr.is-off .av{filter:grayscale(1);opacity:.55}tr.is-editing{background:#fffcf0!important}
.who{display:flex;align-items:center;gap:10px}.av{flex:0 0 36px;height:36px;border-radius:50%;display:grid;place-items:center;font-weight:700;font-size:13px}.av.r-admin{background:#ece9fb;color:#4a3a9e}.av.r-tech{background:#e3f3ed;color:#246b55}.av.r-colab{background:#e8eff5;color:#3f5f7a}
.sub{color:#8a989c;font-size:12.5px;margin-top:2px}.ellip{max-width:190px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.pill{display:inline-block;padding:3px 9px;border-radius:20px;font-size:12px;font-weight:700;white-space:nowrap}.pill.r-admin{background:#ece9fb;color:#4a3a9e}.pill.r-tech{background:#e3f3ed;color:#246b55}.pill.r-colab{background:#e8eff5;color:#3f5f7a}
.status{display:inline-flex;align-items:center;gap:6px;font-weight:700;font-size:13px}.status:before{content:"";width:7px;height:7px;border-radius:50%;background:currentColor}.status.on{color:var(--ok)}.status.off{color:var(--bad)}
.tag{display:inline-block;font-size:11px;padding:1px 7px;border-radius:10px;background:#eef2f3;color:#5f7176;vertical-align:middle;font-weight:600}.tag.you{background:var(--y);color:#0b1213}.tag.warn-t{background:#fff1d6;color:#8a5a00}.tag.muted{background:#f1f1f1;color:#888}
.acts{white-space:nowrap;text-align:right}.act{color:#8a6200;font-weight:700;text-decoration:none;font-size:14px;padding:6px 9px;border-radius:7px}.act:hover{background:var(--ysoft)}
.more{display:inline-block;position:relative}.more summary{list-style:none;cursor:pointer;padding:4px 10px;border-radius:7px;font-weight:700;color:#5f7176;user-select:none}.more summary::-webkit-details-marker{display:none}.more summary:hover,.more[open] summary{background:#eef2f3}
.menu{position:absolute;right:0;top:calc(100% + 4px);background:#fff;border:1px solid var(--line);border-radius:10px;box-shadow:0 12px 32px #12312b26;min-width:240px;padding:6px;z-index:20;text-align:left}.menu form{margin:0}.menu button,.menu a{display:block;width:100%;margin:0;border:0;background:none;color:#34484e;text-align:left;padding:9px 10px;border-radius:7px;font:15px 'DM Sans',Arial,sans-serif;text-decoration:none;cursor:pointer}.menu button:hover,.menu a:hover{background:#f4f7f7}.menu .m-danger{color:var(--bad)}
.menu.up{top:auto;bottom:calc(100% + 4px)}
@media(min-width:861px){.tbl-panel{display:flex;flex-direction:column;max-height:calc(100vh - 86px);min-height:420px;overflow:hidden}.tbl-panel>.toolbar,.tbl-panel>.acc-count{flex:0 0 auto}.tbl-scroll{flex:1 1 auto;min-height:0;overflow:auto;overscroll-behavior:contain;border-top:1px solid var(--line)}.acc-table th{position:sticky;top:0;z-index:3;border-top:0;border-bottom:0;box-shadow:inset 0 -1px var(--line)}}
.empty{text-align:center;color:var(--muted);padding:26px 0}.linkish{background:none;border:0;color:#8a6200;padding:0;text-decoration:underline;font:inherit;cursor:pointer}
/* janelas */
dialog.dlg{border:0;border-radius:14px;padding:0;width:min(700px,calc(100% - 24px));max-height:92vh;box-shadow:0 24px 70px #0d252640;color:var(--ink)}dialog.dlg::backdrop{background:#10272966}.dlg-h{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;padding:22px 24px 0}.dlg-h h2{font-size:20px}.dlg-b{padding:0 24px 22px}.x{border:0;background:none;font-size:26px;line-height:1;color:#809094;cursor:pointer;padding:2px 6px;border-radius:7px}.x:hover{background:#f1f4f4}
.role-extra[hidden]{display:none}
@media(max-width:1050px){.stats{grid-template-columns:repeat(3,1fr)}.toolbar{grid-template-columns:1fr 1fr}.toolbar input{grid-column:1/-1}.content{padding:24px 22px 60px}.top{padding:0 22px}}
@media(max-width:860px){
.top{position:static;margin-left:0;height:58px;padding:0 14px}.crumb{display:none}.m-logo{display:block;height:38px;width:auto}
.side{position:sticky;top:0;bottom:auto;width:auto;height:auto;flex-direction:row;padding:8px 10px;border-right:0;border-bottom:1px solid var(--line);overflow-x:auto;overflow-y:hidden;scrollbar-width:none;box-shadow:0 6px 16px #1e41430a}.side::-webkit-scrollbar{display:none}
.side .logo,.side .n-group,.side-foot{display:none}.side nav{display:flex;gap:4px}.n-item{white-space:nowrap;padding:8px 12px;font-size:14px;flex:0 0 auto;border:1px solid var(--line)}.n-item.on{border-color:#f5d76e}.n-ic{display:none}.dot,.n-count{margin-left:2px}
.main{margin-left:0}.content{padding:18px 14px 50px}.page-head{flex-direction:column;gap:12px}.page-head h1{font-size:23px}.head-acts,.head-acts .btn{width:100%}
.grid2{grid-template-columns:1fr}.pend-form{grid-template-columns:1fr 1fr}.pend-form>div{grid-column:1/-1}
.form-foot{flex-direction:column-reverse;align-items:stretch}.form-foot .btn{width:100%}.form-foot .left{margin-right:0}
.panel{padding:17px}.state{align-items:flex-start}input:not([type=checkbox]):not([type=hidden]),select{font-size:16px}.btn{min-height:42px}.btn-sm{min-height:34px}
}
@media(max-width:720px){.stats{grid-template-columns:repeat(2,1fr);gap:8px}.stat{padding:11px 12px}.stat b{font-size:22px}
.acc-table thead{display:none}.acc-table,.acc-table tbody,.acc-table tr,.acc-table td{display:block}.acc-table tr{border-top:1px solid var(--line);padding:8px 16px}.acc-table td,.acc-table td:first-child,.acc-table td:last-child{border:0;padding:5px 0;display:grid;grid-template-columns:100px 1fr;column-gap:12px;text-align:right;align-items:center}.acc-table td>*{grid-column:2;justify-self:end}.acc-table td[data-l]:before{content:attr(data-l);color:#91a0a3;font-size:11.5px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;text-align:left;grid-row:1/span 3}.acc-table td[data-l="Pessoa"]{display:block;text-align:left;padding-bottom:6px}.acc-table td[data-l="Pessoa"]:before{display:none}.acc-table td[data-l="Pessoa"]>*{justify-self:stretch}.panel.tbl-panel{padding:0}.acc-table td.acts{display:flex;justify-content:flex-end;gap:4px;border-top:1px solid #f0f3f3;margin-top:4px;padding-top:8px}.ellip{max-width:180px}}
</style></head>
<body data-start="<?= h($tab) ?>" data-post="<?= $postAction !== '' ? '1' : '0' ?>">
<header class="top"><img class="m-logo" src="icones/icon-192.png" alt="Atende"><div class="crumb"><a href="app.php">Atende</a> <span>/</span> <a href="#contas" data-tab="contas">Administração</a> <span>/</span> <strong id="crumb-cur">Contas</strong></div><div class="top-acts"><a class="btn" href="app.php">← Voltar ao painel</a><a class="btn btn-q" href="logout.php">Sair</a></div></header>
<aside class="side"><a class="logo" href="app.php"><img src="icones/icon-192.png" alt="Atende"></a>
<nav aria-label="Seções da administração"><?php foreach ($nav as $group => $items): ?><div class="n-group"><?= h($group) ?></div><?php foreach ($items as $key => [$ic, $label, $extra]): ?><a class="n-item<?= $key === $tab ? ' on' : '' ?>" href="#<?= $key ?>" data-tab="<?= $key ?>"><span class="n-ic"><?= $ic ?></span><?= h($label) ?><?= $extra ?></a><?php endforeach; endforeach; ?></nav>
<div class="side-foot"><span class="me"><?= h($initials((string)$admin['name'])) ?></span><span><strong><?= h($admin['name']) ?></strong><small>Administrador</small></span></div></aside>
<main class="main"><div class="content">
<?php if (($_GET['salvo'] ?? '') === '1' && !$postAction): ?><p class="flash ok">Dados da conta atualizados.</p><?php endif; ?>
<?php if ($message): ?><p class="flash ok"><?= h($message) ?></p><?php endif; ?>
<?php if ($created): ?><p class="flash ok">Conta criada para <strong><?= h($created['name']) ?></strong>. Login: <strong><?= h($created['username']) ?></strong>. Informe a senha padrão compartilhada à pessoa.<?= !empty($created['admin']) ? ' Por ser técnico ou administrador, ela vai criar uma senha própria no primeiro acesso.' : '' ?></p><?php endif; ?>
<?php if ($error && !$openCreate && !($postAction === 'update_user' && $editUser)): ?><p class="flash err"><?= h($error) ?></p><?php endif; ?>
<?php if (empty($admin['email'])): ?><p class="flash warn">Sua conta ainda não tem e-mail. Cadastre-o em <a href="usuarios.php?editar=<?= (int)$admin['id'] ?>">Editar minha conta</a> para receber avisos de novos cadastros e poder recuperar sua senha.</p><?php endif; ?>

<section class="tab<?= $tab === 'contas' ? ' on' : '' ?>" id="p-contas" data-key="contas" data-title="Contas">
<div class="page-head"><div><p class="eyebrow">Pessoas</p><h1>Contas</h1><p class="sub-h">Quem pode entrar no Atende, com qual perfil, e como está o acesso de cada pessoa.</p></div><div class="head-acts"><button type="button" class="btn btn-p" data-open="dlg-criar">＋ Nova conta</button></div></div>
<?php if ($pendingUsers): ?><p class="flash warn"><strong><?= count($pendingUsers) ?> cadastro(s)</strong> aguardando aprovação. <a href="#pendentes" data-tab="pendentes">Ver aprovações →</a></p><?php endif; ?>
<div class="stats">
<button type="button" class="stat" data-set="all">Total<b><?= $stats['total'] ?></b></button>
<button type="button" class="stat ok" data-set="status:1">Ativas<b><?= $stats['ativas'] ?></b></button>
<button type="button" class="stat off" data-set="status:0">Inativas<b><?= $stats['inativas'] ?></b></button>
<button type="button" class="stat" data-set="role:tech">Técnicos<b><?= $stats['tecnicos'] ?></b></button>
<button type="button" class="stat" data-set="role:admin">Administradores<b><?= $stats['admins'] ?></b></button>
<button type="button" class="stat warn-s" data-set="flag:nunca">Nunca entraram<b><?= $stats['nunca'] ?></b></button>
</div>
<div class="panel tbl-panel">
<div class="toolbar">
<input type="search" id="acc-q" placeholder="Buscar nome, login, e-mail, equipe…" autocomplete="off">
<select id="acc-role" aria-label="Perfil"><option value="">Todos os perfis</option><option value="colab">Colaboradores</option><option value="tech">Técnicos</option><option value="admin">Administradores</option></select>
<select id="acc-status" aria-label="Situação"><option value="">Todas as situações</option><option value="1">Ativas</option><option value="0">Inativas</option></select>
<select id="acc-team" aria-label="Equipe"><option value="">Todas as equipes</option><?php foreach ($teams as $t): ?><option value="<?= h(mb_strtolower($t)) ?>"><?= h($t) ?></option><?php endforeach; ?></select>
<select id="acc-sort" aria-label="Ordenar"><option value="name">Ordem: nome</option><option value="login">Último acesso</option><option value="tickets">Mais chamados</option></select>
</div>
<p class="acc-count" id="acc-count"></p>
<div class="tbl-scroll" id="acc-scroll"><table class="acc-table"><thead><tr><th>Pessoa</th><th>Contato</th><th>Perfil</th><th>Equipe</th><th>Situação</th><th>Último acesso</th><th class="num">Chamados</th><th></th></tr></thead><tbody id="acc-body">
<?php foreach ($users as $u):
    $uid = (int)$u['id'];
    $isSelf = $uid === (int)$admin['id'];
    $isAdm = is_admin_user($u);
    $ownPw = needs_own_password($u); // técnicos e administradores não usam a senha padrão
    $isTech = (int)$u['can_technician'] === 1 || $u['role'] === 'Técnico de TI';
    $roleKey = $isAdm ? 'admin' : ($isTech ? 'tech' : 'colab');
    $roleTags = trim(($isAdm ? 'admin ' : '') . ($isTech ? 'tech ' : '') . (!$isAdm && !$isTech ? 'colab' : ''));
    $active = (int)$u['active'] === 1;
    $tk = (int)($ticketsByUser[$uid] ?? 0);
    $last = $u['last_login_at'] ? (int)$u['last_login_at'] : 0;
    $search = mb_strtolower(implode(' ', [$u['name'], $u['username'], $u['email'] ?? '', $u['whatsapp'] ?? '', format_phone($u['whatsapp'] ?? null), $u['ad_login'] ?? '', $u['chapa'] ?? '', $u['team'], $u['role']]));
?>
<tr class="<?= $active ? '' : 'is-off' ?><?= $editUser && (int)$editUser['id'] === $uid ? ' is-editing' : '' ?>" data-q="<?= h($search) ?>" data-roles="<?= h($roleTags) ?>" data-status="<?= $active ? '1' : '0' ?>" data-team="<?= h(mb_strtolower(trim((string)$u['team']))) ?>" data-name="<?= h(mb_strtolower($u['name'])) ?>" data-login="<?= $last ?>" data-tickets="<?= $tk ?>" data-flags="<?= $last ? '' : 'nunca' ?>">
<td data-l="Pessoa"><div class="who"><span class="av r-<?= $roleKey ?>"><?= h($initials((string)$u['name'])) ?></span><div><strong><?= h($u['name']) ?></strong><?= $isSelf ? ' <span class="tag you">você</span>' : '' ?><div class="sub">@<?= h($u['username']) ?><?= !empty($u['chapa']) ? ' · chapa ' . h($u['chapa']) : '' ?><?= !empty($u['ad_login']) ? ' · rede: ' . h($u['ad_login']) : '' ?></div></div></div></td>
<td data-l="Contato"><?php if ($u['email']): ?><div class="sub ellip" title="<?= h($u['email']) ?>">✉ <?= h($u['email']) ?></div><?php endif; ?><?php if ($u['whatsapp']): ?><div class="sub">☏ <?= h(format_phone($u['whatsapp'])) ?><?= (int)$u['whatsapp_notify'] !== 1 ? ' <span class="tag muted" title="Não recebe avisos de chamados no WhatsApp">sem avisos</span>' : '' ?></div><?php endif; ?><?php if (!$u['email'] && !$u['whatsapp']): ?><span class="tag warn-t" title="Sem e-mail nem WhatsApp: não recebe avisos e não recupera a senha sozinho">sem contato</span><?php endif; ?></td>
<td data-l="Perfil"><span class="pill r-<?= $roleKey ?>"><?= h($u['role']) ?></span><?php if ($u['role'] === 'Administrador' && $isTech): ?><div class="sub">+ atende chamados</div><?php elseif ($u['role'] !== 'Administrador' && (int)$u['can_admin'] === 1): ?><div class="sub">+ administra</div><?php endif; ?></td>
<td data-l="Equipe"><?= $u['team'] !== '' ? h($u['team']) : '<span class="sub">—</span>' ?></td>
<td data-l="Situação"><span class="status <?= $active ? 'on' : 'off' ?>"><?= $active ? 'Ativa' : 'Inativa' ?></span><?php if (!$ownPw): ?><div class="sub"><?= (int)$u['own_password'] === 1 ? 'senha própria' : 'senha padrão' ?></div><?php endif; ?></td>
<td data-l="Último acesso"><span class="<?= $last ? '' : 'sub' ?>" <?= $last ? 'title="' . h(date('d/m/Y H:i', $last)) . '"' : '' ?>><?= h($ago($last ?: null)) ?></span></td>
<td data-l="Chamados" class="num"><?= $tk ?: '<span class="sub">0</span>' ?></td>
<td class="acts"><a class="act" href="usuarios.php?editar=<?= $uid ?>">Editar</a>
<details class="more"><summary aria-label="Mais ações">⋯</summary><div class="menu">
<?php if (!$isSelf): ?><form method="post" action="usuarios.php" onsubmit="return confirm('<?= $active ? 'Desativar a conta de ' . h(addslashes($u['name'])) . '? A pessoa não vai mais conseguir entrar.' : 'Reativar a conta de ' . h(addslashes($u['name'])) . '?' ?>')"><?= $csrf ?><input type="hidden" name="user_id" value="<?= $uid ?>"><button name="action" value="toggle_active" class="<?= $active ? 'm-danger' : '' ?>"><?= $active ? 'Desativar conta' : 'Reativar conta' ?></button></form><?php endif; ?>
<?php if (!$ownPw && $hasDefault): ?><form method="post" action="usuarios.php" onsubmit="return confirm('Voltar a senha de <?= h(addslashes($u['name'])) ?> para a senha padrão compartilhada?')"><?= $csrf ?><input type="hidden" name="user_id" value="<?= $uid ?>"><button name="action" value="reset_password">Voltar para a senha padrão</button></form><?php endif; ?>
<?php if ($u['whatsapp']): ?><a href="https://wa.me/<?= h(preg_replace('/\D/', '', (string)$u['whatsapp'])) ?>" target="_blank" rel="noopener">Abrir conversa no WhatsApp</a><?php endif; ?>
<?php if ($u['email']): ?><a href="mailto:<?= h($u['email']) ?>">Enviar e-mail</a><?php endif; ?>
</div></details></td>
</tr>
<?php endforeach; ?>
</tbody></table><p class="empty" id="acc-empty" hidden>Nenhuma conta com esses filtros. <button type="button" class="linkish" data-set="all">Limpar filtros</button></p></div>
</div>
</section>

<section class="tab<?= $tab === 'pendentes' ? ' on' : '' ?>" id="p-pendentes" data-key="pendentes" data-title="Aprovações">
<div class="page-head"><div><p class="eyebrow">Pessoas</p><h1>Aprovações</h1><p class="sub-h">Cadastros feitos pela <a href="cadastro.php" target="_blank" rel="noopener">página de cadastro</a> que ainda esperam a sua decisão.<?= admin_emails() ? ' Você recebe um e-mail a cada pedido novo.' : '' ?></p></div></div>
<div class="panel">
<?php if (!$pendingUsers): ?><div class="empty-big"><b>✓</b>Nenhum cadastro aguardando aprovação.<br>Quando alguém se cadastrar pelo site, o pedido aparece aqui.</div>
<?php else: foreach ($pendingUsers as $p): ?><div class="pend"><span class="av r-colab"><?= h($initials((string)$p['name'])) ?></span><div class="pend-b"><strong><?= h($p['name']) ?></strong><p class="pend-meta"><?= h($p['email']) ?><?= $p['whatsapp'] ? ' · ☏ ' . h(format_phone($p['whatsapp'])) : '' ?><?= !empty($p['chapa']) ? ' · chapa ' . h($p['chapa']) : '' ?> · pediu em <?= h(date('d/m/Y H:i', strtotime((string)$p['created_at']))) ?></p><?php if (email_auto_approved((string)$p['email'])): ?><p class="pend-meta"><span class="tag warn-t">aguardando a pessoa confirmar o e-mail</span> você também pode aprovar agora.</p><?php endif; ?>
<form method="post" action="usuarios.php" class="pend-form"><?= $csrf ?><input type="hidden" name="user_id" value="<?= (int)$p['id'] ?>"><div><label>Perfil</label><select name="role"><?= $roleOptions('Colaborador') ?></select></div><div><label>Equipe ou área</label><input name="team" maxlength="120" value="<?= h($p['team']) ?>"></div><button class="btn btn-p" name="action" value="approve_user">Aprovar</button><button class="btn" name="action" value="reject_user" onclick="return confirm('Recusar e apagar este cadastro?')">Recusar</button></form></div></div>
<?php endforeach; endif; ?>
</div>
</section>

<section class="tab<?= $tab === 'senha' ? ' on' : '' ?>" id="p-senha" data-key="senha" data-title="Senha padrão">
<div class="page-head"><div><p class="eyebrow">Acesso</p><h1>Senha padrão</h1><p class="sub-h">A senha compartilhada das contas de colaboradores criadas por você. Ninguém é obrigado a trocá-la; quem quiser troca em “Alterar senha”. Técnicos e administradores não usam a senha padrão: no primeiro acesso com ela, criam uma senha própria.</p></div></div>
<div class="state <?= $hasDefault ? 'on' : 'warn' ?>"><span class="state-ic">⚿</span><div class="state-body"><strong><?= $hasDefault ? 'Senha padrão definida' : 'Ainda não há senha padrão' ?></strong><p class="meta"><?= $hasDefault ? $pw['padrao'] . ' conta(s) ativa(s) usam a senha padrão · ' . $pw['propria'] . ' usam senha própria. Por segurança, ela não aparece na tela.' : 'Defina uma para poder criar contas.' ?></p></div></div>
<form method="post" action="usuarios.php" class="panel"><?= $csrf ?><input type="hidden" name="action" value="set_shared_password"><h2><?= $hasDefault ? 'Trocar a senha padrão' : 'Definir a senha padrão' ?></h2><p class="lead">A nova senha vale na hora para quem usa a senha padrão.</p>
<div class="grid2"><div class="field"><label>Nova senha padrão</label><input type="password" name="shared_password" required autocomplete="new-password"></div><div class="field"><label>Digite novamente</label><input type="password" name="shared_password_confirm" required autocomplete="new-password"></div></div>
<div class="sw-list" style="margin-top:14px"><?= $sw('replace_own', false, 'Também substituir a senha de quem já trocou a própria senha', $pw['propria'] . ' conta(s) seriam afetadas.') ?></div>
<div class="form-foot"><button class="btn btn-p">Salvar senha padrão</button></div></form>
</section>

<section class="tab<?= $tab === 'email' ? ' on' : '' ?>" id="p-email" data-key="email" data-title="E-mail e cadastro">
<div class="page-head"><div><p class="eyebrow">Acesso</p><h1>E-mail e cadastro</h1><p class="sub-h">Os e-mails saem pelo servidor da hospedagem e avisam sobre cadastros, aprovações, recuperação de senha e andamento dos chamados.</p></div></div>
<div class="state <?= signup_enabled() ? 'on' : '' ?>"><span class="state-ic">✉</span><div class="state-body"><strong><?= signup_enabled() ? 'Cadastro pelo site aberto' : 'Cadastro pelo site fechado' ?></strong><p class="meta">Remetente: <?= h(setting_get('mail_from', '') ?: mail_from_address()) ?><?= auto_approve_domains() ? ' · Entram sem aprovação: ' . h(implode(', ', auto_approve_domains())) : ' · Todo cadastro passa pela sua aprovação' ?></p></div></div>
<form id="f-test-mail" method="post" action="usuarios.php"><?= $csrf ?><input type="hidden" name="action" value="test_mail"></form>
<form method="post" action="usuarios.php" class="panel"><?= $csrf ?><input type="hidden" name="action" value="mail_settings"><h2>Envio de e-mails</h2>
<div class="field"><label>Endereço do site (usado nos links dos e-mails)</label><input name="site_url" required value="<?= h($siteBase) ?>"></div>
<div class="field"><label>Remetente dos e-mails</label><input name="mail_from" type="email" value="<?= h(setting_get('mail_from', '')) ?>" placeholder="<?= h(mail_from_address()) ?>"><span class="hint">Deixe vazio para usar <?= h(mail_from_address()) ?>. Use um e-mail do mesmo domínio do site para não cair no spam.</span></div>
<p class="sec-t">Cadastro pelo site</p>
<div class="sw-list"><?= $sw('signup_enabled', signup_enabled(), 'Permitir que as pessoas se cadastrem pelo site', 'O link “Criar minha conta” aparece na tela de login.') ?></div>
<div class="field"><label>Domínios liberados sem aprovação</label><input name="signup_auto_domains" value="<?= h(implode(', ', auto_approve_domains())) ?>" placeholder="Ex.: exemplo.com.br"><span class="hint">Quem se cadastra com e-mail desses domínios recebe um link de confirmação e entra como Colaborador, sem passar pela aprovação. Separe vários por vírgula; deixe vazio para aprovar todos manualmente.</span></div>
<div class="form-foot"><button class="btn left" form="f-test-mail">Enviar e-mail de teste para mim</button><button class="btn btn-p">Salvar</button></div></form>
</section>

<section class="tab<?= $tab === 'whatsapp' ? ' on' : '' ?>" id="p-whatsapp" data-key="whatsapp" data-title="WhatsApp">
<div class="page-head"><div><p class="eyebrow">Integrações</p><h1>WhatsApp</h1><p class="sub-h">Avisa os técnicos de chamados novos e atribuídos e deixa eles responderem, assumirem, mudarem o status, resolverem e anexarem fotos pelo celular. Colaboradores com WhatsApp cadastrado abrem e acompanham os próprios chamados. Usa a plataforma oficial da Meta.</p></div></div>
<div class="state <?= $waOn ? 'on' : ($waErr !== '' ? 'bad' : '') ?>"><span class="state-ic">☏</span><div class="state-body"><strong><?= $waOn ? 'Ativo' : 'Desativado ou incompleto' ?></strong><p class="meta">Última mensagem recebida: <?= $waLastHook ? h(date('d/m/Y H:i', $waLastHook)) : 'nenhuma ainda' ?></p><?php if ($waErr !== ''): ?><p class="err-line"><strong style="display:inline;font:inherit;font-weight:700">Último erro:</strong> <?= h($waErr) ?></p><?php endif; ?></div></div>
<form id="f-wa-test" method="post" action="usuarios.php"><?= $csrf ?><input type="hidden" name="action" value="wa_test"></form>
<form method="post" action="usuarios.php" class="panel"><?= $csrf ?><input type="hidden" name="action" value="wa_settings"><h2>Configuração</h2>
<div class="sw-list"><?= $sw('wa_enabled', $wc('wa_enabled'), '<strong>Ativar WhatsApp</strong>') ?></div>
<div class="grid2"><div class="field"><label>Identificação do número (Phone number ID)</label><input name="wa_phone_number_id" inputmode="numeric" value="<?= h($wf('wa_phone_number_id')) ?>"></div><div class="field"><label>Versão da API</label><input name="wa_api_version" value="<?= h($wf('wa_api_version', 'v25.0')) ?>"></div>
<div class="field"><label>Token de acesso</label><input name="wa_token" type="password" autocomplete="off" value="<?= h($waKeep ? (string)($_POST['wa_token'] ?? '') : '') ?>" placeholder="<?= wa_setting('wa_token') !== '' ? 'Já configurado · deixe vazio para manter' : 'Cole aqui o token' ?>"></div><div class="field"><label>Chave secreta do aplicativo (App secret)</label><input name="wa_app_secret" type="password" autocomplete="off" value="<?= h($waKeep ? (string)($_POST['wa_app_secret'] ?? '') : '') ?>" placeholder="<?= wa_setting('wa_app_secret') !== '' ? 'Já configurada · deixe vazio para manter' : 'Cole aqui a chave secreta' ?>"></div>
<div class="field"><label>Nome do modelo de aviso</label><input name="wa_template_name" value="<?= h($wf('wa_template_name', 'atende_aviso')) ?>"></div><div class="field"><label>Idioma do modelo</label><input name="wa_template_lang" value="<?= h($wf('wa_template_lang', 'pt_BR')) ?>"></div></div>
<p class="sec-t">Comportamento</p>
<div class="sw-list"><?= $sw('wa_template_button', $wc('wa_template_button', '1'), 'O modelo tem o botão de resposta rápida “Abrir”') ?><?= $sw('wa_notify_new', $wc('wa_notify_new', '1'), 'Avisar todos os técnicos quando um chamado novo for aberto') ?><?= $sw('wa_requesters', $wc('wa_requesters', '1'), 'Colaboradores podem abrir e acompanhar chamados pelo WhatsApp', 'E recebem as respostas da TI por ele.') ?><?= $sw('wa_free_only', $wc('wa_free_only', '1'), 'Só mensagens gratuitas', 'Nunca envia o modelo de aviso, que é cobrado pela Meta. Quem não falou com o número nas últimas 24 h não recebe aviso pelo WhatsApp (o e-mail continua).') ?></div>
<div class="form-foot"><button class="btn left" form="f-wa-test">Enviar teste para o meu WhatsApp</button><button class="btn btn-p">Salvar</button></div></form>
<div class="panel"><h2>Conexão com a Meta</h2><p class="lead">Em WhatsApp → Configuração → Webhook, no painel da Meta. O passo a passo completo está no README.</p>
<ol class="steps"><li>Cole a URL de retorno:<?= $copy($siteBase . '/whatsapp.php') ?></li><li>Cole o token de verificação:<?= $copy(wa_setting('wa_verify_token')) ?></li><li>Depois, assine o campo <strong>messages</strong>.</li></ol></div>
<div class="panel" id="wa-diagnostico"><h2>Diagnóstico · últimas mensagens recebidas</h2><p class="lead">As 30 mensagens mais recentes que chegaram ao Atende e o que o robô fez com cada uma.</p>
<?php if (!$waHooks): ?><div class="empty-big">Nenhuma mensagem registrada ainda.</div><?php else: ?><div class="log-wrap"><table class="log"><thead><tr><th>Quando</th><th>Número</th><th>Mensagem</th><th>Resultado</th><th class="r">Tempo</th></tr></thead><tbody><?php foreach ($waHooks as $hk): ?><tr><td class="nw"><?= h(date('d/m H:i:s', (int)$hk['at'])) ?></td><td class="nw"><?= h(format_phone((string)$hk['phone'])) ?></td><td><?= h((string)$hk['info']) ?></td><td><?= h((string)$hk['result']) ?></td><td class="r nw"><?= $hk['ms'] !== null ? h(number_format((int)$hk['ms'] / 1000, 1, ',', '.')) . ' s' : '—' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
</section>

<section class="tab<?= $tab === 'ia' ? ' on' : '' ?>" id="p-ia" data-key="ia" data-title="IA (Claude)">
<div class="page-head"><div><p class="eyebrow">Integrações</p><h1>IA no WhatsApp</h1><p class="sub-h">Quando o robô não entende a mensagem de um técnico (“abre um chamado para o monitor que queimou”, “passa o 0029 para em atendimento”), a IA interpreta o pedido e o Atende executa. Quando um colaborador descreve o problema, a IA escolhe título, tipo e local, e o robô só pede a confirmação. Usa o Claude Haiku 5.5.</p></div></div>
<div class="state <?= $iaOn ? 'on' : '' ?>"><span class="state-ic">✦</span><div class="state-body"><strong><?= $iaOn ? 'Ativa' : 'Não está em uso' ?></strong><p class="meta"><?= $iaOn ? '' : h(mb_strtoupper(mb_substr((string)$iaWhy, 0, 1)) . mb_substr((string)$iaWhy, 1)) . ' · ' ?>Gasto em <?= h(date('m/Y')) ?>: <strong style="display:inline;font:inherit;font-weight:700;color:var(--ink)">US$ <?= h(number_format($iaCost, $iaCost < 1 ? 4 : 2, ',', '.')) ?></strong> de US$ <?= h(number_format($iaLimit, 2, ',', '.')) ?> · <?= $iaCalls ?> consulta(s)</p><div class="meter <?= $iaPct >= 100 ? 'bad' : ($iaPct >= 75 ? 'warn' : '') ?>"><span style="width:<?= max(1, $iaPct) ?>%"></span></div><p class="meta">Ditado por áudio (Google Gemini): <?= gemini_enabled() ? 'ativo · ' . (int)(setting_get('gemini_month', '') === ia_month_key() ? setting_get('gemini_calls', '0') : 0) . ' áudio(s) neste mês' : (setting_get('gemini_api_key', '') === '' ? 'sem chave' : 'desligado junto com a IA') ?></p>
<?php if (setting_get('ia_last_error', '') !== ''): ?><p class="err-line"><strong style="display:inline;font:inherit;font-weight:700">Último erro:</strong> <?= h(setting_get('ia_last_error', '')) ?></p><?php endif; ?><?php if (setting_get('gemini_last_error', '') !== ''): ?><p class="err-line"><strong style="display:inline;font:inherit;font-weight:700">Último erro do áudio:</strong> <?= h(setting_get('gemini_last_error', '')) ?></p><?php endif; ?></div></div>
<form id="f-ia-test" method="post" action="usuarios.php"><?= $csrf ?><input type="hidden" name="action" value="ia_test"></form>
<form method="post" action="usuarios.php" class="panel"><?= $csrf ?><input type="hidden" name="action" value="ia_settings"><h2>Configuração</h2>
<div class="sw-list"><?= $sw('ia_enabled', setting_get('ia_enabled', '0') === '1', '<strong>Usar a IA</strong>', 'Mensagens livres dos técnicos e triagem dos chamados dos colaboradores.') ?></div>
<div class="grid2"><div class="field"><label>Chave da API da Anthropic</label><input name="ia_api_key" type="password" autocomplete="off" placeholder="<?= setting_get('ia_api_key', '') !== '' ? 'Já configurada · deixe vazio para manter' : 'sk-ant-…' ?>"><span class="hint">Pode ser uma chave nova da mesma conta do inventário: o saldo é o mesmo.</span></div><div class="field"><label>Limite de gasto por mês (US$)</label><input name="ia_limit_usd" inputmode="decimal" value="<?= h(number_format($iaLimit, 2, ',', '')) ?>"><span class="hint">Ao atingir o limite, o robô volta às regras fixas até o mês seguinte.</span></div></div>
<p class="sec-t">Áudio</p>
<div class="field" style="margin-top:8px"><label>Chave do Google Gemini (o áudio do WhatsApp vira texto)</label><input name="gemini_api_key" type="password" autocomplete="off" placeholder="<?= setting_get('gemini_api_key', '') !== '' ? 'Já configurada · deixe vazio para manter' : 'Cole a chave do Google AI Studio' ?>"><span class="hint">A API do Claude não recebe áudio. Com esta chave, o áudio vira texto e segue o mesmo caminho de uma mensagem escrita. Sem ela, o robô pede para escrever.</span></div>
<?php if (setting_get('gemini_api_key', '') !== ''): ?><div class="sw-list" style="margin-top:10px"><?= $sw('gemini_remove', false, 'Remover a chave do Gemini') ?></div><?php endif; ?>
<div class="form-foot"><button class="btn left" form="f-ia-test">Testar a IA (não abre chamado)</button><button class="btn btn-p">Salvar</button></div></form>
</section>

<section class="tab<?= $tab === 'rds' ? ' on' : '' ?>" id="p-rds" data-key="rds" data-title="Derrubar sessão">
<div class="page-head"><div><p class="eyebrow">Integrações</p><h1>Derrubar sessão do sistema remoto</h1><p class="sub-h">Quando alguém pede “derrubar o usuário x.y” (técnico, pelo WhatsApp ou pelo site) ou “me derruba” (colaborador, só a própria sessão e com confirmação), o Atende abre o chamado e o agente do servidor interno faz o logoff nos hosts do RDS. Ao terminar, o chamado é resolvido sozinho; se falhar, fica aberto e os técnicos são avisados.</p></div></div>
<div class="state <?= $rdsState === 'off' ? '' : $rdsState ?>"><span class="state-ic">⏻</span><div class="state-body"><strong><?= ['off' => 'Desligado', 'warn' => 'Ligado, mas falta gerar o token do agente', 'on' => 'Agente conectado', 'bad' => 'Agente sem sinal'][$rdsState] ?></strong><p class="meta">Último contato do agente: <?= $rdsPoll ? h(date('d/m/Y H:i:s', $rdsPoll)) . (setting_get('rds_agent_host', '') !== '' ? ' (' . h(setting_get('rds_agent_host', '')) . ')' : '') : 'nunca' ?></p></div></div>
<form method="post" action="usuarios.php" class="panel"><?= $csrf ?><input type="hidden" name="action" value="rds_settings"><h2>Configuração</h2>
<div class="sw-list"><?= $sw('rds_enabled', $rdsSet, '<strong>Ligado</strong>') ?></div>
<div class="field"><label>Domínios de e-mail que dão o usuário de rede</label><input name="rds_domains" value="<?= h(setting_get('rds_domains', 'exemplo.com.br')) ?>"><span class="hint">O usuário de rede é o começo do e-mail: joao.silva@exemplo.com.br → joao.silva. Sem e-mail desses domínios (nem usuário de rede na conta), a pessoa não derruba a própria sessão; a TI ainda consegue.</span></div>
<div class="field"><label>Usuários protegidos (nunca derrubados automaticamente)</label><input name="rds_protected" value="<?= h(setting_get('rds_protected', RDS_DEFAULT_PROTECTED)) ?>"><span class="hint">Separe por vírgula. Logins que começam com svc também são protegidos.</span></div>
<div class="form-foot"><button class="btn btn-p">Salvar</button></div></form>
<div class="panel"><h2>Agente do servidor interno</h2><p class="lead">O agente consulta este endereço a cada poucos segundos para buscar os pedidos.</p><?= $copy($siteBase . '/rds_agente.php') ?>
<form method="post" action="usuarios.php" onsubmit="return confirm('Gerar um token novo? O agente atual para de funcionar até receber o novo token.')" class="form-foot"><?= $csrf ?><input type="hidden" name="action" value="rds_new_token"><span class="hint left" style="margin:0">O token só aparece uma vez, logo depois de gerado.</span><button class="btn"><?= setting_get('rds_agent_token', '') === '' ? 'Gerar token do agente' : 'Gerar novo token do agente' ?></button></form></div>
<div class="panel"><h2>Últimos pedidos</h2><?php if (!$rdsJobs): ?><div class="empty-big">Nenhum pedido ainda.</div><?php else: ?><div class="log-wrap"><table class="log"><thead><tr><th>Quando</th><th>Usuário</th><th>Chamado</th><th>Resultado</th></tr></thead><tbody><?php foreach ($rdsJobs as $j): ?><tr><td class="nw"><?= h(date('d/m H:i:s', (int)$j['created_at'])) ?></td><td><?= h($j['ad_user']) ?></td><td class="nw"><?= h($j['ticket_code']) ?></td><td><?= h(['fila' => '⏳ na fila', 'exec' => '⏳ executando', 'ok' => '✅ derrubado', 'nenhuma' => 'ℹ️ sem sessão', 'erro' => '⚠️ erro'][$j['status']] ?? $j['status']) ?><?= $j['result'] !== '' ? ' — ' . h($j['result']) : '' ?><?= $j['done_at'] ? ' (' . ((int)$j['done_at'] - (int)$j['created_at']) . ' s)' : '' ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?></div>
</section>

<section class="tab<?= $tab === 'manutencao' ? ' on' : '' ?>" id="p-manutencao" data-key="manutencao" data-title="Manutenção">
<div class="page-head"><div><p class="eyebrow">Sistema</p><h1>Manutenção</h1><p class="sub-h">Ações que não têm volta. Use com cuidado.</p></div></div>
<form method="post" action="usuarios.php" class="panel danger-zone" onsubmit="return confirm('Apagar permanentemente todos os chamados e anexos? Esta ação não pode ser desfeita.')"><?= $csrf ?><input type="hidden" name="action" value="delete_all_tickets"><h2>Excluir todos os chamados</h2><p class="lead">Apaga todos os chamados e os arquivos anexados. Usuários e configurações continuam.</p>
<p style="margin-top:14px"><span class="big-num"><?= number_format($ticketCount, 0, ',', '.') ?></span> <span class="hint" style="display:inline">chamado(s) no banco agora</span></p>
<div class="field"><label>Para confirmar, digite APAGAR TODOS</label><input name="confirmation" required autocomplete="off" <?= $ticketCount === 0 ? 'disabled' : '' ?>></div>
<div class="form-foot"><button class="btn btn-d" <?= $ticketCount === 0 ? 'disabled' : '' ?>>Excluir todos os chamados</button></div></form>
</section>
</div></main>

<dialog class="dlg" id="dlg-criar"><div class="dlg-h"><div><p class="eyebrow">Nova conta</p><h2>Criar usuário</h2></div><button type="button" class="x" data-close aria-label="Fechar">×</button></div><div class="dlg-b">
<p class="lead">Use para quem não tem e-mail. Quem tem e-mail pode se cadastrar sozinho em “Criar minha conta”, na tela de login. Contas criadas aqui usam a senha padrão compartilhada.</p>
<?php if ($openCreate): ?><p class="flash err" style="margin-top:12px"><?= h($error) ?></p><?php endif; ?>
<?php if (!$hasDefault): ?><p class="flash warn" style="margin-top:12px">Defina a <a href="#senha" data-tab="senha">senha padrão</a> antes de criar contas.</p><?php endif; ?>
<form method="post" action="usuarios.php"><?= $csrf ?><input type="hidden" name="action" value="create_user">
<div class="grid2"><div class="field"><label>Nome completo</label><input name="name" required maxlength="120" value="<?= $cv('name') ?>"></div><div class="field"><label>Nome de usuário para entrar</label><input name="username" required minlength="3" maxlength="60" pattern="[a-zA-Z0-9._-]+" autocomplete="off" value="<?= $cv('username') ?>"></div>
<div class="field"><label>E-mail</label><input name="email" type="email" maxlength="190" placeholder="Opcional" value="<?= $cv('email') ?>"></div><div class="field"><label>Equipe ou área</label><input name="team" maxlength="120" value="<?= $cv('team') ?>"></div></div>
<div class="grid2"><div class="field"><label>WhatsApp (com DDD)</label><input name="whatsapp" inputmode="tel" maxlength="25" placeholder="Opcional · abre e acompanha chamados pelo WhatsApp" value="<?= $cv('whatsapp') ?>"></div><div class="field"><label>Chapa</label><input name="chapa" maxlength="20" autocomplete="off" placeholder="Opcional · ex.: 123456A" value="<?= $cv('chapa') ?>"></div></div>
<div class="field"><label>Perfil / permissões</label><select name="role" id="create-role"><?= $roleOptions($openCreate ? (string)($_POST['role'] ?? 'Colaborador') : 'Colaborador') ?></select></div>
<div class="role-extra sw-list" id="create-admin-tech-option"><?= $sw('admin_is_technician', $openCreate && isset($_POST['admin_is_technician']), 'Administrador também pode atuar como técnico e receber chamados') ?></div><div class="role-extra sw-list" id="create-tech-admin-option"><?= $sw('technician_is_admin', $openCreate && isset($_POST['technician_is_admin']), 'Técnico também pode administrar usuários e configurações') ?></div>
<div class="form-foot"><button type="button" class="btn" data-close>Cancelar</button><button class="btn btn-p">Criar conta</button></div></form></div></dialog>

<?php if ($editUser): $editIsAdmin = needs_own_password($editUser); ?><dialog class="dlg" id="dlg-editar" data-auto><div class="dlg-h"><div><p class="eyebrow">Editar conta</p><h2><?= h($editUser['name']) ?></h2></div><button type="button" class="x" data-close aria-label="Fechar">×</button></div><div class="dlg-b">
<?php if ($postAction === 'update_user' && $error): ?><p class="flash err" style="margin-top:12px"><?= h($error) ?></p><?php endif; ?>
<form method="post" action="usuarios.php?editar=<?= (int)$editUser['id'] ?>"><?= $csrf ?><input type="hidden" name="action" value="update_user"><input type="hidden" name="user_id" value="<?= (int)$editUser['id'] ?>">
<div class="grid2"><div class="field"><label>Nome completo</label><input name="name" required maxlength="120" value="<?= h($editUser['name']) ?>"></div><div class="field"><label>Nome de usuário para entrar</label><input name="username" required minlength="3" maxlength="60" pattern="[a-zA-Z0-9._-]+" value="<?= h($editUser['username']) ?>"></div>
<div class="field"><label>E-mail (também serve de login)</label><input name="email" type="email" maxlength="190" value="<?= h($editUser['email'] ?? '') ?>" placeholder="Opcional"></div><div class="field"><label>Equipe ou área</label><input name="team" maxlength="120" value="<?= h($editUser['team']) ?>"></div>
<div class="field"><label>WhatsApp (com DDD)</label><input name="whatsapp" inputmode="tel" maxlength="25" value="<?= h(format_phone($editUser['whatsapp'] ?? null)) ?>" placeholder="Opcional · (11) 98888-7777"></div><div class="field"><label>Usuário de rede (sistema remoto)</label><input name="ad_login" maxlength="40" value="<?= h($editUser['ad_login'] ?? '') ?>" placeholder="Ex.: joao.silva"></div>
<div class="field"><label>Chapa (também serve de login)</label><input name="chapa" maxlength="20" autocomplete="off" value="<?= h($editUser['chapa'] ?? '') ?>" placeholder="Opcional · obrigatória no almoxarifado"></div></div>
<span class="hint">Com o usuário de rede, a pessoa derruba a própria sessão pelo WhatsApp sem passar pela TI. Vazio: usa o começo do e-mail da empresa.</span>
<div class="sw-list" style="margin-top:8px"><?= $sw('whatsapp_notify', (int)($editUser['whatsapp_notify'] ?? 1) === 1, 'Receber avisos de chamados no WhatsApp') ?></div>
<p class="sec-t">Permissões</p>
<div class="grid2"><div class="field"><label>Perfil</label><select name="role" id="edit-role"><?= $roleOptions((string)$editUser['role']) ?></select></div><div class="field"><label>Situação da conta</label><select name="active"><option value="1" <?= (int)$editUser['active'] === 1 ? 'selected' : '' ?>>Ativa</option><option value="0" <?= (int)$editUser['active'] === 0 ? 'selected' : '' ?>>Inativa</option></select></div></div>
<div class="role-extra sw-list" id="edit-admin-tech-option"><?= $sw('admin_is_technician', (int)$editUser['can_technician'] === 1, 'Administrador também pode atuar como técnico e receber chamados') ?></div><div class="role-extra sw-list" id="edit-tech-admin-option"><?= $sw('technician_is_admin', (int)$editUser['can_admin'] === 1, 'Técnico também pode administrar usuários e configurações') ?></div>
<p class="sec-t">Senha</p>
<div class="field" style="margin-top:8px"><label>Nova senha (opcional)</label><input type="password" name="new_password" autocomplete="new-password" placeholder="Deixe vazio para manter a atual"><span class="hint"><?= $editIsAdmin ? 'Técnicos e administradores: pelo menos 8 caracteres e diferente da senha padrão. Se for de outra pessoa, ela cria uma senha própria no próximo acesso.' : 'Qualquer senha não vazia. A senha atual não é exibida.' ?></span></div>
<div class="form-foot"><button type="button" class="btn" data-close>Cancelar</button><button class="btn btn-p">Salvar alterações</button></div></form></div></dialog><?php endif; ?>

<script>
function bindRoleOptions(roleId,adminTechId,techAdminId){const role=document.getElementById(roleId);if(!role)return;const adminTech=document.getElementById(adminTechId),techAdmin=document.getElementById(techAdminId);function update(){adminTech.hidden=role.value!=='Administrador';techAdmin.hidden=role.value!=='Técnico de TI'}role.addEventListener('change',update);update()}bindRoleOptions('create-role','create-admin-tech-option','create-tech-admin-option');bindRoleOptions('edit-role','edit-admin-tech-option','edit-tech-admin-option');
(function(){const tabs=[...document.querySelectorAll('.tab')],links=[...document.querySelectorAll('.n-item')],crumb=document.getElementById('crumb-cur'),B=document.body;
const qs=()=>location.search.replace(/[?&](salvo|criado)=1/g,'').replace(/^&/,'?');
function show(k,top){const p=document.getElementById('p-'+k);if(!p||!p.classList.contains('tab'))return false;tabs.forEach(t=>t.classList.toggle('on',t===p));links.forEach(a=>a.classList.toggle('on',a.dataset.tab===k));crumb.textContent=p.dataset.title;document.title=p.dataset.title+' — Atende';history.replaceState(null,'',location.pathname+qs()+'#'+k);const cur=document.querySelector('.n-item.on');if(cur&&cur.scrollIntoView&&window.innerWidth<=860)cur.scrollIntoView({block:'nearest',inline:'center'});if(top)window.scrollTo(0,0);return true}
document.querySelectorAll('a[data-tab]').forEach(a=>a.addEventListener('click',e=>{e.preventDefault();document.querySelectorAll('dialog[open]').forEach(d=>d.close());show(a.dataset.tab,true)}));
let h=location.hash.slice(1);if(B.dataset.post==='1')h=B.dataset.start;const el=h&&(document.getElementById('p-'+h)||document.getElementById(h)),host=el&&el.closest('.tab');
if(host){show(host.dataset.key);if(el!==host)setTimeout(()=>el.scrollIntoView({block:'start'}),0)}else show(B.dataset.start);
window.addEventListener('hashchange',()=>show(location.hash.slice(1),true));
document.querySelectorAll('[data-open]').forEach(b=>b.addEventListener('click',()=>document.getElementById(b.dataset.open).showModal()));
document.querySelectorAll('dialog [data-close]').forEach(b=>b.addEventListener('click',()=>b.closest('dialog').close()));
document.querySelectorAll('dialog.dlg').forEach(d=>d.addEventListener('click',e=>{if(e.target===d)d.close()}));
const ed=document.getElementById('dlg-editar');if(ed){ed.showModal();ed.addEventListener('close',()=>{history.replaceState(null,'','usuarios.php#contas');document.querySelectorAll('tr.is-editing').forEach(r=>r.classList.remove('is-editing'))})}
<?php if ($openCreate): ?>document.getElementById('dlg-criar').showModal();<?php endif; ?>
document.querySelectorAll('[data-copy]').forEach(b=>b.addEventListener('click',()=>{const done=()=>{b.textContent='Copiado ✓';setTimeout(()=>b.textContent='Copiar',1600)};if(navigator.clipboard)navigator.clipboard.writeText(b.dataset.copy).then(done,()=>{});else{const c=b.previousElementSibling,r=document.createRange();r.selectNodeContents(c);getSelection().removeAllRanges();getSelection().addRange(r)}}));
})();
(function(){const body=document.getElementById('acc-body');if(!body)return;const rows=[...body.rows],q=document.getElementById('acc-q'),role=document.getElementById('acc-role'),status=document.getElementById('acc-status'),team=document.getElementById('acc-team'),sort=document.getElementById('acc-sort'),count=document.getElementById('acc-count'),empty=document.getElementById('acc-empty'),stats=[...document.querySelectorAll('.stat')];let flag='';
const norm=s=>s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g,'');
function apply(){const words=norm(q.value.trim()).split(/\s+/).filter(Boolean);let shown=0;
for(const r of rows){const ok=words.every(w=>norm(r.dataset.q).includes(w))&&(!role.value||r.dataset.roles.split(' ').includes(role.value))&&(!status.value||r.dataset.status===status.value)&&(!team.value||r.dataset.team===team.value)&&(!flag||r.dataset.flags.split(' ').includes(flag));r.hidden=!ok;if(ok)shown++}
const k=sort.value;const sorted=rows.slice().sort((a,b)=>k==='name'?a.dataset.name.localeCompare(b.dataset.name,'pt-BR'):(+b.dataset[k==='login'?'login':'tickets'])-(+a.dataset[k==='login'?'login':'tickets'])||a.dataset.name.localeCompare(b.dataset.name,'pt-BR'));sorted.forEach(r=>body.appendChild(r));
count.textContent=shown===rows.length?rows.length+' conta(s)':shown+' de '+rows.length+' conta(s)';empty.hidden=shown>0;
const cur=flag?'flag:'+flag:status.value&&!role.value?'status:'+status.value:role.value&&!status.value?'role:'+role.value:(!role.value&&!status.value&&!team.value&&!q.value?'all':'');stats.forEach(s=>s.classList.toggle('sel',s.dataset.set===cur));
try{localStorage.setItem('atende-contas',JSON.stringify({role:role.value,status:status.value,team:team.value,sort:sort.value}))}catch(e){}}
function set(v){q.value='';role.value='';status.value='';team.value='';flag='';const[t,x]=v.split(':');if(t==='status')status.value=x;if(t==='role')role.value=x;if(t==='flag')flag=x;apply()}
document.querySelectorAll('[data-set]').forEach(b=>b.addEventListener('click',()=>set(b.dataset.set)));
[q,role,status,team,sort].forEach(el=>el.addEventListener(el===q?'input':'change',()=>{if(el!==sort)flag='';apply()}));
try{const s=JSON.parse(localStorage.getItem('atende-contas')||'{}');if(s.role)role.value=s.role;if(s.status)status.value=s.status;if(s.team&&[...team.options].some(o=>o.value===s.team))team.value=s.team;if(s.sort)sort.value=s.sort}catch(e){}
const box=document.getElementById('acc-scroll');document.querySelectorAll('details.more').forEach(d=>d.addEventListener('toggle',()=>{const m=d.querySelector('.menu');m.classList.remove('up');if(!d.open)return;const lim=box&&getComputedStyle(box).overflowY!=='visible'?box.getBoundingClientRect().bottom:window.innerHeight,r=m.getBoundingClientRect();if(r.bottom>lim-4&&d.getBoundingClientRect().top-r.height>(box?box.getBoundingClientRect().top:0))m.classList.add('up')}));
document.addEventListener('click',e=>document.querySelectorAll('details.more[open]').forEach(d=>{if(!d.contains(e.target))d.removeAttribute('open')}));
document.addEventListener('keydown',e=>{const a=document.activeElement;if(e.key==='/'&&!/INPUT|TEXTAREA|SELECT/.test(a.tagName)&&document.getElementById('p-contas').classList.contains('on')&&!document.querySelector('dialog[open]')){e.preventDefault();q.focus()}if(e.key==='Escape')document.querySelectorAll('details.more[open]').forEach(d=>d.removeAttribute('open'))});
apply()})();
</script></body></html>
