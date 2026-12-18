<?php
declare(strict_types=1);
require __DIR__ . '/db.php';
require __DIR__ . '/tickets.php';
$user = require_admin();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function delete_reply(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') delete_reply(['error' => 'Método não permitido.'], 405);
$csrf = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($csrf === '' || empty($_SESSION['csrf']) || !hash_equals((string)$_SESSION['csrf'], $csrf)) delete_reply(['error' => 'Sessão expirada. Atualize a página e tente novamente.'], 403);
$ticketCode = trim((string)($_POST['ticket_id'] ?? ''));
if (!preg_match('/^(?:[0-9]{4,}|AT-[A-Z0-9-]{6,36})$/', $ticketCode)) delete_reply(['error' => 'Número de chamado inválido.'], 400);
try {
    $pdo = db();
    $pdo->beginTransaction();
    $stmt = $pdo->prepare('SELECT disk_name FROM app_attachments WHERE ticket_code=?');
    $stmt->execute([$ticketCode]);
    $files = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $stmt = $pdo->prepare('DELETE FROM app_attachments WHERE ticket_code=?');
    $stmt->execute([$ticketCode]);
    $stmt = $pdo->prepare('DELETE FROM app_tickets WHERE ticket_code=?');
    $stmt->execute([$ticketCode]);
    if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        delete_reply(['error' => 'Chamado não encontrado.'], 404);
    }
    forget_wa_ticket_links($pdo, $ticketCode);
    $pdo->commit();
    delete_attachment_files($files);
    delete_reply(['ok' => true, 'ticketId' => $ticketCode]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    delete_reply(['error' => 'Não foi possível excluir o chamado. Tente novamente.'], 500);
}
