# LilyGO T-Dongle-S3 Remote Wake

Remote wake firmware for the LilyGO T-Dongle-S3. It lets the dongle join your
WiFi, poll a tiny PHP relay on your own domain, and send a Wake-on-LAN packet
inside your home network when you press a web button from any normal browser.

The reference hardware is the LilyGO T-Dongle-S3 with its 160x80 color TFT.
Other ESP32 boards need different pins, display settings and possibly button
logic.

## What it does

- Wake a configured PC by Wake-on-LAN / Wake-on-Wireless-LAN.
- Use a public PHP relay without port-forwarding the ESP32 into the internet.
- Show a local web UI on the dongle for setup, wake and status.
- Poll the relay gently: 60 seconds normally, faster only right after wake.
- Offer two firmware builds:
  - `remote_start_basic`: remote wake and PC status.
  - `remote_start_stats`: remote wake plus CPU/GPU/RAM display skins.
- Hide the public dashboard behind a long bookmark token and show a fake 404 to unknown visitors.
- Send crawler deterrents: `robots.txt`, `X-Robots-Tag` and noindex HTML meta tags.

## Hardware

- LilyGO T-Dongle-S3.
- A free USB-A port. The dongle plugs in directly; a USB-A extension cable is optional.
- A PC that supports Wake-on-LAN or Wake-on-Wireless-LAN from the sleep state you want to use.
- Optional: a Windows machine for the helper scripts and stats agent.

Cold boot from a fully powered-off PC only works when the PC firmware, OS and
network adapter support it. The dongle cannot replace a physical power-button
circuit without hardware modification.

## Quick start

Install PlatformIO, then build one of the release presets:

```powershell
pio run -e remote_start_basic
pio run -e remote_start_stats
```

To flash, put the dongle into bootloader mode if normal upload fails:

1. Unplug the dongle.
2. Hold BOOT.
3. Plug it back in.
4. Release BOOT.
5. Run:

```powershell
pio run -e remote_start_basic -t upload
```

On first boot the dongle opens a setup WiFi named `WakeStick-Setup-XXXX`.
Connect to it and open:

```text
http://192.168.4.1/
```

Enter WiFi, target MAC, target host/IP, web token and optional relay values.

The current firmware uses WiFi/LAN for relay polling and optional stats. USB is used for power, flashing and optional HID wake, not for fetching stats.

## Public relay setup

Upload `server/wakeup` to your PHP webspace, for example:

```text
https://example.com/wakeup/
```

Copy the sample config and create long random tokens:

```powershell
copy server\wakeup\config.sample.php server\wakeup\config.php
```

Edit `config.php` on the server:

```php
const WAKESTICK_ADMIN_TOKEN = 'CHANGE_ME_LONG_RANDOM_BROWSER_TOKEN';
const WAKESTICK_DEVICE_TOKEN = 'CHANGE_ME_LONG_RANDOM_DEVICE_TOKEN';
```

Then configure the dongle with:

```text
Public Wake URL: https://example.com/wakeup/?mode=poll
Device token:    CHANGE_ME_LONG_RANDOM_DEVICE_TOKEN
```

Open the browser bookmark:

```text
https://example.com/wakeup/?token=CHANGE_ME_LONG_RANDOM_BROWSER_TOKEN
```

The first tokenized visit sets a cookie and redirects to the clean dashboard
URL. Treat that bookmark like a password.

## Optional stats display

Build `remote_start_stats` and run the Windows stats agent:

```powershell
.\scripts\wakestick-stats-agent.ps1 -Token "CHANGE_ME_LONG_RANDOM_STATS_TOKEN"
```

Configure the dongle with:

```text
Stats URL:   http://YOUR-PC-LAN-IP:8765/stats
Stats token: CHANGE_ME_LONG_RANDOM_STATS_TOKEN
```

CPU and RAM are usually reliable. GPU is best effort because Windows exposes
different counters depending on driver and hardware.

The agent remains listening after Windows logon, but blocks while no client is
connected. System counters are refreshed only after an authorized stats request,
so a disconnected dongle does not cause continuous background CPU usage.

To start the stats agent automatically after Windows logon, install the
scheduled task:

```powershell
.\scripts\install-wakestick-stats-agent-task.ps1 -RunNow
```

The starter reads `LOCAL_STATS_TOKEN` from `include/local_secrets.h`, so the
token is not stored in the Task Scheduler arguments. Remove it with:

```powershell
.\scripts\install-wakestick-stats-agent-task.ps1 -Remove
```

If your router, hotspot or local IP address changes often, use the runner:

```powershell
.\scripts\wakestick-stats-runner.cmd
```

It starts the agent when needed, discovers the dongle on the current subnet,
updates the dongle's stats URL and adds a tray menu with Copy URL, Restart and
Exit. Console-only mode:

```powershell
.\scripts\wakestick-stats-runner.ps1 -CliOnly
```

For a one-shot health check without starting another agent or updating the
dongle, run:

```powershell
.\scripts\wakestick-stats-runner.ps1 -Once -NoStart -NoDongleUpdate
```

The runner also handles a disconnected dongle cleanly and reports it as not
found instead of failing under PowerShell StrictMode.

## Display

The firmware is tuned for the LilyGO T-Dongle-S3 ST7735 160x80 TFT. Backlight
defaults to 30 percent. A short BOOT press cycles screens; a long press toggles
the display.

<p>
  <img src="docs/display-mockups/00-wakestick-wake.svg" alt="WakeStick status screen" width="260">
  <img src="docs/display-mockups/00-wakestick-network.svg" alt="Network status screen" width="260">
  <img src="docs/display-mockups/10-deep-violet-readable-bars.svg" alt="System stats screen" width="260">
</p>

More renderings are in `docs/display-mockups`.

## Files you must keep private

Never commit:

- `include/local_secrets.h`
- `wakestick-secret.txt`
- `wakestick-public-bookmark.txt`
- `server/wakeup/config.php`
- generated queue/status JSON files on the webspace

Use `include/local_secrets.example.h` and `server/wakeup/config.sample.php` as
templates only.

## Useful checks before publishing changes

```powershell
pio run -e remote_start_basic
pio run -e remote_start_stats
pio run -e diagnostic
php -l server\wakeup\index.php
php -l server\wakeup\config.sample.php
rg -n "CHANGE_ME|local_secrets.h|YOUR_REAL_DOMAIN|token" .
```
