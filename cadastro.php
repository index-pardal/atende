<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/mail.php';
require_once __DIR__ . '/wa.php';
start_app_session();
if (!empty($_SESSION['user'])) { header('Location: app.php'); exit; }
$pdo = db();
$error = '';
$done = ''; // 'admin' = aguarda aprovação; 'verify' = aguarda confirmação do e-mail
$form = ['name' => '', 'email' => '', 'team' => '', 'whatsapp' => '', 'chapa' => ''];
$autoDomains = auto_approve_domains();

function unique_username(PDO $pdo, string $email): string
{
    $base = preg_replace('/[^a-z0-9._-]/', '', strtolower(explode('@', $email)[0])) ?: 'usuario';
    $base = substr(str_pad($base, 3, '0'), 0, 50);
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM app_users WHERE username=?');
    $candidate = $base;
    for ($i = 2; $i < 1000; $i++) {
        $stmt->execute([$candidate]);
        if ((int)$stmt->fetchColumn() === 0) return $candidate;
        $candidate = $base . $i;
    }
    return $base . bin2hex(random_bytes(3));
}

/** Envia o link de confirmação. A conta só é ativada quando a pessoa abre o link e digita a senha que escolheu. */
function send_signup_verification(PDO $pdo, int $userId, string $name, string $email, string $base): bool
{
    $token = bin2hex(random_bytes(32));
    $pdo->prepare('UPDATE app_email_verifications SET used=1 WHERE user_id=? AND used=0')->execute([$userId]);
    $pdo->prepare('INSERT INTO app_email_verifications (user_id,token_hash,expires_at) VALUES (?,?,?)')->execute([$userId, hash('sha256', $token), time() + 86400]);
    $first = explode(' ', $name)[0];
    return send_mail($email, 'Confirme seu cadastro no Atende', "Olá, {$first}!\n\nPara ativar sua conta na Central de TI, abra o link abaixo e digite a senha que você escolheu no cadastro (o link vale por 24 horas):\n\n{$base}/confirmar-email.php?token={$token}\n\nSe não foi você que se cadastrou, ignore este e-mail. Nenhuma conta será ativada.");
}

