<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
error_log('API HIT: /api/admin/vehicle_lookup.php');

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/page_data.php';

try {
    $type = strtolower(trim((string) ($_GET['type'] ?? 'auto')));
    $query = trim((string) ($_GET['query'] ?? ''));

    if ($query === '') {
        sendJSON(['status' => 'success', 'vehicle' => null, 'bookings' => [], 'violations' => [], 'payments' => []]);
    }

    sendJSON(adminVehicleLookupData($db, $type, $query, ($_GET['refresh'] ?? '0') === '1'));
} catch (Throwable $e) {
    error_log('[ADMIN_API_ERROR] vehicle_lookup.php: ' . $e->getMessage());
    sendJSON(['status' => 'error', 'message' => 'Vehicle lookup API failed.', 'vehicle' => null, 'bookings' => [], 'violations' => [], 'payments' => []], 500);
}
