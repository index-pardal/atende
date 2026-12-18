<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
$user = require_login();
$forced = !empty($_SESSION['must_change_password']);
$isAdmin = needs_own_password($user); // técnico ou administrador
$error = '';
$saved = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!valid_csrf()) $error = 'A sessão expirou. Atualize a página e tente novamente.';
    else {
        $current = (string)($_POST['current_password'] ?? '');
        $password = (string)($_POST['new_password'] ?? '');
        $confirm = (string)($_POST['confirm_password'] ?? '');
        $stmt = db()->prepare('SELECT password_hash FROM app_users WHERE id=? AND active=1');
        $stmt->execute([$user['id']]);
        $hash = $stmt->fetchColumn();
        $problem = password_problem($password, $isAdmin);
        if (!$hash || !password_verify($current, $hash)) $error = 'A senha atual não confere.';
        elseif ($problem) $error = $problem;
        elseif ($password !== $confirm) $error = 'A confirmação da senha está diferente.';
        else {
            $stmt = db()->prepare('UPDATE app_users SET password_hash=?,must_change_password=0,own_password=1 WHERE id=?');
            $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            $saved = true;
            if ($forced) {
                unset($_SESSION['must_change_password']);
                header('Location: app.php');
                exit;
            }
        }
    }
}
account_page_start('Minha senha');
?><p class="eyebrow">MINHA CONTA</p><h1><?= $forced ? 'Crie sua senha própria' : 'Minha senha' ?></h1>
<?php if ($forced): ?><p class="notice">Por segurança, contas de técnico e de administrador não podem usar a senha padrão compartilhada. Escolha uma senha só sua, com pelo menos 8 caracteres, para continuar.</p>
<?php elseif ($isAdmin): ?><p class="intro">Como técnico ou administrador, sua senha precisa ter pelo menos 8 caracteres e ser diferente da senha padrão.</p>
<?php else: ?><p class="intro">Trocar a senha é opcional. Você pode escolher qualquer senha.</p><?php endif; ?>
<?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
<?php if ($saved): ?><p class="notice">Senha alterada.</p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><div class="field"><label for="current_password">Senha atual</label><input id="current_password" type="password" name="current_password" autocomplete="current-password" required></div><div class="field"><label for="new_password">Nova senha</label><input id="new_password" type="password" name="new_password" autocomplete="new-password" required <?= $isAdmin ? 'minlength="8"' : '' ?>></div><div class="field"><label for="confirm_password">Confirme a nova senha</label><input id="confirm_password" type="password" name="confirm_password" autocomplete="new-password" required></div><button class="submit">Salvar senha</button></form>
<div class="links"><?php if ($forced): ?><a href="logout.php">Sair</a><?php else: ?><a href="app.php">Voltar ao painel</a><?php endif; ?></div>
<?php account_page_end();
