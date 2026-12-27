<?php
require_once __DIR__ . '/engine/uns_orchestrator.php';

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $orchestrator = new UNSOrchestrator();
    $result = $orchestrator->run();

    if (PHP_SAPI === 'cli') {
        echo json_encode($result, JSON_PRETTY_PRINT) . PHP_EOL;
    } else {
        sendJSON(['success' => true, 'result' => $result]);
    }
}