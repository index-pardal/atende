# Agente de logoff do Atende: roda no servidor do agente como tarefa agendada "Atende - Agente RDS".
# A cada poucos segundos busca no site os pedidos de "derrubar" (rds_agente.php), faz o logoff da pessoa
# nos hosts de sessão do RDS (quser + logoff, via PowerShell Remoting) e devolve o resultado.
# Só faz conexões de saída para o site; nada precisa ser aberto no firewall.
#   Teste manual (uma rodada só):  powershell -ExecutionPolicy Bypass -File agente-rds.ps1 -UmaVez
param([string]$Config = (Join-Path $PSScriptRoot 'config.json'), [switch]$UmaVez)

$ErrorActionPreference = 'Stop'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$cfg = Get-Content $Config -Raw -Encoding UTF8 | ConvertFrom-Json
$log = Join-Path $PSScriptRoot 'agente-rds.log'
$intervalo = [Math]::Max(5, [int]$cfg.intervalo)
$opcoes = New-PSSessionOption -OpenTimeout 8000 -OperationTimeout 60000

# Testa a porta do WinRM (5985) de todos os hosts ao mesmo tempo, com até 5 segundos para cada um.
# Devolve uma tabela: nome do host -> $true (respondeu) ou $false (não respondeu).
function Test-Portas([string[]]$lista) {
    $tentativas = @()
    foreach ($h in $lista) {
        $cli = New-Object System.Net.Sockets.TcpClient
        $ar = $null
        try { $ar = $cli.BeginConnect($h, 5985, $null, $null) } catch { }
        $tentativas += [pscustomobject]@{ host = $h; cli = $cli; ar = $ar; inicio = Get-Date }
    }
    $resultado = @{}
    foreach ($t in $tentativas) {
        $ok = $false
        try {
            if ($t.ar) {
                $restante = [Math]::Max(100, 5000 - [int]((Get-Date) - $t.inicio).TotalMilliseconds)
                $ok = $t.ar.AsyncWaitHandle.WaitOne($restante, $false) -and $t.cli.Connected
            }
        } catch { }
        try { $t.cli.Close() } catch { }
        $resultado[$t.host] = [bool]$ok
    }
    return $resultado
}

function Write-Log([string]$texto) {
    $linha = (Get-Date -Format 'yyyy-MM-dd HH:mm:ss') + ' ' + $texto
    try {
        Add-Content -Path $log -Value $linha -Encoding UTF8
        if ((Get-Item $log).Length -gt 2MB) { Move-Item $log "$log.1" -Force }
    } catch { }
    if ($UmaVez) { Write-Host $linha }
}

function Invoke-Atende([hashtable]$corpo) {
    $corpo.maquina = $env:COMPUTERNAME
    $json = $corpo | ConvertTo-Json -Compress
    Invoke-RestMethod -Uri $cfg.site -Method Post -Body ([Text.Encoding]::UTF8.GetBytes($json)) `
        -ContentType 'application/json; charset=utf-8' -Headers @{ 'X-Atende-Token' = [string]$cfg.token } `
        -UserAgent 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AtendeAgente/1.0' -TimeoutSec 30
}

