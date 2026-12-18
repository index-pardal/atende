<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require_login();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
$html = file_get_contents(__DIR__ . '/demo.html');
$html = str_replace('href="styles.css"', 'href="styles.css?v=20261204-paginas"', $html);
$html = str_replace('<script src="app.js"></script>', '<script>window.ATENDE_PRODUCTION=true;</script><script src="app.js?v=20261210-todos2"></script>', $html);
echo $html;
