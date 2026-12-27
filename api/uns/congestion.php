<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/analytics_engine.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['status' => 'success', 'success' => true, 'data' => []]);
}

try {
    $engine = UNSAnalyticsEngine::fromGlobals();
    $snapshots = $engine->getZoneSnapshots();
    $latestCongestion = $engine->latestCongestionRows();
    $latestDecisions = [];
    foreach ($engine->getRecentDecisions(200) as $decision) {
        $zoneId = (string) ($decision['zone_id'] ?? '');
        if ($zoneId !== '' && !isset($latestDecisions[$zoneId])) {
            $latestDecisions[$zoneId] = $decision;
        }
    }

    $zones = [];
    foreach ($snapshots as $zoneId => $snapshot) {
        $decision = $latestDecisions[$zoneId] ?? null;
        $zones[] = [
            'zone_id' => $zoneId,
            'zone_name' => $snapshot['zone_name'],
            'latitude' => $snapshot['latitude'],
            'longitude' => $snapshot['longitude'],
            'occupancy_percent' => $snapshot['occupancy_percent'],
            'gps_density' => $snapshot['gps_density'],
            'avg_speed' => $snapshot['avg_speed'],
            'recent_bookings' => $snapshot['recent_bookings'],
            'recent_complaints' => $snapshot['recent_complaints'],
            'current_density' => isset($latestCongestion[$zoneId]['density']) ? intval($latestCongestion[$zoneId]['density']) : intval($snapshot['gps_density']),
            'congestion_level' => strtolower((string) ($latestCongestion[$zoneId]['congestion_level'] ?? $snapshot['stored_congestion_level'] ?? 'low')),
            'decision' => $decision ? [
                'decision_id' => intval($decision['id'] ?? 0),
                'predicted_for' => $decision['predicted_for'] ?? null,
                'predicted_congestion_level' => strtolower((string) ($decision['congestion_level'] ?? 'low')),
                'confidence_score' => isset($decision['confidence_score']) ? floatval($decision['confidence_score']) : 0,
                'recommended_actions' => json_decode((string) ($decision['recommended_actions'] ?? '[]'), true)
            ] : null,
            'congestion' => $latestCongestion[$zoneId] ?? null
        ];
    }

    usort($zones, static function (array $a, array $b): int {
        return ($b['current_density'] <=> $a['current_density']);
    });

    unsJsonResponse([
        'status' => 'success',
        'success' => true,
        'data' => $zones,
        'zones' => $zones
    ]);
} catch (Throwable $e) {
    error_log('UNS congestion API error [api/uns/congestion.php]: ' . $e->getMessage());
    unsJsonResponse([
        'status' => 'error',
        'success' => false,
        'message' => 'Failed to load congestion data.',
        'error' => $e->getMessage(),
        'data' => []
    ], 500);
}
