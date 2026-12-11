#Requires -RunAsAdministrator
<#
  Installs the cyber cafe agent on this PC. Run once per PC, in an elevated PowerShell:
    .\install.ps1 -Server https://10.0.10.2 -Code A1B2C3D4 -Thumbprint <sha1 from make-cert.sh>
  The code is shown next to this PC under Settings in the dashboard.
  Accounts listed in -ExemptUsers (default: the account you run this from) are never locked.
#>
param(
    [Parameter(Mandatory)][string]$Server,
    [Parameter(Mandatory)][string]$Code,
    [string]$Thumbprint = '',
    [string[]]$ExemptUsers = @($env:USERNAME),
    [int]$Port = 47800
)
$ErrorActionPreference = 'Stop'
$src = Join-Path $PSScriptRoot 'CyberAgent.exe'
if (-not (Test-Path $src)) { throw 'CyberAgent.exe not found next to this script. Run build.cmd first.' }
if ($Server -like 'https://*' -and -not $Thumbprint) {
    Write-Warning 'No -Thumbprint given: the server certificate must be trusted by this PC. For the self-signed certificate from make-cert.sh, pass its thumbprint.'
}

$dir  = Join-Path $env:ProgramFiles 'CyberAgent'
$data = Join-Path $env:ProgramData  'CyberAgent'

if (Get-Service CyberAgent -ErrorAction SilentlyContinue) {
    Stop-Service CyberAgent -Force -ErrorAction SilentlyContinue
    sc.exe delete CyberAgent | Out-Null
    Start-Sleep -Seconds 2
}
Get-Process CyberAgent -ErrorAction SilentlyContinue | Stop-Process -Force
New-Item -ItemType Directory -Force $dir, $data | Out-Null
Copy-Item $src $dir -Force

$cfg = [ordered]@{
    server       = $Server.TrimEnd('/')
    thumbprint   = $Thumbprint
    enrol_code   = $Code
    port         = $Port
    exempt_users = @($ExemptUsers)
}
$cfg | ConvertTo-Json | Set-Content (Join-Path $data 'config.json') -Encoding UTF8
Remove-Item (Join-Path $data 'token.txt') -ErrorAction SilentlyContinue

# The data folder holds the device secret: only SYSTEM and administrators may read it.
icacls $data /inheritance:r /grant:r 'SYSTEM:(OI)(CI)F' 'Administrators:(OI)(CI)F' | Out-Null

New-Service -Name CyberAgent -DisplayName 'Cyber Cafe Agent' -StartupType Automatic `
    -BinaryPathName "`"$dir\CyberAgent.exe`" service" | Out-Null
sc.exe failure CyberAgent reset= 0 actions= restart/5000/restart/5000/restart/5000 | Out-Null
Start-Service CyberAgent

# Lock screen starts at every sign-in (accounts in -ExemptUsers close it straight away).
New-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Run' -Name CyberAgentUI `
    -Value "`"$dir\CyberAgent.exe`" ui $Port" -Force | Out-Null

Write-Host "Installed. Sign out and back in as a customer account to see the lock screen."
Write-Host "Log: $data\agent.log"
