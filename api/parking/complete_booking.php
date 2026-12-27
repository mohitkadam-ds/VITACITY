<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../../lib/parking_workflow.php';
require_once __DIR__ . '/../../lib/consistency_repair.php';

$currentUser = vitacityRequireUser();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendError('POST required.', 405);
}

function vitacityCompleteParseQr(string $raw): array
{
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return [
            'booking_id' => '',
            'vehicle_id' => '',
            'vehicle_number' => '',
        ];
    }

    return [
        'booking_id' => trim((string) ($decoded['booking_id'] ?? '')),
        'vehicle_id' => trim((string) ($decoded['vehicle_id'] ?? '')),
        'vehicle_number' => strtoupper(trim((string) ($decoded['vehicle_number'] ?? ''))),
    ];
}

function vitacityCompleteFindBooking(PDO $db, string $bookingId = '', string $vehicleId = '', string $vehicleNumber = ''): ?array
{
    $where = [];
    $params = [];

    if ($bookingId !== '') {
        $where[] = 'b.id = :booking_id';
        $params['booking_id'] = $bookingId;
    }
    if ($vehicleId !== '') {
        $where[] = 'b.vehicle_id = :vehicle_id';
        $params['vehicle_id'] = $vehicleId;
    }
    if ($vehicleNumber !== '') {
        $where[] = "(UPPER(v.license_plate) = :vehicle_number_plate OR UPPER(COALESCE(v.vehicle_number, '')) = :vehicle_number_value)";
        $params['vehicle_number_plate'] = strtoupper($vehicleNumber);
        $params['vehicle_number_value'] = strtoupper($vehicleNumber);
    }

    if (!$where) {
        return null;
    }

    $parkingStatusSelect = adminColumnExists($db, 'bookings', 'parking_status') ? 'b.parking_status' : "'paid'";
    $arrivalTimeSelect = adminColumnExists($db, 'bookings', 'arrival_time') ? 'b.arrival_time' : 'b.actual_start';
    $exitTimeSelect = adminColumnExists($db, 'bookings', 'exit_time') ? 'b.exit_time' : 'b.actual_end';
    $extraChargeSelect = adminColumnExists($db, 'bookings', 'extra_charge') ? 'b.extra_charge' : '0.00';
    $finalPaymentStatusSelect = adminColumnExists($db, 'bookings', 'final_payment_status') ? 'b.final_payment_status' : "'not_required'";

    $sql = "
        SELECT
            b.id,
            b.booking_code,
            b.user_id,
            b.vehicle_id,
            b.zone_id,
            b.slot_id,
            b.booked_at,
            b.scheduled_start,
            b.scheduled_end,
            b.actual_start,
            b.actual_end,
            b.duration_minutes,
            b.hourly_rate,
            b.total_cost,
            b.payment_status,
            b.payment_method,
            b.status,
            {$parkingStatusSelect} AS parking_status,
            {$arrivalTimeSelect} AS arrival_time,
            {$exitTimeSelect} AS exit_time,
            {$extraChargeSelect} AS extra_charge,
            {$finalPaymentStatusSelect} AS final_payment_status,
            COALESCE(NULLIF(v.vehicle_number, ''), v.license_plate) AS vehicle_number,
            v.vehicle_type,
            z.name AS zone_name,
            ps.slot_number
        FROM bookings b
        INNER JOIN vehicles v ON v.id = b.vehicle_id
        LEFT JOIN zones z ON z.id = b.zone_id
        LEFT JOIN parking_slots ps ON ps.id = b.slot_id
        WHERE " . implode(' OR ', $where) . "
        ORDER BY b.created_at DESC
        LIMIT 1
    ";

    return adminFetchOne($db, $sql, $params);
}

