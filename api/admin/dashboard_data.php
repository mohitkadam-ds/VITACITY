<?php
declare(strict_types=1);

function adminDashboardTodayWindow(): array
{
    $todayStart = date('Y-m-d 00:00:00');
    $tomorrowStart = date('Y-m-d 00:00:00', strtotime('+1 day'));
    $yesterdayStart = date('Y-m-d 00:00:00', strtotime('-1 day'));
    $weekStart = date('Y-m-d 00:00:00', strtotime('-6 days'));

    return [
        'today_start' => $todayStart,
        'tomorrow_start' => $tomorrowStart,
        'yesterday_start' => $yesterdayStart,
        'week_start' => $weekStart,
    ];
}

function adminDashboardHasPaymentCompletedAt(PDO $db): bool
{
    static $resolved = null;

    if ($resolved !== null) {
        return $resolved;
    }

    $resolved = adminColumnExists($db, 'bookings', 'payment_completed_at');
    return $resolved;
}

function adminDashboardCacheKey(string $suffix): string
{
    return 'admin:dashboard:' . $suffix;
}

function adminDashboardInvalidateCaches(): void
{
    adminCacheDelete(adminDashboardCacheKey('summary:v2'));
    adminCacheDelete(adminDashboardCacheKey('metric-snapshot:v2'));
    adminCacheDelete(adminDashboardCacheKey('live-snapshot:v2'));
}

