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

    $incidents = $engine->getRecentIncidents($zoneId !== '' ? $zoneId : null, $limit);
    $alerts = $engine->getActiveAlerts($zoneId !== '' ? $zoneId : null, $limit);
    $feedback = $engine->getRecentFeedback($limit, $zoneId !== '' ? $zoneId : null);

    unsJsonResponse([
        'status' => 'success',
        'success' => true,
        'data' => [
            'incidents' => $incidents,
            'alerts' => $alerts,
            'feedback_loop' => $feedback
        ],
        'incidents' => $incidents,
        'alerts' => $alerts,
        'feedback_loop' => $feedback
    ]);
} catch (Throwable $e) {
    error_log('UNS incidents API error [api/uns/incidents.php]: ' . $e->getMessage());
    unsJsonResponse([
        'status' => 'error',
        'success' => false,
        'message' => 'Failed to load incidents.',
        'error' => $e->getMessage(),
        'data' => []
    ], 500);
}
