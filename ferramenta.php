<?php
declare(strict_types=1);
// Download das Ferramentas de TI (página "Ferramentas de TI" do painel): só técnicos e administradores logados.
// Os arquivos ficam em private_ferramentas/, que o navegador não abre direto (.htaccess "Require all denied").
require __DIR__ . '/db.php';
require __DIR__ . '/tickets.php';
$user = require_login();
if (!actor_is_tech($user)) { http_response_code(403); exit('Acesso permitido apenas para técnicos de TI.'); }
// "Servidor": um .cmd que cria na área de trabalho o atalho para o inventário web do .90 (sem abrir o RDP)
if (($_GET['f'] ?? '') === 'servidor') {
    $cmd = <<<'CMD'
@echo off
powershell -NoProfile -Command "$a = Join-Path ([Environment]::GetFolderPath('Desktop')) 'Inventario servidor.url'; Set-Content -Path $a -Value '[InternetShortcut]','URL=http://SERVIDOR:8080/inventario','IconFile=C:\Windows\System32\imageres.dll','IconIndex=109'; Write-Host ('Atalho criado: ' + $a)"
echo Pronto. Abra o atalho "Inventario servidor" na area de trabalho (precisa estar na rede da empresa ou na VPN).
pause
CMD;
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="Atalho-Inventario-Servidor.cmd"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    exit(preg_replace("/\r?\n/", "\r\n", $cmd));
}
$arquivos = ['inventario' => 'Inventario.exe'];
$nome = $arquivos[(string)($_GET['f'] ?? '')] ?? null;
$path = $nome === null ? null : __DIR__ . '/private_ferramentas/' . $nome;
// o arquivo pode estar inteiro ou em partes (Inventario.exe.parte1, .parte2...), juntadas aqui na ordem
$partes = $path === null ? [] : (is_file($path) ? [$path] : (glob($path . '.parte*') ?: []));
natsort($partes);
if (!$partes) { http_response_code(404); exit('Arquivo não encontrado.'); }
header('Content-Type: application/vnd.microsoft.portable-executable');
header('Content-Length: ' . (string)array_sum(array_map('filesize', $partes)));
header('Content-Disposition: attachment; filename="' . $nome . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
foreach ($partes as $parte) readfile($parte);
