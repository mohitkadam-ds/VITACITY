<?php
declare(strict_types=1);

$requiredRoles = ['super_admin', 'traffic_officer', 'support_staff'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/dashboard_data.php';

$forceRefresh = ($_GET['refresh'] ?? '0') === '1';
sendJSON([
    'status' => 'success',
    'snapshot' => adminDashboardLiveSnapshot($db, $forceRefresh),
]);