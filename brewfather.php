<?php
declare(strict_types=1);

const LOG_DIR       = __DIR__ . '/logs';
const LOG_FILE      = LOG_DIR . '/telemetry.log';
const SENT_CSV_FILE = LOG_DIR . '/brewfather_sent.csv';
const LOCK_FILE     = LOG_DIR . '/brewfather.lock';
const SENT_HEADER   = ['sent_at', 'timestamp', 'deviceId', 'name', 'http_status'];

$isCli = PHP_SAPI === 'cli';

if (!$isCli) {
    header('Content-Type: application/json');
}

function finish(int $status, array $body): void
{
    global $isCli;

    if ($isCli) {
        fwrite($status >= 400 ? STDERR : STDOUT, json_encode($body) . PHP_EOL);
        exit($status >= 400 ? 1 : 0);
    }

    http_response_code($status);
    echo json_encode($body);
    exit;
}

function config(): array
{
    static $config = null;
    if ($config === null) {
        $configFile = __DIR__ . '/config.php';
        $loaded = is_file($configFile) ? require $configFile : [];
        $config = is_array($loaded) ? $loaded : [];
    }
    return $config;
}

function setting(string $env, string $key): ?string
{
    $value = getenv($env);
    if (is_string($value) && $value !== '') {
        return $value;
    }

    $config = config();
    return !empty($config[$key]) ? (string) $config[$key] : null;
}

function lastLogEntry(): ?array
{
    if (!is_file(LOG_FILE)) {
        return null;
    }

    $handle = fopen(LOG_FILE, 'rb');
    if ($handle === false) {
        return null;
    }

    // Read backwards from the end so the growing log is never fully loaded.
    $buffer = '';
    $position = filesize(LOG_FILE);
    while ($position > 0) {
        $chunk = min(4096, $position);
        $position -= $chunk;
        fseek($handle, $position);
        $buffer = fread($handle, $chunk) . $buffer;

        $lines = preg_split('/\R/', rtrim($buffer));
        if (count($lines) > 1 || $position === 0) {
            fclose($handle);
            $entry = json_decode((string) end($lines), true);
            return is_array($entry) ? $entry : null;
        }
    }

    fclose($handle);
    return null;
}

function isAlreadySent(array $entry): bool
{
    if (!is_file(SENT_CSV_FILE)) {
        return false;
    }

    $handle = fopen(SENT_CSV_FILE, 'rb');
    if ($handle === false) {
        finish(500, ['error' => 'Cannot read sent CSV']);
    }

    $found = false;
    while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
        if (count($row) === count(SENT_HEADER)
            && $row[1] === $entry['timestamp']
            && $row[2] === $entry['deviceId']) {
            $found = true;
            break;
        }
    }

    fclose($handle);
    return $found;
}

function recordSent(array $entry, int $httpStatus): bool
{
    $isNew = !is_file(SENT_CSV_FILE) || filesize(SENT_CSV_FILE) === 0;
    $handle = fopen(SENT_CSV_FILE, 'ab');
    if ($handle === false) {
        return false;
    }

    $row = [gmdate('Y-m-d\TH:i:s\Z'), $entry['timestamp'], $entry['deviceId'], $entry['name'], $httpStatus];

    $success = flock($handle, LOCK_EX);
    if ($success && $isNew) {
        $success = fputcsv($handle, SENT_HEADER, ',', '"', '') !== false;
    }
    $success = $success && fputcsv($handle, $row, ',', '"', '') !== false;
    $success = $success && fflush($handle);

    flock($handle, LOCK_UN);
    fclose($handle);

    return $success;
}

function postToBrewfather(string $url, array $payload): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
    ]);

    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    return [$status, is_string($body) ? $body : '', $error];
}

if (!$isCli) {
    $token = setting('CRON_TOKEN', 'cron_token');
    if ($token !== null && !hash_equals($token, (string) ($_GET['token'] ?? ''))) {
        finish(401, ['error' => 'Invalid token']);
    }
}

$streamUrl = setting('BREWFATHER_STREAM_URL', 'brewfather_stream_url');
if ($streamUrl === null) {
    finish(500, ['error' => 'Brewfather stream URL not configured']);
}

if (!function_exists('curl_init')) {
    finish(500, ['error' => 'PHP curl extension not available']);
}

if (!is_dir(LOG_DIR) && !mkdir(LOG_DIR, 0775, true) && !is_dir(LOG_DIR)) {
    finish(500, ['error' => 'Cannot create log directory']);
}

$lock = fopen(LOCK_FILE, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    finish(409, ['error' => 'Another run is in progress']);
}

$entry = lastLogEntry();
if ($entry === null) {
    finish(200, ['status' => 'no data']);
}

foreach (['timestamp', 'deviceId', 'name'] as $field) {
    if (!isset($entry[$field]) || !is_string($entry[$field])) {
        finish(500, ['error' => "Last log entry misses field: $field"]);
    }
}

if (isAlreadySent($entry)) {
    finish(200, ['status' => 'already sent', 'timestamp' => $entry['timestamp']]);
}

// Forward the entry as received; Brewfather only recognises "temp" for temperature.
$payload = $entry;
if (isset($entry['temperature'])) {
    $payload['temp'] = $entry['temperature'];
}

[$status, $body, $error] = postToBrewfather($streamUrl, $payload);

if ($status < 200 || $status >= 300) {
    finish(502, [
        'error'       => 'Brewfather rejected the data',
        'http_status' => $status,
        'response'    => $error !== '' ? $error : $body,
    ]);
}

if (!recordSent($entry, $status)) {
    finish(500, ['error' => 'Sent to Brewfather, but cannot write sent CSV']);
}

finish(200, ['status' => 'sent', 'timestamp' => $entry['timestamp'], 'response' => $body]);
