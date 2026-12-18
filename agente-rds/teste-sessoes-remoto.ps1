# Testa do notebook, passando pela .90, a listagem de sessões no broker (SOMENTE LEITURA).
# Passa a credencial salva adiante para evitar o problema do "segundo salto" do WinRM.
$cred = Import-Clixml (Join-Path $HOME '.vm-controle-ips.xml')
Invoke-Command -ComputerName SERVIDOR -Credential $cred -ArgumentList $cred -ScriptBlock {
    param($c)
    $broker = 'RDCB01.empresa.local'
    "== Sessões pelo broker, executado a partir de $env:COMPUTERNAME"
    try {
        $s = Invoke-Command -ComputerName $broker -Credential $c -ErrorAction Stop -ArgumentList $broker -ScriptBlock {
            param($b)
            [Threading.Thread]::CurrentThread.CurrentUICulture = 'pt-BR'
            [Threading.Thread]::CurrentThread.CurrentCulture = 'pt-BR'
            Import-Module RemoteDesktop
            Get-RDUserSession -ConnectionBroker $b -CollectionName 'Colecao RDS'
        }
        "total: $(@($s).Count)"
        $s | Group-Object HostServer | ForEach-Object { "$($_.Name): $($_.Count)" }
        $s | Group-Object SessionState | ForEach-Object { "estado $($_.Name): $($_.Count)" }
        "exemplo de campos: " + (($s | Select-Object -First 1 UserName, HostServer, SessionState, UnifiedSessionId | Out-String).Trim())
    } catch { "FALHOU: $($_.Exception.Message)" }
}
