$ErrorActionPreference = "Continue"

$repoRoot = Split-Path -Parent $PSScriptRoot
$logPath = Join-Path $repoRoot "wakestick-wake-diagnostics.log"

function Write-Log {
    param([string]$Message)
    $line = "$(Get-Date -Format s)  $Message"
    Write-Host $line
    Add-Content -LiteralPath $logPath -Value $line -Encoding UTF8
}

function Write-CommandLog {
    param(
        [string]$Title,
        [scriptblock]$Command
    )

    Write-Log ""
    Write-Log "===== $Title ====="
    try {
        (& $Command 2>&1 | Out-String).TrimEnd() -split "`r?`n" |
            Where-Object { $_ -ne "" } |
            ForEach-Object { Write-Log $_ }
    } catch {
        Write-Log "FAILED: $($_.Exception.Message)"
    }
}

Set-Content -LiteralPath $logPath -Value "WakeStick wake diagnostics log" -Encoding UTF8

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = [Security.Principal.WindowsPrincipal]::new($identity)
Write-Log "Running as admin: $($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator))"

Write-CommandLog "Computer model" {
    Get-CimInstance Win32_ComputerSystem | Select-Object Manufacturer,Model,SystemType | Format-List
}

Write-CommandLog "BIOS" {
    Get-CimInstance Win32_BIOS | Select-Object Manufacturer,SMBIOSBIOSVersion,ReleaseDate | Format-List
}

Write-CommandLog "Sleep states" {
    powercfg /a
}

Write-CommandLog "Last wake" {
    powercfg /lastwake
}

Write-CommandLog "Wake armed" {
    powercfg /devicequery wake_armed
}

Write-CommandLog "Wake programmable" {
    powercfg /devicequery wake_programmable
}

Write-CommandLog "Wake timers" {
    powercfg /waketimers
}

Write-CommandLog "Net adapters" {
    Get-NetAdapter | Select-Object Name,InterfaceDescription,Status,MacAddress,LinkSpeed | Format-Table -AutoSize
}

Write-CommandLog "WLAN power management" {
    Get-NetAdapterPowerManagement -Name "WLAN" | Format-List *
}

Write-CommandLog "WLAN advanced properties" {
    Get-NetAdapterAdvancedProperty -Name "WLAN" |
        Select-Object DisplayName,DisplayValue,RegistryKeyword,RegistryValue |
        Format-Table -AutoSize
}

Write-CommandLog "Recent power events" {
    Get-WinEvent -FilterHashtable @{ LogName = "System"; ProviderName = "Microsoft-Windows-Kernel-Power"; StartTime = (Get-Date).AddHours(-4) } |
        Select-Object -First 20 TimeCreated,Id,ProviderName,Message |
        Format-List
}

Write-CommandLog "Recent power troubleshooting events" {
    Get-WinEvent -FilterHashtable @{ LogName = "System"; ProviderName = "Microsoft-Windows-Power-Troubleshooter"; StartTime = (Get-Date).AddHours(-4) } |
        Select-Object -First 20 TimeCreated,Id,ProviderName,Message |
        Format-List
}

Write-Log ""
Write-Log "Done. Close this window after reviewing."
Read-Host "Press Enter to close"
