<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../uns/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/analytics_engine.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['success' => true, 'status' => 'success', 'data' => []]);
}

$user = vitacityRequireUser();
$userId = (string) ($user['id'] ?? '');

if ($userId === '') {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'Authentication required.',
        'data' => []
    ], 401);
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'POST required.',
        'data' => []
    ], 405);
}

$engine = UNSAnalyticsEngine::fromGlobals();
$engine->ensureAgenticTables();

$input = getJSONInput();
$consentFlag = array_key_exists('consent_flag', $input)
    ? filter_var($input['consent_flag'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
    : true;
$consent = $consentFlag !== false;

if (!$consent) {
    unsJsonResponse([
        'success' => true,
        'status' => 'success',
        'message' => 'GPS consent denied by user. Stream acknowledged.',
        'data' => [
            'consent_flag' => false,
            'stored' => false
        ]
    ]);
}

$latitude = isset($input['latitude']) ? (float) $input['latitude'] : null;
$longitude = isset($input['longitude']) ? (float) $input['longitude'] : null;
$speed = isset($input['speed']) ? (float) $input['speed'] : null;
$timestampInput = trim((string) ($input['timestamp'] ?? ''));

if ($latitude === null || $longitude === null || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'Valid latitude and longitude are required.',
        'data' => []
    ], 400);
}

$recordedAt = date('Y-m-d H:i:s');
if ($timestampInput !== '') {
    $parsed = strtotime($timestampInput);
    if ($parsed !== false) {
        $recordedAt = date('Y-m-d H:i:s', $parsed);
    }
}

$zone = unsNearestZone($conn, $latitude, $longitude);
$zoneId = (string) ($zone['id'] ?? '');
$zoneName = (string) ($zone['name'] ?? '');

$insert = $conn->prepare("INSERT INTO user_gps_logs (user_id, latitude, longitude, speed, zone_id, timestamp, consent_flag) VALUES (:user_id, :latitude, :longitude, :speed, :zone_id, :timestamp, :consent_flag)");
$insert->execute([
    'user_id' => $userId,
    'latitude' => $latitude,
    'longitude' => $longitude,
    'speed' => $speed,
    'zone_id' => $zoneId !== '' ? $zoneId : null,
    'timestamp' => $recordedAt,
    'consent_flag' => 1
]);
$gpsLogId = (int) $conn->lastInsertId();

if (unsTableExists($conn, 'user_locations')) {
    adminExec($conn, 'INSERT INTO user_locations (id, user_id, zone_id, latitude, longitude, speed, timestamp) VALUES (:id, :user_id, :zone_id, :latitude, :longitude, :speed, :timestamp)', [
        'id' => $engine->uuid(),
        'user_id' => $userId,
        'zone_id' => $zoneId !== '' ? $zoneId : null,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'speed' => $speed,
        'timestamp' => $recordedAt
    ]);
}

if (unsTableExists($conn, 'user_live_locations')) {
    $existingLive = adminFetchOne($conn, 'SELECT id FROM user_live_locations WHERE user_id = :user_id LIMIT 1', ['user_id' => $userId]);
    adminExec($conn, 'INSERT INTO user_live_locations (id, user_id, latitude, longitude, speed, recorded_at) VALUES (:id, :user_id, :latitude, :longitude, :speed, :recorded_at) ON DUPLICATE KEY UPDATE latitude = VALUES(latitude), longitude = VALUES(longitude), speed = VALUES(speed), recorded_at = VALUES(recorded_at)', [
        'id' => $existingLive['id'] ?? $engine->uuid(),
        'user_id' => $userId,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'speed' => $speed,
        'recorded_at' => $recordedAt
    ]);
}

if (unsTableExists($conn, 'uns_logs')) {
    adminExec($conn, 'INSERT INTO uns_logs (user_id, latitude, longitude, speed, recorded_at) VALUES (:user_id, :latitude, :longitude, :speed, :recorded_at)', [
        'user_id' => $userId,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'speed' => $speed,
        'recorded_at' => $recordedAt
    ]);
}

$density = 0;
$congestionLevel = 'low';
if ($zoneId !== '' && unsTableExists($conn, 'user_gps_logs')) {
    $densityRow = adminFetchOne($conn, 'SELECT COUNT(DISTINCT user_id) AS density, AVG(speed) AS avg_speed FROM user_gps_logs WHERE zone_id = :zone_id AND consent_flag = 1 AND timestamp >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)', ['zone_id' => $zoneId]);
    $density = (int) ($densityRow['density'] ?? 0);
    $avgSpeed = isset($densityRow['avg_speed']) ? (float) $densityRow['avg_speed'] : null;

    if ($density >= 20 || ($avgSpeed !== null && $avgSpeed < 12 && $density >= 8)) {
        $congestionLevel = 'high';
    } elseif ($density >= 10 || ($avgSpeed !== null && $avgSpeed < 20)) {
        $congestionLevel = 'medium';
    }

    if (unsTableExists($conn, 'zone_congestion')) {
        adminExec($conn, 'INSERT INTO zone_congestion (id, zone_id, density, congestion_level, source, timestamp) VALUES (:id, :zone_id, :density, :congestion_level, :source, :timestamp)', [
            'id' => $engine->uuid(),
            'zone_id' => $zoneId,
            'density' => $density,
            'congestion_level' => $congestionLevel,
            'source' => 'gps_stream',
            'timestamp' => $recordedAt
        ]);
    }

    if (unsTableExists($conn, 'zones')) {
        adminExec($conn, 'UPDATE zones SET congestion_level = :congestion_level, updated_at = :updated_at WHERE id = :zone_id', [
            'zone_id' => $zoneId,
            'congestion_level' => ucfirst($congestionLevel),
            'updated_at' => $recordedAt
        ]);
    }
}

unsJsonResponse([
    'success' => true,
    'status' => 'success',
    'message' => 'GPS stream ingested successfully.',
    'data' => [
        'id' => $gpsLogId,
        'user_id' => $userId,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'speed' => $speed,
        'zone_id' => $zoneId !== '' ? $zoneId : null,
        'zone_name' => $zoneName !== '' ? $zoneName : null,
        'distance_km' => $zone['distance_km'] ?? null,
        'timestamp' => $recordedAt,
        'consent_flag' => true,
        'density' => $density,
        'congestion_level' => $congestionLevel
    ]
]);
