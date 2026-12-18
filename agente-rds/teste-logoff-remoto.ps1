# Do notebook, via .90: derruba TODAS as sessões de um usuário nos hosts de sessão.
#   .\teste-logoff-remoto.ps1 -Usuario joao.silva [-SoListar]
param([Parameter(Mandatory)][ValidatePattern('^[A-Za-z0-9._-]{2,40}$')][string]$Usuario, [switch]$SoListar)
$cred = Import-Clixml (Join-Path $HOME '.vm-controle-ips.xml')
Invoke-Command -ComputerName SERVIDOR -Credential $cred -ArgumentList $cred, $Usuario, $SoListar.IsPresent -ScriptBlock {
    param($c, $u, $so)
    foreach ($h in 'RDSH02','RDSH03') {
        $r = Invoke-Command -ComputerName "$h.empresa.local" -Credential $c -ArgumentList $u, $so -ScriptBlock {
            param($u, $so)
            $out = @()
            foreach ($l in (quser 2>$null | Select-Object -Skip 1)) {
                $l = "$l".TrimStart('>', ' ')
                $nome = ($l -split '\s+')[0]
                if ($nome -ne $u) { continue }
                $id = [regex]::Match($l, '\s(\d+)\s+(Ativo|Active|Disco|Disc)').Groups[1].Value
                if (-not $id) { $out += "sessão de $u sem ID reconhecido: $l"; continue }
                if ($so) { $out += "encontrada: $l"; continue }
                logoff $id
                $out += "logoff da sessão $id (código $LASTEXITCODE): $l"
            }
            if (-not $out) { $out = "nenhuma sessão de $u" }
            $out
        }
        $r | ForEach-Object { "${h}: $_" }
    }
}