try {
    $input = getJSONInput();
    if (!$input) {
        $input = $_POST;
    }

    $bookingId = trim((string) ($input['booking_id'] ?? ''));
    $qrCode = trim((string) ($input['qr_code'] ?? ''));
    $collectPayment = (bool) ($input['collect_payment'] ?? false);
    $paymentMethod = strtolower(trim((string) ($input['payment_method'] ?? 'upi')));
    $providedTransactionId = trim((string) ($input['transaction_id'] ?? ''));

    $parsed = vitacityCompleteParseQr($qrCode);

    $booking = vitacityCompleteFindBooking(
        $db,
        $bookingId !== '' ? $bookingId : $parsed['booking_id'],
        $parsed['vehicle_id'],
        $parsed['vehicle_number']
    );

    if (!$booking) {
        sendError('Booking not found for completion.', 404);
    }

    $hasParkingStatus = adminColumnExists($db, 'bookings', 'parking_status');
    $hasArrivalTime = adminColumnExists($db, 'bookings', 'arrival_time');
    $hasExitTime = adminColumnExists($db, 'bookings', 'exit_time');
    $hasExtraCharge = adminColumnExists($db, 'bookings', 'extra_charge');
    $hasFinalPaymentStatus = adminColumnExists($db, 'bookings', 'final_payment_status');
    $hasFinalTransactionId = adminColumnExists($db, 'bookings', 'final_transaction_id');
    $hasFinalPaymentAt = adminColumnExists($db, 'bookings', 'final_payment_at');

    $dbNowRow = adminFetchOne($db, 'SELECT NOW() AS now_ts');
    $dbNowTime = (string) ($dbNowRow['now_ts'] ?? date('Y-m-d H:i:s'));
    $arrivalTime = $booking['arrival_time'] ?: ($booking['actual_start'] ?: $dbNowTime);
    $exitTime = $dbNowTime;

    $bookedMinutes = (int) ($booking['duration_minutes'] ?? 0);
    if ($bookedMinutes <= 0 && !empty($booking['scheduled_start']) && !empty($booking['scheduled_end'])) {
        $bookedMinutes = max(0, (int) ((strtotime((string) $booking['scheduled_end']) - strtotime((string) $booking['scheduled_start'])) / 60));
    }

    $actualMinutes = max(0, (int) floor((strtotime($exitTime) - strtotime((string) $arrivalTime)) / 60));
    $overstayMinutes = max(0, $actualMinutes - $bookedMinutes);
    $hourlyRate = (float) ($booking['hourly_rate'] ?? 0);
    $extraCharge = round(($hourlyRate / 60) * $overstayMinutes, 2);

    $finalPaymentRequired = $extraCharge > 0;
    $finalPaymentStatus = 'not_required';
    $finalTransactionId = null;
    $finalPaymentAt = null;

    if ($finalPaymentRequired) {
        if ($collectPayment) {
            $finalPaymentStatus = 'paid';
            $finalTransactionId = $providedTransactionId !== ''
                ? $providedTransactionId
                : ('TXN-FINAL-' . strtoupper(substr(md5($booking['id'] . microtime(true)), 0, 12)));
            $finalPaymentAt = $dbNowTime;
        } else {
            $finalPaymentStatus = 'pending';
        }
    }

    $db->beginTransaction();

    $set = [
        "status = 'completed'",
        "updated_at = NOW()",
    ];
    $params = [
        'booking_id' => $booking['id'],
        'actual_end' => $exitTime,
    ];

    if (adminColumnExists($db, 'bookings', 'actual_end')) {
        $set[] = 'actual_end = :actual_end';
    }
    if ($hasParkingStatus) {
        $set[] = "parking_status = 'exited'";
    }
    if ($hasArrivalTime) {
        $set[] = 'arrival_time = COALESCE(arrival_time, :arrival_time)';
        $params['arrival_time'] = $arrivalTime;
    }
    if ($hasExitTime) {
        $set[] = 'exit_time = :exit_time';
        $params['exit_time'] = $exitTime;
    }
    if ($hasExtraCharge) {
        $set[] = 'extra_charge = :extra_charge';
        $params['extra_charge'] = $extraCharge;
    }
    if ($hasFinalPaymentStatus) {
        $set[] = 'final_payment_status = :final_payment_status';
        $params['final_payment_status'] = $finalPaymentStatus;
    }
    if ($hasFinalTransactionId) {
        $set[] = 'final_transaction_id = :final_transaction_id';
        $params['final_transaction_id'] = $finalTransactionId;
    }
    if ($hasFinalPaymentAt) {
        $set[] = 'final_payment_at = :final_payment_at';
        $params['final_payment_at'] = $finalPaymentAt;
    }

    adminExec($db, 'UPDATE bookings SET ' . implode(', ', $set) . ' WHERE id = :booking_id', $params);

    adminExec($db, "UPDATE parking_slots SET state = 'available', updated_at = NOW() WHERE id = :slot_id", [
        'slot_id' => $booking['slot_id'],
    ]);
    $slotId = trim((string) ($booking['slot_id'] ?? ''));
    error_log('EXIT SLOT ID: ' . $slotId);

    if (adminTableExists($db, 'parking_allotment')) {
        $bookingTransactionId = trim((string) ($booking['transaction_id'] ?? ''));
        $allotmentTransactionId = $bookingTransactionId !== '' ? $bookingTransactionId : (string) $booking['id'];
        adminExec($db, "
            UPDATE parking_allotment
            SET
                parking_status = 'empty',
                actual_duration_minutes = :actual_minutes,
                parking_exit_time = :exit_time
            WHERE transaction_id = :transaction_id
            ORDER BY created_at DESC
            LIMIT 1
        ", [
            'actual_minutes' => $actualMinutes,
            'exit_time' => $exitTime,
            'transaction_id' => $allotmentTransactionId,
        ]);
    }

    ParkingWorkflow::syncLiveStateByBookingId($db, (string) $booking['id']);
    if (adminTableExists($db, 'vitacity_live_state')
        && adminColumnExists($db, 'vitacity_live_state', 'occupancy_status')
        && adminColumnExists($db, 'vitacity_live_state', 'led_status')
    ) {
        adminExec(
            $db,
            "UPDATE vitacity_live_state
             SET led_status = 'green'
             WHERE occupancy_status = 'available'
               AND (led_status IS NULL OR LOWER(led_status) <> 'green')"
        );
    }
    error_log('LED updated to GREEN');

    $consistency = vitacityEnsureBookingConsistency($db, (string) $booking['id']);
    if (($consistency['payment_linked'] ?? true) !== true || ($consistency['live_state_linked'] ?? false) !== true) {
        error_log('Completion consistency warning [api/parking/complete_booking.php]: ' . json_encode([
            'booking_id' => (string) $booking['id'],
            'actions' => $consistency['actions'] ?? [],
            'payment_linked' => $consistency['payment_linked'] ?? null,
            'live_state_linked' => $consistency['live_state_linked'] ?? null,
        ], JSON_UNESCAPED_SLASHES));
    }

    $db->commit();

    sendSuccess('Booking completed successfully.', [
        'booking_id' => $booking['id'],
        'booking_code' => $booking['booking_code'],
        'vehicle_id' => $booking['vehicle_id'],
        'vehicle_number' => $booking['vehicle_number'],
        'zone' => $booking['zone_name'] ?: $booking['zone_id'],
        'slot' => !empty($booking['slot_number']) ? ('Slot ' . $booking['slot_number']) : $booking['slot_id'],
        'arrival_time' => $arrivalTime,
        'exit_time' => $exitTime,
        'booked_minutes' => $bookedMinutes,
        'actual_minutes' => $actualMinutes,
        'overstay_minutes' => $overstayMinutes,
        'hourly_rate' => $hourlyRate,
        'extra_charge' => $extraCharge,
        'final_payment_required' => $finalPaymentRequired,
        'final_payment_status' => $finalPaymentStatus,
        'final_transaction_id' => $finalTransactionId,
        'receipt_url' => '/VITACITY/api/parking/generate_receipt.php?booking_id=' . urlencode((string) $booking['id']),
        'next' => $finalPaymentRequired && !$collectPayment
            ? '/VITACITY/public/final-payment.html?booking_id=' . urlencode((string) $booking['id']) . '&extra_charge=' . urlencode((string) $extraCharge)
            : null,
    ]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    error_log('Complete booking error: ' . $e->getMessage());
    sendError('Failed to complete booking.', 500);
}

