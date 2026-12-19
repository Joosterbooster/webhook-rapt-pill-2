<?php
declare(strict_types=1);

const LOG_DIR  = __DIR__ . '/logs';
const LOG_FILE = LOG_DIR . '/telemetry.log';
const CSV_LOG_FILE = LOG_DIR . '/telemetry.csv';
const BREWFATHER_STATE_FILE = LOG_DIR . '/brewfather-state.json';
const LOG_RETENTION_SECONDS = 7 * 24 * 60 * 60;
const BREWFATHER_MIN_INTERVAL_SECONDS = 15 * 60;

header('Content-Type: application/json');

function respond(int $status, array $body): void
{
    http_response_code($status);
    echo json_encode($body);
    exit;
}

function signingSecret(): ?string
{
    $secret = getenv('RAPT_SIGNING_SECRET');
    if (is_string($secret) && $secret !== '') {
        return $secret;
    }

    $configFile = __DIR__ . '/config.php';
    if (is_file($configFile)) {
        $config = require $configFile;
        if (is_array($config) && !empty($config['signing_secret'])) {
            return (string) $config['signing_secret'];
        }
    }

    return null;
}

function brewfatherStreamUrl(): ?string
{
    $url = getenv('BREWFATHER_STREAM_URL');
    if (is_string($url) && $url !== '') {
        return $url;
    }

    $configFile = __DIR__ . '/config.php';
    if (is_file($configFile)) {
        $config = require $configFile;
        if (is_array($config) && !empty($config['brewfather_stream_url'])) {
            return (string) $config['brewfather_stream_url'];
        }
    }

    return null;
}

function forwardToBrewfather(array $entry, string $url): string
{
    $measurementTime = strtotime($entry['timestamp']);
    if ($measurementTime === false || $measurementTime > time()) {
        return 'invalid_timestamp';
    }

    $stateHandle = fopen(BREWFATHER_STATE_FILE, 'c+');
    if ($stateHandle === false) {
        return 'state_error';
    }

    if (!flock($stateHandle, LOCK_EX)) {
        fclose($stateHandle);
        return 'state_error';
    }

    rewind($stateHandle);
    $stateContents = stream_get_contents($stateHandle);
    if ($stateContents === false) {
        flock($stateHandle, LOCK_UN);
        fclose($stateHandle);
        return 'state_error';
    }

    $state = $stateContents === '' ? [] : json_decode($stateContents, true);
    if (
        !is_array($state)
        || ($stateContents !== '' && (
            !isset($state['timestamp'], $state['sent_at'])
            || !is_int($state['timestamp'])
            || !is_int($state['sent_at'])
        ))
    ) {
        flock($stateHandle, LOCK_UN);
        fclose($stateHandle);
        return 'state_error';
    }

    if (
        isset($state['timestamp'], $state['sent_at'])
        && (
            $measurementTime < (int) $state['timestamp'] + BREWFATHER_MIN_INTERVAL_SECONDS
            || time() < (int) $state['sent_at'] + BREWFATHER_MIN_INTERVAL_SECONDS
        )
    ) {
        flock($stateHandle, LOCK_UN);
        fclose($stateHandle);
        return 'interval_not_elapsed';
    }

    $brewfatherPayload = [
        'name'             => $entry['name'],
        'temp'             => (float) $entry['temperature'],
        'temp_unit'        => 'C',
        'gravity'          => (float) $entry['gravity'],
        'gravity_unit'     => 'SG',
        'gravity_velocity' => (float) $entry['gravity_velocity'],
        'battery'          => (float) $entry['battery'],
        'rssi'             => (float) $entry['rssi'],
    ];

    $body = json_encode($brewfatherPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($body === false || !function_exists('curl_init')) {
        flock($stateHandle, LOCK_UN);
        fclose($stateHandle);
        return 'request_error';
    }

    $curl = curl_init($url);
    if ($curl === false) {
        flock($stateHandle, LOCK_UN);
        fclose($stateHandle);
        return 'request_error';
    }

    curl_setopt_array($curl, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
    ]);

    $response = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);

    if ($response === false || $status < 200 || $status >= 300) {
        flock($stateHandle, LOCK_UN);
        fclose($stateHandle);
        return 'request_error';
    }

    $newState = json_encode([
        'timestamp' => $measurementTime,
        'sent_at'   => time(),
    ]);
    $saved = $newState !== false
        && ftruncate($stateHandle, 0)
        && rewind($stateHandle)
        && fwrite($stateHandle, $newState) === strlen($newState)
        && fflush($stateHandle);

    flock($stateHandle, LOCK_UN);
    fclose($stateHandle);

    return $saved ? 'sent' : 'state_error';
}

function isValidSignature(string $body, string $timestamp, string $signature, string $secret): bool
{
    if ($timestamp === '' || $signature === '') {
        return false;
    }

    $digest = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    return hash_equals($digest, strtolower($signature));
}

