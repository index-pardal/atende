<?php
declare(strict_types=1);

const APP_SCHEMA_VERSION = 9;
const DEFAULT_AUTO_APPROVE_DOMAINS = '';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $file = __DIR__ . '/config.php';
    if (!is_file($file)) {
        http_response_code(503);
        exit('Falta configurar o banco. Copie config.example.php para config.php e preencha os dados do cPanel.');
    }
    $config = require $file;
    try {
        $pdo = new PDO(
            'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4',
            $config['db_user'],
            $config['db_pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
        );
    } catch (Throwable $e) {
        http_response_code(503);
        exit('Não foi possível conectar ao banco. Confira o arquivo config.php e as permissões do usuário MySQL.');
    }
    ensure_schema($pdo);
    return $pdo;
}

function app_config(): array
{
    static $config = null;
    if ($config === null) $config = is_file(__DIR__ . '/config.php') ? (require __DIR__ . '/config.php') : [];
    return $config;
}

function ensure_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
        setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
        setting_value TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $version = (int)($pdo->query("SELECT setting_value FROM app_settings WHERE setting_key='schema_version'")->fetchColumn() ?: 0);
    if ($version >= APP_SCHEMA_VERSION) return;

    $table = $pdo->query("SHOW TABLES LIKE 'app_users'")->fetchColumn();
    if (!$table) return; // setup.php ainda não criou as contas
    $columns = array_column($pdo->query('SHOW COLUMNS FROM app_users')->fetchAll(), 'Field');
    if (!in_array('can_technician', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD can_technician TINYINT(1) NOT NULL DEFAULT 0');
    if (!in_array('can_admin', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD can_admin TINYINT(1) NOT NULL DEFAULT 0');
    if (!in_array('email', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD email VARCHAR(190) NULL UNIQUE AFTER username');
    if (!in_array('own_password', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD own_password TINYINT(1) NOT NULL DEFAULT 0');
    if (!in_array('pending_approval', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD pending_approval TINYINT(1) NOT NULL DEFAULT 0');
    if (!in_array('whatsapp', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD whatsapp VARCHAR(20) NULL');
    if (!in_array('whatsapp_notify', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD whatsapp_notify TINYINT(1) NOT NULL DEFAULT 1');
    if (!in_array('ad_login', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD ad_login VARCHAR(40) NULL UNIQUE'); // usuário de rede (derrubar sessão)
    if (!in_array('last_login_at', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD last_login_at INT UNSIGNED NULL'); // painel de contas
    if (!in_array('chapa', $columns, true)) $pdo->exec('ALTER TABLE app_users ADD chapa VARCHAR(20) NULL UNIQUE'); // matrícula: opcional no TI, obrigatória no almoxarifado
    $pdo->exec("UPDATE app_users SET can_technician=1 WHERE role='Técnico de TI' AND can_technician=0");
    $pdo->exec("UPDATE app_users SET can_admin=1 WHERE role='Administrador' AND can_admin=0");
    $pdo->exec("UPDATE app_users SET email=LOWER(email) WHERE email IS NOT NULL");
    $pdo->exec("UPDATE app_users SET email=NULL WHERE email=''");

    $pdo->exec("CREATE TABLE IF NOT EXISTS app_rate_limits (
        bucket VARCHAR(190) NOT NULL PRIMARY KEY,
        hits INT UNSIGNED NOT NULL DEFAULT 0,
        window_start INT UNSIGNED NOT NULL,
        locked_until INT UNSIGNED NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_password_resets (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at INT UNSIGNED NOT NULL,
        used TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_wa_messages (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        wa_message_id VARCHAR(190) NULL UNIQUE,
        direction ENUM('in','out') NOT NULL,
        phone VARCHAR(20) NOT NULL,
        ticket_code VARCHAR(40) NULL,
        body TEXT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(phone), INDEX(ticket_code)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_wa_contacts (
        phone VARCHAR(20) NOT NULL PRIMARY KEY,
        last_inbound_at INT UNSIGNED NOT NULL DEFAULT 0,
        state VARCHAR(20) NULL,
        state_ticket VARCHAR(40) NULL,
        state_at INT UNSIGNED NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_email_verifications (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        user_id BIGINT UNSIGNED NOT NULL,
        token_hash CHAR(64) NOT NULL UNIQUE,
        expires_at INT UNSIGNED NOT NULL,
        used TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX(user_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    if (!$pdo->query("SHOW COLUMNS FROM app_wa_contacts LIKE 'state_data'")->fetch()) $pdo->exec('ALTER TABLE app_wa_contacts ADD state_data TEXT NULL');
    // Chamados, anexos e estado do painel
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_tickets (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, ticket_code VARCHAR(40) NOT NULL UNIQUE, owner_user_id BIGINT UNSIGNED NOT NULL, payload LONGTEXT NOT NULL, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, INDEX(owner_user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_state (state_key VARCHAR(80) NOT NULL PRIMARY KEY, state_value LONGTEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_attachments (attachment_id CHAR(48) NOT NULL PRIMARY KEY, ticket_code VARCHAR(40) NOT NULL, owner_user_id BIGINT UNSIGNED NOT NULL, uploaded_by BIGINT UNSIGNED NOT NULL, file_name VARCHAR(190) NOT NULL, mime_type VARCHAR(100) NOT NULL, file_size INT UNSIGNED NOT NULL, disk_name VARCHAR(80) NOT NULL, uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX(ticket_code), INDEX(owner_user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Diagnóstico do webhook do WhatsApp (aparece em Usuários e equipes → WhatsApp)
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_wa_hooks (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        at INT UNSIGNED NOT NULL,
        ms INT UNSIGNED NULL,
        phone VARCHAR(20) NOT NULL DEFAULT '',
        wa_id VARCHAR(120) NOT NULL DEFAULT '',
        info VARCHAR(255) NOT NULL DEFAULT '',
        result VARCHAR(255) NOT NULL DEFAULT 'processando'
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Derrubar sessão (RDS): fila do agente e consultas de quem está logado
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_rds_jobs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ticket_code VARCHAR(40) NOT NULL,
        ad_user VARCHAR(40) NOT NULL,
        requested_by BIGINT UNSIGNED NOT NULL,
        reply_phone VARCHAR(20) NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'fila',
        result VARCHAR(500) NOT NULL DEFAULT '',
        created_at INT UNSIGNED NOT NULL,
        picked_at INT UNSIGNED NULL,
        done_at INT UNSIGNED NULL,
        INDEX(status), INDEX(ad_user, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Lote (várias pessoas num pedido só): batch = chamado do lote; suggest = login parecido achado logado; summarized = já entrou no resumo
    $cols = $pdo->query('SHOW COLUMNS FROM app_rds_jobs')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('batch', $cols, true)) $pdo->exec("ALTER TABLE app_rds_jobs ADD batch VARCHAR(40) NULL, ADD suggest VARCHAR(255) NOT NULL DEFAULT '', ADD summarized TINYINT NOT NULL DEFAULT 0, ADD INDEX(batch)");
    // Consultas "quem está logado" (só leitura: o agente lista as sessões, ninguém é derrubado)
    $pdo->exec("CREATE TABLE IF NOT EXISTS app_rds_queries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        term VARCHAR(60) NOT NULL DEFAULT '',
        requested_by BIGINT UNSIGNED NOT NULL,
        reply_phone VARCHAR(20) NULL,
        status VARCHAR(10) NOT NULL DEFAULT 'fila',
        created_at INT UNSIGNED NOT NULL,
        picked_at INT UNSIGNED NULL,
        done_at INT UNSIGNED NULL,
        INDEX(status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $stmt = $pdo->prepare("INSERT INTO app_settings (setting_key,setting_value) VALUES ('schema_version',?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    $stmt->execute([(string)APP_SCHEMA_VERSION]);
}

// ---------- Configurações gravadas no banco ----------

function setting_get(string $key, ?string $default = null): ?string
{
    $stmt = db()->prepare('SELECT setting_value FROM app_settings WHERE setting_key=?');
    $stmt->execute([$key]);
    $value = $stmt->fetchColumn();
    return $value === false ? $default : (string)$value;
}

function setting_set(string $key, string $value): void
{
    $stmt = db()->prepare('INSERT INTO app_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
    $stmt->execute([$key, $value]);
}

function signup_enabled(): bool
{
    return setting_get('signup_enabled', '1') === '1';
}

/** Domínios de e-mail cujo cadastro é liberado sem aprovação, depois que a pessoa confirma o e-mail. */
function auto_approve_domains(): array
{
    $raw = strtolower((string)setting_get('signup_auto_domains', DEFAULT_AUTO_APPROVE_DOMAINS));
    $domains = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return array_values(array_unique(array_filter(array_map(static fn($d) => ltrim($d, '@'), $domains), static fn($d) => (bool)preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)+$/', $d))));
}

function email_auto_approved(string $email): bool
{
    $domain = strtolower((string)substr(strrchr($email, '@') ?: '', 1));
    return $domain !== '' && in_array($domain, auto_approve_domains(), true);
}

/** Endereço do site usado nos links enviados por e-mail. Só é confiável depois que um administrador o grava. */
function site_url(): ?string
{
    $url = setting_get('site_url');
    return $url ? rtrim($url, '/') : null;
}

function current_request_base_url(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $host = preg_replace('/[^a-zA-Z0-9.:-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $dir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return ($https ? 'https' : 'http') . '://' . $host . $dir;
}

/** Chamado em páginas de administrador: grava o endereço do site na primeira vez. */
function remember_site_url(): void
{
    if (!site_url()) setting_set('site_url', current_request_base_url());
}

// ---------- Limite de tentativas ----------

function client_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

function rate_limited(string $bucket): int
{
    $stmt = db()->prepare('SELECT locked_until FROM app_rate_limits WHERE bucket=?');
    $stmt->execute([substr($bucket, 0, 190)]);
    $until = (int)($stmt->fetchColumn() ?: 0);
    return $until > time() ? $until - time() : 0;
}

function rate_hit(string $bucket, int $max, int $windowSeconds, int $lockSeconds): void
{
    $pdo = db();
    $bucket = substr($bucket, 0, 190);
    $now = time();
    if (random_int(1, 50) === 1) {
        $pdo->prepare('DELETE FROM app_rate_limits WHERE window_start<? AND locked_until<?')->execute([$now - 86400, $now]);
    }
    $stmt = $pdo->prepare('SELECT hits,window_start FROM app_rate_limits WHERE bucket=?');
    $stmt->execute([$bucket]);
    $row = $stmt->fetch();
    if (!$row || (int)$row['window_start'] < $now - $windowSeconds) {
        $pdo->prepare('REPLACE INTO app_rate_limits (bucket,hits,window_start,locked_until) VALUES (?,1,?,0)')->execute([$bucket, $now]);
        $hits = 1;
    } else {
        $hits = (int)$row['hits'] + 1;
        $pdo->prepare('UPDATE app_rate_limits SET hits=? WHERE bucket=?')->execute([$hits, $bucket]);
    }
    if ($hits >= $max) {
        $pdo->prepare('UPDATE app_rate_limits SET locked_until=?, hits=0, window_start=? WHERE bucket=?')->execute([$now + $lockSeconds, $now, $bucket]);
    }
}

function rate_clear(string $bucket): void
{
    db()->prepare('DELETE FROM app_rate_limits WHERE bucket=?')->execute([substr($bucket, 0, 190)]);
}

function wait_text(int $seconds): string
{
    $minutes = max(1, (int)ceil($seconds / 60));
    return $minutes . ' minuto' . ($minutes === 1 ? '' : 's');
}

// ---------- Sessão e permissões ----------

function is_admin_user(array $user): bool
{
    return ($user['role'] ?? '') === 'Administrador' || !empty($user['can_admin']);
}

/** Técnicos e administradores não podem usar a senha padrão compartilhada: têm acesso a todos os chamados. */
function needs_own_password(array $user): bool
{
    return is_admin_user($user) || ($user['role'] ?? '') === 'Técnico de TI' || !empty($user['can_technician']);
}

function shared_password_hash(): ?string
{
    return setting_get('shared_password_hash');
}

function valid_email(string $email): bool
{
    return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

/** Chapa (matrícula) em maiúsculas e sem espaços. Ex.: " 100301u " → "123456A". */
function normalize_chapa(string $chapa): string
{
    return strtoupper((string)preg_replace('/\s+/', '', $chapa));
}

/** Formatos usados pelo almoxarifado: letras, números, hífen e sublinhado (ex.: 123456A, TER_12, PEDREIRO-F). */
function valid_chapa(string $chapa): bool
{
    return (bool)preg_match('/^[A-Z0-9][A-Z0-9_-]{2,19}$/', $chapa);
}

/** Lê o campo opcional "chapa" do formulário. Devolve [chapa ou null, erro ou null]. */
function read_chapa_field(PDO $pdo, ?int $exceptUserId): array
{
    $chapa = normalize_chapa((string)($_POST['chapa'] ?? ''));
    if ($chapa === '') return [null, null];
    if (!valid_chapa($chapa)) return [null, 'Chapa inválida. Use letras e números (ex.: 123456A).'];
    $stmt = $pdo->prepare('SELECT id FROM app_users WHERE chapa=? AND id<>? LIMIT 1');
    $stmt->execute([$chapa, (int)$exceptUserId]);
    if ($stmt->fetchColumn()) return [null, 'Esta chapa já está cadastrada em outra conta.'];
    return [$chapa, null];
}

function start_app_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    // Sessões guardadas na pasta do site, valendo 8 horas sem uso (o padrão da hospedagem derruba em ~24 min).
    $dir = __DIR__ . '/private_sessions';
    if (!is_dir($dir) && @mkdir($dir, 0700, true)) {
        @file_put_contents($dir . '/.htaccess', "Require all denied\n");
        @file_put_contents($dir . '/index.html', '');
    }
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
    }
    ini_set('session.gc_maxlifetime', '28800');
    session_set_cookie_params(['lifetime' => 28800, 'httponly' => true, 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', 'samesite' => 'Lax']);
    session_start();
}

function require_login(): array
{
    start_app_session();
    if (empty($_SESSION['user'])) {
        header('Location: login.php');
        exit;
    }
    $user = $_SESSION['user'];
    $stmt = db()->prepare('SELECT id,name,username,email,role,team,active,can_technician,can_admin FROM app_users WHERE id=? LIMIT 1');
    $stmt->execute([(int)($user['id'] ?? 0)]);
    $fresh = $stmt->fetch();
    if (!$fresh || (int)$fresh['active'] !== 1) {
        unset($_SESSION['user']);
        header('Location: login.php');
        exit;
    }
    unset($fresh['active']);
    $_SESSION['user'] = $fresh;
    if (!empty($_SESSION['must_change_password']) && !in_array(basename((string)($_SERVER['SCRIPT_NAME'] ?? '')), ['trocar-senha.php', 'logout.php'], true)) {
        header('Location: trocar-senha.php');
        exit;
    }
    return $fresh;
}

function require_admin(): array
{
    $user = require_login();
    if (!is_admin_user($user)) {
        http_response_code(403);
        exit('Acesso permitido apenas para administradores.');
    }
    return $user;
}

function csrf_token(): string
{
    start_app_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function valid_csrf(): bool
{
    start_app_session();
    return isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']);
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

/** Regras de senha: técnicos e administradores precisam de senha própria com 8+ caracteres; os demais, qualquer senha não vazia. */
function password_problem(string $password, bool $ownRequired): ?string
{
    if ($password === '') return 'Digite uma senha.';
    if ($ownRequired) {
        if (mb_strlen($password) < 8) return 'Técnicos e administradores precisam de uma senha com pelo menos 8 caracteres.';
        $shared = shared_password_hash();
        if ($shared && password_verify($password, $shared)) return 'Técnicos e administradores não podem usar a senha padrão compartilhada. Escolha uma senha própria.';
    }
    return null;
}

/** Visual simples usado pelas páginas de conta (login, cadastro, senha). */
function account_page_start(string $title): void
{
    echo '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="default"><meta name="apple-mobile-web-app-title" content="Atende"><meta name="theme-color" content="#ffffff"><link rel="manifest" href="manifest.json"><link rel="apple-touch-icon" href="icones/apple-touch-icon.png"><link rel="icon" type="image/png" sizes="32x32" href="icones/favicon-32.png"><meta name="robots" content="noindex"><meta name="referrer" content="no-referrer"><title>' . h($title) . ' — Atende</title><link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@500;600;700;800&display=swap" rel="stylesheet"><style>*{box-sizing:border-box}body{font-family:\'DM Sans\',Arial,sans-serif;background:#f4f7f6;color:#0b1213;margin:0;min-height:100vh;display:grid;place-items:center;padding:24px}.login{width:min(460px,100%);background:#fff;border:1px solid #e5ece9;border-radius:20px;padding:40px;box-shadow:0 16px 50px #0b121312}.brand{font:800 28px Manrope,sans-serif;letter-spacing:-1.5px}.dot{color:#f2b700}.sub{color:#5b6670;margin:4px 0 30px;font-size:14px}.eyebrow{font-size:12px;letter-spacing:1.5px;color:#5b6670;font-weight:700;margin:0 0 8px}.login h1{font:700 25px Manrope,sans-serif;margin:0 0 8px}.intro{color:#5b6670;margin:0 0 24px;line-height:1.5}.field{margin:18px 0}.field label{display:block;font-size:13px;font-weight:700;margin-bottom:7px}.field input{width:100%;height:48px;border:1px solid #d8e2de;border-radius:9px;padding:0 13px;font:inherit;outline:none}.field input:focus{border-color:#f2b700;box-shadow:0 0 0 3px #f2b70040}.field small{display:block;color:#5b6670;margin-top:6px;font-size:12px}.submit{width:100%;height:48px;background:#f2b700;color:#0b1213;border:0;border-radius:9px;padding:0 12px;font:700 15px \'DM Sans\',sans-serif;cursor:pointer;margin-top:8px}.submit:hover{background:#d9a200}.error{background:#fff0ef;border:1px solid #f0ceca;color:#a13d35;padding:11px 13px;border-radius:9px;font-size:14px}.notice{background:#fff9e6;border:1px solid #fbe8a6;color:#5c4a1a;padding:11px 13px;border-radius:9px;font-size:14px;line-height:1.5}.links{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;margin-top:20px;font-size:14px}.links a{color:#8a6200}.foot{color:#879790;font-size:12px;text-align:center;margin:22px 0 0}.hp{position:absolute;left:-9999px}</style></head><body><main class="login"><div class="brand">atende<span class="dot">.</span></div><p class="sub">Central de TI</p>';
}

function account_page_end(): void
{
    echo '</main></body></html>';
}
