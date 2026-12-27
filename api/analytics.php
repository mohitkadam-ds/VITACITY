<?php
declare(strict_types=1);

/**
 * Administrative analytics endpoint.
 * GET /api/analytics.php
 */

$requiredRoles = ['super_admin', 'traffic_officer', 'support_staff'];
require_once __DIR__ . '/admin/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendError('Method not allowed.', 405);
}

try {
    $metrics = adminFetchOne("
        SELECT
            (SELECT COUNT(*) FROM bookings WHERE DATE(created_at) = CURDATE()) AS today_bookings,
            (SELECT COALESCE(SUM(total_cost), 0) FROM bookings WHERE DATE(actual_end) = CURDATE()) AS today_revenue,
            (SELECT COUNT(*) FROM complaints WHERE status IN ('open', 'in_progress')) AS open_complaints,
            (SELECT COUNT(*) FROM alerts WHERE status = 'active') AS active_alerts,
            (SELECT COUNT(*) FROM users) AS total_users,
            (SELECT COALESCE(SUM(reward_points), 0) FROM users) AS total_reward_points,
            (SELECT COUNT(*) FROM zones) AS total_zones,
            (SELECT COALESCE(SUM(total_slots), 0) FROM zones) AS total_slots
    ");

    $zoneStats = adminFetchAll("
        SELECT z.id, z.name, z.total_slots,
               COUNT(CASE WHEN ps.state = 'occupied' THEN 1 END) AS occupied,
               COUNT(CASE WHEN ps.state = 'available' THEN 1 END) AS available
        FROM zones z
        LEFT JOIN parking_slots ps ON ps.zone_id = z.id
        GROUP BY z.id, z.name, z.total_slots
        ORDER BY z.id
    ");

    $recentBookings = adminFetchAll("
        SELECT b.booking_code, b.created_at, z.name AS zone_name, u.full_name AS user_name
        FROM bookings b
        INNER JOIN zones z ON z.id = b.zone_id
        INNER JOIN users u ON u.id = b.user_id
        ORDER BY b.created_at DESC
        LIMIT 10
    ");

    $recentComplaints = adminFetchAll("
        SELECT c.complaint_code, c.type, c.created_at, z.name AS zone_name
        FROM complaints c
        LEFT JOIN zones z ON z.id = c.zone_id
        ORDER BY c.created_at DESC
        LIMIT 10
    ");

    $hourlyTrend = adminFetchAll("
        SELECT HOUR(created_at) AS hour, COUNT(*) AS booking_count
        FROM bookings
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        GROUP BY HOUR(created_at)
        ORDER BY hour
    ");

    $totalSlots = (int) ($metrics['total_slots'] ?? 0);
    $totalOccupied = array_sum(array_map(static fn(array $row): int => (int) $row['occupied'], $zoneStats));
    $overallOccupancy = $totalSlots > 0 ? round(($totalOccupied / $totalSlots) * 100, 2) : 0;

    sendJSON([
        'success' => true,
        'summary' => [
            'today_bookings' => (int) ($metrics['today_bookings'] ?? 0),
            'today_revenue' => (float) ($metrics['today_revenue'] ?? 0),
            'open_complaints' => (int) ($metrics['open_complaints'] ?? 0),
            'active_alerts' => (int) ($metrics['active_alerts'] ?? 0),
            'total_users' => (int) ($metrics['total_users'] ?? 0),
            'total_reward_points' => (int) ($metrics['total_reward_points'] ?? 0),
            'total_zones' => (int) ($metrics['total_zones'] ?? 0),
            'total_slots' => $totalSlots,
            'overall_occupancy' => $overallOccupancy,
        ],
        'zone_stats' => array_map(static function (array $zone): array {
            $total = (int) $zone['total_slots'];
            $occupied = (int) $zone['occupied'];
            return [
                'zone_id' => $zone['id'],
                'zone_name' => $zone['name'],
                'total_slots' => $total,
                'occupied' => $occupied,
                'available' => (int) $zone['available'],
                'occupancy_percent' => $total > 0 ? round(($occupied / $total) * 100, 2) : 0,
            ];
        }, $zoneStats),
        'recent_activity' => [
            'bookings' => array_map(static fn(array $row): array => [
                'code' => $row['booking_code'],
                'zone' => $row['zone_name'],
                'user' => $row['user_name'],
                'time' => $row['created_at'],
            ], $recentBookings),
            'complaints' => array_map(static fn(array $row): array => [
                'code' => $row['complaint_code'],
                'type' => $row['type'],
                'zone' => $row['zone_name'],
                'time' => $row['created_at'],
            ], $recentComplaints),
        ],
        'hourly_trend' => array_map(static fn(array $row): array => [
            'hour' => (int) $row['hour'],
            'bookings' => (int) $row['booking_count'],
        ], $hourlyTrend),
        'timestamp' => date('Y-m-d H:i:s'),
    ]);
} catch (Throwable $e) {
    error_log('Analytics error: ' . $e->getMessage());
    sendError('Failed to fetch analytics.', 500);
}