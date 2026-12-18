<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
start_app_session();
$pdo = db();
$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$error = '';
$reset = null;
if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $stmt = $pdo->prepare('SELECT r.id,r.user_id,u.name,u.role,u.can_admin,u.can_technician FROM app_password_resets r JOIN app_users u ON u.id=r.user_id WHERE r.token_hash=? AND r.used=0 AND r.expires_at>? AND u.active=1 LIMIT 1');
    $stmt->execute([hash('sha256', $token), time()]);
    $reset = $stmt->fetch() ?: null;
}
if ($reset && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm'] ?? '');
    $problem = password_problem($password, needs_own_password($reset));
    if ($problem) $error = $problem;
    elseif ($password !== $confirm) $error = 'As duas senhas não são iguais.';
    else {
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE app_users SET password_hash=?,must_change_password=0,own_password=1 WHERE id=?')->execute([password_hash($password, PASSWORD_DEFAULT), (int)$reset['user_id']]);
        $pdo->prepare('UPDATE app_password_resets SET used=1 WHERE user_id=?')->execute([(int)$reset['user_id']]);
        $pdo->commit();
        unset($_SESSION['user'], $_SESSION['must_change_password']);
        header('Location: login.php?senha=ok');
        exit;
    }
}
account_page_start('Nova senha');
if (!$reset): ?>
<h1>Link inválido ou vencido</h1><p class="intro">Este link já foi usado ou passou de 1 hora. Peça um novo link.</p><div class="links"><a href="esqueci-senha.php">Pedir novo link</a><a href="login.php">Voltar ao login</a></div>
<?php else: ?>
<p class="eyebrow">NOVA SENHA</p><h1>Olá, <?= h(explode(' ', (string)$reset['name'])[0]) ?></h1><p class="intro">Escolha sua nova senha<?= needs_own_password($reset) ?' (mínimo de 8 caracteres, diferente da senha padrão)' : '' ?>.</p>
<?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
<form method="post"><input type="hidden" name="token" value="<?= h($token) ?>"><div class="field"><label for="password">Nova senha</label><input id="password" name="password" type="password" required autocomplete="new-password" autofocus></div><div class="field"><label for="confirm">Repita a nova senha</label><input id="confirm" name="confirm" type="password" required autocomplete="new-password"></div><button class="submit">Salvar nova senha</button></form>
<?php endif;
account_page_end();
