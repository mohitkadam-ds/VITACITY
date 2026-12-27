<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/analytics_engine.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['status' => 'success', 'success' => true, 'data' => []]);
}

try {
    $engine = UNSAnalyticsEngine::fromGlobals();
    $zoneId = trim((string) ($_GET['zone_id'] ?? ''));
    $limit = max(1, min(100, intval($_GET['limit'] ?? 20)));

    $actions = $engine->getRecentActions($zoneId !== '' ? $zoneId : null, $limit);
    $alerts = $engine->getActiveAlerts($zoneId !== '' ? $zoneId : null, $limit);
    $decisions = $engine->getRecentDecisions($limit, $zoneId !== '' ? $zoneId : null);

    $enrichedDecisions = array_map(static function (array $decision): array {
        $decision['recommended_actions'] = json_decode((string) ($decision['recommended_actions'] ?? '[]'), true);
        if (!is_array($decision['recommended_actions'])) {
            $decision['recommended_actions'] = [];
        }
        $decision['anomaly_flags'] = json_decode((string) ($decision['anomaly_flags'] ?? '[]'), true);
        if (!is_array($decision['anomaly_flags'])) {
            $decision['anomaly_flags'] = [];
        }
        return $decision;
    }, $decisions);

    unsJsonResponse([
        'status' => 'success',
        'success' => true,
        'data' => [
            'actions' => $actions,
            'alerts' => $alerts,
            'decisions' => $enrichedDecisions
        ],
        'actions' => $actions,
        'alerts' => $alerts,
        'decisions' => $enrichedDecisions,
        'generated_at' => date('Y-m-d H:i:s')
    ]);
} catch (Throwable $e) {
    error_log('UNS actions API error [api/uns/actions.php]: ' . $e->getMessage());
    unsJsonResponse([
        'status' => 'error',
        'success' => false,
        'message' => 'Failed to load UNS actions.',
        'error' => $e->getMessage(),
        'data' => []
    ], 500);
}
