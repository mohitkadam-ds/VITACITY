<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/require_auth.php';
require_once __DIR__ . '/../lib/parking_workflow.php';
require_once __DIR__ . '/../lib/consistency_repair.php';
require_once __DIR__ . '/../lib/user_qr.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

function resolveVehicleIdForUser(string $userId, ?string $vehicleId = null): ?string
{
    global $db;

    if (!empty($vehicleId)) {
        $vehicle = adminFetchOne(
            $db,
            "SELECT id FROM vehicles WHERE id = :id AND user_id = :user_id AND status = 'active' LIMIT 1",
            ['id' => $vehicleId, 'user_id' => $userId]
        );
        if ($vehicle) {
            return $vehicle['id'];
        }

        sendError('You are not authorized to use the selected vehicle.', 403);
    }

    $existing = adminFetchOne(
        $db,
        "SELECT id FROM vehicles WHERE user_id = :user_id AND status = 'active' ORDER BY registered_at ASC LIMIT 1",
        ['user_id' => $userId]
    );
    if ($existing) {
        return $existing['id'];
    }

    $newVehicleId = adminGenerateUuid($db);
    $tmpNumber = 'TMP' . strtoupper(substr(md5($userId . microtime(true)), 0, 7));
    $tmpPayload = (string) json_encode([
        'vehicle_id' => $newVehicleId,
        'vehicle_number' => $tmpNumber,
        'user_id' => $userId,
    ], JSON_UNESCAPED_SLASHES);

    adminExec($db, "
        INSERT INTO vehicles (
            id, user_id, license_plate, vehicle_number, vehicle_type, model, color, qr_code, qr_code_path, total_trips, status
        ) VALUES (
            :id, :user_id, :license_plate, :vehicle_number, '4W', 'Auto Assigned', 'Silver', :qr_code, :qr_code_path, 0, 'active'
        )
    ", [
        'id' => $newVehicleId,
        'user_id' => $userId,
        'license_plate' => $tmpNumber,
        'vehicle_number' => $tmpNumber,
        'qr_code' => $tmpPayload,
        'qr_code_path' => vitacityQrImageUrlFromPayload($tmpPayload),
    ]);

    return $newVehicleId;
}

function vitacityQrImageUrlFromPayload(string $payload): string
{
    return 'https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
        'size' => '320x320',
        'data' => $payload,
        'format' => 'png',
    ]);
}

function vitacityBookingScanUrl(string $bookingId): string
{
    return rtrim(vitacityAppUrl(), '/') . '/api/parking/get_booking_by_qr.php?booking_id=' . urlencode($bookingId);
}

