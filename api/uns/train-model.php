<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../require_auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['success' => true, 'status' => 'success', 'data' => []]);
}

vitacityRequireUser();

function unsClusterLevel(int $density): string
{
    if ($density >= 30) {
        return 'high';
    }
    if ($density >= 12) {
        return 'medium';
    }
    return 'low';
}

function unsMergeLevels(string $a, string $b): string
{
    $weight = ['low' => 1, 'medium' => 2, 'high' => 3];
    return ($weight[$a] >= $weight[$b]) ? $a : $b;
}

function unsNearestCluster(array $clusters, float $lat, float $lng): ?array
{
    $nearest = null;
    $bestDistance = PHP_FLOAT_MAX;
    foreach ($clusters as $cluster) {
        $distance = unsHaversineKm($lat, $lng, (float) $cluster['latitude'], (float) $cluster['longitude']);
        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $nearest = $cluster + ['distance_km' => $distance];
        }
    }
    return $nearest;
}

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($method, ['GET', 'POST'], true)) {
    unsJsonResponse(['success' => false, 'status' => 'error', 'message' => 'Method not allowed.', 'data' => []], 405);
}

$mode = strtolower((string) ($_GET['mode'] ?? $_POST['mode'] ?? 'train'));
if (in_array($mode, ['preview', 'summary'], true)) {
    $clusters = adminFetchAll($conn, "
        SELECT cluster_id, latitude, longitude, density, created_at
        FROM uns_clusters
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ORDER BY density DESC, cluster_id ASC
    ");
    $predictions = adminFetchAll($conn, "
        SELECT zone, congestion_level, confidence, predicted_at
        FROM uns_predictions
        WHERE predicted_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ORDER BY predicted_at DESC
        LIMIT 200
    ");

    if (!$predictions && unsTableExists($conn, 'ai_predictions')) {
        $predictions = adminFetchAll($conn, "
            SELECT zone_id AS zone, predicted_congestion_level AS congestion_level, confidence_score AS confidence, predicted_at
            FROM ai_predictions
            WHERE predicted_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ORDER BY predicted_at DESC
            LIMIT 200
        ");
    }

    unsJsonResponse([
        'success' => true,
        'status' => 'success',
        'message' => 'Preview loaded.',
        'data' => [
            'clusters' => $clusters,
            'predictions' => $predictions
        ],
        'clusters' => $clusters,
        'predictions' => $predictions
    ]);
}

$hours = max(1, min(48, (int) ($_GET['hours'] ?? $_POST['hours'] ?? 24)));
$maxPoints = max(200, min(5000, (int) ($_GET['limit'] ?? $_POST['limit'] ?? 1500)));
$threshold = date('Y-m-d H:i:s', time() - ($hours * 3600));

$logs = [];
if (unsTableExists($conn, 'user_gps_logs')) {
    $logs = adminFetchAll($conn, "
        SELECT latitude, longitude, speed, timestamp AS recorded_at
        FROM user_gps_logs
        WHERE consent_flag = 1
          AND timestamp >= :threshold
        ORDER BY timestamp DESC
        LIMIT {$maxPoints}
    ", ['threshold' => $threshold]);
}

if (!$logs) {
    $logs = adminFetchAll($conn, "
        SELECT latitude, longitude, speed, recorded_at
        FROM uns_logs
        WHERE recorded_at >= :threshold
        ORDER BY recorded_at DESC
        LIMIT {$maxPoints}
    ", ['threshold' => $threshold]);
}

if (count($logs) < 6) {
    unsJsonResponse([
        'success' => true,
        'status' => 'success',
        'message' => 'Not enough GPS logs for model training.',
        'data' => [
            'clusters' => [],
            'predictions' => [],
            'trained_points' => count($logs)
        ]
    ]);
}

$points = array_map(static fn(array $row): array => [
    'latitude' => (float) $row['latitude'],
    'longitude' => (float) $row['longitude'],
    'speed' => isset($row['speed']) ? (float) $row['speed'] : null
], $logs);

$k = max(2, min(6, (int) round(sqrt(count($points) / 60))));
$centroids = [];
for ($i = 0; $i < $k; $i++) {
    $index = (int) floor(($i * count($points)) / $k);
    $centroids[] = [
        'latitude' => $points[$index]['latitude'],
        'longitude' => $points[$index]['longitude']
    ];
}

$assignments = [];
for ($iteration = 0; $iteration < 8; $iteration++) {
    $assignments = array_fill(0, $k, []);

    foreach ($points as $point) {
        $bestCluster = 0;
        $bestDistance = PHP_FLOAT_MAX;
        foreach ($centroids as $cid => $centroid) {
            $distance = unsHaversineKm($point['latitude'], $point['longitude'], $centroid['latitude'], $centroid['longitude']);
            if ($distance < $bestDistance) {
                $bestDistance = $distance;
                $bestCluster = $cid;
            }
        }
        $assignments[$bestCluster][] = $point;
    }

    foreach ($assignments as $cid => $clusterPoints) {
        if (!$clusterPoints) {
            continue;
        }
        $latSum = 0.0;
        $lngSum = 0.0;
        foreach ($clusterPoints as $point) {
            $latSum += $point['latitude'];
            $lngSum += $point['longitude'];
        }
        $centroids[$cid]['latitude'] = $latSum / count($clusterPoints);
        $centroids[$cid]['longitude'] = $lngSum / count($clusterPoints);
    }
}

$clusterRows = [];
foreach ($centroids as $cid => $centroid) {
    $density = count($assignments[$cid] ?? []);
    $clusterRows[] = [
        'cluster_id' => $cid + 1,
        'latitude' => round((float) $centroid['latitude'], 7),
        'longitude' => round((float) $centroid['longitude'], 7),
        'density' => $density,
        'congestion_level' => unsClusterLevel($density)
    ];
}

$conn->beginTransaction();
try {
    adminExec($conn, 'DELETE FROM uns_clusters WHERE created_at < DATE_SUB(NOW(), INTERVAL 7 DAY)');
    adminExec($conn, 'DELETE FROM uns_clusters');
    foreach ($clusterRows as $clusterRow) {
        adminExec($conn, "
            INSERT INTO uns_clusters (cluster_id, latitude, longitude, density, created_at)
            VALUES (:cluster_id, :latitude, :longitude, :density, NOW())
        ", [
            'cluster_id' => $clusterRow['cluster_id'],
            'latitude' => $clusterRow['latitude'],
            'longitude' => $clusterRow['longitude'],
            'density' => $clusterRow['density']
        ]);
    }

    $predictions = [];
    if (unsTableExists($conn, 'zones')) {
        $zones = adminFetchAll($conn, "SELECT id, name, latitude, longitude FROM zones WHERE status = 'active'");
        foreach ($zones as $zone) {
            $zLat = (float) $zone['latitude'];
            $zLng = (float) $zone['longitude'];
            $localPoints = array_filter($points, static fn(array $point): bool => unsHaversineKm($zLat, $zLng, $point['latitude'], $point['longitude']) <= 1.5);
            $userCount = count($localPoints);
            $speedValues = array_values(array_filter(array_map(static fn(array $p) => $p['speed'], $localPoints), static fn($v) => $v !== null));
            $avgSpeed = $speedValues ? (array_sum($speedValues) / count($speedValues)) : null;

            $rule = unsRuleCongestion($avgSpeed, $userCount);
            $nearestCluster = unsNearestCluster($clusterRows, $zLat, $zLng);
            $mlLevel = $nearestCluster ? unsClusterLevel((int) ($nearestCluster['density'] ?? 0)) : 'low';
            $congestion = unsMergeLevels($rule['congestion'], $mlLevel);

            $confidenceBase = 0.45 + min(0.45, ($userCount / 60));
            $confidence = round(max($confidenceBase, (float) $rule['confidence']), 2);

            adminExec($conn, "
                INSERT INTO uns_predictions (zone, congestion_level, confidence, predicted_at)
                VALUES (:zone, :congestion_level, :confidence, NOW())
            ", [
                'zone' => $zone['id'],
                'congestion_level' => $congestion,
                'confidence' => $confidence
            ]);

            $predictions[] = [
                'zone' => $zone['id'],
                'zone_name' => $zone['name'],
                'congestion_level' => $congestion,
                'confidence' => $confidence,
                'source' => 'ml',
                'avg_speed' => $avgSpeed !== null ? round($avgSpeed, 2) : null,
                'nearby_users' => $userCount
            ];
        }
    }

    $conn->commit();

    unsJsonResponse([
        'success' => true,
        'status' => 'success',
        'message' => 'Model trained successfully.',
        'data' => [
            'trained_points' => count($points),
            'clusters' => $clusterRows,
            'predictions' => $predictions,
            'model' => [
                'type' => 'kmeans + moving-average',
                'k' => $k,
                'hours' => $hours
            ]
        ],
        'clusters' => $clusterRows,
        'predictions' => $predictions
    ]);
} catch (Throwable $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }

    error_log('UNS train-model error: ' . $e->getMessage());
    unsJsonResponse([
        'success' => false,
        'status' => 'error',
        'message' => 'Failed to train model.',
        'data' => []
    ], 500);
}
