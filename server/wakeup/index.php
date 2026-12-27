<?php
declare(strict_types=1);

// Put this folder on your PHP webspace, for example:
// https://example.com/wakeup/
//
// Browser/admin access:
// - open /wakeup/?token=...
//
// ESP32 device access:
// - firmware polls /wakeup/?mode=poll with Authorization: Bearer ...

$configFile = __DIR__ . '/config.php';
if (is_file($configFile)) {
    require $configFile;
}

define('ADMIN_TOKEN', getenv('WAKESTICK_ADMIN_TOKEN') ?: (defined('WAKESTICK_ADMIN_TOKEN') ? WAKESTICK_ADMIN_TOKEN : ''));
define('DEVICE_TOKEN', getenv('WAKESTICK_DEVICE_TOKEN') ?: (defined('WAKESTICK_DEVICE_TOKEN') ? WAKESTICK_DEVICE_TOKEN : ''));

const QUEUE_FILE = __DIR__ . '/wake-queue.json';
const QUEUE_LOCK_FILE = __DIR__ . '/wake-queue.lock';
const STATUS_FILE = __DIR__ . '/wake-status.json';
const COOKIE_NAME = 'route_auth';
const COOKIE_TTL_SECONDS = 60 * 60 * 24 * 30;

function no_index(): void {
    header('X-Robots-Tag: noindex, nofollow, noarchive, nosnippet, noimageindex');
    header('Referrer-Policy: no-referrer');
}

function no_cache(): void {
    no_index();
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
}

function json_response(array $payload, int $status = 200): never {
    no_cache();
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function redirect_home(): never {
    no_index();
    header('Location: ./', true, 303);
    exit;
}

function robots_response(): never {
    no_cache();
    header('Content-Type: text/plain; charset=utf-8');
    echo "User-agent: *\n";
    echo "Disallow: /\n";
    exit;
}

function h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function token_configured(string $token): bool {
    return $token !== '' && strpos($token, 'CHANGE_ME') !== 0;
}

function clipped_param(string $name, int $maxLength = 80): string {
    $value = trim((string) ($_GET[$name] ?? ''));
    if (strlen($value) > $maxLength) {
        $value = substr($value, 0, $maxLength);
    }
    return $value;
}

function age_text(?string $isoTime): string {
    if (!$isoTime) {
        return 'nie';
    }

    $timestamp = strtotime($isoTime);
    if ($timestamp === false) {
        return 'unbekannt';
    }

    $age = max(0, time() - $timestamp);
    if ($age < 10) {
        return 'gerade eben';
    }
    if ($age < 60) {
        return $age . 's';
    }
    if ($age < 3600) {
        return floor($age / 60) . 'm';
    }
    return floor($age / 3600) . 'h';
}

function bearer_token(): string {
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                $header = (string) $value;
                break;
            }
        }
    }
    if (stripos($header, 'Bearer ') === 0) {
        return substr($header, 7);
    }
    return '';
}

function device_header_token(): string {
    $token = $_SERVER['HTTP_X_DEVICE_TOKEN'] ?? '';
    if ($token === '' && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, 'X-Device-Token') === 0) {
                return (string) $value;
            }
        }
    }
    return (string) $token;
}

function cookie_signature(): string {
    return hash_hmac('sha256', 'wakestick-browser-session', ADMIN_TOKEN);
}

