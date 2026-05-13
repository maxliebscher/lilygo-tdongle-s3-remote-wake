$ErrorActionPreference = "Continue"

$repoRoot = Split-Path -Parent $PSScriptRoot
$logPath = Join-Path $repoRoot "wakestick-wake-enable.log"
$wifiDevice = "Killer(R) Wi-Fi 6E AX1675x 160MHz Wireless Network Adapter (210NGW)"

function Write-Log {
    param([string]$Message)
    $line = "$(Get-Date -Format s)  $Message"
    Write-Host $line
    Add-Content -LiteralPath $logPath -Value $line -Encoding UTF8
}

Set-Content -LiteralPath $logPath -Value "WakeStick WiFi wake enable log" -Encoding UTF8

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
$isAdmin = $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
Write-Log "Running as admin: $isAdmin"

Write-Log "Available sleep states:"
(& powercfg /a 2>&1) | ForEach-Object { Write-Log $_ }

Write-Log "Wake armed before:"
(& powercfg /devicequery wake_armed 2>&1) | ForEach-Object { Write-Log $_ }

Write-Log "Enabling wake for WiFi device: $wifiDevice"
(& powercfg /deviceenablewake "$wifiDevice" 2>&1) | ForEach-Object { Write-Log $_ }

try {
    Write-Log "Trying NetAdapter power management settings for WLAN."
    Set-NetAdapterPowerManagement -Name "WLAN" -WakeOnMagicPacket Enabled -WakeOnPattern Enabled -ErrorAction Continue 2>&1 |
        ForEach-Object { Write-Log $_ }
} catch {
    Write-Log "Set-NetAdapterPowerManagement failed: $($_.Exception.Message)"
}

try {
    Write-Log "Current NetAdapter power management:"
    Get-NetAdapterPowerManagement -Name "WLAN" 2>&1 |
        Format-List * |
        Out-String |
        ForEach-Object { $_.TrimEnd() } |
        Where-Object { $_ } |
        ForEach-Object { Write-Log $_ }
} catch {
    Write-Log "Get-NetAdapterPowerManagement failed: $($_.Exception.Message)"
}

try {
    Write-Log "Wake-related advanced properties:"
    Get-NetAdapterAdvancedProperty -Name "WLAN" 2>&1 |
        Where-Object { $_.DisplayName -match "Wake|Magic|WoW|Packet|Pattern|Energie|Power|Ruhe" -or $_.RegistryKeyword -match "Wake|Magic|WoW|Packet|Pattern|PME" } |
        Select-Object DisplayName,DisplayValue,RegistryKeyword,RegistryValue |
        Format-Table -AutoSize |
        Out-String |
        ForEach-Object { $_.TrimEnd() } |
        Where-Object { $_ } |
        ForEach-Object { Write-Log $_ }
} catch {
    Write-Log "Get-NetAdapterAdvancedProperty failed: $($_.Exception.Message)"
}

Write-Log "Wake armed after:"
(& powercfg /devicequery wake_armed 2>&1) | ForEach-Object { Write-Log $_ }

Write-Log "Done. Close this window after reviewing."
Read-Host "Press Enter to close"
