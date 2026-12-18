# Do notebook, via .90: lista as sessões em cada host de sessão (SOMENTE LEITURA, quser local em cada host).
$cred = Import-Clixml (Join-Path $HOME '.vm-controle-ips.xml')
Invoke-Command -ComputerName SERVIDOR -Credential $cred -ArgumentList $cred -ScriptBlock {
    param($c)
    foreach ($h in 'RDSH01','RDSH02','RDSH03') {
        $fqdn = "$h.empresa.local"
        try {
            $linhas = Invoke-Command -ComputerName $fqdn -Credential $c -ErrorAction Stop -ScriptBlock {
                $o = quser 2>&1; $o | ForEach-Object { "$_" }
            }
            $sess = @($linhas | Select-Object -Skip 1)
            "$h : $($sess.Count) sessões | ativas: $(@($sess | Where-Object { $_ -match '\sAtiv|\sActive' }).Count)"
            "   cabeçalho: $(@($linhas)[0])"
            "   exemplo:   $(@($sess)[0])"
        } catch { "$h : FALHOU - $($_.Exception.Message.Split([char]10)[0])" }
    }
}
