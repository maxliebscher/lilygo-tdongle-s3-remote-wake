$ErrorActionPreference = "Continue"

$repoRoot = Split-Path -Parent $PSScriptRoot
$logPath = Join-Path $repoRoot "wakestick-hid-wake-enable.log"

function Write-Log {
    param([string]$Message)
    $line = "$(Get-Date -Format s)  $Message"
    Write-Host $line
    Add-Content -LiteralPath $logPath -Value $line -Encoding UTF8
}

Set-Content -LiteralPath $logPath -Value "WakeStick HID wake enable log" -Encoding UTF8

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
Write-Log "Running as admin: $($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator))"

$devices = @(& powercfg /devicequery wake_programmable 2>&1) |
    Where-Object {
        $_ -match '^HID-' -or
        $_ -match '^HID-' -or
        $_ -match '^HID' -or
        $_ -match 'HID-' -or
        $_ -match 'HID-' -or
        $_ -match 'HID'
    } |
    Sort-Object -Unique

Write-Log "Wake-programmable HID devices:"
$devices | ForEach-Object { Write-Log "  $_" }

foreach ($device in $devices) {
    Write-Log "Enabling wake: $device"
    (& powercfg /deviceenablewake "$device" 2>&1) | ForEach-Object { Write-Log "  $_" }
}

Write-Log "Wake armed after:"
(& powercfg /devicequery wake_armed 2>&1) | ForEach-Object { Write-Log "  $_" }

Write-Log "Done. Close this window after reviewing."
Read-Host "Press Enter to close"
