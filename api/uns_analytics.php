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

    $trend = adminTableExists($db, 'user_gps_logs')
        ? adminFetchAll($db, "SELECT HOUR(timestamp) AS hour, COUNT(*) AS density FROM user_gps_logs WHERE consent_flag = 1 AND timestamp >= CURDATE() GROUP BY HOUR(timestamp) ORDER BY hour")
        : [];

    $peak = $trend;
    usort($peak, static fn(array $a, array $b): int => ((int) ($b['density'] ?? 0)) <=> ((int) ($a['density'] ?? 0)));
    $peak = array_slice($peak, 0, 3);

    $speed = adminTableExists($db, 'user_gps_logs')
        ? adminFetchOne($db, "SELECT AVG(speed) AS avg_speed FROM user_gps_logs WHERE consent_flag = 1 AND speed IS NOT NULL AND timestamp >= DATE_SUB(NOW(), INTERVAL 1 HOUR)")
        : ['avg_speed' => 0];

    $zoneDensity = adminTableExists($db, 'user_gps_logs')
        ? adminFetchAll($db, "SELECT zone_id, COUNT(*) AS density FROM user_gps_logs WHERE consent_flag = 1 AND zone_id IS NOT NULL AND timestamp >= DATE_SUB(NOW(), INTERVAL 10 MINUTE) GROUP BY zone_id HAVING density > 5")
        : [];

    $alerts = [];
    foreach ($zoneDensity as $row) {
        $zoneName = adminFetchOne($db, 'SELECT name FROM zones WHERE id = :id LIMIT 1', ['id' => $row['zone_id']]);
        $alerts[] = [
            'zone_id' => $row['zone_id'],
            'zone_name' => $zoneName['name'] ?? $row['zone_id'],
            'message' => 'High congestion detected',
            'density' => intval($row['density']),
            'timestamp' => date('Y-m-d H:i:s')
        ];
    }

    $distribution = adminTableExists($db, 'user_gps_logs')
        ? adminFetchAll($db, "SELECT z.name AS area, COUNT(g.id) AS count FROM user_gps_logs g LEFT JOIN zones z ON CONVERT(g.zone_id USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(z.id USING utf8mb4) COLLATE utf8mb4_unicode_ci WHERE g.consent_flag = 1 AND g.timestamp >= DATE_SUB(NOW(), INTERVAL 1 HOUR) GROUP BY g.zone_id, z.name ORDER BY count DESC")
        : [];

    sendJSON([
        'success' => true,
        'trend' => $trend ?: [],
        'peak_times' => $peak ?: [],
        'avg_speed' => isset($speed['avg_speed']) ? round((float) $speed['avg_speed'], 2) : 0,
        'alerts' => $alerts,
        'area_distribution' => $distribution ?: [],
        'agent_health' => $engine->decisionHealthSummary()
    ]);
} catch (Throwable $e) {
    error_log('UNS analytics error: ' . $e->getMessage());
    sendJSON([
        'success' => false,
        'error' => 'Failed to load UNS analytics',
        'trend' => [],
        'peak_times' => [],
        'avg_speed' => 0,
        'alerts' => [],
        'area_distribution' => []
    ], 500);
}