if (signup_enabled() && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $form['name'] = trim((string)($_POST['name'] ?? ''));
    $form['email'] = strtolower(trim((string)($_POST['email'] ?? '')));
    $form['team'] = trim((string)($_POST['team'] ?? ''));
    $form['whatsapp'] = trim((string)($_POST['whatsapp'] ?? ''));
    $form['chapa'] = normalize_chapa((string)($_POST['chapa'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm'] ?? '');
    $bucket = 'signup-ip:' . client_ip();
    $siteBase = site_url();
    $auto = $siteBase !== null && email_auto_approved($form['email']);
    if (($_POST['website'] ?? '') !== '') {
        $done = 'admin'; // robô preencheu o campo escondido: finge sucesso
    } elseif ($wait = rate_limited($bucket)) {
        $error = 'Muitos cadastros a partir desta rede. Tente de novo em ' . wait_text($wait) . '.';
    } elseif ($form['name'] === '' || mb_strlen($form['name']) > 120) {
        $error = 'Informe seu nome completo.';
    } elseif (!valid_email($form['email'])) {
        $error = 'Informe um e-mail válido.';
    } elseif (mb_strlen($form['team']) > 120) {
        $error = 'O nome da área está muito longo.';
    } elseif ($password === '') {
        $error = 'Escolha uma senha.';
    } elseif ($password !== $confirm) {
        $error = 'As duas senhas não são iguais.';
    } else {
        $stmt = $pdo->prepare('SELECT id,pending_approval FROM app_users WHERE email=? LIMIT 1');
        $stmt->execute([$form['email']]);
        $existing = $stmt->fetch() ?: null;
        $resend = $existing && (int)$existing['pending_approval'] === 1 && $auto;
        [$whatsapp, $waError] = read_whatsapp_field($pdo, $resend ? (int)$existing['id'] : null, false);
        [$chapa, $chapaError] = read_chapa_field($pdo, $resend ? (int)$existing['id'] : null);
        $mailBucket = 'signup-verify:' . $form['email'];
        if ($existing && !$resend) {
            $error = (int)$existing['pending_approval'] === 1
                ? 'Já existe um cadastro com este e-mail aguardando aprovação.'
                : 'Este e-mail já tem uma conta. Entre pelo login ou use “Esqueci minha senha”.';
        } elseif ($waError) {
            $error = $waError;
        } elseif ($chapaError) {
            $error = $chapaError;
        } elseif ($auto && ($wait = rate_limited($mailBucket))) {
            $error = 'Já enviamos vários e-mails de confirmação para este endereço. Aguarde ' . wait_text($wait) . ' e confira também a caixa de spam.';
        } else {
            rate_hit($bucket, 5, 3600, 3600);
            if ($auto) rate_hit($mailBucket, 3, 3600, 3600);
            try {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                if ($resend) {
                    // Novo envio do mesmo cadastro ainda não confirmado: vale a senha e os dados mais recentes.
                    $userId = (int)$existing['id'];
                    $pdo->prepare('UPDATE app_users SET name=?,team=?,whatsapp=?,chapa=?,password_hash=? WHERE id=? AND pending_approval=1')
                        ->execute([$form['name'], $form['team'], $whatsapp, $chapa, $hash, $userId]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO app_users (name,username,email,whatsapp,chapa,role,team,password_hash,active,pending_approval,own_password,must_change_password,can_technician,can_admin) VALUES (?,?,?,?,?,'Colaborador',?,?,0,1,1,0,0,0)");
                    $stmt->execute([$form['name'], unique_username($pdo, $form['email']), $form['email'], $whatsapp, $chapa, $form['team'], $hash]);
                    $userId = (int)$pdo->lastInsertId();
                }
                if ($auto && send_signup_verification($pdo, $userId, $form['name'], $form['email'], $siteBase)) {
                    $done = 'verify';
                } else {
                    $done = 'admin';
                    $body = "Novo cadastro aguardando aprovação no Atende:\n\nNome: {$form['name']}\nE-mail: {$form['email']}\nÁrea: " . ($form['team'] ?: '—') . "\nChapa: " . ($chapa ?: '—') . "\nWhatsApp: " . ($whatsapp ? format_phone($whatsapp) : '—') . "\n\nPara aprovar ou recusar, acesse:\n" . link_to('usuarios.php#pendentes');
                    foreach (admin_emails() as $adminEmail) send_mail($adminEmail, 'Novo cadastro aguardando aprovação — ' . $form['name'], $body);
                }
            } catch (PDOException $e) {
                $error = $e->getCode() === '23000' ? 'Este e-mail ou esta chapa já está cadastrado.' : 'Não foi possível concluir o cadastro. Tente novamente.';
            }
        }
    }
}
$domainList = implode(' ou ', array_map(static fn($d) => '@' . $d, $autoDomains));
account_page_start('Criar conta');
if (!signup_enabled()): ?>
<h1>Cadastro fechado</h1><p class="intro">O cadastro pelo site está desativado. Peça ao administrador de TI para criar sua conta.</p><div class="links"><a href="login.php">Voltar ao login</a></div>
<?php elseif ($done === 'verify'): ?>
<p class="eyebrow">CONFIRME SEU E-MAIL</p><h1>Falta só um passo</h1><p class="notice">Enviamos um link para <strong><?= h($form['email']) ?></strong>. Abra o link e digite a senha que você escolheu para ativar sua conta. Ele vale por 24 horas. Confira também a caixa de spam.</p><div class="links"><a href="login.php">Voltar ao login</a></div>
<?php elseif ($done === 'admin'): ?>
<p class="eyebrow">CADASTRO ENVIADO</p><h1>Quase lá!</h1><p class="notice">Recebemos seu cadastro. Assim que o administrador aprovar, você receberá um e-mail e poderá entrar usando <strong>seu e-mail</strong> e a senha que escolheu.</p><div class="links"><a href="login.php">Voltar ao login</a></div>
<?php else: ?>
<p class="eyebrow">NOVA CONTA</p><h1>Criar minha conta</h1><p class="intro">Preencha seus dados. Seu e-mail será o seu login.<?php if ($autoDomains && site_url() !== null): ?> E-mails <strong><?= h($domainList) ?></strong> são liberados na hora, depois de confirmar o e-mail. Os demais aguardam a aprovação do administrador.<?php else: ?> O acesso é liberado depois da aprovação do administrador.<?php endif; ?></p>
<?php if ($error): ?><p class="error"><?= h($error) ?></p><?php endif; ?>
<form method="post"><div class="hp" aria-hidden="true"><label>Site <input name="website" tabindex="-1" autocomplete="off"></label></div>
<div class="field"><label for="name">Nome completo</label><input id="name" name="name" required maxlength="120" autocomplete="name" value="<?= h($form['name']) ?>"></div>
<div class="field"><label for="email">E-mail</label><input id="email" name="email" type="email" required maxlength="190" autocomplete="email" value="<?= h($form['email']) ?>"></div>
<div class="field"><label for="team">Área ou setor</label><input id="team" name="team" maxlength="120" placeholder="Ex.: Financeiro" value="<?= h($form['team']) ?>"></div>
<div class="field"><label for="chapa">Chapa <span class="opt">(opcional)</span></label><input id="chapa" name="chapa" maxlength="20" autocomplete="off" placeholder="Ex.: 123456A" value="<?= h($form['chapa']) ?>"><small>Também serve para entrar no site. É obrigatória para usar o almoxarifado.</small></div>
<div class="wa-tip"><strong>💬 Abra chamados pelo WhatsApp</strong>Cadastre seu celular para abrir e acompanhar seus chamados mandando mensagem para o WhatsApp da TI, sem precisar entrar no site.</div>
<div class="field"><label for="whatsapp">WhatsApp com DDD <span class="opt">(opcional)</span></label><input id="whatsapp" name="whatsapp" type="tel" inputmode="tel" maxlength="25" autocomplete="tel" placeholder="(11) 98888-7777" value="<?= h($form['whatsapp']) ?>"></div>
<div class="field"><label for="password">Senha</label><input id="password" name="password" type="password" required autocomplete="new-password"></div>
<div class="field"><label for="confirm">Repita a senha</label><input id="confirm" name="confirm" type="password" required autocomplete="new-password"></div>
<button class="submit">Enviar cadastro</button></form>
<style>.wa-tip{background:#ecf8f2;border:1px solid #cae9d9;color:#256446;border-radius:9px;padding:12px 14px;margin:22px 0 -6px;font-size:14px;line-height:1.45}.wa-tip strong{display:block;margin-bottom:3px;color:#17352c}.opt{font-weight:400;color:#71847e}</style>
<div class="links"><a href="login.php">Já tenho conta</a></div>
<?php endif;
account_page_end();
