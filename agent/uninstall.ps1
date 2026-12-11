#Requires -RunAsAdministrator
$ErrorActionPreference = 'Continue'
Stop-Service CyberAgent -Force -ErrorAction SilentlyContinue
sc.exe delete CyberAgent | Out-Null
Remove-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows\CurrentVersion\Run' -Name CyberAgentUI -ErrorAction SilentlyContinue
Get-Process CyberAgent -ErrorAction SilentlyContinue | Stop-Process -Force
Remove-Item (Join-Path $env:ProgramFiles 'CyberAgent') -Recurse -Force -ErrorAction SilentlyContinue
Remove-Item (Join-Path $env:ProgramData  'CyberAgent') -Recurse -Force -ErrorAction SilentlyContinue
Write-Host 'Removed.'
