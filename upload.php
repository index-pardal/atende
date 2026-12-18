<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/tickets.php';
$user = require_login();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function upload_reply(array $data, int $status = 200): never { http_response_code($status); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') upload_reply(['error'=>'Método não permitido.'],405);
$csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($csrf === '' || empty($_SESSION['csrf']) || !hash_equals((string)$_SESSION['csrf'],$csrf)) upload_reply(['error'=>'Sessão expirada. Atualize a página e tente novamente.'],403);
$ticketCode = trim((string)($_POST['ticket_id'] ?? ''));
if ($ticketCode === '' || !isset($_FILES['file'])) upload_reply(['error'=>'Chamado ou arquivo ausente.'],400);
$file = $_FILES['file'];
if ((int)$file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string)$file['tmp_name'])) upload_reply(['error'=>'O envio do arquivo falhou. Tente novamente.'],400);
if ((int)$file['size'] > 2 * 1024 * 1024) upload_reply(['error'=>'Cada anexo deve ter no máximo 2 MB.'],413);

$pdo = db();
$ticket = ticket_find($pdo, $ticketCode);
if (!$ticket) upload_reply(['error'=>'Chamado não encontrado.'],404);
if (!actor_is_tech($user) && $ticket['_owner_id'] !== (int)$user['id']) upload_reply(['error'=>'Você não tem acesso a este chamado.'],403);
try {
    $saved = attachment_store($pdo, $user, $ticketCode, (string)file_get_contents((string)$file['tmp_name']), basename(str_replace('\\','/',(string)$file['name'])), 2 * 1024 * 1024);
} catch (RuntimeException $e) {
    upload_reply(['error'=>$e->getMessage()], $e->getCode() ?: 500);
}
upload_reply(['ok'=>true,'attachment'=>$saved]);
