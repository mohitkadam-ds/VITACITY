<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../uns/engine/analytics_engine.php';

if (!headers_sent()) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache, no-transform');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');
}

try {
    $engine = UNSAnalyticsEngine::fromGlobals();
    $payload = [
        'timestamp' => date(DATE_ATOM),
        'health' => $engine->decisionHealthSummary(),
        'latest_decisions' => array_slice($engine->getRecentDecisions(20), 0, 10),
        'latest_congestion' => array_values($engine->latestCongestionRows()),
        'latest_feedback' => array_slice($engine->getRecentFeedback(20), 0, 10)
    ];

    echo "retry: 5000\n";
    echo "event: uns_update\n";
    echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";

    if (function_exists('ob_get_level') && ob_get_level() > 0) {
        @ob_flush();
    }
    flush();
    exit;
} catch (Throwable $e) {
    echo "retry: 15000\n";
    echo "event: uns_error\n";
    echo 'data: ' . json_encode(['message' => $e->getMessage()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    if (function_exists('ob_get_level') && ob_get_level() > 0) {
        @ob_flush();
    }
    flush();
    exit;
}
