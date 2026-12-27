<?php
require_once __DIR__ . '/db.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

try {
    $history = adminFetchAll($db, "SELECT zone_id, timestamp, congestion_level, density, source FROM zone_congestion WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY timestamp DESC LIMIT 200");

    $incidents = adminTableExists($db, 'traffic_incidents')
        ? adminFetchAll($db, "SELECT zone_id, timestamp, description, severity, incident_type FROM traffic_incidents WHERE timestamp >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY timestamp DESC LIMIT 120")
        : [];

    $decisions = adminTableExists($db, 'uns_decisions')
        ? adminFetchAll($db, "SELECT id, zone_id, decision_timestamp, predicted_for, congestion_level, confidence_score, predicted_occupancy_percent, action_status FROM uns_decisions WHERE decision_timestamp >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY decision_timestamp DESC LIMIT 160")
        : [];

    $predictions = adminTableExists($db, 'ai_predictions')
        ? adminFetchAll($db, "SELECT zone_id, predicted_at, prediction_for, predicted_congestion_level, confidence_score, predicted_occupancy_percent FROM ai_predictions WHERE predicted_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY predicted_at DESC LIMIT 160")
        : [];

    $feedback = adminTableExists($db, 'uns_feedback_loop')
        ? adminFetchAll($db, "SELECT decision_id, zone_id, evaluation_timestamp, predicted_congestion_level, actual_congestion_level, error_margin, reinforcement_score FROM uns_feedback_loop WHERE evaluation_timestamp >= DATE_SUB(NOW(), INTERVAL 7 DAY) ORDER BY evaluation_timestamp DESC LIMIT 160")
        : [];

    sendJSON([
        'success' => true,
        'history' => $history ?: [],
        'incidents' => $incidents ?: [],
        'predictions' => $predictions ?: [],
        'decisions' => $decisions ?: [],
        'feedback_loop' => $feedback ?: []
    ]);
} catch (Throwable $e) {
    error_log('UNS history error: ' . $e->getMessage());
    sendJSON([
        'success' => false,
        'error' => 'Failed to load UNS history',
        'history' => [],
        'incidents' => [],
        'predictions' => [],
        'decisions' => [],
        'feedback_loop' => []
    ], 500);
}
