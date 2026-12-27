<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../require_auth.php';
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

$engine = UNSAnalyticsEngine::fromGlobals();
$engine->ensureAgenticTables();

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

if ($method === 'POST') {
    $input = getJSONInput();
    $latitude = isset($input['latitude']) ? (float) $input['latitude'] : null;
    $longitude = isset($input['longitude']) ? (float) $input['longitude'] : null;
    $speed = isset($input['speed']) ? (float) $input['speed'] : null;
    $timestamp = trim((string) ($input['timestamp'] ?? ''));
    $consent = array_key_exists('consent_flag', $input)
        ? filter_var($input['consent_flag'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
        : true;

    if ($consent === false) {
        unsJsonResponse([
            'success' => true,
            'status' => 'success',
            'message' => 'Consent denied. No GPS log saved.',
            'data' => ['consent_flag' => false]
        ]);
    }

    if ($latitude === null || $longitude === null || $latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        unsJsonResponse([
            'success' => false,
            'status' => 'error',
            'message' => 'Valid latitude and longitude are required.',
            'data' => []
        ], 400);
    }

    $recordedAt = date('Y-m-d H:i:s');
    if ($timestamp !== '') {
        $parsed = strtotime($timestamp);
        if ($parsed !== false) {
            $recordedAt = date('Y-m-d H:i:s', $parsed);
        }
    }

    $zone = unsNearestZone($conn, $latitude, $longitude);
    $zoneId = $zone['id'] ?? null;

    $stmt = $conn->prepare('INSERT INTO user_gps_logs (user_id, latitude, longitude, speed, zone_id, timestamp, consent_flag) VALUES (:user_id, :latitude, :longitude, :speed, :zone_id, :timestamp, :consent_flag)');
    $stmt->execute([
        'user_id' => $userId,
        'latitude' => $latitude,
        'longitude' => $longitude,
        'speed' => $speed,
        'zone_id' => $zoneId,
        'timestamp' => $recordedAt,
        'consent_flag' => 1
    ]);

    if (unsTableExists($conn, 'uns_logs')) {
        adminExec($conn, 'INSERT INTO uns_logs (user_id, latitude, longitude, speed, recorded_at) VALUES (:user_id, :latitude, :longitude, :speed, :recorded_at)', [
            'user_id' => $userId,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'speed' => $speed,
            'recorded_at' => $recordedAt
        ]);
    }

    unsJsonResponse([
        'success' => true,
        'status' => 'success',
        'message' => 'GPS log saved.',
        'data' => [
            'id' => (int) $conn->lastInsertId(),
            'user_id' => $userId,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'speed' => $speed,
            'timestamp' => $recordedAt,
            'zone' => $zone['id'] ?? null,
            'zone_name' => $zone['name'] ?? null,
            'distance_km' => $zone['distance_km'] ?? null,
            'consent_flag' => true
        ]
    ]);
}

if ($method === 'GET') {
    $minutes = max(1, min(240, (int) ($_GET['minutes'] ?? 30)));
    $limit = max(50, min(2500, (int) ($_GET['limit'] ?? 500)));
    $zoneId = trim((string) ($_GET['zone_id'] ?? ''));

    $threshold = date('Y-m-d H:i:s', time() - ($minutes * 60));
    $sql = 'SELECT id, user_id, latitude, longitude, speed, zone_id, timestamp, consent_flag FROM user_gps_logs WHERE consent_flag = 1 AND timestamp >= :threshold';
    $params = ['threshold' => $threshold];

    if ($zoneId !== '') {
        $sql .= ' AND zone_id = :zone_id';
        $params['zone_id'] = $zoneId;
    }

    $sql .= ' ORDER BY timestamp DESC LIMIT ' . (int) $limit;
    $rows = adminFetchAll($conn, $sql, $params);
    $heatmap = array_map(static function (array $row): array {
        $speed = isset($row['speed']) ? (float) $row['speed'] : 0.0;
        $intensity = max(0.2, min(1.0, 1.0 - ($speed / 80)));
        return [
            'id' => (int) $row['id'],
            'user_id' => $row['user_id'],
            'zone_id' => $row['zone_id'],
            'lat' => (float) $row['latitude'],
            'lng' => (float) $row['longitude'],
            'speed' => $speed,
            'recorded_at' => $row['timestamp'],
            'consent_flag' => (bool) ($row['consent_flag'] ?? 0),
            'intensity' => round($intensity, 3)
        ];
    }, $rows);

    unsJsonResponse([
        'success' => true,
        'status' => 'success',
        'data' => [
            'count' => count($heatmap),
            'points' => $heatmap
        ],
        'points' => $heatmap
    ]);
}

unsJsonResponse([
    'success' => false,
    'status' => 'error',
    'message' => 'Method not allowed.',
    'data' => []
], 405);
