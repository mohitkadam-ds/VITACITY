<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('default_charset', 'UTF-8');
error_reporting(E_ALL);
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}
if (function_exists('mb_http_output')) {
    mb_http_output('UTF-8');
}
if (!headers_sent()) {
    header('Content-Type: application/json; charset=UTF-8');
}

if (!defined('VITACITY_EXPECT_JSON')) {
    define('VITACITY_EXPECT_JSON', true);
}

function vitacityClearOutputBuffers(): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
}

function vitacityEmergencyJson(string $message, int $code = 500, array $data = []): void
{
    vitacityClearOutputBuffers();
    http_response_code($code);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'success' => false,
        'message' => $message,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

set_error_handler(static function (int $errno, string $errstr, string $errfile, int $errline): bool {
    if (!(error_reporting() & $errno)) {
        return false;
    }

    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

set_exception_handler(static function (Throwable $e): void {
    error_log('[VITACITY_API_EXCEPTION] ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    vitacityEmergencyJson('Server error.', 500);
});

require_once __DIR__ . '/../private/includes/db.php';

adminSendSecurityHeaders(true);

$GLOBALS['vitacity_api_started_at'] = microtime(true);
$GLOBALS['vitacity_api_timing_logged'] = false;

function vitacityApiDurationMs(): float
{
    $startedAt = (float) ($GLOBALS['vitacity_api_started_at'] ?? microtime(true));
    return round((microtime(true) - $startedAt) * 1000, 2);
}

function vitacityLogApiTiming(array $payload = []): void
{
    if (($GLOBALS['vitacity_api_timing_logged'] ?? false) === true) {
        return;
    }

    $GLOBALS['vitacity_api_timing_logged'] = true;
    $status = http_response_code() ?: 200;
    $duration = vitacityApiDurationMs();
    if (!headers_sent()) {
        header('X-Response-Time-Ms: ' . $duration);
    }

    error_log('[VITACITY_API_TIMING] ' . json_encode([
        'method' => $_SERVER['REQUEST_METHOD'] ?? null,
        'uri' => parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: null,
        'status' => $status,
        'duration_ms' => $duration,
    ] + $payload, JSON_UNESCAPED_SLASHES));
}

register_shutdown_function(static function (): void {
    $error = error_get_last();
    if (is_array($error)) {
        vitacityLogApiTiming([
            'shutdown_error' => $error['message'] ?? 'fatal_error',
            'file' => $error['file'] ?? null,
            'line' => $error['line'] ?? null,
        ]);

        $fatalTypes = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
        if (in_array((int) ($error['type'] ?? 0), $fatalTypes, true)) {
            vitacityEmergencyJson('Server error.', 500);
        }
        return;
    }

    vitacityLogApiTiming();
});

function vitacityAllowedOrigins(): array
{
    $origins = [];

    $appUrl = vitacityAppUrl();
    if ($appUrl !== '') {
        $scheme = (string) parse_url($appUrl, PHP_URL_SCHEME);
        $host = (string) parse_url($appUrl, PHP_URL_HOST);
        $port = parse_url($appUrl, PHP_URL_PORT);
        if ($scheme !== '' && $host !== '') {
            $origins[] = $scheme . '://' . $host . ($port ? ':' . $port : '');
        }
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    if ($host !== '') {
        $origins[] = $scheme . '://' . $host;
    }

    return array_values(array_unique(array_filter($origins)));
}

function vitacityApplyCorsHeaders(array $methods = ['GET', 'POST', 'OPTIONS'], array $headers = ['Content-Type', 'X-CSRF-Token']): void
{
    if (headers_sent()) {
        return;
    }

    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin !== '' && in_array($origin, vitacityAllowedOrigins(), true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }

    header('Access-Control-Allow-Methods: ' . implode(', ', $methods));
    header('Access-Control-Allow-Headers: ' . implode(', ', $headers));
}

function vitacityMaskSensitive($value)
{
    if (is_array($value)) {
        $masked = [];
        foreach ($value as $key => $val) {
            $lowerKey = is_string($key) ? strtolower($key) : $key;
            if (in_array($lowerKey, ['password', 'password_hash', '_csrf', 'csrf', 'token', 'session'], true)) {
                $masked[$key] = '***';
                continue;
            }
            $masked[$key] = vitacityMaskSensitive($val);
        }
        return $masked;
    }
    return $value;
}

function vitacityLogApi(string $stage, array $payload): void
{
    $entry = [
        'stage' => $stage,
        'method' => $_SERVER['REQUEST_METHOD'] ?? null,
        'uri' => parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: null,
    ] + $payload;
    error_log('[VITACITY_API] ' . json_encode($entry, JSON_UNESCAPED_SLASHES));
}

function vitacityPasswordHashCost(): int
{
    $cost = (int) vitacityConfig('PASSWORD_HASH_COST', '10');
    if ($cost < 8) {
        return 8;
    }
    if ($cost > 12) {
        return 12;
    }
    return $cost;
}
function vitacityApplyApiRateLimit(?string $scope = null, ?int $maxAttempts = null, ?int $windowSeconds = null): void
{
    global $db;

    if (PHP_SAPI === 'cli') {
        return;
    }

    $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'OPTIONS') {
        return;
    }

    $scope ??= 'api:' . trim((string) ($_SERVER['SCRIPT_NAME'] ?? 'unknown'));
    $maxAttempts ??= $method === 'GET' ? 240 : 90;
    $windowSeconds ??= 60;
    adminApplyRateLimit($db, $scope, $maxAttempts, $windowSeconds, adminCurrentIp());
}

function getJSONInput(): array
{
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '', true);

    return is_array($data) ? $data : [];
}

function sendJSON($data, int $code = 200): void
{
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        $code = 500;
        $data = [
            'success' => false,
            'message' => 'JSON encoding failed.',
            'data' => [],
        ];
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    vitacityClearOutputBuffers();
    http_response_code($code);
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
    }
    vitacityLogApi('response', ['status' => $code, 'payload_bytes' => strlen((string) $json)]);
    vitacityLogApiTiming([
        'payload_bytes' => strlen((string) $json),
    ]);
    echo $json;
    exit;
}

function sendSuccess(string $message, array $data = [], int $code = 200): void
{
    sendJSON([
        'success' => true,
        'message' => $message,
        'data' => $data,
    ], $code);
}

function sendError(string $message, int $code = 400, array $data = []): void
{
    sendJSON([
        'success' => false,
        'message' => $message,
        'data' => $data,
    ], $code);
}

vitacityApplyCorsHeaders();
vitacityApplyApiRateLimit();

class Database
{
    public static function fetchOne(string $sql, array $params = [])
    {
        global $db;
        return adminFetchOne($db, $sql, $params);
    }

    public static function fetchAll(string $sql, array $params = [])
    {
        global $db;
        return adminFetchAll($db, $sql, $params);
    }

    public static function execute(string $sql, array $params = [])
    {
        global $db;
        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public static function lastInsertId()
    {
        global $db;
        return $db->lastInsertId();
    }
}