function set_admin_cookie(): void {
    setcookie(COOKIE_NAME, cookie_signature(), [
        'expires' => time() + COOKIE_TTL_SECONDS,
        'path' => dirname($_SERVER['SCRIPT_NAME'] ?? '/wakeup/') ?: '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function clear_admin_cookie(): void {
    setcookie(COOKIE_NAME, '', [
        'expires' => time() - 3600,
        'path' => dirname($_SERVER['SCRIPT_NAME'] ?? '/wakeup/') ?: '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function admin_ok(): bool {
    if (!token_configured(ADMIN_TOKEN)) {
        return false;
    }

    if (isset($_GET['token']) && hash_equals(ADMIN_TOKEN, (string) $_GET['token'])) {
        return true;
    }

    $cookie = $_COOKIE[COOKIE_NAME] ?? '';
    return is_string($cookie) && hash_equals(cookie_signature(), $cookie);
}

function device_ok(): bool {
    if (!token_configured(DEVICE_TOKEN)) {
        return false;
    }

    return hash_equals(DEVICE_TOKEN, bearer_token()) || hash_equals(DEVICE_TOKEN, device_header_token());
}

function with_queue_lock(callable $callback): mixed {
    $lock = fopen(QUEUE_LOCK_FILE, 'c');
    if ($lock === false) {
        return null;
    }

    try {
        if (!flock($lock, LOCK_EX)) {
            return null;
        }
        return $callback();
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function read_command_unlocked(): ?array {
    if (!is_file(QUEUE_FILE)) {
        return null;
    }

    $raw = file_get_contents(QUEUE_FILE);
    if ($raw === false) {
        return null;
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function read_command(): ?array {
    return with_queue_lock(static fn (): ?array => read_command_unlocked());
}

function write_command(): ?array {
    return with_queue_lock(static function (): ?array {
        $command = [
            'id' => bin2hex(random_bytes(12)),
            'created' => gmdate('c'),
        ];

        $json = json_encode($command, JSON_PRETTY_PRINT);
        if ($json === false || file_put_contents(QUEUE_FILE, $json) === false) {
            return null;
        }
        return $command;
    });
}

function consume_command(): ?array {
    return with_queue_lock(static function (): ?array {
        $command = read_command_unlocked();
        if ($command !== null) {
            @unlink(QUEUE_FILE);
        }
        return $command;
    });
}

function read_status(): array {
    if (!is_file(STATUS_FILE)) {
        return [];
    }

    $raw = file_get_contents(STATUS_FILE);
    if ($raw === false) {
        return [];
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function write_status(): void {
    if (!isset($_GET['state'])) {
        return;
    }

    $state = clipped_param('state', 24);
    if (!in_array($state, ['online', 'offline', 'waking', 'checking', 'unknown'], true)) {
        $state = 'unknown';
    }

    $status = [
        'seen' => gmdate('c'),
        'state' => $state,
        'ip' => clipped_param('ip', 45),
        'wake' => clipped_param('wake', 80),
        'usb' => clipped_param('usb', 80),
    ];

    $json = json_encode($status, JSON_PRETTY_PRINT);
    if ($json !== false) {
        @file_put_contents(STATUS_FILE, $json, LOCK_EX);
    }
}

function render_cover(): never {
    no_cache();
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="robots" content="noindex,nofollow,noarchive,nosnippet,noimageindex">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>404</title>
  <style>
    :root { color-scheme: dark; font-family: system-ui, -apple-system, Segoe UI, sans-serif; background: #101014; color: #eceaf2; }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; }
    main { width: min(430px, 100%); }
    h1 { margin: 0; font-size: clamp(4.5rem, 22vw, 7rem); line-height: .9; font-weight: 800; letter-spacing: 0; color: #f0edf8; }
    h2 { margin: 16px 0 8px; font-size: 1.25rem; letter-spacing: 0; }
    p { margin: 0 0 22px; color: #aaa3b8; line-height: 1.45; }
  </style>
</head>
<body>
<main>
  <h1>404</h1>
  <h2>Seite nicht gefunden</h2>
  <p>Die angeforderte Ressource ist nicht verfuegbar.</p>
</main>
</body>
</html>
    <?php
    exit;
}

function render_dashboard(?array $pending, array $status): never {
    no_cache();
    header('Content-Type: text/html; charset=utf-8');
    $state = (string) ($status['state'] ?? 'unknown');
    $seen = (string) ($status['seen'] ?? '');
    $isOnline = $state === 'online';
    $isWaking = $state === 'waking' || $state === 'checking';
    $stateText = match ($state) {
        'online' => 'System online',
        'offline' => 'System schlaeft',
        'waking' => 'Startsignal unterwegs',
        'checking' => 'Status wird geprueft',
        default => 'Status unbekannt',
    };
    ?>
<!doctype html>
<html lang="de">
<head>
  <meta charset="utf-8">
  <meta name="robots" content="noindex,nofollow,noarchive,nosnippet,noimageindex">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta http-equiv="refresh" content="5">
  <title>Startsteuerung</title>
  <style>
    :root { color-scheme: dark; font-family: system-ui, -apple-system, Segoe UI, sans-serif; background: #101014; color: #f1edf8; }
    * { box-sizing: border-box; }
    body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; }
    main { width: min(460px, 100%); display: grid; gap: 14px; }
    section, form { border: 1px solid #2e2838; border-radius: 8px; background: #17141f; padding: 16px; }
    h1 { margin: 0 0 8px; font-size: 1.35rem; letter-spacing: 0; }
    p { margin: 0; color: #aaa3b8; line-height: 1.45; }
    button { width: 100%; border: 0; border-radius: 7px; background: #7657d9; color: white; padding: 14px 16px; font: inherit; font-weight: 800; cursor: pointer; }
    a { color: #bca9ff; }
    .ok { color: #82df9a; }
    .wait { color: #ffd166; }
    .bad { color: #ff8585; }
    .muted { color: #aaa3b8; font-size: .92rem; margin-top: 8px; }
    dl { display: grid; grid-template-columns: 120px 1fr; gap: 8px; margin: 0; }
    dt { color: #aaa3b8; }
    dd { margin: 0; font-weight: 700; }
  </style>
</head>
<body>
<main>
  <section>
    <h1>Startsteuerung</h1>
    <?php if ($pending): ?>
      <p class="wait">Ein Startsignal wartet auf den Stick.</p>
    <?php else: ?>
      <p class="ok">Bereit. Der Stick fragt diese Seite automatisch ab.</p>
    <?php endif; ?>
    <p class="muted">Die Ansicht aktualisiert alle 5 Sekunden. Der Stick fragt im Leerlauf etwa alle 60 Sekunden ab.</p>
  </section>
  <section>
    <dl>
      <dt>System</dt>
      <dd class="<?= $isOnline ? 'ok' : ($isWaking ? 'wait' : 'bad') ?>"><?= h($stateText) ?></dd>
      <dt>Stick</dt>
      <dd><?= h(age_text($seen)) ?></dd>
      <dt>IP</dt>
      <dd><?= h((string) ($status['ip'] ?? '-')) ?></dd>
      <dt>Wake</dt>
      <dd><?= h((string) ($status['wake'] ?? '-')) ?></dd>
    </dl>
  </section>
  <form method="post" action="./">
    <input type="hidden" name="action" value="wake">
    <button type="submit">Startsignal senden</button>
  </form>
  <section>
    <p><a href="./?logout=1">Abmelden</a></p>
  </section>
</main>
</body>
</html>
    <?php
    exit;
}

$requestPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (basename($requestPath) === 'robots.txt') {
    robots_response();
}

if (($_GET['mode'] ?? '') === 'poll') {
    if (!device_ok()) {
        json_response(['ok' => false, 'error' => 'forbidden'], 403);
    }

    write_status();
    $command = consume_command();
    if ($command === null) {
        json_response(['ok' => true, 'wake' => false]);
    }

    json_response([
        'ok' => true,
        'wake' => true,
        'id' => (string) ($command['id'] ?? ''),
        'created' => (string) ($command['created'] ?? ''),
    ]);
}

if (isset($_GET['logout'])) {
    clear_admin_cookie();
    redirect_home();
}

if (isset($_GET['token']) && token_configured(ADMIN_TOKEN) && hash_equals(ADMIN_TOKEN, (string) $_GET['token'])) {
    set_admin_cookie();
    redirect_home();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'wake' && admin_ok()) {
        if (write_command() === null) {
            http_response_code(500);
            echo 'Failed to queue wake command';
            exit;
        }
        redirect_home();
    }

    http_response_code(403);
    echo 'Forbidden';
    exit;
}

if (!admin_ok()) {
    render_cover();
}

render_dashboard(read_command(), read_status());