# Derruba todas as sessões do usuário em todos os hosts. Devolve @{resultado = ok|nenhuma|erro; detalhes = '...'}
# Ordem: 1) testa todos os hosts em paralelo; 2) derruba nos que responderam;
#        3) só então repete o teste nos que falharam e derruba nos que voltaram a responder.
function Invoke-Logoff([string]$usuario) {
    if ($usuario -notmatch '^[a-z0-9][a-z0-9._-]{1,39}$') { return @{ resultado = 'erro'; detalhes = 'usuário inválido' } }
    $alvo = if ($usuario.Length -gt 20) { $usuario.Substring(0, 20) } else { $usuario } # o quser corta nomes longos
    $feitos = @(); $falhas = @(); $semResposta = @(); $logados = @()

    $ordem = @($cfg.hosts)

    $prontos = Test-Portas $ordem
    $fila = @($ordem | Where-Object { $prontos[$_] })
    $pendentes = @($ordem | Where-Object { -not $prontos[$_] })

    for ($rodada = 1; $rodada -le 2; $rodada++) {
        if ($rodada -eq 2) {
            if ($pendentes.Count -eq 0) { break }
            $prontos = Test-Portas @($pendentes)
            $fila = @($pendentes | Where-Object { $prontos[$_] })
            $pendentes = @($pendentes | Where-Object { -not $prontos[$_] })
        }
        foreach ($hostRds in $fila) {
            $nome = ([string]$hostRds).Split('.')[0]
            try {
                $sessoes = Invoke-Command -ComputerName $hostRds -SessionOption $opcoes -ErrorAction Stop -ArgumentList $alvo -ScriptBlock {
                    param($u)
                    $saida = @(); $todos = @()
                    foreach ($linha in (quser 2>$null | Select-Object -Skip 1)) {
                        $linha = "$linha".TrimStart('>', ' ')
                        $quem = ($linha -split '\s+')[0]
                        if ($quem -ne $u) { $todos += $quem; continue }
                        $m = [regex]::Match($linha, '\s(\d+)\s+(Ativo|Active|Disco|Disc)')
                        if (-not $m.Success) { continue }
                        logoff $m.Groups[1].Value
                        $saida += [pscustomobject]@{ id = $m.Groups[1].Value; estado = $m.Groups[2].Value; codigo = $LASTEXITCODE }
                    }
                    [pscustomobject]@{ sessoes = $saida; todos = $todos }
                }
                # Quem mais está logado: se o nome exato não for achado, o site sugere um nome parecido (grazieli → grazielle)
                foreach ($q in @($sessoes.todos)) { if ($q) { $logados += "$($q.ToLower())|$nome" } }
                foreach ($s in @($sessoes.sessoes)) {
                    if (-not $s) { continue }
                    $estado = if ($s.estado -match '^Disc') { ', desconectada' } else { '' }
                    if ($s.codigo -eq 0) { $feitos += "$nome sessão $($s.id)$estado" } else { $falhas += "$nome sessão $($s.id) (código $($s.codigo))" }
                }
            } catch {
                $semResposta += $nome
                Write-Log "  $nome sem resposta: $($_.Exception.Message.Split([char]10)[0])"
            }
        }
        $fila = @()
    }

    foreach ($h in $pendentes) {
        $nome = ([string]$h).Split('.')[0]
        $semResposta += "$nome (fora do ar)"
        Write-Log "  $nome fora do ar: porta 5985 não respondeu nas duas tentativas"
    }

    if ($falhas) { return @{ resultado = 'erro'; detalhes = 'falhou: ' + ($falhas -join '; ') + $(if ($feitos) { '; derrubadas: ' + ($feitos -join '; ') }) } }
    # A pessoa fica logada em um só host: se achou e derrubou em algum, deu certo. Host sem resposta vira só observação.
    if ($feitos) {
        $obs = if ($semResposta) { '; não verificado em ' + ($semResposta -join ', ') } else { '' }
        return @{ resultado = 'ok'; detalhes = ($feitos -join '; ') + $obs }
    }
    # Nada encontrado e algum host não verificado: a pessoa pode estar nele, então não dá para afirmar que não estava logada.
    $lista = @($logados | Select-Object -Unique -First 300)
    if ($semResposta) { return @{ resultado = 'erro'; detalhes = 'não encontrada nos hosts verificados; não verificado em ' + ($semResposta -join ', '); logados = $lista } }
    return @{ resultado = 'nenhuma'; detalhes = ''; logados = $lista }
}

