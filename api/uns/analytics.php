<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/uns_orchestrator.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    unsJsonResponse(['status' => 'success', 'success' => true, 'data' => []]);
}

try {
    $engine = UNSAnalyticsEngine::fromGlobals();
    $hours = max(1, min(6, intval($_GET['hours'] ?? 3)));

    $shouldRefresh = (($_GET['refresh'] ?? '') === '1') || unsPredictionsNeedRefresh($conn, $hours);
    $runResult = null;
    if ($shouldRefresh) {
        $runResult = (new UNSOrchestrator($engine))->run();
    }

    $zoneSnapshots = array_values($engine->getZoneSnapshots());
    $latestCongestion = array_values($engine->latestCongestionRows());
    $predictions = unsNormalizePredictions($engine->getLatestPredictions(null, $hours));
    $decisions = $engine->getRecentDecisions(40);
    $feedback = $engine->getRecentFeedback(40);
    $incidents = $engine->getRecentIncidents(null, 20);
    $actions = $engine->getRecentActions(null, 20);
    $alerts = $engine->getActiveAlerts(null, 20);

    $payload = [
        'zone_snapshots' => $zoneSnapshots,
        'latest_congestion' => $latestCongestion,
        'predictions' => $predictions,
        'decisions' => $decisions,
        'feedback_loop' => $feedback,
        'incidents' => $incidents,
        'actions' => $actions,
        'alerts' => $alerts,
        'agent_health' => $engine->decisionHealthSummary(),
        'orchestrator_run' => $runResult,
        'generated_at' => date('Y-m-d H:i:s')
    ];

    unsJsonResponse([
        'status' => 'success',
        'success' => true,
        'data' => $payload
    ] + $payload);
} catch (Throwable $e) {
    error_log('UNS analytics API error [api/uns/analytics.php]: ' . $e->getMessage());
    unsJsonResponse([
        'status' => 'error',
        'success' => false,
        'message' => 'Failed to load UNS analytics.',
        'error' => $e->getMessage(),
        'data' => []
    ], 500);
}
