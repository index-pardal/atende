<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/tickets.php';
$user = require_login();
$id = (string)($_GET['id'] ?? '');
if (!preg_match('/^[a-f0-9]{48}$/',$id)) { http_response_code(404); exit('Anexo não encontrado.'); }
$pdo = db();
$stmt = $pdo->prepare('SELECT a.ticket_code,a.owner_user_id,a.file_name,a.mime_type,a.disk_name FROM app_attachments a WHERE a.attachment_id=? LIMIT 1');
$stmt->execute([$id]);
$attachment = $stmt->fetch();
if (!$attachment) { http_response_code(404); exit('Anexo não encontrado.'); }
if (!actor_is_tech($user) && (int)$attachment['owner_user_id'] !== (int)$user['id']) { http_response_code(403); exit('Acesso não permitido.'); }
$path = attachment_path((string)$attachment['disk_name']);
if ($path === null) { http_response_code(404); exit('Anexo não encontrado.'); }
if (!is_file($path)) { http_response_code(404); exit('O arquivo não está disponível na hospedagem.'); }
$inline = str_starts_with((string)$attachment['mime_type'],'image/');
header('Content-Type: ' . $attachment['mime_type']);
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename*=UTF-8\'\'' . rawurlencode((string)$attachment['file_name']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
