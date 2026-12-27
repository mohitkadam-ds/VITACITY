<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
error_log('API HIT: /api/admin/map_data.php');

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/page_data.php';

try {
    $options = [
        'slot_limit' => $_GET['slot_limit'] ?? 300,
        'device_limit' => $_GET['device_limit'] ?? 160,
        'violation_limit' => $_GET['violation_limit'] ?? 60,
    ];

    sendJSON(adminMapData($db, $options, ($_GET['refresh'] ?? '0') === '1'));
} catch (Throwable $e) {
    error_log('[ADMIN_API_ERROR] map_data.php: ' . $e->getMessage());
    sendJSON([
        'status' => 'error',
        'message' => 'Map API failed.',
        'summary' => ['zones' => 0, 'slots' => 0, 'devices' => 0, 'offline_devices' => 0, 'violations' => 0],
        'meta' => ['generated_at' => date(DATE_ATOM)],
        'zones' => [],
        'slots' => [],
        'devices' => [],
        'violations' => [],
        'heatmap' => [],
    ], 500);
}
