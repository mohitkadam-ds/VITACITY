<?php
declare(strict_types=1);

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/admin/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function vitacityUnsSettingsDefaults(): array
{
    return [
        'gps_enabled' => true,
        'refresh_interval' => 12,
        'threshold' => 20,
        'api_endpoint' => '/VITACITY/api/uns_congestion.php',
        'preferences' => '',
    ];
}

function vitacityUnsReadSettings(string $path): array
{
    if (!is_file($path)) {
        return [];
    }

    $raw = @file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? array_intersect_key($decoded, array_flip(['gps_enabled', 'refresh_interval', 'threshold', 'api_endpoint', 'preferences'])) : [];
}

$settingsPath = __DIR__ . DIRECTORY_SEPARATOR . 'uns_settings.json';
$settings = array_merge(vitacityUnsSettingsDefaults(), vitacityUnsReadSettings($settingsPath));
$orsConfigured = trim((string) vitacityConfig('OPENROUTESERVICE_API_KEY', '')) !== '';
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'GET') {
    sendJSON($settings + [
        'ors_api_key_configured' => $orsConfigured,
        'csrf_token' => adminCsrfToken(),
    ]);
}

if ($method !== 'POST') {
    sendError('Method not allowed.', 405);
}

$input = getJSONInput();
if (!$input) {
    sendError('A JSON settings object is required.', 400);
}

$updated = $settings;
if (array_key_exists('gps_enabled', $input)) {
    if (!is_bool($input['gps_enabled'])) {
        sendError('gps_enabled must be a boolean.', 400);
    }
    $updated['gps_enabled'] = $input['gps_enabled'];
}

foreach (['refresh_interval' => [5, 60], 'threshold' => [5, 200]] as $key => [$minimum, $maximum]) {
    if (!array_key_exists($key, $input)) {
        continue;
    }
    if (!is_numeric($input[$key])) {
        sendError($key . ' must be numeric.', 400);
    }
    $updated[$key] = max($minimum, min($maximum, (int) $input[$key]));
}

if (array_key_exists('api_endpoint', $input)) {
    $endpoint = trim((string) $input['api_endpoint']);
    if (strlen($endpoint) > 150 || !preg_match('#^/VITACITY/api/[A-Za-z0-9_./-]+$#', $endpoint) || str_contains($endpoint, '..')) {
        sendError('api_endpoint must be a local VITACITY API path.', 400);
    }
    $updated['api_endpoint'] = $endpoint;
}

if (array_key_exists('preferences', $input)) {
    $preferences = trim((string) $input['preferences']);
    if (strlen($preferences) > 1000) {
        sendError('preferences must be 1000 characters or fewer.', 400);
    }
    $updated['preferences'] = $preferences;
}

$encoded = json_encode($updated, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if ($encoded === false || file_put_contents($settingsPath, $encoded . PHP_EOL, LOCK_EX) === false) {
    sendError('Could not save settings.', 500);
}

sendJSON([
    'success' => true,
    'message' => 'Settings saved.',
    'ors_api_key_configured' => $orsConfigured,
]);