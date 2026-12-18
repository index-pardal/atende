# Teste SOMENTE LEITURA para rodar no servidor do agente.
# Não derruba ninguém: só lista sessões e confere se o servidor alcança o que o agente precisa.
# Uso (PowerShell como o usuário de domínio que vai testar):
#   powershell -ExecutionPolicy Bypass -File .\teste-sessoes.ps1

$broker  = 'RDCB01.empresa.local'
$colecao = 'Colecao RDS'
$hosts   = 'RDSH01','RDSH02','RDSH03'
$site    = 'https://chamados.exemplo.com.br/login.php'

"== Quem sou: $(whoami) em $env:COMPUTERNAME"

"`n== 1. Rede até o broker"
foreach ($p in 5985, 445) {
    $t = Test-NetConnection $broker -Port $p -WarningAction SilentlyContinue
    "porta $p : $(if ($t.TcpTestSucceeded) {'OK'} else {'FALHOU'})"
}

"`n== 2. Sessões pelo broker (módulo RemoteDesktop rodando no próprio broker)"
try {
    Invoke-Command -ComputerName $broker -ErrorAction Stop -ScriptBlock {
        param($b, $c)
        Import-Module RemoteDesktop
        Get-RDUserSession -ConnectionBroker $b -CollectionName $c |
            Sort-Object UserName | Select-Object -First 5 UserName, HostServer, SessionState, UnifiedSessionId
    } -ArgumentList $broker, $colecao | Format-Table UserName, HostServer, SessionState, UnifiedSessionId -AutoSize
} catch { "FALHOU: $($_.Exception.Message)" }

"`n== 3. Alternativa sem o broker: quser direto nos hosts"
foreach ($h in $hosts) {
    $out = quser /server:$h 2>&1
    "$h : $(@($out).Count - 1) sessões (primeira linha: $(@($out)[1]))"
}

"`n== 4. Saída para a internet (o agente precisa falar com o site)"
try {
    $r = Invoke-WebRequest $site -UseBasicParsing -TimeoutSec 15 -UserAgent 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AtendeAgente/1.0'
    "site respondeu: HTTP $($r.StatusCode)"
} catch { "FALHOU: $($_.Exception.Message)" }
