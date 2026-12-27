<?php
declare(strict_types=1);

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/bootstrap.php';

$days = [];
for ($i = 13; $i >= 0; $i -= 1) {
    $days[] = date('Y-m-d', strtotime('-' . $i . ' days'));
}

$revenueRows = adminFetchAll($db, '
    SELECT DATE(COALESCE(payment_completed_at, booked_at, created_at)) AS day, COALESCE(SUM(total_cost),0) AS total
    FROM bookings
    WHERE COALESCE(payment_completed_at, booked_at, created_at) >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
    GROUP BY day ORDER BY day
');
$revenueMap = [];
foreach ($revenueRows as $row) {
    $revenueMap[$row['day']] = (float) $row['total'];
}

$violationRows = adminFetchAll($db, '
    SELECT DATE(detected_at) AS day, COUNT(*) AS total
    FROM parking_violation
    WHERE detected_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
    GROUP BY day ORDER BY day
');
$violationMap = [];
foreach ($violationRows as $row) {
    $violationMap[$row['day']] = (int) $row['total'];
}

$resolutionRows = adminFetchAll($db, '
    SELECT DATE(updated_at) AS day,
           SUM(CASE WHEN status = "resolved" THEN 1 ELSE 0 END) AS resolved_total,
           COUNT(*) AS total
    FROM complaints
    WHERE updated_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
    GROUP BY day ORDER BY day
');
$resolutionMap = [];
foreach ($resolutionRows as $row) {
    $total = (int) ($row['total'] ?? 0);
    $resolutionMap[$row['day']] = $total > 0 ? round(((int) $row['resolved_total'] / $total) * 100, 1) : 0.0;
}

$deviceHealth = adminFetchOne($db, '
    SELECT COUNT(*) AS total_devices,
           SUM(CASE WHEN connection_status = "offline" OR last_seen IS NULL OR last_seen < DATE_SUB(NOW(), INTERVAL 10 MINUTE) THEN 1 ELSE 0 END) AS offline_devices
    FROM iot_devices
');
$totalDevices = (int) ($deviceHealth['total_devices'] ?? 0);
$offlineDevices = (int) ($deviceHealth['offline_devices'] ?? 0);
$deviceHealthPercent = $totalDevices > 0 ? round((($totalDevices - $offlineDevices) / $totalDevices) * 100, 1) : 100.0;

$uptime = adminFetchOne($db, '
    SELECT ROUND(100 - (SUM(CASE WHEN connection_status = "offline" THEN 1 ELSE 0 END) / NULLIF(COUNT(*),0) * 100), 1) AS uptime_percent
    FROM iot_devices
');
$complaints = adminFetchOne($db, 'SELECT COUNT(*) AS total, SUM(CASE WHEN status = "resolved" THEN 1 ELSE 0 END) AS resolved_total FROM complaints');
$revenueTotal = adminFetchOne($db, 'SELECT COALESCE(SUM(total_cost),0) AS total FROM bookings WHERE payment_status = "paid"');
$violationsTotal = adminFetchOne($db, 'SELECT COUNT(*) AS total FROM parking_violation');
$comparison = adminFetchOne($db, '
    SELECT
        (SELECT COALESCE(SUM(total_cost), 0) FROM bookings WHERE DATE(COALESCE(payment_completed_at, booked_at, created_at)) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)) AS current_revenue,
        (SELECT COALESCE(SUM(total_cost), 0) FROM bookings WHERE DATE(COALESCE(payment_completed_at, booked_at, created_at)) BETWEEN DATE_SUB(CURDATE(), INTERVAL 13 DAY) AND DATE_SUB(CURDATE(), INTERVAL 7 DAY)) AS previous_revenue,
        (SELECT COUNT(*) FROM parking_violation WHERE DATE(detected_at) >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)) AS current_violations,
        (SELECT COUNT(*) FROM parking_violation WHERE DATE(detected_at) BETWEEN DATE_SUB(CURDATE(), INTERVAL 13 DAY) AND DATE_SUB(CURDATE(), INTERVAL 7 DAY)) AS previous_violations
');

$currentRevenue = (float) ($comparison['current_revenue'] ?? 0);
$previousRevenue = (float) ($comparison['previous_revenue'] ?? 0);
$currentViolations = (int) ($comparison['current_violations'] ?? 0);
$previousViolations = (int) ($comparison['previous_violations'] ?? 0);
$revenueGrowth = $previousRevenue > 0 ? round((($currentRevenue - $previousRevenue) / $previousRevenue) * 100, 1) : ($currentRevenue > 0 ? 100.0 : 0.0);
$violationGrowth = $previousViolations > 0 ? round((($currentViolations - $previousViolations) / $previousViolations) * 100, 1) : ($currentViolations > 0 ? 100.0 : 0.0);
$resolutionRate = (int) ($complaints['total'] ?? 0) > 0 ? round(((int) ($complaints['resolved_total'] ?? 0) / (int) $complaints['total']) * 100, 1) : 0.0;

sendJSON([
    'status' => 'success',
    'summary' => [
        'total_revenue' => (float) ($revenueTotal['total'] ?? 0),
        'violations_total' => (int) ($violationsTotal['total'] ?? 0),
        'complaint_resolution_rate' => $resolutionRate,
        'system_uptime' => (float) ($uptime['uptime_percent'] ?? 100),
        'device_health' => $deviceHealthPercent,
    ],
    'comparison' => [
        'current_revenue' => $currentRevenue,
        'previous_revenue' => $previousRevenue,
        'revenue_growth' => $revenueGrowth,
        'current_violations' => $currentViolations,
        'previous_violations' => $previousViolations,
        'violation_growth' => $violationGrowth,
    ],
    'trend' => [
        'days' => $days,
        'revenue' => array_map(static fn(string $day): float => $revenueMap[$day] ?? 0.0, $days),
        'violations' => array_map(static fn(string $day): int => $violationMap[$day] ?? 0, $days),
        'resolution_rate' => array_map(static fn(string $day): float => $resolutionMap[$day] ?? 0.0, $days),
    ],
]);
