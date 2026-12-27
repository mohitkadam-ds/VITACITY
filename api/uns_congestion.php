<?php
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/../uns/engine/analytics_engine.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

try {
    $engine = UNSAnalyticsEngine::fromGlobals();
    $snapshots = $engine->getZoneSnapshots();
    $latest = $engine->latestCongestionRows();

    $zones = [];
    foreach ($snapshots as $zoneId => $snapshot) {
        $current = $latest[$zoneId] ?? [];
        $zones[] = [
            'zone_id' => $zoneId,
            'zone_name' => $snapshot['zone_name'],
            'latitude' => $snapshot['latitude'],
            'longitude' => $snapshot['longitude'],
            'congestion_level' => strtolower((string) ($current['congestion_level'] ?? $snapshot['stored_congestion_level'] ?? 'low')),
            'current_density' => isset($current['density']) ? intval($current['density']) : intval($snapshot['gps_density']),
            'historical_density' => 0
        ];
    }

    sendJSON([
        'success' => true,
        'zones' => $zones
    ]);
} catch (Throwable $e) {
    error_log('UNS congestion error: ' . $e->getMessage());
    sendJSON([
        'success' => false,
        'error' => 'Failed to load congestion data',
        'zones' => []
    ], 500);
}
