# Instala o agente de logoff do Atende como tarefa agendada. Rode NO servidor do agente,
# num PowerShell aberto como administrador, dentro da pasta do agente (C:\AtendeAgente):
#   powershell -ExecutionPolicy Bypass -File C:\AtendeAgente\instalar.ps1
# Pede: o token do agente (gerado no Atende) e a senha da conta que vai rodar a tarefa.
$ErrorActionPreference = 'Stop'
$dir = $PSScriptRoot
$cfgPath = Join-Path $dir 'config.json'
if (-not (Test-Path $cfgPath)) { Copy-Item (Join-Path $dir 'config.exemplo.json') $cfgPath }
$cfg = Get-Content $cfgPath -Raw -Encoding UTF8 | ConvertFrom-Json

$novo = Read-Host 'Cole o token do agente (Atende > Usuários e equipes > Derrubar sessão). Enter mantém o atual'
if ($novo.Trim()) { $cfg.token = $novo.Trim() }
if (-not $cfg.token -or $cfg.token -eq 'COLE_AQUI') { throw 'Sem token. Gere no Atende e rode de novo.' }
$cfg | ConvertTo-Json | Set-Content $cfgPath -Encoding UTF8

$cred = Get-Credential -UserName 'EMPRESA\Administrador' -Message 'Conta que vai rodar o agente (precisa fazer logoff nos hosts do RDS)'
# config.json tem o token: só administradores, SYSTEM e a conta do agente leem
icacls $cfgPath /inheritance:r /grant:r '*S-1-5-32-544:F' '*S-1-5-18:F' "$($cred.UserName):R" | Out-Null

$acao = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$dir\agente-rds.ps1`"" -WorkingDirectory $dir
$gatilho = New-ScheduledTaskTrigger -AtStartup
$ajustes = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew
Register-ScheduledTask -TaskName 'Atende - Agente RDS' -Action $acao -Trigger $gatilho -Settings $ajustes `
    -User $cred.UserName -Password $cred.GetNetworkCredential().Password -RunLevel Highest -Force | Out-Null
Start-ScheduledTask -TaskName 'Atende - Agente RDS'
Start-Sleep -Seconds 5
Write-Host "Tarefa 'Atende - Agente RDS' instalada e iniciada. Log: $dir\agente-rds.log"
Get-Content (Join-Path $dir 'agente-rds.log') -Tail 5 -ErrorAction SilentlyContinue
