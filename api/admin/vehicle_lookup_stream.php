<?php
declare(strict_types=1);

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/page_data.php';

$type = strtolower(trim((string) ($_GET['type'] ?? 'auto')));
$query = trim((string) ($_GET['query'] ?? ''));
if ($query === '') {
    http_response_code(400);
    exit;
}

if (!headers_sent()) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache, no-transform');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');
}

$snapshot = adminVehicleLookupSnapshot($db, $type, $query, true);

echo "retry: 1000\n";
echo "event: tracking_update\n";
echo 'data: ' . json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";

if (function_exists('ob_get_level') && ob_get_level() > 0) {
    @ob_flush();
}
flush();
exit;
