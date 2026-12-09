<#
  Registers the TaskMAN runner in Windows Task Scheduler (every N minutes, only while you are logged in).
  Run once in PowerShell from this folder:  powershell -ExecutionPolicy Bypass -File .\install.ps1
  Remove:                                   schtasks /Delete /TN "TaskMAN Runner" /F
#>
param([ValidateRange(1, 1440)][int]$EveryMinutes = 10, [string]$Config = (Join-Path $PSScriptRoot 'config.json'), [string]$Role = '')
$ErrorActionPreference = 'Stop'
$dir = $PSScriptRoot
$cfgPath = [IO.Path]::GetFullPath($Config)
if (-not (Test-Path $cfgPath)) {
    Copy-Item (Join-Path $dir 'config.example.json') $cfgPath
}
$cfg = Get-Content $cfgPath -Raw -Encoding UTF8 | ConvertFrom-Json
$changed = $false
while (-not ("$($cfg.server)" -match '^https?://[^{}]+$')) {
    $cfg.server = (Read-Host 'TaskMAN server address (e.g. https://task.example.com)').Trim().TrimEnd('/')
    $changed = $true
}
while ("$($cfg.token)" -notmatch '^[a-fA-F0-9]{64}$') {
    $cfg.token = (Read-Host 'TaskMAN agent key (TaskMAN app -> AI -> new key)').Trim()
    $changed = $true
}
if ($changed) {
    $cfg | ConvertTo-Json -Depth 5 | Set-Content $cfgPath -Encoding UTF8
    Write-Host "Saved $cfgPath"
}
if (-not $Role -and $cfg.role) { $Role = [string]$cfg.role }
if ($Role -and $Role -notmatch '^[a-z_]+$') { throw 'Invalid role name' }
$taskName = if ($Role) { 'TaskMAN Runner ' + $Role } else { 'TaskMAN Runner' }
$script = Join-Path $dir 'taskman-runner.ps1'
$cmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$script`" -Config `"$cfgPath`" -Role `"$Role`""
schtasks /Create /F /SC MINUTE /MO $EveryMinutes /TN $taskName /TR $cmd | Out-Null
Write-Host "Installed: '$taskName' runs every $EveryMinutes minutes. Log: $dir\runner.log"
Write-Host 'Test now:  powershell -ExecutionPolicy Bypass -File .\taskman-runner.ps1 -Once'
