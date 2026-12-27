<?php
declare(strict_types=1);

$requiredRoles = ['super_admin', 'traffic_officer'];
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/dashboard_data.php';

function demoScenario(): array
{
    return [
        ['step' => 'vehicle_entry', 'label' => 'Vehicle enters smart parking', 'tone' => 'success'],
        ['step' => 'parking_fill', 'label' => 'Zone occupancy surges', 'tone' => 'info'],
        ['step' => 'violation', 'label' => 'Violation and alert cascade', 'tone' => 'danger'],
        ['step' => 'resolve', 'label' => 'Admin resolves field issue', 'tone' => 'success'],
    ];
}

function demoBaseContext(PDO $db): array
{
    $user = adminFetchOne($db, '
        SELECT u.id, u.full_name, u.email, u.phone, v.id AS vehicle_id,
               COALESCE(NULLIF(v.vehicle_number, ""), v.license_plate) AS vehicle_number,
               v.license_plate, v.qr_code
        FROM users u
        INNER JOIN vehicles v ON v.user_id = u.id
        WHERE COALESCE(v.status, "active") = "active"
        ORDER BY u.created_at ASC, v.registered_at ASC
        LIMIT 1
    ');
    if (!$user) {
        throw new RuntimeException('Demo mode requires at least one user and one vehicle.');
    }

    $slot = adminFetchOne($db, '
        SELECT ps.id, ps.zone_id, ps.slot_number, ps.state, z.name AS zone_name, z.latitude, z.longitude,
               COALESCE(z.dynamic_price_per_hour, z.base_price_per_hour, 60) AS hourly_rate
        FROM parking_slots ps
        INNER JOIN zones z ON z.id = ps.zone_id
        WHERE ps.state = "available"
        ORDER BY z.id, ps.slot_number
        LIMIT 1
    ');
    if (!$slot) {
        $slot = adminFetchOne($db, '
            SELECT ps.id, ps.zone_id, ps.slot_number, ps.state, z.name AS zone_name, z.latitude, z.longitude,
                   COALESCE(z.dynamic_price_per_hour, z.base_price_per_hour, 60) AS hourly_rate
            FROM parking_slots ps
            INNER JOIN zones z ON z.id = ps.zone_id
            ORDER BY ps.updated_at ASC, ps.slot_number ASC
            LIMIT 1
        ');
    }
    if (!$slot) {
        throw new RuntimeException('Demo mode requires at least one parking slot.');
    }

    return ['user' => $user, 'slot' => $slot];
}

function ensureDemoDevice(PDO $db, array $slot): array
{
    if (!adminTableExists($db, 'iot_devices')) {
        return [
            'device_id' => 'DEMO-VIRTUAL-SENSOR',
            'zone_id' => $slot['zone_id'],
            'device_parking_location' => $slot['id'],
            'connection_status' => 'online',
            'last_seen' => date('Y-m-d H:i:s'),
        ];
    }

    $device = adminFetchOne($db, '
        SELECT device_id, zone_id, device_parking_location, connection_status, last_seen
        FROM iot_devices
        WHERE zone_id = :zone_id OR device_parking_location = :slot_id
        ORDER BY created_at ASC
        LIMIT 1
    ', [
        'zone_id' => $slot['zone_id'],
        'slot_id' => $slot['id'],
    ]);

    if ($device) {
        return $device;
    }

    $deviceId = 'DEMO-SENSOR-' . strtoupper(substr(md5($slot['zone_id'] . $slot['id']), 0, 8));
    adminExec($db, '
        INSERT INTO iot_devices (
            device_id,
            device_parking_location,
            zone_id,
            device_status,
            connection_status,
            firmware_version,
            installed_at,
            last_seen,
            last_offline_at,
            device_type,
            created_at
        ) VALUES (
            :device_id,
            :slot_id,
            :zone_id,
            "in_use",
            "online",
            "demo-1.0.0",
            NOW(),
            NOW(),
            NULL,
            "parking_sensor",
            NOW()
        )
        ON DUPLICATE KEY UPDATE
            zone_id = VALUES(zone_id),
            device_parking_location = VALUES(device_parking_location),
            connection_status = "online",
            device_status = "in_use",
            last_seen = NOW(),
            firmware_version = VALUES(firmware_version)
    ', [
        'device_id' => $deviceId,
        'slot_id' => $slot['id'],
        'zone_id' => $slot['zone_id'],
    ]);

    return [
        'device_id' => $deviceId,
        'zone_id' => $slot['zone_id'],
        'device_parking_location' => $slot['id'],
        'connection_status' => 'online',
        'last_seen' => date('Y-m-d H:i:s'),
    ];
}

function latestDemoBooking(PDO $db): ?array
{
    return adminFetchOne($db, '
        SELECT b.id, b.booking_code, b.user_id, b.vehicle_id, b.zone_id, b.slot_id, b.transaction_id,
               b.total_cost, b.status, b.payment_status, z.name AS zone_name, ps.slot_number,
               COALESCE(NULLIF(v.vehicle_number, ""), v.license_plate) AS vehicle_number
        FROM bookings b
        LEFT JOIN zones z ON z.id = b.zone_id
        LEFT JOIN parking_slots ps ON ps.id = b.slot_id
        LEFT JOIN vehicles v ON v.id = b.vehicle_id
        WHERE b.booking_code LIKE "DEMO-%"
        ORDER BY b.created_at DESC
        LIMIT 1
    ');
}

function latestDemoComplaint(PDO $db): ?array
{
    return adminFetchOne($db, '
        SELECT id, complaint_code, user_id, zone_id, status
        FROM complaints
        WHERE complaint_code LIKE "CMP-DEMO-%"
        ORDER BY created_at DESC
        LIMIT 1
    ');
}

function latestDemoViolation(PDO $db): ?array
{
    if (!adminTableExists($db, 'parking_violation')) {
        return null;
    }

    return adminFetchOne($db, '
        SELECT id, booking_id, slot_id, vehicle_id, status
        FROM parking_violation
        WHERE booking_id IN (SELECT id FROM bookings WHERE booking_code LIKE "DEMO-%")
        ORDER BY detected_at DESC
        LIMIT 1
    ');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    sendJSON([
        'status' => 'success',
        'steps' => demoScenario(),
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendJSON(['status' => 'error', 'message' => 'Unsupported method'], 405);
}

adminRequireCsrf();
$payload = getJSONInput();
$action = (string) ($payload['action'] ?? '');
$step = (string) ($payload['step'] ?? '');

if ($action !== 'run_step' || $step === '') {
    sendJSON(['status' => 'error', 'message' => 'Invalid demo request'], 400);
}

try {
    $context = demoBaseContext($db);

    if ($step === 'vehicle_entry') {
        $device = ensureDemoDevice($db, $context['slot']);
        $bookingId = adminGenerateUuid($db);
        $bookingCode = 'DEMO-' . date('His') . '-' . random_int(100, 999);
        $transactionId = 'DEMO-TXN-' . strtoupper(substr(md5($bookingId . microtime(true)), 0, 12));
        $hours = 2;
        $totalCost = round(((float) ($context['slot']['hourly_rate'] ?? 60)) * $hours, 2);

        $db->beginTransaction();
        adminExec($db, '
            INSERT INTO bookings (
                id, booking_code, user_id, vehicle_id, zone_id, slot_id, booked_at, scheduled_start,
                actual_start, scheduled_end, duration_minutes, hourly_rate, total_cost,
                payment_status, payment_method, transaction_id, payment_completed_at,
                status, created_at, updated_at
            ) VALUES (
                :id, :booking_code, :user_id, :vehicle_id, :zone_id, :slot_id, NOW(), NOW(), NOW(),
                DATE_ADD(NOW(), INTERVAL 2 HOUR), 120, :hourly_rate, :total_cost,
                "paid", "UPI", :transaction_id, NOW(), "active", NOW(), NOW()
            )
        ', [
            'id' => $bookingId,
            'booking_code' => $bookingCode,
            'user_id' => $context['user']['id'],
            'vehicle_id' => $context['user']['vehicle_id'],
            'zone_id' => $context['slot']['zone_id'],
            'slot_id' => $context['slot']['id'],
            'hourly_rate' => (float) ($context['slot']['hourly_rate'] ?? 60),
            'total_cost' => $totalCost,
            'transaction_id' => $transactionId,
        ]);
        if (adminTableExists($db, 'parking_payments')) {
            adminExec($db, '
                INSERT INTO parking_payments (payment_id, session_id, amount, payment_method, payment_status, payment_time)
                VALUES (:payment_id, :session_id, :amount, "UPI", "paid", NOW())
                ON DUPLICATE KEY UPDATE amount = VALUES(amount), payment_status = "paid", payment_time = NOW()
            ', [
                'payment_id' => $transactionId,
                'session_id' => $bookingId,
                'amount' => $totalCost,
            ]);
        }
        adminExec($db, '
            UPDATE parking_slots
            SET state = "reserved", sensor_status = 1, last_occupied_at = NOW(), updated_at = NOW()
            WHERE id = :slot_id
        ', ['slot_id' => $context['slot']['id']]);
        if (adminTableExists($db, 'iot_devices')) {
            adminExec($db, '
                UPDATE iot_devices
                SET connection_status = "online", device_status = "in_use", last_seen = NOW(), last_offline_at = NULL
                WHERE device_id = :device_id
            ', ['device_id' => $device['device_id']]);
        }
        adminExec($db, 'UPDATE vehicles SET total_trips = total_trips + 1 WHERE id = :vehicle_id', [
            'vehicle_id' => $context['user']['vehicle_id'],
        ]);
        adminCreateNotification(
            $db,
            'payment_success',
            'Demo booking confirmed',
            sprintf('Vehicle %s entered %s and payment was confirmed.', $context['user']['vehicle_number'] ?? $context['user']['license_plate'], $context['slot']['zone_name']),
            'user',
            $context['user']['id'],
            'system',
            [
                'booking_id' => $bookingId,
                'booking_code' => $bookingCode,
                'zone_id' => $context['slot']['zone_id'],
                'slot_id' => $context['slot']['id'],
                'transaction_id' => $transactionId,
            ]
        );
        adminLog($db, 'demo_vehicle_entry', 'Demo vehicle entry simulated', [
            'booking_id' => $bookingId,
            'zone_id' => $context['slot']['zone_id'],
            'slot_id' => $context['slot']['id'],
        ]);
        $db->commit();
        adminDashboardInvalidateCaches();

        sendJSON([
            'status' => 'success',
            'message' => sprintf('Vehicle %s entered %s and occupied slot %s.', $context['user']['vehicle_number'] ?? $context['user']['license_plate'], $context['slot']['zone_name'], $context['slot']['slot_number']),
            'focus' => ['metricGrid', 'zoneSnapshot', 'demoTimeline'],
            'step' => $step,
        ]);
    }

    if ($step === 'parking_fill') {
        $booking = latestDemoBooking($db);
        if (!$booking) {
            sendJSON(['status' => 'error', 'message' => 'Run vehicle entry before parking fill.'], 400);
        }

        $device = ensureDemoDevice($db, ['zone_id' => $booking['zone_id'], 'id' => $booking['slot_id']]);
        $zoneSlots = adminFetchAll($db, '
            SELECT id, slot_number
            FROM parking_slots
            WHERE zone_id = :zone_id
            ORDER BY slot_number ASC
        ', ['zone_id' => $booking['zone_id']]);
        $target = max(1, (int) ceil(count($zoneSlots) * 0.78));

        $db->beginTransaction();
        adminExec($db, 'UPDATE bookings SET status = "active", updated_at = NOW() WHERE id = :id', ['id' => $booking['id']]);
        foreach ($zoneSlots as $index => $slot) {
            $state = $index < $target ? (($index % 5 === 0) ? 'reserved' : 'occupied') : 'available';
            adminExec($db, '
                UPDATE parking_slots
                SET state = :state,
                    sensor_status = 1,
                    last_occupied_at = CASE WHEN :state = "available" THEN last_occupied_at ELSE NOW() END,
                    updated_at = NOW()
                WHERE id = :slot_id
            ', [
                'state' => $slot['id'] === $booking['slot_id'] ? 'occupied' : $state,
                'slot_id' => $slot['id'],
            ]);
        }
        if (adminTableExists($db, 'iot_devices')) {
            adminExec($db, '
                UPDATE iot_devices
                SET connection_status = "online", device_status = "in_use", last_seen = NOW(), last_offline_at = NULL
                WHERE device_id = :device_id
            ', ['device_id' => $device['device_id']]);
        }
        adminLog($db, 'demo_parking_fill', 'Demo occupancy surge simulated', [
            'booking_id' => $booking['id'],
            'zone_id' => $booking['zone_id'],
            'target_occupied' => $target,
        ]);
        $db->commit();
        adminDashboardInvalidateCaches();

        sendJSON([
            'status' => 'success',
            'message' => sprintf('%s is now running near capacity for the live demo.', $booking['zone_name'] ?? $booking['zone_id']),
            'focus' => ['metricGrid', 'comparisonList', 'zoneSnapshot', 'demoTimeline'],
            'step' => $step,
        ]);
    }

    if ($step === 'violation') {
        $booking = latestDemoBooking($db);
        if (!$booking) {
            sendJSON(['status' => 'error', 'message' => 'Run vehicle entry before triggering a violation.'], 400);
        }
        if (!adminTableExists($db, 'parking_violation')) {
            sendJSON(['status' => 'error', 'message' => 'parking_violation table is required for the violation demo step.'], 500);
        }

        $device = ensureDemoDevice($db, ['zone_id' => $booking['zone_id'], 'id' => $booking['slot_id']]);
        $violation = latestDemoViolation($db);
        $complaint = latestDemoComplaint($db);
        $complaintId = $complaint['id'] ?? adminGenerateUuid($db);
        $complaintCode = $complaint['complaint_code'] ?? ('CMP-DEMO-' . date('His') . '-' . random_int(10, 99));

        $db->beginTransaction();
        if (adminTableExists($db, 'iot_devices')) {
            adminExec($db, '
                UPDATE iot_devices
                SET connection_status = "offline", last_offline_at = NOW(), last_seen = DATE_SUB(NOW(), INTERVAL 16 MINUTE)
                WHERE device_id = :device_id
            ', ['device_id' => $device['device_id']]);
        }
        adminCreateAlert(
            $db,
            'device_offline',
            'Device offline during live demo',
            sprintf('Sensor %s stopped reporting from %s.', $device['device_id'], $booking['zone_name'] ?? $booking['zone_id']),
            'high',
            $device['device_id'],
            $booking['zone_id'],
            'iot_devices',
            'demo:device_offline:' . $device['device_id'],
            [
                'device_id' => $device['device_id'],
                'slot_id' => $booking['slot_id'],
                'booking_id' => $booking['id'],
            ]
        );

        if ($violation) {
            adminExec($db, '
                UPDATE parking_violation
                SET status = "pending", detected_at = NOW(), fine_amount = 500.00, violation_type = "unauthorized_parking"
                WHERE id = :id
            ', ['id' => $violation['id']]);
            $violationId = (string) $violation['id'];
        } else {
            adminExec($db, '
                INSERT INTO parking_violation (booking_id, transaction_id, slot_id, vehicle_id, violation_type, fine_amount, status, detected_at)
                VALUES (:booking_id, :transaction_id, :slot_id, :vehicle_id, "unauthorized_parking", 500.00, "pending", NOW())
            ', [
                'booking_id' => $booking['id'],
                'transaction_id' => $booking['transaction_id'],
                'slot_id' => $booking['slot_id'],
                'vehicle_id' => $booking['vehicle_id'],
            ]);
            $violationId = (string) $db->lastInsertId();
        }

        adminCreateAlert(
            $db,
            'parking_violation',
            'Parking violation detected',
            sprintf('Violation detected for vehicle %s at slot %s.', $booking['vehicle_number'], $booking['slot_number'] ?? $booking['slot_id']),
            'critical',
            $violationId,
            $booking['zone_id'],
            'parking_violation',
            'demo:parking_violation:' . $booking['id'],
            [
                'booking_id' => $booking['id'],
                'vehicle_id' => $booking['vehicle_id'],
                'slot_id' => $booking['slot_id'],
            ]
        );

        if ($complaint) {
            adminExec($db, '
                UPDATE complaints
                SET status = "open", priority = "High", type = "violation_escalation",
                    title = "Unauthorized parking escalation",
                    description = :description,
                    updated_at = NOW()
                WHERE id = :id
            ', [
                'id' => $complaintId,
                'description' => 'Enforcement intervention required for a live parking violation detected during the command center demo.',
            ]);
        } else {
            adminExec($db, '
                INSERT INTO complaints (
                    id, complaint_code, user_id, zone_id, slot_id, type, title, description,
                    priority, status, ai_category, ai_priority, requires_maintenance, created_at, updated_at
                ) VALUES (
                    :id, :complaint_code, :user_id, :zone_id, :slot_id, "violation_escalation",
                    "Unauthorized parking escalation", :description,
                    "High", "open", "Enforcement", "High", 1, NOW(), NOW()
                )
            ', [
                'id' => $complaintId,
                'complaint_code' => $complaintCode,
                'user_id' => $booking['user_id'],
                'zone_id' => $booking['zone_id'],
                'slot_id' => $booking['slot_id'],
                'description' => 'Enforcement intervention required for a live parking violation detected during the command center demo.',
            ]);
        }

        adminCreateAlert(
            $db,
            'complaint_created',
            'Complaint escalated for enforcement review',
            sprintf('Citizen support case %s opened for zone %s.', $complaintCode, $booking['zone_name'] ?? $booking['zone_id']),
            'high',
            $complaintId,
            $booking['zone_id'],
            'complaints',
            'demo:complaint:' . $complaintId,
            [
                'booking_id' => $booking['id'],
                'slot_id' => $booking['slot_id'],
            ]
        );

        adminCreateNotification(
            $db,
            'violation_detected',
            'Violation detected',
            'A parking violation was detected and forwarded to the enforcement desk.',
            'user',
            $booking['user_id'],
            'system',
            [
                'booking_id' => $booking['id'],
                'violation_id' => $violationId,
                'zone_id' => $booking['zone_id'],
            ]
        );
        adminLog($db, 'demo_violation', 'Demo violation cascade simulated', [
            'booking_id' => $booking['id'],
            'violation_id' => $violationId,
            'complaint_id' => $complaintId,
            'device_id' => $device['device_id'],
        ]);
        $db->commit();
        adminDashboardInvalidateCaches();

        sendJSON([
            'status' => 'success',
            'message' => 'Violation created, device went offline, and real-time alerts were pushed into the command queue.',
            'focus' => ['metricGrid', 'dashboardInsights', 'demoTimeline'],
            'step' => $step,
        ]);
    }

    if ($step === 'resolve') {
        $booking = latestDemoBooking($db);
        $complaint = latestDemoComplaint($db);
        $violation = latestDemoViolation($db);
        if (!$booking || !$complaint || !$violation) {
            sendJSON(['status' => 'error', 'message' => 'Run the violation step before resolving the incident.'], 400);
        }

        $device = ensureDemoDevice($db, ['zone_id' => $booking['zone_id'], 'id' => $booking['slot_id']]);
        $db->beginTransaction();
        adminExec($db, 'UPDATE complaints SET status = "resolved", updated_at = NOW() WHERE id = :id', ['id' => $complaint['id']]);
        adminExec($db, 'UPDATE parking_violation SET status = "resolved" WHERE id = :id', ['id' => $violation['id']]);
        adminExec($db, '
            UPDATE parking_slots
            SET state = CASE WHEN id = :slot_id THEN "available" ELSE state END,
                updated_at = NOW()
            WHERE zone_id = :zone_id
        ', [
            'slot_id' => $booking['slot_id'],
            'zone_id' => $booking['zone_id'],
        ]);
        if (adminTableExists($db, 'iot_devices')) {
            adminExec($db, '
                UPDATE iot_devices
                SET connection_status = "online", last_seen = NOW(), last_offline_at = NULL
                WHERE device_id = :device_id
            ', ['device_id' => $device['device_id']]);
        }
        adminExec($db, '
            UPDATE admin_alerts
            SET status = "read", updated_at = NOW()
            WHERE event_key = :device_event
               OR event_key = :violation_event
               OR event_key = :complaint_event
        ', [
            'device_event' => 'demo:device_offline:' . $device['device_id'],
            'violation_event' => 'demo:parking_violation:' . $booking['id'],
            'complaint_event' => 'demo:complaint:' . $complaint['id'],
        ]);
        adminCreateNotification(
            $db,
            'complaint_resolved',
            'Incident resolved',
            'The demo violation and complaint workflow has been successfully resolved by the control room.',
            'user',
            $booking['user_id'],
            'system',
            [
                'booking_id' => $booking['id'],
                'complaint_id' => $complaint['id'],
                'violation_id' => $violation['id'],
            ]
        );
        adminLog($db, 'demo_resolve', 'Demo incident resolved', [
            'booking_id' => $booking['id'],
            'complaint_id' => $complaint['id'],
            'violation_id' => $violation['id'],
            'device_id' => $device['device_id'],
        ]);
        $db->commit();
        adminDashboardInvalidateCaches();

        sendJSON([
            'status' => 'success',
            'message' => 'Incident resolved, alerts acknowledged, and device telemetry restored to healthy state.',
            'focus' => ['metricGrid', 'comparisonList', 'zoneSnapshot', 'demoTimeline'],
            'step' => $step,
        ]);
    }

    sendJSON(['status' => 'error', 'message' => 'Unsupported demo step'], 400);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    adminLog($db, 'demo_error', 'Demo mode failed', ['message' => $e->getMessage(), 'step' => $step]);
    sendJSON(['status' => 'error', 'message' => $e->getMessage()], 500);
}
