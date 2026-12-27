<?php
declare(strict_types=1);

$requiredRoles = ['super_admin', 'traffic_officer', 'support_staff'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/dashboard_data.php';

if (!headers_sent()) {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache, no-transform');
    header('Connection: keep-alive');
    header('X-Accel-Buffering: no');
}

$snapshot = adminDashboardLiveSnapshot($db, true);
$payload = [
    'timestamp' => $snapshot['timestamp'] ?? date(DATE_ATOM),
    'revision' => $snapshot['revision'] ?? null,
    'changes' => [
        'metrics' => $snapshot['metrics'] ?? [],
        'alerts' => $snapshot['alerts'] ?? [],
        'complaints' => $snapshot['complaints'] ?? [],
    ],
];

echo "retry: 1000\n";
echo "event: city_update\n";
echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";

if (function_exists('ob_get_level') && ob_get_level() > 0) {
    @ob_flush();
}
flush();
exit;
