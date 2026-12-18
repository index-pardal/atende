<?php
declare(strict_types=1);
// Ativa um cadastro de domínio liberado (ex.: @exemplo.com.br) depois que a pessoa abre o link e digita a senha que escolheu.
require __DIR__ . '/db.php';
start_app_session();
$pdo = db();
$token = (string)($_GET['token'] ?? $_POST['token'] ?? '');
$error = '';
$activated = false;
$row = null;
if (preg_match('/^[a-f0-9]{64}$/', $token)) {
    $stmt = $pdo->prepare('SELECT v.id,v.user_id,u.name,u.email,u.password_hash FROM app_email_verifications v JOIN app_users u ON u.id=v.user_id WHERE v.token_hash=? AND v.used=0 AND v.expires_at>? AND u.pending_approval=1 LIMIT 1');
    $stmt->execute([hash('sha256', $token), time()]);
    $row = $stmt->fetch() ?: null;
}
if ($row && !email_auto_approved((string)$row['email'])) $row = null; // o domínio deixou de ser liberado: volta para a aprovação do administrador
if ($row && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $bucket = 'verify-token:' . substr(hash('sha256', $token), 0, 32);
    $ipBucket = 'verify-ip:' . client_ip();
    if ($wait = max(rate_limited($bucket), rate_limited($ipBucket))) {
        $error = 'Muitas tentativas. Aguarde ' . wait_text($wait) . ' e tente de novo.';
    } elseif (!password_verify((string)($_POST['password'] ?? ''), (string)$row['password_hash'])) {
        rate_hit($bucket, 5, 900, 900);
        rate_hit($ipBucket, 15, 900, 900);
        $error = 'Senha incorreta. Digite a mesma senha que você escolheu no cadastro.';
    } else {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE app_users SET active=1,pending_approval=0,role='Colaborador',can_technician=0,can_admin=0 WHERE id=? AND pending_approval=1")->execute([(int)$row['user_id']]);
        $pdo->prepare('UPDATE app_email_verifications SET used=1 WHERE user_id=?')->execute([(int)$row['user_id']]);
        $pdo->commit();
        rate_clear($bucket);
        $activated = true;
    }
}
account_page_start('Confirmar cadastro');
if ($activated): ?>
<p class="eyebrow">CONTA ATIVADA</p><h1>Tudo certo, <?= h(explode(' ', (string)$row['name'])[0]) ?>!</h1><p class="notice">Sua conta está liberada. Entre com o seu e-mail (<strong><?= h($row['email']) ?></strong>) e a sua senha.</p><div class="links"><a href="login.php">Ir para o login</a></div>
<?php elseif (!$row): ?>
<h1>Link inválido ou vencido</h1><p class="intro">Este link já foi usado, passou de 24 horas ou a conta já está ativa. Tente entrar; se não conseguir, faça o cadastro de novo para receber outro link.</p><div class="links"><a href="login.php">Ir para o login</a><a href="cadastro.php">Cadastrar de novo</a></div>
<?php else: ?>
<p class="eyebrow">CONFIRMAR CADASTRO</p><h1>Olá, <?= h(explode(' ', (string)$row['name'])[0]) ?></h1><p class="intro">Para ativar a conta <strong><?= h($row['email']) ?></strong>, digite a senha que você escolheu no cadastro.</p>
<?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
<form method="post"><input type="hidden" name="token" value="<?= h($token) ?>"><div class="field"><label for="password">Senha</label><input id="password" name="password" type="password" required autocomplete="current-password" autofocus></div><button class="submit">Ativar minha conta</button></form>
<div class="links"><a href="cadastro.php">Esqueci a senha: cadastrar de novo</a></div>
<?php endif;
account_page_end();
