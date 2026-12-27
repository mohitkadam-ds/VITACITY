<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
error_log('API HIT: /api/admin/live_status.php');

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/page_data.php';

try {
    sendJSON(adminLiveStatusData($db, ($_GET['refresh'] ?? '0') === '1'));
} catch (Throwable $e) {
    error_log('[ADMIN_API_ERROR] live_status.php: ' . $e->getMessage());
    sendJSON(['status' => 'error', 'message' => 'Live status API failed.', 'zones' => []], 500);
}
