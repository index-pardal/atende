<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
start_app_session();
$pdo = db();
$config = require __DIR__ . '/config.php';
$pdo->exec("CREATE TABLE IF NOT EXISTS app_users (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    username VARCHAR(60) NOT NULL UNIQUE,
    email VARCHAR(190) NULL UNIQUE,
    role ENUM('Colaborador','Técnico de TI','Administrador') NOT NULL DEFAULT 'Colaborador',
    team VARCHAR(120) NOT NULL DEFAULT '',
    password_hash VARCHAR(255) NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 1,
    must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (
    setting_key VARCHAR(80) NOT NULL PRIMARY KEY,
    setting_value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$columns = $pdo->query('SHOW COLUMNS FROM app_users')->fetchAll(PDO::FETCH_COLUMN, 0);
if (!in_array('username', $columns, true)) {
    $pdo->exec('ALTER TABLE app_users ADD username VARCHAR(60) NULL AFTER name');
    foreach ($pdo->query('SELECT id,name,email FROM app_users')->fetchAll() as $oldUser) {
        $base = strtolower((string)($oldUser['email'] ? explode('@', $oldUser['email'])[0] : $oldUser['name']));
        $base = preg_replace('/[^a-z0-9._-]/', '', $base) ?: 'usuario';
        $username = substr($base, 0, 45) . (int)$oldUser['id'];
        $stmt = $pdo->prepare('UPDATE app_users SET username=? WHERE id=?');
        $stmt->execute([$username, $oldUser['id']]);
    }
    $pdo->exec('ALTER TABLE app_users MODIFY username VARCHAR(60) NOT NULL');
    $pdo->exec('ALTER TABLE app_users ADD UNIQUE KEY uniq_app_users_username (username)');
}
$pdo->exec('ALTER TABLE app_users MODIFY email VARCHAR(190) NULL');
$count = (int)$pdo->query('SELECT COUNT(*) FROM app_users')->fetchColumn();
if ($count > 0) {
    // Instalação já concluída: este arquivo não é mais necessário e se apaga sozinho.
    @unlink(__FILE__);
    http_response_code(404);
    exit('Instalação já concluída. Acesse login.php.');
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $count === 0) {
    $setupKey = (string)($_POST['setup_key'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $username = strtolower(trim($_POST['username'] ?? ''));
    $password = $_POST['password'] ?? '';
    if (!isset($config['setup_key']) || strlen((string)$config['setup_key']) < 32 || str_starts_with((string)$config['setup_key'], 'TROQUE_') || !hash_equals((string)$config['setup_key'], $setupKey)) {
        $error = 'A chave não confere. Em config.php, setup_key precisa ter pelo menos 32 caracteres; copie o mesmo valor para este campo.';
    } elseif ($name === '' || !preg_match('/^[a-z0-9._-]{3,60}$/', $username) || $password === '') {
        $error = 'Informe nome, usuário (3 a 60 caracteres) e uma senha.';
    } else {
        $stmt = $pdo->prepare('INSERT INTO app_users (name,username,role,team,password_hash) VALUES (?, ?, \'Administrador\', \'TI\', ?)');
        $stmt->execute([$name, $username, password_hash($password, PASSWORD_DEFAULT)]);
        header('Location: login.php?setup=ok');
        exit;
    }
}
?><!doctype html><html lang="pt-BR"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Configurar Atende</title><style>body{font:16px Arial;background:#f4f7f6;margin:0;min-height:100vh;display:grid;place-items:center;color:#172b26}.card{background:white;padding:32px;border-radius:16px;width:min(420px,calc(100% - 40px));box-shadow:0 12px 40px #1232}label{display:block;margin:16px 0 6px}input{box-sizing:border-box;width:100%;padding:12px;border:1px solid #ccd7d3;border-radius:8px}button{margin-top:20px;background:#147d61;color:white;border:0;padding:12px 18px;border-radius:8px;font-weight:bold;width:100%}.error{color:#a22}.hint{font-size:14px;color:#52675f}</style><main class="card"><h1>Configurar acesso</h1><?php if ($count > 0): $first=$pdo->query('SELECT username FROM app_users ORDER BY id LIMIT 1')->fetchColumn(); ?><p>A conta inicial já existe. O login é o nome de usuário abaixo; agora entre para criar os demais acessos.</p><p><strong><?= htmlspecialchars((string)$first, ENT_QUOTES, 'UTF-8') ?></strong></p><a href="login.php">Ir para o login</a><?php else: ?><p>Crie a primeira conta. Ela será o administrador inicial e poderá cadastrar todas as outras pessoas.</p><?php if ($error): ?><p class="error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?><form method="post"><label for="setup_key">Chave de instalação</label><input id="setup_key" name="setup_key" required autocomplete="off"><p class="hint">Copie exatamente a chave de <code>setup_key</code> no config.php. Ela precisa ter pelo menos 32 caracteres.</p><label for="name">Seu nome</label><input id="name" name="name" required autocomplete="name"><label for="username">Nome de usuário para entrar</label><input id="username" name="username" required minlength="3" maxlength="60" pattern="[a-zA-Z0-9._-]+" autocomplete="username"><label for="password">Sua senha de administrador</label><input id="password" name="password" type="password" required autocomplete="new-password"><p class="hint">Você poderá escolher uma senha padrão para os demais usuários depois.</p><button>Criar administrador</button></form><?php endif; ?></main></html>
