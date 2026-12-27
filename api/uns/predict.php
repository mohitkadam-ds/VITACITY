<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/uns_orchestrator.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['status' => 'success', 'success' => true, 'data' => []]);
}

$hybridMode =
    (($_GET['hybrid'] ?? '') === '1')
    || (strtolower((string) ($_GET['mode'] ?? '')) === 'hybrid')
    || isset($_GET['lat']) || isset($_GET['latitude']);

$engine = UNSAnalyticsEngine::fromGlobals();

if ($hybridMode) {
    try {
        $lat = isset($_GET['lat']) ? (float) $_GET['lat'] : (isset($_GET['latitude']) ? (float) $_GET['latitude'] : null);
        $lng = isset($_GET['lng']) ? (float) $_GET['lng'] : (isset($_GET['longitude']) ? (float) $_GET['longitude'] : null);
        $zoneInput = trim((string) ($_GET['zone'] ?? $_GET['zone_id'] ?? ''));

        $zoneId = $zoneInput;
        $zoneName = $zoneInput;

        if ($zoneInput === '' && $lat !== null && $lng !== null) {
            $nearestZone = unsNearestZone($conn, $lat, $lng);
            if ($nearestZone) {
                $zoneId = (string) ($nearestZone['id'] ?? '');
                $zoneName = (string) ($nearestZone['name'] ?? $zoneId);
            }
        } elseif ($zoneInput !== '' && unsTableExists($conn, 'zones')) {
            $zoneRow = adminFetchOne($conn, 'SELECT id, name FROM zones WHERE id = :id LIMIT 1', ['id' => $zoneInput]);
            if ($zoneRow) {
                $zoneId = (string) $zoneRow['id'];
                $zoneName = (string) $zoneRow['name'];
            }
        }

        $recentDecisions = $engine->getRecentDecisions(120, $zoneId !== '' ? $zoneId : null);
        $decision = $recentDecisions[0] ?? null;
        if (!$decision || strtotime((string) ($decision['decision_timestamp'] ?? '1970-01-01')) < (time() - 600)) {
            $run = (new UNSOrchestrator($engine))->run();
            $zoneDecisions = $engine->getRecentDecisions(120, $zoneId !== '' ? $zoneId : null);
            $decision = $zoneDecisions[0] ?? null;
        }

        $fallbackDensity = 0;
        $fallbackSpeed = null;
        if (unsTableExists($conn, 'user_gps_logs')) {
            $sql = "SELECT COUNT(*) AS users_count, AVG(speed) AS avg_speed FROM user_gps_logs WHERE consent_flag = 1 AND timestamp >= DATE_SUB(NOW(), INTERVAL 10 MINUTE)";
            $params = [];
            if ($lat !== null && $lng !== null) {
                $sql .= ' AND latitude BETWEEN :min_lat AND :max_lat AND longitude BETWEEN :min_lng AND :max_lng';
                $params['min_lat'] = $lat - 0.02;
                $params['max_lat'] = $lat + 0.02;
                $params['min_lng'] = $lng - 0.02;
                $params['max_lng'] = $lng + 0.02;
            }
            $row = adminFetchOne($conn, $sql, $params) ?: ['users_count' => 0, 'avg_speed' => null];
            $fallbackDensity = (int) ($row['users_count'] ?? 0);
            $fallbackSpeed = isset($row['avg_speed']) ? (float) $row['avg_speed'] : null;
        }
        $rule = unsRuleCongestion($fallbackSpeed, $fallbackDensity);

        $source = 'rule';
        $congestion = $rule['congestion'];
        $confidence = (float) $rule['confidence'];
        $recommendedActions = [];

        if ($decision) {
            $source = 'decision_agent';
            $congestion = strtolower((string) ($decision['congestion_level'] ?? $congestion));
            $confidence = (float) ($decision['confidence_score'] ?? $confidence);
            $recommendedActions = json_decode((string) ($decision['recommended_actions'] ?? '[]'), true);
            if (!is_array($recommendedActions)) {
                $recommendedActions = [];
            }
        }

        $bestAlternative = $zoneId !== '' ? $engine->findAlternativeZone($zoneId) : null;

        unsJsonResponse([
            'success' => true,
            'status' => 'success',
            'zone' => $zoneName !== '' ? $zoneName : ($zoneId !== '' ? $zoneId : 'citywide'),
            'congestion' => $congestion,
            'confidence' => round($confidence, 4),
            'source' => $source,
            'data' => [
                'zone' => $zoneName !== '' ? $zoneName : ($zoneId !== '' ? $zoneId : 'citywide'),
                'zone_id' => $zoneId !== '' ? $zoneId : null,
                'congestion' => $congestion,
                'confidence' => round($confidence, 4),
                'source' => $source,
                'decision' => $decision,
                'rule' => [
                    'congestion' => $rule['congestion'],
                    'confidence' => $rule['confidence'],
                    'users_count' => $fallbackDensity,
                    'avg_speed' => $fallbackSpeed
                ],
                'recommended_actions' => $recommendedActions,
                'alternative_zone' => $bestAlternative
            ]
        ]);
    } catch (Throwable $e) {
        error_log('UNS hybrid predict error [api/uns/predict.php]: ' . $e->getMessage());
        unsJsonResponse([
            'status' => 'error',
            'success' => false,
            'message' => 'Failed to compute hybrid prediction.',
            'error' => $e->getMessage(),
            'data' => []
        ], 500);
    }
}

try {
    if (!unsTableExists($conn, 'ai_predictions')) {
        unsJsonResponse([
            'status' => 'success',
            'success' => true,
            'zone_id' => $_GET['zone_id'] ?? null,
            'hours' => max(1, min(6, intval($_GET['hours'] ?? 3))),
            'data' => [],
            'predictions' => []
        ]);
    }

    $zoneId = $_GET['zone_id'] ?? null;
    $hoursAhead = max(1, min(6, intval($_GET['hours'] ?? 3)));

    if (unsPredictionsNeedRefresh($conn, $hoursAhead)) {
        (new UNSOrchestrator($engine))->run();
    }

    $predictions = unsNormalizePredictions($engine->getLatestPredictions($zoneId, $hoursAhead));
    $latestDecision = null;
    if ($zoneId) {
        $rows = $engine->getRecentDecisions(1, (string) $zoneId);
        $latestDecision = $rows[0] ?? null;
    }

    unsJsonResponse([
        'status' => 'success',
        'success' => true,
        'zone_id' => $zoneId,
        'hours' => $hoursAhead,
        'latest_decision' => $latestDecision,
        'data' => $predictions,
        'predictions' => $predictions
    ]);
} catch (Throwable $e) {
    error_log('UNS predict API error [api/uns/predict.php]: ' . $e->getMessage());
    unsJsonResponse([
        'status' => 'error',
        'success' => false,
        'message' => 'Failed to load predictions.',
        'error' => $e->getMessage(),
        'data' => []
    ], 500);
}
