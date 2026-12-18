<?php
declare(strict_types=1);
// Teste da regra que reconhece pedidos de derrubar sessão (rds_parse). Não usa banco nem rede.
// Rodar no computador: php testes/teste-derrubar.php   (sai com erro se algum caso falhar)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../rds.php';

// texto => o que a regra deve devolver: null (não é pedido), 'eu' (a própria sessão) ou a lista de logins
$casos = [
    'derrube o joao.silva' => ['joao.silva'],
    'derraba o x.y' => ['x.y'],
    'Derruba a Maria.Silva por favor' => ['maria.silva'],
    'fazer logoff do usuário maria.silva' => ['maria.silva'],
    'desloga a maria.silva' => ['maria.silva'],
    'derrube o joao ponto silva' => ['joao.silva'],
    'derrube EMPRESA\\joao.pereira' => ['joao.pereira'],
    'derrube joao.pereira@exemplo.com.br' => ['joao.pereira'],
    'derrube o ana.lima e o caio.martins' => ['ana.lima', 'caio.martins'],
    'me derruba' => 'eu',
    'derrubar meu usuário' => 'eu',
    'derruba minha sessão' => 'eu',
    'derrubei o sistema sem querer' => null,
    'o RC caiu de novo' => null,
    'o sistema me derrubou' => null,
    'a impressora não liga' => null,
    'derruba o exemplo.com.br' => [],   // domínio não é login: pedido sem ninguém
];

$falhas = 0;
foreach ($casos as $texto => $esperado) {
    $r = rds_parse($texto);
    $obtido = $r === null ? null : ($r['self'] ? 'eu' : $r['logins']);
    $ok = $obtido === $esperado;
    if (!$ok) $falhas++;
    echo ($ok ? '  ok   ' : '  FALHA ') . $texto . ($ok ? '' : '  → esperado ' . json_encode($esperado) . ', veio ' . json_encode($obtido)) . "\n";
}
echo $falhas ? "\n{$falhas} caso(s) falharam.\n" : "\nTodos os " . count($casos) . " casos passaram.\n";
exit($falhas ? 1 : 0);
