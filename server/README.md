# Public Wake Relay

Upload this folder as `/wakeup` to PHP webspace, for example:

```text
https://example.com/wakeup/
```

Create `config.php` from `config.sample.php` and set two long random tokens:

```php
const WAKESTICK_ADMIN_TOKEN = 'CHANGE_ME_LONG_RANDOM_BROWSER_TOKEN';
const WAKESTICK_DEVICE_TOKEN = 'CHANGE_ME_LONG_RANDOM_DEVICE_TOKEN';
```

Configure the dongle:

```text
Public Wake URL: https://example.com/wakeup/?mode=poll
Device token:    CHANGE_ME_LONG_RANDOM_DEVICE_TOKEN
```

Open this bookmark from phone, tablet, watch or desktop:

```text
https://example.com/wakeup/?token=CHANGE_ME_LONG_RANDOM_BROWSER_TOKEN
```

The visible dashboard does not wake anything by itself. Only the dashboard
button writes a one-time wake command. Unknown visitors see a plain 404 page.

The relay sets `X-Robots-Tag: noindex, nofollow`, serves `robots.txt`, and the
HTML pages contain noindex meta tags. That helps against normal indexing, but
the token remains the real access control.

The PHP process must be able to write `wake-queue.json` and `wake-status.json`
in this directory. The included Apache `.htaccess` blocks direct web access to
JSON and log files when Apache allows local rules.