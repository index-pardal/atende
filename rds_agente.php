<?php
declare(strict_types=1);
// Endereço usado só pelo agente interno de logoff (agente-rds/agente-rds.ps1).
// Autenticação: cabeçalho X-Atende-Token com o token gerado em Usuários e equipes → Derrubar sessão.
//   {"acao":"buscar"}                                      → pega até 5 pedidos da fila
//   {"acao":"resultado","id":1,"resultado":"ok|nenhuma|erro","detalhes":"..."}
//   {"acao":"sessoes","id":1,"sessoes":["usuario|HOST|Ativo",...],"semResposta":"..."}  → resposta de "quem está logado" (versão 2+)
require __DIR__ . '/db.php';
require_once __DIR__ . '/rds.php';
require_once __DIR__ . '/wa_solicitante.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function rds_reply(array $data, int $code = 200): never { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); exit; }

if ($_SERVER['REQUEST_METHOD'] !== 'POST') rds_reply(['erro' => 'Método não permitido.'], 405);
$bucket = 'rds-agente:' . client_ip();
$token = (string)setting_get('rds_agent_token', '');
$given = (string)($_SERVER['HTTP_X_ATENDE_TOKEN'] ?? '');
// O bloqueio vale só para token errado: o agente com o token certo nunca fica preso
// (ex.: depois de gerar um token novo, as tentativas com o antigo não travam o certo).
if ($token === '' || $given === '' || !hash_equals(hash('sha256', $token), hash('sha256', $given))) {
    if (rate_limited($bucket) > 0) rds_reply(['erro' => 'Muitas tentativas. Aguarde.'], 429);
    rate_hit($bucket, 10, 600, 900);
    rds_reply(['erro' => 'Token inválido.'], 403);
}

$pdo = db();
$raw = (string)file_get_contents('php://input');
if (!mb_check_encoding($raw, 'UTF-8')) $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'); // PowerShell antigo pode mandar em ANSI
$input = json_decode($raw, true);
if (!is_array($input)) rds_reply(['erro' => 'Dados inválidos.'], 400);
setting_set('rds_last_poll', (string)time());
setting_set('rds_agent_host', mb_substr(preg_replace('/[^A-Za-z0-9._-]/', '', (string)($input['maquina'] ?? '')), 0, 60));

$acao = (string)($input['acao'] ?? '');
if ($acao === 'buscar') {
    rds_expire($pdo);
    try { wa_req_close_idle($pdo); } catch (Throwable) {} // o agente chama a cada 10 s: serve de relógio para encerrar conversas paradas
    if (setting_get('rds_enabled', '0') !== '1') rds_reply(['pedidos' => [], 'ligado' => false]);
    $pdo->beginTransaction();
    $rows = $pdo->query("SELECT id,ad_user FROM app_rds_jobs WHERE status='fila' ORDER BY id LIMIT 5 FOR UPDATE")->fetchAll();
    if ($rows) {
        $ids = implode(',', array_map(static fn($r) => (int)$r['id'], $rows));
        $pdo->exec("UPDATE app_rds_jobs SET status='exec', picked_at=" . time() . " WHERE id IN ($ids)");
    }
    $pdo->commit();
    // Agente versão 2+: também recebe as consultas "quem está logado" (ele só lista; não derruba ninguém)
    $versao = (int)($input['versao'] ?? 1);
    setting_set('rds_agent_version', (string)$versao);
    $consultas = [];
    if ($versao >= RDS_QUERY_VERSION) {
        $pdo->beginTransaction();
        $qs = $pdo->query("SELECT id FROM app_rds_queries WHERE status='fila' ORDER BY id LIMIT 5 FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
        if ($qs) $pdo->exec("UPDATE app_rds_queries SET status='exec', picked_at=" . time() . ' WHERE id IN (' . implode(',', array_map('intval', $qs)) . ')');
        $pdo->commit();
        $consultas = array_map(static fn($id) => ['id' => (int)$id], $qs);
    }
    rds_reply(['pedidos' => array_map(static fn($r) => ['id' => (int)$r['id'], 'usuario' => (string)$r['ad_user']], $rows), 'consultas' => $consultas, 'ligado' => true]);
}
if ($acao === 'sessoes') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) rds_reply(['erro' => 'Consulta inválida.'], 400);
    $sessoes = array_slice(array_values(array_filter((array)($input['sessoes'] ?? []), 'is_string')), 0, 500);
    rds_query_finish($pdo, $id, $sessoes, mb_substr((string)($input['semResposta'] ?? ''), 0, 200));
    rds_reply(['ok' => true]);
}
if ($acao === 'resultado') {
    $id = (int)($input['id'] ?? 0);
    if ($id <= 0) rds_reply(['erro' => 'Pedido inválido.'], 400);
    $logados = array_slice(array_values(array_filter((array)($input['logados'] ?? []), 'is_string')), 0, 300);
    rds_finish($pdo, $id, (string)($input['resultado'] ?? 'erro'), (string)($input['detalhes'] ?? ''), $logados);
    rds_reply(['ok' => true]);
}
rds_reply(['erro' => 'Ação desconhecida.'], 400);
