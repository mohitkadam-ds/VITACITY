<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
error_log('API HIT: /api/admin/alerts.php');

$requiredRoles = ['super_admin', 'traffic_officer', 'support_staff'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/page_data.php';

try {
    $action = $_GET['action'] ?? 'fetch';

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $payload = getJSONInput();
        $action = $payload['action'] ?? $action;

        if ($action === 'mark_read') {
            $alertId = (int) ($payload['id'] ?? 0);
            if ($alertId <= 0) {
                sendJSON(['status' => 'error', 'message' => 'Invalid alert id'], 400);
            }

            adminExec($db, 'UPDATE admin_alerts SET status = "read", updated_at = NOW() WHERE id = :id', ['id' => $alertId]);
            adminLog($db, 'alert_marked_read', 'Alert marked as read', ['alert_id' => $alertId]);
            adminCacheDelete(adminPageCacheKey('alerts:snapshot:v1'));
            sendJSON(['status' => 'success']);
        }
    }

    if ($action === 'count') {
        $snapshot = adminAlertsSnapshot($db, ($_GET['refresh'] ?? '0') === '1');
        sendJSON(['status' => 'success', 'count' => (int) ($snapshot['unread_count'] ?? 0)]);
    }

    if ($action === 'fetch') {
        sendJSON(adminAlertsData($db, [
            'severity' => $_GET['severity'] ?? 'all',
            'status' => $_GET['status'] ?? 'all',
            'type' => $_GET['type'] ?? 'all',
        ]));
    }

    sendJSON(['status' => 'error', 'message' => 'Unsupported action'], 400);
} catch (Throwable $e) {
    error_log('[ADMIN_API_ERROR] alerts.php: ' . $e->getMessage());
    sendJSON(['status' => 'error', 'message' => 'Alerts API failed.'], 500);
}