function adminDashboardEnsureDemoData(PDO $db): void
{
    static $bootstrapped = false;

    if ($bootstrapped) {
        return;
    }
    $bootstrapped = true;

    if (!adminTableExists($db, 'users') || !adminTableExists($db, 'vehicles') || !adminTableExists($db, 'zones') || !adminTableExists($db, 'parking_slots') || !adminTableExists($db, 'bookings')) {
        return;
    }

    $seedState = adminCacheGet(adminDashboardCacheKey('seeded:v1'));
    if ($seedState === true) {
        return;
    }

    $usersCount = (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM users')['total'] ?? 0));
    $vehiclesCount = (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM vehicles')['total'] ?? 0));
    $zonesCount = (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM zones')['total'] ?? 0));
    $slotsCount = (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM parking_slots')['total'] ?? 0));
    $bookingsCount = (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM bookings')['total'] ?? 0));
    $complaintsCount = adminTableExists($db, 'complaints') ? (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM complaints')['total'] ?? 0)) : 0;
    $reportsCount = adminTableExists($db, 'parking_reports') ? (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM parking_reports')['total'] ?? 0)) : 0;
    $violationsCount = adminTableExists($db, 'parking_violation') ? (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM parking_violation')['total'] ?? 0)) : 0;

    if ($usersCount > 0 || $vehiclesCount > 0 || $zonesCount > 0 || $slotsCount > 0 || $bookingsCount > 0) {
        adminCacheSet(adminDashboardCacheKey('seeded:v1'), true, 300);
        return;
    }

    $paymentCompleted = adminDashboardHasPaymentCompletedAt($db);
    $users = [
        [
            'id' => '11111111-1111-1111-1111-111111111111',
            'email' => 'demo.operator@vitacity.local',
            'full_name' => 'Aarav Sharma',
            'phone' => '0000000001',
            'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT),
            'role' => 'user',
            'reward_points' => 320,
            'tier' => 'Gold',
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-6 days')),
        ],
        [
            'id' => '22222222-2222-2222-2222-222222222222',
            'email' => 'demo.field@vitacity.local',
            'full_name' => 'Meera Nair',
            'phone' => '0000000002',
            'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT),
            'role' => 'user',
            'reward_points' => 240,
            'tier' => 'Silver',
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-4 days')),
        ],
        [
            'id' => '33333333-3333-3333-3333-333333333333',
            'email' => 'demo.mobility@vitacity.local',
            'full_name' => 'Rohan Verma',
            'phone' => '0000000003',
            'password_hash' => password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT),
            'role' => 'user',
            'reward_points' => 180,
            'tier' => 'Bronze',
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-2 days')),
        ],
    ];

    $zones = [
        ['id' => 'ZN-A', 'name' => 'Civic Center', 'latitude' => 12.97160, 'longitude' => 77.59460, 'total_slots' => 12, 'base_price_per_hour' => 30, 'dynamic_price_per_hour' => 38, 'congestion_level' => 'Medium', 'rating' => 4.60, 'status' => 'active'],
        ['id' => 'ZN-B', 'name' => 'Transit Hub', 'latitude' => 12.97510, 'longitude' => 77.60120, 'total_slots' => 10, 'base_price_per_hour' => 35, 'dynamic_price_per_hour' => 42, 'congestion_level' => 'High', 'rating' => 4.35, 'status' => 'active'],
        ['id' => 'ZN-C', 'name' => 'Riverfront Plaza', 'latitude' => 12.96750, 'longitude' => 77.58720, 'total_slots' => 8, 'base_price_per_hour' => 28, 'dynamic_price_per_hour' => 31, 'congestion_level' => 'Low', 'rating' => 4.75, 'status' => 'active'],
    ];

    $slots = [];
    $slotStates = ['occupied', 'reserved', 'available', 'available'];
    foreach ($zones as $zoneIndex => $zone) {
        for ($slot = 1; $slot <= 6; $slot += 1) {
            $slots[] = [
                'id' => sprintf('DEMO-%s-%02d', $zone['id'], $slot),
                'zone_id' => $zone['id'],
                'slot_number' => $slot,
                'slot_type' => $slot <= 2 ? 'EV' : 'Standard',
                'state' => $slotStates[($slot + $zoneIndex) % count($slotStates)],
                'sensor_status' => 1,
                'qr_code' => sprintf('QR-%s-%02d', $zone['id'], $slot),
                'last_occupied_at' => date('Y-m-d H:i:s', strtotime('-' . ($slot + 1) . ' hours')),
            ];
        }
    }

    $vehicles = [
        ['id' => 'veh-demo-01', 'user_id' => $users[0]['id'], 'license_plate' => 'KA01AA1010', 'vehicle_type' => 'Four-Wheeler', 'model' => 'Tata Nexon', 'color' => 'Blue', 'registered_at' => date('Y-m-d H:i:s', strtotime('-6 days'))],
        ['id' => 'veh-demo-02', 'user_id' => $users[1]['id'], 'license_plate' => 'KA01BB2020', 'vehicle_type' => 'Two-Wheeler', 'model' => 'Ather 450X', 'color' => 'White', 'registered_at' => date('Y-m-d H:i:s', strtotime('-3 days'))],
        ['id' => 'veh-demo-03', 'user_id' => $users[2]['id'], 'license_plate' => 'KA01CC3030', 'vehicle_type' => 'Four-Wheeler', 'model' => 'Hyundai i20', 'color' => 'Red', 'registered_at' => date('Y-m-d H:i:s', strtotime('-1 day'))],
    ];

    $bookings = [
        [
            'id' => '44444444-4444-4444-4444-444444444444',
            'booking_code' => 'BK-DEMO-001',
            'user_id' => $users[0]['id'],
            'vehicle_id' => $vehicles[0]['id'],
            'zone_id' => 'ZN-A',
            'slot_id' => 'DEMO-ZN-A-01',
            'booked_at' => date('Y-m-d H:i:s', strtotime('-90 minutes')),
            'scheduled_start' => date('Y-m-d H:i:s', strtotime('-80 minutes')),
            'actual_start' => date('Y-m-d H:i:s', strtotime('-75 minutes')),
            'scheduled_end' => date('Y-m-d H:i:s', strtotime('+45 minutes')),
            'actual_end' => null,
            'duration_minutes' => 120,
            'hourly_rate' => 38,
            'total_cost' => 76,
            'payment_status' => 'paid',
            'status' => 'active',
            'created_at' => date('Y-m-d H:i:s', strtotime('-90 minutes')),
            'updated_at' => date('Y-m-d H:i:s', strtotime('-5 minutes')),
            'payment_completed_at' => date('Y-m-d H:i:s', strtotime('-80 minutes')),
        ],
        [
            'id' => '55555555-5555-5555-5555-555555555555',
            'booking_code' => 'BK-DEMO-002',
            'user_id' => $users[1]['id'],
            'vehicle_id' => $vehicles[1]['id'],
            'zone_id' => 'ZN-B',
            'slot_id' => 'DEMO-ZN-B-02',
            'booked_at' => date('Y-m-d H:i:s', strtotime('-4 hours')),
            'scheduled_start' => date('Y-m-d H:i:s', strtotime('-4 hours')),
            'actual_start' => date('Y-m-d H:i:s', strtotime('-4 hours')),
            'scheduled_end' => date('Y-m-d H:i:s', strtotime('-2 hours')),
            'actual_end' => date('Y-m-d H:i:s', strtotime('-125 minutes')),
            'duration_minutes' => 120,
            'hourly_rate' => 42,
            'total_cost' => 84,
            'payment_status' => 'paid',
            'status' => 'completed',
            'created_at' => date('Y-m-d H:i:s', strtotime('-4 hours')),
            'updated_at' => date('Y-m-d H:i:s', strtotime('-2 hours')),
            'payment_completed_at' => date('Y-m-d H:i:s', strtotime('-4 hours')),
        ],
        [
            'id' => '66666666-6666-6666-6666-666666666666',
            'booking_code' => 'BK-DEMO-003',
            'user_id' => $users[2]['id'],
            'vehicle_id' => $vehicles[2]['id'],
            'zone_id' => 'ZN-C',
            'slot_id' => 'DEMO-ZN-C-03',
            'booked_at' => date('Y-m-d H:i:s', strtotime('-25 minutes')),
            'scheduled_start' => date('Y-m-d H:i:s', strtotime('+10 minutes')),
            'actual_start' => null,
            'scheduled_end' => date('Y-m-d H:i:s', strtotime('+90 minutes')),
            'actual_end' => null,
            'duration_minutes' => 90,
            'hourly_rate' => 31,
            'total_cost' => 46.5,
            'payment_status' => 'paid',
            'status' => 'reserved',
            'created_at' => date('Y-m-d H:i:s', strtotime('-25 minutes')),
            'updated_at' => date('Y-m-d H:i:s', strtotime('-10 minutes')),
            'payment_completed_at' => date('Y-m-d H:i:s', strtotime('-20 minutes')),
        ],
    ];

    $complaints = [
        [
            'id' => '77777777-7777-7777-7777-777777777777',
            'complaint_code' => 'CMP-DEMO-001',
            'user_id' => $users[1]['id'],
            'zone_id' => 'ZN-B',
            'slot_id' => 'DEMO-ZN-B-02',
            'type' => 'Parking Sensor',
            'title' => 'Sensor update lag in Transit Hub',
            'description' => 'Bay occupancy sensor took longer than expected to sync during the commuter rush.',
            'priority' => 'High',
            'status' => 'open',
        ],
        [
            'id' => '88888888-8888-8888-8888-888888888888',
            'complaint_code' => 'CMP-DEMO-002',
            'user_id' => $users[0]['id'],
            'zone_id' => 'ZN-A',
            'slot_id' => 'DEMO-ZN-A-01',
            'type' => 'Billing',
            'title' => 'Receipt sync verification',
            'description' => 'The citizen asked for confirmation that the paid session posted to the ledger.',
            'priority' => 'Medium',
            'status' => 'in_progress',
        ],
    ];

    try {
        $db->beginTransaction();

        if ($zonesCount === 0) {
            $zoneSql = 'INSERT INTO zones (id, name, latitude, longitude, total_slots, base_price_per_hour, dynamic_price_per_hour, congestion_level, rating, status, created_at, updated_at) VALUES (:id, :name, :latitude, :longitude, :total_slots, :base_price_per_hour, :dynamic_price_per_hour, :congestion_level, :rating, :status, NOW(), NOW())';
            foreach ($zones as $zone) {
                adminExec($db, $zoneSql, $zone);
            }
        }

        if ($usersCount === 0) {
            $userSql = 'INSERT INTO users (id, email, full_name, phone, password_hash, role, reward_points, tier, status, created_at, updated_at) VALUES (:id, :email, :full_name, :phone, :password_hash, :role, :reward_points, :tier, :status, :created_at, NOW())';
            foreach ($users as $user) {
                adminExec($db, $userSql, $user);
            }
        }

        if ($vehiclesCount === 0) {
            $vehicleSql = 'INSERT INTO vehicles (id, user_id, license_plate, vehicle_type, model, color, registered_at) VALUES (:id, :user_id, :license_plate, :vehicle_type, :model, :color, :registered_at)';
            foreach ($vehicles as $vehicle) {
                adminExec($db, $vehicleSql, $vehicle);
            }
        }

        if ($slotsCount === 0) {
            $slotSql = 'INSERT INTO parking_slots (id, zone_id, slot_number, slot_type, state, sensor_status, qr_code, last_occupied_at, created_at, updated_at) VALUES (:id, :zone_id, :slot_number, :slot_type, :state, :sensor_status, :qr_code, :last_occupied_at, NOW(), NOW())';
            foreach ($slots as $slot) {
                adminExec($db, $slotSql, $slot);
            }
        }

        if ($bookingsCount === 0) {
            $bookingSql = adminDashboardHasPaymentCompletedAt($db)
                ? 'INSERT INTO bookings (id, booking_code, user_id, vehicle_id, zone_id, slot_id, booked_at, scheduled_start, actual_start, scheduled_end, actual_end, duration_minutes, hourly_rate, total_cost, payment_status, status, created_at, updated_at, payment_completed_at) VALUES (:id, :booking_code, :user_id, :vehicle_id, :zone_id, :slot_id, :booked_at, :scheduled_start, :actual_start, :scheduled_end, :actual_end, :duration_minutes, :hourly_rate, :total_cost, :payment_status, :status, :created_at, :updated_at, :payment_completed_at)'
                : 'INSERT INTO bookings (id, booking_code, user_id, vehicle_id, zone_id, slot_id, booked_at, scheduled_start, actual_start, scheduled_end, actual_end, duration_minutes, hourly_rate, total_cost, payment_status, status, created_at, updated_at) VALUES (:id, :booking_code, :user_id, :vehicle_id, :zone_id, :slot_id, :booked_at, :scheduled_start, :actual_start, :scheduled_end, :actual_end, :duration_minutes, :hourly_rate, :total_cost, :payment_status, :status, :created_at, :updated_at)';
            foreach ($bookings as $booking) {
                $payload = $booking;
                if (!$paymentCompleted) {
                    unset($payload['payment_completed_at']);
                }
                adminExec($db, $bookingSql, $payload);
            }
        }

        if ($complaintsCount === 0 && adminTableExists($db, 'complaints')) {
            $complaintSql = 'INSERT INTO complaints (id, complaint_code, user_id, zone_id, slot_id, type, title, description, priority, status, created_at, updated_at) VALUES (:id, :complaint_code, :user_id, :zone_id, :slot_id, :type, :title, :description, :priority, :status, NOW(), NOW())';
            foreach ($complaints as $complaint) {
                adminExec($db, $complaintSql, $complaint);
            }
        }

        if ($reportsCount === 0 && adminTableExists($db, 'parking_reports')) {
            adminExec($db, 'INSERT INTO parking_reports (id, reported_user_id, reported_by, slot_id, reason, created_at) VALUES (:id, :reported_user_id, :reported_by, :slot_id, :reason, NOW())', [
                'id' => '99999999-9999-9999-9999-999999999999',
                'reported_user_id' => $users[2]['id'],
                'reported_by' => $users[0]['id'],
                'slot_id' => 'DEMO-ZN-C-03',
                'reason' => 'Demo overflow check for the command center queue.',
            ]);
        }

        if ($violationsCount === 0 && adminTableExists($db, 'parking_violation')) {
            adminExec($db, 'INSERT INTO parking_violation (booking_id, transaction_id, slot_id, vehicle_id, violation_type, fine_amount, status, detected_at) VALUES (:booking_id, :transaction_id, :slot_id, :vehicle_id, :violation_type, :fine_amount, :status, NOW())', [
                'booking_id' => $bookings[2]['id'],
                'transaction_id' => 'TXN-DEMO-003',
                'slot_id' => 'DEMO-ZN-C-03',
                'vehicle_id' => $vehicles[2]['id'],
                'violation_type' => 'No Parking Zone',
                'fine_amount' => 500,
                'status' => 'pending',
            ]);
        }

        $db->commit();
        adminDashboardInvalidateCaches();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[VITACITY_DASHBOARD_SEED] ' . $e->getMessage());
    }

    adminCacheSet(adminDashboardCacheKey('seeded:v1'), true, 300);
}

function adminDashboardMetricSnapshot(PDO $db, bool $forceRefresh = false): array
{
    adminDashboardEnsureDemoData($db);
    $cacheKey = adminDashboardCacheKey('metric-snapshot:v2');
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 2, static function () use ($db): array {
        $window = adminDashboardTodayWindow();
        $paymentColumn = adminDashboardHasPaymentCompletedAt($db) ? 'payment_completed_at' : 'booked_at';
        $users = adminFetchOne($db, 'SELECT COUNT(*) AS total, MAX(created_at) AS latest_at FROM users');
        $vehicles = adminFetchOne($db, 'SELECT COUNT(*) AS total, MAX(registered_at) AS latest_at FROM vehicles');
        $activeParking = adminFetchOne($db, "SELECT COUNT(*) AS total, MAX(updated_at) AS latest_at FROM bookings WHERE status IN ('confirmed','active','reserved') AND (scheduled_end IS NULL OR scheduled_end >= NOW())");
        $revenueToday = adminFetchOne($db, "SELECT COALESCE(SUM(total_cost), 0) AS total, MAX({$paymentColumn}) AS latest_at FROM bookings WHERE payment_status = 'paid' AND {$paymentColumn} >= :today_start AND {$paymentColumn} < :tomorrow_start", [
            'today_start' => $window['today_start'],
            'tomorrow_start' => $window['tomorrow_start'],
        ]);
        $alerts = adminTableExists($db, 'admin_alerts')
            ? adminFetchOne($db, 'SELECT COUNT(*) AS unread_count, MAX(updated_at) AS latest_at FROM admin_alerts WHERE status = :status', ['status' => 'unread'])
            : ['unread_count' => 0, 'latest_at' => null];
        $complaints = adminTableExists($db, 'complaints')
            ? adminFetchOne($db, 'SELECT COUNT(*) AS open_count, MAX(updated_at) AS latest_at FROM complaints WHERE status IN (\'open\', \'in_progress\')')
            : ['open_count' => 0, 'latest_at' => null];
        $offlineDevices = adminTableExists($db, 'iot_devices')
            ? adminFetchOne($db, 'SELECT COUNT(*) AS total, MAX(COALESCE(last_offline_at, last_seen, created_at)) AS latest_at FROM iot_devices WHERE connection_status = \'offline\' OR last_seen IS NULL OR last_seen < DATE_SUB(NOW(), INTERVAL 10 MINUTE)')
            : ['total' => 0, 'latest_at' => null];
        $reportTotals = adminTableExists($db, 'parking_reports')
            ? adminFetchOne($db, 'SELECT COUNT(*) AS total, MAX(created_at) AS latest_at FROM parking_reports')
            : ['total' => 0, 'latest_at' => null];
        $violationTotals = adminTableExists($db, 'parking_violation')
            ? adminFetchOne($db, 'SELECT COUNT(*) AS total, MAX(detected_at) AS latest_at FROM parking_violation')
            : ['total' => 0, 'latest_at' => null];

        return [
            'timestamp' => date(DATE_ATOM),
            'metrics' => [
                'users' => (int) ($users['total'] ?? 0),
                'vehicles' => (int) ($vehicles['total'] ?? 0),
                'active_parking' => (int) ($activeParking['total'] ?? 0),
                'revenue_today' => (float) ($revenueToday['total'] ?? 0),
                'violations' => (int) (($reportTotals['total'] ?? 0) + ($violationTotals['total'] ?? 0)),
                'offline_devices' => (int) ($offlineDevices['total'] ?? 0),
            ],
            'alerts' => [
                'unread_count' => (int) ($alerts['unread_count'] ?? 0),
                'latest_at' => $alerts['latest_at'] ?? null,
            ],
            'complaints' => [
                'open_count' => (int) ($complaints['open_count'] ?? 0),
                'latest_at' => $complaints['latest_at'] ?? null,
            ],
            'meta' => [
                'latest' => [
                    'users' => $users['latest_at'] ?? null,
                    'vehicles' => $vehicles['latest_at'] ?? null,
                    'active_parking' => $activeParking['latest_at'] ?? null,
                    'revenue_today' => $revenueToday['latest_at'] ?? null,
                    'violations' => max((string) ($reportTotals['latest_at'] ?? ''), (string) ($violationTotals['latest_at'] ?? '')) ?: null,
                    'offline_devices' => $offlineDevices['latest_at'] ?? null,
                ],
            ],
        ];
    });
}

function adminDashboardSummary(PDO $db, bool $forceRefresh = false): array
{
    adminDashboardEnsureDemoData($db);
    $cacheKey = adminDashboardCacheKey('summary:v2');
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 8, static function () use ($db): array {
        $metricSnapshot = adminDashboardMetricSnapshot($db, true);
        $window = adminDashboardTodayWindow();
        $paymentColumn = adminDashboardHasPaymentCompletedAt($db) ? 'payment_completed_at' : 'booked_at';

        $comparison = adminFetchOne($db, "
            SELECT
                COALESCE(SUM(CASE WHEN payment_status = 'paid' AND {$paymentColumn} >= :today_revenue_start AND {$paymentColumn} < :today_revenue_end THEN total_cost ELSE 0 END), 0) AS today_revenue,
                COALESCE(SUM(CASE WHEN payment_status = 'paid' AND {$paymentColumn} >= :yesterday_revenue_start AND {$paymentColumn} < :yesterday_revenue_end THEN total_cost ELSE 0 END), 0) AS yesterday_revenue,
                SUM(CASE WHEN created_at >= :today_booking_start AND created_at < :today_booking_end THEN 1 ELSE 0 END) AS today_bookings,
                SUM(CASE WHEN created_at >= :yesterday_booking_start AND created_at < :yesterday_booking_end THEN 1 ELSE 0 END) AS yesterday_bookings
            FROM bookings
        ", [
            'today_revenue_start' => $window['today_start'],
            'today_revenue_end' => $window['tomorrow_start'],
            'yesterday_revenue_start' => $window['yesterday_start'],
            'yesterday_revenue_end' => $window['today_start'],
            'today_booking_start' => $window['today_start'],
            'today_booking_end' => $window['tomorrow_start'],
            'yesterday_booking_start' => $window['yesterday_start'],
            'yesterday_booking_end' => $window['today_start'],
        ]);

        $occupancyRows = adminFetchAll($db, "
            SELECT
                z.id,
                z.name,
                z.total_slots,
                z.latitude,
                z.longitude,
                SUM(CASE WHEN ps.state IN ('occupied', 'reserved') THEN 1 ELSE 0 END) AS occupied
            FROM zones z
            LEFT JOIN parking_slots ps ON ps.zone_id = z.id
            GROUP BY z.id, z.name, z.total_slots, z.latitude, z.longitude
            ORDER BY z.name ASC
        ");

        $peakRows = adminFetchAll($db, '
            SELECT HOUR(booked_at) AS hour_slot, COUNT(*) AS total
            FROM bookings
            WHERE booked_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            GROUP BY hour_slot
            ORDER BY total DESC, hour_slot ASC
            LIMIT 3
        ');
        $peakHours = array_map(static function (array $row): string {
            $hour = (int) ($row['hour_slot'] ?? 0);
            return sprintf('%02d:00-%02d:00', $hour, ($hour + 1) % 24);
        }, $peakRows);

        $days = [];
        for ($i = 6; $i >= 0; $i -= 1) {
            $days[] = date('Y-m-d', strtotime('-' . $i . ' days'));
        }

        $revenueRows = adminFetchAll($db, "
            SELECT DATE({$paymentColumn}) AS day_bucket, COALESCE(SUM(total_cost), 0) AS revenue
            FROM bookings
            WHERE payment_status = 'paid'
              AND {$paymentColumn} >= :week_start
            GROUP BY day_bucket
            ORDER BY day_bucket ASC
        ", [
            'week_start' => $window['week_start'],
        ]);
        $revenueMap = [];
        foreach ($revenueRows as $row) {
            $revenueMap[(string) $row['day_bucket']] = (float) ($row['revenue'] ?? 0);
        }

        $userRows = adminFetchAll($db, '
            SELECT DATE(created_at) AS day_bucket, COUNT(*) AS total
            FROM users
            WHERE created_at >= :week_start
            GROUP BY day_bucket
            ORDER BY day_bucket ASC
        ', [
            'week_start' => $window['week_start'],
        ]);
        $userMap = [];
        foreach ($userRows as $row) {
            $userMap[(string) $row['day_bucket']] = (int) ($row['total'] ?? 0);
        }

        $parkingStatusSelect = adminColumnExists($db, 'bookings', 'parking_status') ? 'b.parking_status' : 'b.status';
        $latestBookings = adminFetchAll($db, '
            SELECT
                b.id AS booking_id,
                b.booking_code,
                b.total_cost,
                b.status,
                ' . $parkingStatusSelect . ' AS parking_status,
                u.full_name,
                COALESCE(v.vehicle_number, v.license_plate) AS vehicle_number,
                z.name AS zone_name
            FROM bookings b
            LEFT JOIN users u ON u.id = b.user_id
            LEFT JOIN vehicles v ON v.id = b.vehicle_id
            LEFT JOIN zones z ON z.id = b.zone_id
            ORDER BY b.created_at DESC
            LIMIT 6
        ');

        $latestComplaints = adminTableExists($db, 'complaints')
            ? adminFetchAll($db, '
                SELECT
                    c.complaint_code,
                    c.title,
                    c.priority,
                    c.status,
                    z.name AS zone_name
                FROM complaints c
                LEFT JOIN zones z ON z.id = c.zone_id
                ORDER BY c.created_at DESC
                LIMIT 6
            ')
            : [];

        $complaintHotspot = adminTableExists($db, 'complaints')
            ? adminFetchOne($db, '
                SELECT COALESCE(z.name, c.zone_id) AS name, COUNT(*) AS total
                FROM complaints c
                LEFT JOIN zones z ON z.id = c.zone_id
                WHERE c.created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                GROUP BY COALESCE(z.name, c.zone_id)
                ORDER BY total DESC
                LIMIT 1
            ')
            : ['name' => null, 'total' => 0];

        $insightActions = [];
        foreach ($occupancyRows as $row) {
            $totalSlots = (int) ($row['total_slots'] ?? 0);
            $occupiedSlots = (int) ($row['occupied'] ?? 0);
            if ($totalSlots > 0 && (($occupiedSlots / $totalSlots) * 100) >= 85) {
                $insightActions[] = 'Open overflow routing in ' . $row['name'] . ' before the next arrival burst.';
                break;
            }
        }
        if (!empty($complaintHotspot['total']) && (int) $complaintHotspot['total'] >= 2) {
            $insightActions[] = 'Prioritize field support in ' . $complaintHotspot['name'] . '.';
        }
        if ((int) ($metricSnapshot['metrics']['offline_devices'] ?? 0) > 0) {
            $insightActions[] = 'Dispatch maintenance for offline field devices.';
        }
        if ($insightActions === []) {
            $insightActions[] = 'Operations stable. Keep the command center in live-monitor mode.';
        }

        return [
            'status' => 'success',
            'generated_at' => date(DATE_ATOM),
            'metrics' => $metricSnapshot['metrics'],
            'alerts' => $metricSnapshot['alerts'],
            'complaints_live' => $metricSnapshot['complaints'],
            'comparison' => [
                'today_revenue' => (float) ($comparison['today_revenue'] ?? 0),
                'yesterday_revenue' => (float) ($comparison['yesterday_revenue'] ?? 0),
                'today_bookings' => (int) ($comparison['today_bookings'] ?? 0),
                'yesterday_bookings' => (int) ($comparison['yesterday_bookings'] ?? 0),
            ],
            'occupancy' => array_map(static function (array $row): array {
                $totalSlots = (int) ($row['total_slots'] ?? 0);
                $occupiedSlots = (int) ($row['occupied'] ?? 0);
                return [
                    'id' => $row['id'],
                    'name' => $row['name'],
                    'total_slots' => $totalSlots,
                    'occupied' => $occupiedSlots,
                    'occupancy' => $totalSlots > 0 ? round(($occupiedSlots / $totalSlots) * 100, 2) : 0,
                    'latitude' => isset($row['latitude']) ? (float) $row['latitude'] : null,
                    'longitude' => isset($row['longitude']) ? (float) $row['longitude'] : null,
                ];
            }, $occupancyRows),
            'trend' => [
                'days' => $days,
                'revenue' => array_map(static fn(string $day): float => $revenueMap[$day] ?? 0.0, $days),
                'users' => array_map(static fn(string $day): int => $userMap[$day] ?? 0, $days),
            ],
            'insights' => [
                'peak_hours' => $peakHours,
                'complaint_hotspot' => [
                    'name' => $complaintHotspot['name'] ?? null,
                    'total' => (int) ($complaintHotspot['total'] ?? 0),
                ],
                'actions' => $insightActions,
            ],
            'latest' => [
                'bookings' => $latestBookings,
                'complaints' => $latestComplaints,
            ],
        ];
    });
}

function adminDashboardLiveSnapshot(PDO $db, bool $forceRefresh = false): array
{
    adminDashboardEnsureDemoData($db);
    $cacheKey = adminDashboardCacheKey('live-snapshot:v2');
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 2, static function () use ($db): array {
        $snapshot = adminDashboardMetricSnapshot($db, true);
        $payload = [
            'timestamp' => date(DATE_ATOM),
            'metrics' => $snapshot['metrics'],
            'alerts' => $snapshot['alerts'],
            'complaints' => $snapshot['complaints'],
        ];
        $payload['revision'] = sha1(json_encode($payload, JSON_UNESCAPED_SLASHES));
        return $payload;
    });
}

function adminDashboardDiff(array $previous, array $current): array
{
    $changes = [];
    foreach (['metrics', 'alerts', 'complaints'] as $section) {
        $previousSection = is_array($previous[$section] ?? null) ? $previous[$section] : [];
        $currentSection = is_array($current[$section] ?? null) ? $current[$section] : [];
        foreach ($currentSection as $key => $value) {
            if (!array_key_exists($key, $previousSection) || $previousSection[$key] !== $value) {
                $changes[$section][$key] = $value;
            }
        }
    }

    return [
        'changed' => $changes !== [],
        'changes' => $changes,
        'timestamp' => $current['timestamp'] ?? date(DATE_ATOM),
        'revision' => $current['revision'] ?? null,
    ];
}