# Só lista quem está logado em cada host (quser), SEM derrubar ninguém. Para "quantos raul tem online?".
# Devolve @{ sessoes = @('usuario|HOST|Ativo', ...); semResposta = 'RDSH01 (fora do ar)' }
function Get-Sessoes {
    $lista = @(); $semResposta = @()
    $prontos = Test-Portas @($cfg.hosts)
    foreach ($hostRds in @($cfg.hosts)) {
        $nome = ([string]$hostRds).Split('.')[0]
        if (-not $prontos[$hostRds]) { $semResposta += "$nome (fora do ar)"; continue }
        try {
            $linhas = Invoke-Command -ComputerName $hostRds -SessionOption $opcoes -ErrorAction Stop -ScriptBlock {
                foreach ($linha in (quser 2>$null | Select-Object -Skip 1)) {
                    $linha = "$linha".TrimStart('>', ' ')
                    $quem = ($linha -split '\s+')[0]
                    $m = [regex]::Match($linha, '\s\d+\s+(Ativo|Active|Disco|Disc)')
                    if ($quem -and $m.Success) { "$quem|$($m.Groups[1].Value)" }
                }
            }
            foreach ($l in @($linhas)) {
                if (-not $l) { continue }
                $p = "$l".Split('|')
                $lista += "$($p[0].ToLower())|$nome|$($p[1])"
            }
        } catch {
            $semResposta += $nome
            Write-Log "  $nome sem resposta na consulta: $($_.Exception.Message.Split([char]10)[0])"
        }
    }
    return @{ sessoes = @($lista | Select-Object -Unique -First 500); semResposta = ($semResposta -join ', ') }
}

Write-Log "Agente iniciado em $env:COMPUTERNAME como $(whoami). Hosts: $($cfg.hosts -join ', ')"
$falhasSeguidas = 0
while ($true) {
    try {
        $resposta = Invoke-Atende @{ acao = 'buscar'; versao = 2 }
        if ($falhasSeguidas -gt 0) { Write-Log 'Conexão com o site restabelecida.' }
        $falhasSeguidas = 0
        foreach ($pedido in @($resposta.pedidos)) {
            if (-not $pedido) { continue }
            Write-Log "Pedido $($pedido.id): derrubar $($pedido.usuario)"
            try { $res = Invoke-Logoff ([string]$pedido.usuario) } catch { $res = @{ resultado = 'erro'; detalhes = $_.Exception.Message } }
            Write-Log "Pedido $($pedido.id): $($res.resultado) $($res.detalhes)"
            for ($tentativa = 1; $tentativa -le 3; $tentativa++) {
                $corpo = @{ acao = 'resultado'; id = [int]$pedido.id; resultado = $res.resultado; detalhes = [string]$res.detalhes }
                if ($res.logados) { $corpo.logados = [string[]]@($res.logados) }
                try { Invoke-Atende $corpo | Out-Null; break }
                catch { Write-Log "  falha ao devolver o resultado (tentativa $tentativa): $($_.Exception.Message)"; Start-Sleep -Seconds 3 }
            }
        }
        # Consultas "quem está logado" (versão 2): só lista, não derruba
        foreach ($consulta in @($resposta.consultas)) {
            if (-not $consulta) { continue }
            try { $res = Get-Sessoes } catch { $res = @{ sessoes = @(); semResposta = 'erro: ' + $_.Exception.Message } }
            Write-Log "Consulta $($consulta.id): $(@($res.sessoes).Count) sessões$(if ($res.semResposta) { '; sem resposta: ' + $res.semResposta })"
            for ($tentativa = 1; $tentativa -le 3; $tentativa++) {
                try { Invoke-Atende @{ acao = 'sessoes'; id = [int]$consulta.id; sessoes = [string[]]@($res.sessoes); semResposta = [string]$res.semResposta } | Out-Null; break }
                catch { Write-Log "  falha ao devolver a consulta (tentativa $tentativa): $($_.Exception.Message)"; Start-Sleep -Seconds 3 }
            }
        }
    } catch {
        $falhasSeguidas++
        if ($falhasSeguidas -le 3 -or $falhasSeguidas % 60 -eq 0) { Write-Log "Falha ao falar com o site ($falhasSeguidas): $($_.Exception.Message)" }
    }
    if ($UmaVez) { break }
    Start-Sleep -Seconds $intervalo
}
