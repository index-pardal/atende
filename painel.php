<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require_login();
header('Location: app.php');
exit;
