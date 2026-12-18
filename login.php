<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
start_app_session();
if (!empty($_SESSION['user'])) { header('Location: app.php'); exit; }
$error = '';
$login = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $login = strtolower(trim((string)($_POST['username'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $isEmail = str_contains($login, '@');
    $digits = preg_replace('/\D+/', '', $login);
    // Celular cadastrado (campo whatsapp): aceita com ou sem DDI 55, com máscara ou não.
    $isPhone = !$isEmail && (bool)preg_match('/^\+?[\d\s().-]{10,20}$/', $login) && strlen($digits) >= 10 && strlen($digits) <= 13;
    $validFormat = $isEmail ? valid_email($login) : ($isPhone || (bool)preg_match('/^[a-z0-9._-]{3,60}$/', $login));
    $userBucket = 'login-user:' . $login;
    $ipBucket = 'login-ip:' . client_ip();
    $wait = max(rate_limited($userBucket), rate_limited($ipBucket));
    if ($wait > 0) {
        $error = 'Muitas tentativas sem sucesso. Aguarde ' . wait_text($wait) . ' e tente de novo, ou use “Esqueci minha senha”.';
    } elseif ($validFormat && $password !== '') {
        $cols = 'id,name,username,email,role,team,password_hash,active,pending_approval,must_change_password,can_technician,can_admin';
        $candidates = [];
        $byUsername = $byChapa = null;
        if (!$isEmail) {
            // nome de usuário (ex.: thiago)
            $stmt = db()->prepare("SELECT $cols FROM app_users WHERE username=? LIMIT 1");
            $stmt->execute([$login]);
            if ($row = $stmt->fetch()) $candidates[] = $byUsername = $row;
            // chapa (ex.: 123456A)
            $chapa = normalize_chapa($login);
            if (valid_chapa($chapa)) {
                $stmt = db()->prepare("SELECT $cols FROM app_users WHERE chapa=? LIMIT 1");
                $stmt->execute([$chapa]);
                if ($row = $stmt->fetch()) $candidates[] = $byChapa = $row;
            }
        } else {
            $stmt = db()->prepare("SELECT $cols FROM app_users WHERE email=? LIMIT 1");
            $stmt->execute([$login]);
            if ($row = $stmt->fetch()) $candidates[] = $row;
        }
        if ($isPhone) {
            // celular cadastrado: compara só os dígitos, com e sem o 55
            $variants = [$digits];
            if (strlen($digits) >= 12 && str_starts_with($digits, '55')) $variants[] = substr($digits, 2);
            if (strlen($digits) <= 11) $variants[] = '55' . $digits;
            $strip = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(whatsapp,' ',''),'-',''),'(',''),')',''),'+',''),'.',''),'/','')";
            $in = implode(',', array_fill(0, count($variants), '?'));
            $stmt = db()->prepare("SELECT $cols FROM app_users WHERE whatsapp IS NOT NULL AND $strip IN ($in)");
            $stmt->execute($variants);
            foreach ($stmt->fetchAll() as $row) $candidates[] = $row;
        }
        // Quem tiver a senha digitada entra (vários usuários podem ter o mesmo celular).
        $user = null;
        if ($byUsername && $byChapa && (int)$byUsername['id'] !== (int)$byChapa['id']
            && password_verify($password, (string)$byUsername['password_hash']) && password_verify($password, (string)$byChapa['password_hash'])) {
            // O texto é o usuário de uma pessoa e a chapa de outra, e a senha serve para as duas: não escolhe ninguém.
            $candidates = [];
            $error = 'Não foi possível saber qual conta usar. Entre com o seu e-mail.';
        }
        foreach ($candidates as $candidate) {
            if (password_verify($password, (string)$candidate['password_hash'])) { $user = $candidate; break; }
        }
        if ($user) {
            if ((int)$user['pending_approval'] === 1) {
                $error = email_auto_approved((string)$user['email']) && site_url() !== null
                    ? 'Falta confirmar seu e-mail. Abra o link que enviamos para ' . $user['email'] . ' (confira o spam). Não chegou? Faça o cadastro de novo para receber outro link.'
                    : 'Seu cadastro ainda aguarda a aprovação do administrador. Você receberá um e-mail quando ele for aprovado.';
            } elseif ((int)$user['active'] === 1) {
                rate_clear($userBucket);
                session_regenerate_id(true);
                try { db()->prepare('UPDATE app_users SET last_login_at=? WHERE id=?')->execute([time(), (int)$user['id']]); } catch (Throwable $e) {}
                $shared = shared_password_hash();
                $mustChange = needs_own_password($user) &&((int)$user['must_change_password'] === 1 || ($shared && password_verify($password, $shared)));
                unset($user['password_hash'], $user['active'], $user['pending_approval'], $user['must_change_password']);
                $_SESSION['user'] = $user;
                if ($mustChange) {
                    $_SESSION['must_change_password'] = true;
                    header('Location: trocar-senha.php');
                    exit;
                }
                header('Location: app.php');
                exit;
            }
        }
    }
    if ($error === '') {
        rate_hit($userBucket, 5, 900, 900);
        rate_hit($ipBucket, 20, 900, 900);
        $error = 'Usuário ou senha inválidos.';
    }
}
account_page_start('Entrar');
?><p class="eyebrow">ACESSO À CONTA</p><h1>Boas-vindas</h1><p class="intro">Entre com seu e-mail, nome de usuário, chapa ou celular cadastrado e sua senha.</p>
<?php if (($_GET['setup'] ?? '') === 'ok'): ?><p class="notice">Administrador criado. Entre com o nome de usuário e a senha cadastrados.</p><?php endif; ?>
<?php if (($_GET['senha'] ?? '') === 'ok'): ?><p class="notice">Senha redefinida. Entre com a nova senha.</p><?php endif; ?>
<?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
<form method="post" autocomplete="on"><div class="field"><label for="username">E-mail, usuário, chapa ou celular</label><input id="username" name="username" autocomplete="username" required autofocus value="<?= h($login) ?>"></div><div class="field"><label for="password">Senha</label><input id="password" name="password" type="password" autocomplete="current-password" required></div><button class="submit" type="submit">Entrar</button></form>
<div class="links"><a href="esqueci-senha.php">Esqueci minha senha</a><?php if (signup_enabled()): ?><a href="cadastro.php">Criar minha conta</a><?php endif; ?></div>
<p class="foot">Novas contas passam pela aprovação do administrador. · <a href="privacidade.php">Privacidade</a></p>
<?php account_page_end();