function vitacityNormalizeDateTimeValue(string $value): ?string
{
    $candidate = trim($value);
    if ($candidate === '') {
        return null;
    }

    $candidate = str_replace('T', ' ', $candidate);
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $candidate) === 1) {
        $candidate .= ':00';
    }

    $timestamp = strtotime($candidate);
    if ($timestamp === false) {
        return null;
    }

    return date('Y-m-d H:i:s', $timestamp);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $input = getJSONInput();
    if (!$input) {
        $input = $_POST;
    }
    $vehicleId = trim((string) ($input['vehicle_id'] ?? ''));
    $zoneId = trim((string) ($input['zone_id'] ?? ''));
    $slotId = trim((string) ($input['slot_id'] ?? ''));
    $hours = max(1, min(24, (int) ($input['hours'] ?? 1)));
    $paymentMethod = strtolower(trim((string) ($input['payment_method'] ?? 'upi')));
    $paymentStatus = strtolower(trim((string) ($input['payment_status'] ?? 'paid')));
    $transactionId = trim((string) ($input['transaction_id'] ?? ''));
    $requestedStartTime = vitacityNormalizeDateTimeValue((string) ($input['start_time'] ?? ''));
    $requestedEndTime = vitacityNormalizeDateTimeValue((string) ($input['end_time'] ?? ''));

    if ($zoneId === '' || $slotId === '') {
        sendError('Zone and slot are required.', 400);
    }

    if ($transactionId === '') {
        $transactionId = 'TXN-' . strtoupper(substr(md5($currentUserId . $slotId . microtime(true)), 0, 16));
    }

    if (!in_array($paymentStatus, ['paid', 'failed'], true)) {
        $paymentStatus = 'paid';
    }

    try {
        if ($paymentStatus === 'failed') {
            if (adminTableExists($db, 'parking_payments')) {
                adminExec($db, "
                    INSERT INTO parking_payments (payment_id, session_id, amount, payment_method, payment_status, payment_time)
                    VALUES (:payment_id, NULL, 0, :payment_method, 'failed', NOW())
                    ON DUPLICATE KEY UPDATE payment_method = VALUES(payment_method), payment_status = 'failed', payment_time = NOW()
                ", [
                    'payment_id' => $transactionId,
                    'payment_method' => strtoupper($paymentMethod === 'upi' ? 'UPI' : $paymentMethod),
                ]);
            }

            adminCreateAlert(
                $db,
                'payment_failed',
                'Payment failure',
                sprintf('Payment failed for user %s in zone %s.', $currentUserId, $zoneId),
                'high',
                $transactionId,
                $zoneId,
                'parking_payments',
                'payment_failed:' . $transactionId,
                [
                    'user_id' => $currentUserId,
                    'slot_id' => $slotId,
                    'payment_method' => $paymentMethod,
                ]
            );

            adminCreateNotification(
                $db,
                'payment_failed',
                'Payment failed',
                'Your parking payment could not be completed. Please retry the transaction.',
                'user',
                $currentUserId,
                'system',
                [
                    'transaction_id' => $transactionId,
                    'zone_id' => $zoneId,
                    'slot_id' => $slotId,
                ]
            );

            sendError('Payment failed.', 402, [
                'transaction_id' => $transactionId,
            ]);
        }

        $resolvedVehicleId = resolveVehicleIdForUser($currentUserId, $vehicleId !== '' ? $vehicleId : null);
        if (!$resolvedVehicleId) {
            sendError('Vehicle could not be resolved for this booking.', 400);
        }

        vitacityEnsureUserQr($currentUserId);

        $slot = adminFetchOne(
            $db,
            "SELECT id, zone_id, state, slot_type, slot_number FROM parking_slots WHERE id = :slot_id LIMIT 1",
            ['slot_id' => $slotId]
        );
        if (!$slot || $slot['state'] !== 'available') {
            sendError('Slot not available.', 400);
        }
        if ($slot['zone_id'] !== $zoneId) {
            sendError('Selected slot does not belong to the selected zone.', 400);
        }

        $zone = adminFetchOne(
            $db,
            "SELECT id, name, dynamic_price_per_hour, base_price_per_hour FROM zones WHERE id = :zone_id LIMIT 1",
            ['zone_id' => $zoneId]
        );
        if (!$zone) {
            sendError('Zone not found.', 404);
        }

        $price = (float) ($zone['dynamic_price_per_hour'] ?? $zone['base_price_per_hour']);
        $bookingCode = 'VTC-' . date('YmdHis') . random_int(100, 999);
        $bookingId = adminGenerateUuid($db);

        $scheduledStart = $requestedStartTime ?: date('Y-m-d H:i:s');
        $scheduledEnd = date('Y-m-d H:i:s', strtotime($scheduledStart . ' +' . $hours . ' hours'));
        $durationMinutes = $hours * 60;
        if ($requestedStartTime !== null && $requestedEndTime !== null) {
            $startTs = strtotime($requestedStartTime);
            $endTs = strtotime($requestedEndTime);
            if ($startTs !== false && $endTs !== false && $endTs > $startTs) {
                $scheduledStart = $requestedStartTime;
                $durationMinutes = max(1, (int) round(($endTs - $startTs) / 60));
                $hours = max(1, min(24, (int) ceil($durationMinutes / 60)));
                $durationMinutes = $hours * 60;
                $scheduledEnd = date('Y-m-d H:i:s', strtotime($scheduledStart . ' +' . $hours . ' hours'));
            }
        }
        $totalCost = round($price * $hours, 2);

        $hasParkingStatus = adminColumnExists($db, 'bookings', 'parking_status');
        $hasArrivalTime = adminColumnExists($db, 'bookings', 'arrival_time');
        $hasExitTime = adminColumnExists($db, 'bookings', 'exit_time');
        $hasExtraCharge = adminColumnExists($db, 'bookings', 'extra_charge');
        $hasFinalPaymentStatus = adminColumnExists($db, 'bookings', 'final_payment_status');
        $hasFinalTransactionId = adminColumnExists($db, 'bookings', 'final_transaction_id');
        $hasFinalPaymentAt = adminColumnExists($db, 'bookings', 'final_payment_at');

        $columns = [
            'id', 'booking_code', 'user_id', 'vehicle_id', 'zone_id', 'slot_id', 'scheduled_start', 'scheduled_end',
            'duration_minutes', 'hourly_rate', 'total_cost', 'payment_status', 'payment_method', 'transaction_id',
            'payment_completed_at', 'status', 'created_at', 'updated_at'
        ];
        $values = [
            ':id', ':code', ':user_id', ':vehicle_id', ':zone_id', ':slot_id', ':scheduled_start', ':scheduled_end',
            ':duration_minutes', ':rate', ':total_cost', "'paid'", ':payment_method', ':transaction_id',
            'NOW()', "'confirmed'", 'NOW()', 'NOW()'
        ];

        if ($hasParkingStatus) {
            $columns[] = 'parking_status';
            $values[] = "'paid'";
        }
        if ($hasArrivalTime) {
            $columns[] = 'arrival_time';
            $values[] = 'NULL';
        }
        if ($hasExitTime) {
            $columns[] = 'exit_time';
            $values[] = 'NULL';
        }
        if ($hasExtraCharge) {
            $columns[] = 'extra_charge';
            $values[] = '0.00';
        }
        if ($hasFinalPaymentStatus) {
            $columns[] = 'final_payment_status';
            $values[] = "'not_required'";
        }
        if ($hasFinalTransactionId) {
            $columns[] = 'final_transaction_id';
            $values[] = 'NULL';
        }
        if ($hasFinalPaymentAt) {
            $columns[] = 'final_payment_at';
            $values[] = 'NULL';
        }

        $db->beginTransaction();

        adminExec($db, sprintf(
            'INSERT INTO bookings (%s) VALUES (%s)',
            implode(', ', $columns),
            implode(', ', $values)
        ), [
            'id' => $bookingId,
            'code' => $bookingCode,
            'user_id' => $currentUserId,
            'vehicle_id' => $resolvedVehicleId,
            'zone_id' => $zoneId,
            'slot_id' => $slotId,
            'scheduled_start' => $scheduledStart,
            'scheduled_end' => $scheduledEnd,
            'duration_minutes' => $durationMinutes,
            'rate' => $price,
            'total_cost' => $totalCost,
            'payment_method' => $paymentMethod,
            'transaction_id' => $transactionId,
        ]);

        adminExec($db, "UPDATE parking_slots SET state = 'reserved', updated_at = NOW() WHERE id = :slot_id", ['slot_id' => $slotId]);
        adminExec($db, 'UPDATE users SET reward_points = reward_points + 10, updated_at = NOW() WHERE id = :user_id', ['user_id' => $currentUserId]);
        adminExec($db, 'UPDATE vehicles SET total_trips = total_trips + 1 WHERE id = :vehicle_id', ['vehicle_id' => $resolvedVehicleId]);

        $iotContext = ParkingWorkflow::syncBookingAfterPayment($db, [
            'id' => $bookingId,
            'transaction_id' => $transactionId,
            'user_id' => $currentUserId,
            'vehicle_id' => $resolvedVehicleId,
            'zone_id' => $zoneId,
            'slot_id' => $slotId,
            'scheduled_start' => $scheduledStart,
            'scheduled_end' => $scheduledEnd,
            'duration_minutes' => $durationMinutes,
            'payment_method' => $paymentMethod,
            'total_cost' => $totalCost,
        ]);

        ParkingWorkflow::syncLiveStateByBookingId($db, $bookingId);
        $consistency = vitacityEnsureBookingConsistency($db, $bookingId);
        if (($consistency['payment_linked'] ?? false) !== true || ($consistency['live_state_linked'] ?? false) !== true) {
            throw new RuntimeException('Booking consistency verification failed.');
        }

        $vehicleRow = adminFetchOne($db, 'SELECT license_plate, vehicle_number FROM vehicles WHERE id = :id LIMIT 1', ['id' => $resolvedVehicleId]);
        $vehicleNumber = trim((string) ($vehicleRow['vehicle_number'] ?? ''));
        if ($vehicleNumber === '') {
            $vehicleNumber = (string) ($vehicleRow['license_plate'] ?? '');
        }

        $zoneLabel = trim((string) ($zone['name'] ?? ''));
        if ($zoneLabel === '') {
            $zoneLabel = $zoneId;
        }
        $slotLabel = $slotId;
        if (!empty($slot['slot_number'])) {
            $slotLabel = 'Slot ' . $slot['slot_number'];
        }
        $ownerName = trim((string) ($currentUser['full_name'] ?? ''));
        $ownerPhone = trim((string) ($currentUser['phone'] ?? ''));

        $receiptQrPayload = (string) json_encode([
            'booking_id' => $bookingId,
            'vehicle_id' => $resolvedVehicleId,
            'vehicle_number' => $vehicleNumber,
            'user_name' => $ownerName,
            'phone' => $ownerPhone,
            'zone' => $zoneLabel,
            'slot' => $slotLabel,
            'start_time' => $scheduledStart,
            'end_time' => $scheduledEnd,
            'status' => 'paid',
            'user_id' => $currentUserId,
        ], JSON_UNESCAPED_SLASHES);
        $receiptQrImageUrl = vitacityQrImageUrlFromPayload($receiptQrPayload);

        adminCreateNotification(
            $db,
            'payment_success',
            'Payment confirmed',
            sprintf('Payment received for booking %s.', $bookingCode),
            'user',
            $currentUserId,
            'system',
            [
                'booking_id' => $bookingId,
                'booking_code' => $bookingCode,
                'transaction_id' => $transactionId,
                'amount' => $totalCost,
            ]
        );

        $db->commit();

        sendSuccess('Booking confirmed.', [
            'booking_id' => $bookingId,
            'booking_code' => $bookingCode,
            'vehicle_id' => $resolvedVehicleId,
            'vehicle_number' => $vehicleNumber,
            'reward_points_earned' => 10,
            'total_cost' => $totalCost,
            'payment_method' => $paymentMethod,
            'transaction_id' => $transactionId,
            'start_time' => $scheduledStart,
            'end_time' => $scheduledEnd,
            'receipt_url' => '/VITACITY/api/parking/generate_receipt.php?booking_id=' . urlencode($bookingId),
            'qr_scan_url' => vitacityBookingScanUrl($bookingId),
            'receipt_qr_payload' => $receiptQrPayload,
            'receipt_qr_image_url' => $receiptQrImageUrl,
            'booking' => [
                'booking_id' => $bookingId,
                'booking_code' => $bookingCode,
                'status' => 'confirmed',
                'parking_status' => 'paid',
                'vehicle_id' => $resolvedVehicleId,
                'vehicle_number' => $vehicleNumber,
                'reward_points_earned' => 10,
                'total_cost' => $totalCost,
                'payment_method' => $paymentMethod,
                'transaction_id' => $transactionId,
                'start_time' => $scheduledStart,
                'end_time' => $scheduledEnd,
                'receipt_url' => '/VITACITY/api/parking/generate_receipt.php?booking_id=' . urlencode($bookingId),
                'qr_scan_url' => vitacityBookingScanUrl($bookingId),
                'receipt_qr_payload' => $receiptQrPayload,
                'receipt_qr_image_url' => $receiptQrImageUrl,
                'iot' => $iotContext,
            ],
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Booking error: ' . $e->getMessage());
        sendError('Booking failed.', 500);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    try {
        vitacityRunConsistencyRepair($db, 25, 60);
    } catch (Throwable $repairError) {
        error_log('Booking consistency repair warning: ' . $repairError->getMessage());
    }

    $requestedBookingId = trim((string) ($_GET['id'] ?? ''));
    $status = trim((string) ($_GET['status'] ?? ''));
    $limit = max(1, min(100, (int) ($_GET['limit'] ?? 50)));

    $vehicleNumberSelect = adminColumnExists($db, 'vehicles', 'vehicle_number')
        ? "COALESCE(NULLIF(v.vehicle_number, ''), v.license_plate)"
        : 'v.license_plate';
    $parkingStatusSelect = adminColumnExists($db, 'bookings', 'parking_status') ? 'b.parking_status' : "'paid'";
    $arrivalTimeSelect = adminColumnExists($db, 'bookings', 'arrival_time') ? 'b.arrival_time' : 'NULL';
    $exitTimeSelect = adminColumnExists($db, 'bookings', 'exit_time') ? 'b.exit_time' : 'NULL';
    $extraChargeSelect = adminColumnExists($db, 'bookings', 'extra_charge') ? 'b.extra_charge' : '0.00';
    $finalPaymentStatusSelect = adminColumnExists($db, 'bookings', 'final_payment_status') ? 'b.final_payment_status' : "'not_required'";

    $sql = "
        SELECT
            b.id,
            b.booking_code,
            b.vehicle_id,
            b.zone_id,
            b.slot_id,
            b.scheduled_start,
            b.scheduled_end,
            b.actual_start,
            b.actual_end,
            b.booked_at,
            b.created_at,
            b.status,
            {$parkingStatusSelect} AS parking_status,
            {$arrivalTimeSelect} AS arrival_time,
            {$exitTimeSelect} AS exit_time,
            {$extraChargeSelect} AS extra_charge,
            {$finalPaymentStatusSelect} AS final_payment_status,
            b.payment_method,
            b.transaction_id,
            b.hourly_rate,
            b.total_cost,
            v.license_plate,
            {$vehicleNumberSelect} AS vehicle_number,
            z.name AS zone_name,
            ps.slot_number
        FROM bookings b
        LEFT JOIN vehicles v ON b.vehicle_id = v.id
        LEFT JOIN zones z ON b.zone_id = z.id
        LEFT JOIN parking_slots ps ON b.slot_id = ps.id
        WHERE b.user_id = :user_id
    ";
    $params = ['user_id' => $currentUserId];

    if ($status !== '') {
        $sql .= ' AND b.status = :status';
        $params['status'] = $status;
    }
    if ($requestedBookingId !== '') {
        $sql .= ' AND b.id = :booking_id';
        $params['booking_id'] = $requestedBookingId;
        $limit = 1;
    }

    $sql .= ' ORDER BY COALESCE(b.booked_at, b.created_at) DESC LIMIT ' . $limit;
    $bookings = adminFetchAll($db, $sql, $params);
    $mappedBookings = array_map(static function (array $b): array {
        return [
            'id' => $b['id'],
            'code' => $b['booking_code'],
            'vehicle_id' => $b['vehicle_id'] ?? null,
            'vehicle' => $b['license_plate'],
            'vehicle_number' => $b['vehicle_number'] ?? $b['license_plate'],
            'zone_id' => $b['zone_id'],
            'zone_name' => $b['zone_name'],
            'slot_id' => $b['slot_id'],
            'slot_number' => isset($b['slot_number']) ? (int) $b['slot_number'] : null,
            'start' => $b['scheduled_start'],
            'end' => $b['scheduled_end'],
            'start_time' => $b['scheduled_start'],
            'end_time' => $b['scheduled_end'],
            'booking_time' => $b['booked_at'] ?? $b['created_at'],
            'entry_time' => $b['actual_start'] ?? $b['scheduled_start'],
            'exit_time' => $b['actual_end'] ?? $b['scheduled_end'],
            'status' => $b['status'],
            'parking_status' => $b['parking_status'] ?? null,
            'arrival_time' => $b['arrival_time'] ?? null,
            'exit_time_actual' => $b['exit_time'] ?? null,
            'extra_charge' => isset($b['extra_charge']) ? (float) $b['extra_charge'] : 0.0,
            'final_payment_status' => $b['final_payment_status'] ?? null,
            'payment_method' => $b['payment_method'],
            'transaction_id' => $b['transaction_id'],
            'rate' => (float) $b['hourly_rate'],
            'total_cost' => $b['total_cost'] !== null ? (float) $b['total_cost'] : null,
            'receipt_url' => '/VITACITY/api/parking/generate_receipt.php?booking_id=' . urlencode($b['id']),
            'qr_scan_url' => vitacityBookingScanUrl((string) $b['id']),
        ];
    }, $bookings);

    sendSuccess('Bookings loaded.', [
        'bookings' => $mappedBookings,
        'booking' => $requestedBookingId !== '' ? ($mappedBookings[0] ?? null) : null,
        'total' => count($mappedBookings),
    ]);
}

sendError('Method not allowed.', 405);