function writeCsvLog(array $entry): bool
{
    $handle = fopen(CSV_LOG_FILE, 'c+');
    if ($handle === false) {
        return false;
    }

    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return false;
    }

    $cutoff = time() - LOG_RETENTION_SECONDS;
    $rows = [];
    $header = array_keys($entry);
    $hasHeader = false;
    rewind($handle);

    while (($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
        if ($row === $header) {
            if ($hasHeader) {
                flock($handle, LOCK_UN);
                fclose($handle);
                return false;
            }
            $hasHeader = true;
            continue;
        }

        if (!$hasHeader) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }

        if (count($row) !== count($entry)) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }

        $row = array_combine(array_keys($entry), $row);
        if ($row === false) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }

        $receivedAt = strtotime($row['received_at']);
        if ($receivedAt === false) {
            flock($handle, LOCK_UN);
            fclose($handle);
            return false;
        }

        if ($receivedAt >= $cutoff) {
            $rows[] = $row;
        }
    }

    if (!ftruncate($handle, 0) || !rewind($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
        return false;
    }

    $success = fputcsv($handle, $header, ',', '"', '') !== false;
    foreach ($rows as $row) {
        $success = $success && fputcsv($handle, array_values($row), ',', '"', '') !== false;
    }
    $success = $success && fputcsv($handle, array_values($entry), ',', '"', '') !== false;
    $success = $success && fflush($handle);

    flock($handle, LOCK_UN);
    fclose($handle);

    return $success;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond(405, ['error' => 'Method not allowed']);
}

$secret = signingSecret();
if ($secret === null) {
    respond(500, ['error' => 'Signing secret not configured']);
}

$raw = file_get_contents('php://input');
if ($raw === false) {
    $raw = '';
}

if (!isValidSignature(
    $raw,
    $_SERVER['HTTP_X_RAPT_TIMESTAMP'] ?? '',
    $_SERVER['HTTP_X_RAPT_SIGNATURE'] ?? '',
    $secret
)) {
    respond(401, ['error' => 'Invalid signature']);
}

$payload = json_decode($raw, true);

if (!is_array($payload)) {
    respond(400, ['error' => 'Invalid JSON']);
}

if (($payload['event'] ?? null) !== 'telemetry') {
    respond(400, ['error' => 'Unsupported event']);
}

foreach (['deviceId', 'deviceType', 'name', 'timestamp'] as $field) {
    if (!isset($payload[$field]) || !is_string($payload[$field])) {
        respond(400, ['error' => "Missing or invalid field: $field"]);
    }
}

$data = $payload['data'] ?? null;
if (!is_array($data)) {
    respond(400, ['error' => 'Missing or invalid field: data']);
}

// $metrics = [];
// foreach (['temperature', 'gravity', 'gravity_velocity', 'battery', 'rssi'] as $field) {
//     if (!isset($data[$field]) || !is_numeric($data[$field])) {
//         respond(400, ['error' => "Missing or invalid field: data.$field"]);
//     }
//     $metrics[$field] = $data[$field] + 0;
// }

$metrics = [
    'temperature'      => floatval(number_format($data['temperature'], 3)),
    'gravity'          => floatval(number_format($data['gravity'], 3)), 
    'gravity_velocity' => floatval(number_format($data['gravity_velocity'], 3)), 
    'battery'          => floatval(number_format($data['battery'], 3)), 
    'rssi'             => floatval(number_format($data['rssi'], 3))
];

if (!is_dir(LOG_DIR) && !mkdir(LOG_DIR, 0775, true) && !is_dir(LOG_DIR)) {
    respond(500, ['error' => 'Cannot create log directory']);
}

$entry = [
    'received_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'timestamp'   => $payload['timestamp'],
    'deviceId'    => $payload['deviceId'],
    'deviceType'  => $payload['deviceType'],
    'name'        => $payload['name'],
] + $metrics;

$line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;

if (file_put_contents(LOG_FILE, $line, FILE_APPEND | LOCK_EX) === false) {
    respond(500, ['error' => 'Cannot write log']);
}

if (!writeCsvLog($entry)) {
    respond(500, ['error' => 'Cannot write CSV log']);
}

$brewfatherUrl = brewfatherStreamUrl();
if ($brewfatherUrl === null) {
    respond(200, ['status' => 'ok', 'brewfather' => 'not_configured']);
}

$forwardStatus = forwardToBrewfather($entry, $brewfatherUrl);
if ($forwardStatus === 'invalid_timestamp') {
    respond(400, ['error' => 'Invalid telemetry timestamp; data was stored but not forwarded']);
}
if ($forwardStatus === 'state_error') {
    respond(500, ['error' => 'Data was stored but Brewfather forwarding state could not be read or saved']);
}
if ($forwardStatus === 'request_error') {
    respond(502, ['error' => 'Data was stored but Brewfather forwarding failed']);
}

respond(200, [
    'status' => 'ok',
    'brewfather' => $forwardStatus,
]);
