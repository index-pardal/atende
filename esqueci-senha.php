<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/mail.php';
start_app_session();
$pdo = db();
$error = '';
$sent = false;
$email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $ipBucket = 'reset-ip:' . client_ip();
    $mailBucket = 'reset-mail:' . $email;
    if (!valid_email($email)) {
        $error = 'Digite o e-mail cadastrado na sua conta.';
    } elseif ($wait = max(rate_limited($ipBucket), rate_limited($mailBucket))) {
        $error = 'Muitos pedidos seguidos. Aguarde ' . wait_text($wait) . ' e tente de novo.';
    } else {
        rate_hit($ipBucket, 5, 900, 900);
        rate_hit($mailBucket, 3, 3600, 3600);
        $stmt = $pdo->prepare('SELECT id,name FROM app_users WHERE email=? AND active=1 AND pending_approval=0 LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();
        $base = site_url();
        if ($user && $base) {
            $token = bin2hex(random_bytes(32));
            $pdo->prepare('UPDATE app_password_resets SET used=1 WHERE user_id=? AND used=0')->execute([(int)$user['id']]);
            $pdo->prepare('INSERT INTO app_password_resets (user_id,token_hash,expires_at) VALUES (?,?,?)')->execute([(int)$user['id'], hash('sha256', $token), time() + 3600]);
            $first = explode(' ', (string)$user['name'])[0];
            send_mail($email, 'Redefinição de senha — Atende', "Olá, {$first}.\n\nRecebemos um pedido para redefinir a senha da sua conta no Atende.\nPara escolher uma nova senha, abra o link abaixo (vale por 1 hora):\n\n{$base}/redefinir-senha.php?token={$token}\n\nSe não foi você que pediu, ignore este e-mail. Sua senha atual continua valendo.");
        }
        $sent = true;
    }
}
account_page_start('Esqueci minha senha');
if ($sent): ?>
<p class="eyebrow">VERIFIQUE SEU E-MAIL</p><h1>Pedido recebido</h1><p class="notice">Se <strong><?= h($email) ?></strong> estiver cadastrado, enviamos um link para criar uma nova senha. Ele vale por 1 hora. Confira também a caixa de spam.</p><p class="intro">Não chegou? Sua conta pode não ter e-mail cadastrado. Nesse caso, peça ao administrador de TI para redefinir sua senha.</p><div class="links"><a href="login.php">Voltar ao login</a></div>
<?php else: ?>
<p class="eyebrow">RECUPERAR ACESSO</p><h1>Esqueci minha senha</h1><p class="intro">Digite o e-mail da sua conta. Vamos enviar um link para você criar uma nova senha.</p>
<?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
<form method="post"><div class="field"><label for="email">E-mail</label><input id="email" name="email" type="email" required autocomplete="email" autofocus value="<?= h($email) ?>"><small>Se você entra só com nome de usuário (sem e-mail), peça a redefinição ao administrador de TI.</small></div><button class="submit">Enviar link</button></form>
<div class="links"><a href="login.php">Voltar ao login</a></div>
<?php endif;
account_page_end();
