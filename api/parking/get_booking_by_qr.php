<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../../lib/parking_workflow.php';

$requestMethod = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$currentUser = vitacityCurrentUser();
$isAuthenticated = is_array($currentUser) && !empty($currentUser['id']);

if ($requestMethod === 'OPTIONS') {
    exit(0);
}

if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    sendError('Method not allowed.', 405);
}

if (!$isAuthenticated && $requestMethod !== 'GET') {
    sendError('Authentication required.', 401);
}

function vitacityParseQrInput(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [
            'booking_id' => '',
            'booking_code' => '',
            'vehicle_id' => '',
            'vehicle_number' => '',
            'user_id' => '',
        ];
    }

    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        return [
            'booking_id' => trim((string) ($decoded['booking_id'] ?? '')),
            'booking_code' => trim((string) ($decoded['booking_code'] ?? '')),
            'vehicle_id' => trim((string) ($decoded['vehicle_id'] ?? '')),
            'vehicle_number' => strtoupper(trim((string) ($decoded['vehicle_number'] ?? ''))),
            'user_id' => trim((string) ($decoded['user_id'] ?? '')),
        ];
    }

    if (filter_var($raw, FILTER_VALIDATE_URL)) {
        $query = (string) parse_url($raw, PHP_URL_QUERY);
        $queryData = [];
        parse_str($query, $queryData);

        if (!empty($queryData['qr_code'])) {
            return vitacityParseQrInput((string) $queryData['qr_code']);
        }

        return [
            'booking_id' => trim((string) ($queryData['booking_id'] ?? ($queryData['id'] ?? ''))),
            'booking_code' => trim((string) ($queryData['booking_code'] ?? '')),
            'vehicle_id' => trim((string) ($queryData['vehicle_id'] ?? '')),
            'vehicle_number' => strtoupper(trim((string) ($queryData['vehicle_number'] ?? ''))),
            'user_id' => trim((string) ($queryData['user_id'] ?? '')),
        ];
    }

    return [
        'booking_id' => '',
        'booking_code' => '',
        'vehicle_id' => '',
        'vehicle_number' => '',
        'user_id' => '',
    ];
}

function vitacityFindBookingByFilters(PDO $db, array $filters): ?array
{
    $where = [];
    $params = [];

    if (!empty($filters['booking_id'])) {
        $where[] = 'b.id = :booking_id';
        $params['booking_id'] = $filters['booking_id'];
    }
    if (!empty($filters['booking_code'])) {
        $where[] = 'b.booking_code = :booking_code';
        $params['booking_code'] = $filters['booking_code'];
    }
    if (!empty($filters['vehicle_id'])) {
        $where[] = 'b.vehicle_id = :vehicle_id';
        $params['vehicle_id'] = $filters['vehicle_id'];
    }
    if (!empty($filters['vehicle_number'])) {
        $where[] = "(UPPER(v.license_plate) = :vehicle_number_plate OR UPPER(COALESCE(v.vehicle_number, '')) = :vehicle_number_value)";
        $params['vehicle_number_plate'] = strtoupper($filters['vehicle_number']);
        $params['vehicle_number_value'] = strtoupper($filters['vehicle_number']);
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
            b.id AS booking_id,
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
            b.transaction_id,
            b.status,
            {$parkingStatusSelect} AS parking_status,
            {$arrivalTimeSelect} AS arrival_time,
            {$exitTimeSelect} AS exit_time,
            {$extraChargeSelect} AS extra_charge,
            {$finalPaymentStatusSelect} AS final_payment_status,
            u.full_name AS user_name,
            u.phone,
            COALESCE(NULLIF(v.vehicle_number, ''), v.license_plate) AS vehicle_number,
            v.vehicle_type,
            v.model,
            v.color,
            z.name AS zone_name,
            ps.slot_number
        FROM bookings b
        INNER JOIN users u ON u.id = b.user_id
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
    $input = $requestMethod === 'POST' ? getJSONInput() : $_GET;
    if (!$input && $requestMethod === 'POST') {
        $input = $_POST;
    }

    $rawQr = trim((string) ($input['qr_code'] ?? ($input['code'] ?? ($input['token'] ?? ''))));
    $explicitBookingId = trim((string) ($input['booking_id'] ?? ''));
    $explicitBookingCode = trim((string) ($input['booking_code'] ?? ''));

    $parsed = vitacityParseQrInput($rawQr);

    $booking = null;
    if ($explicitBookingId !== '') {
        $booking = vitacityFindBookingByFilters($db, ['booking_id' => $explicitBookingId]);
    }
    if (!$booking && $explicitBookingCode !== '') {
        $booking = vitacityFindBookingByFilters($db, ['booking_code' => $explicitBookingCode]);
    }
    if (!$booking && $parsed['booking_id'] !== '') {
        $booking = vitacityFindBookingByFilters($db, ['booking_id' => $parsed['booking_id']]);
    }
    if (!$booking && $parsed['booking_code'] !== '') {
        $booking = vitacityFindBookingByFilters($db, ['booking_code' => $parsed['booking_code']]);
    }
    if (!$booking && $parsed['vehicle_id'] !== '') {
        $booking = vitacityFindBookingByFilters($db, ['vehicle_id' => $parsed['vehicle_id']]);
    }
    if (!$booking && $parsed['vehicle_number'] !== '') {
        $booking = vitacityFindBookingByFilters($db, ['vehicle_number' => $parsed['vehicle_number']]);
    }

    if (!$booking && $rawQr !== '') {
        $booking = vitacityFindBookingByFilters($db, [
            'booking_id' => $rawQr,
            'vehicle_number' => $rawQr,
        ]);
    }

    if (!$booking) {
        sendError('Booking not found for scanned QR.', 404);
    }

    $parkingStatus = strtolower(trim((string) ($booking['parking_status'] ?? 'paid')));
    $paymentStatus = strtolower(trim((string) ($booking['payment_status'] ?? 'pending')));
    $arrivalTime = $booking['arrival_time'] ?? null;

    $hasParkingStatus = adminColumnExists($db, 'bookings', 'parking_status');
    $hasArrivalTime = adminColumnExists($db, 'bookings', 'arrival_time');

    if ($hasParkingStatus && $paymentStatus === 'paid' && in_array($parkingStatus, ['', 'paid', 'confirmed', 'reserved', 'pending'], true)) {
        $setParts = [
            "parking_status = 'arrived'",
            "updated_at = NOW()",
        ];
        if ($hasArrivalTime) {
            $setParts[] = 'arrival_time = COALESCE(arrival_time, NOW())';
        }
        if (adminColumnExists($db, 'bookings', 'actual_start')) {
            $setParts[] = 'actual_start = COALESCE(actual_start, NOW())';
        }
        $setParts[] = "status = CASE WHEN status IN ('pending','confirmed','reserved') THEN 'active' ELSE status END";

        adminExec($db, 'UPDATE bookings SET ' . implode(', ', $setParts) . ' WHERE id = :booking_id', [
            'booking_id' => $booking['booking_id'],
        ]);

        $booking = vitacityFindBookingByFilters($db, ['booking_id' => $booking['booking_id']]);
        $parkingStatus = strtolower(trim((string) ($booking['parking_status'] ?? 'arrived')));
        $arrivalTime = $booking['arrival_time'] ?? null;
    }

    $bookedMinutes = (int) ($booking['duration_minutes'] ?? 0);
    if ($bookedMinutes <= 0 && !empty($booking['scheduled_start']) && !empty($booking['scheduled_end'])) {
        $bookedMinutes = max(0, (int) ((strtotime((string) $booking['scheduled_end']) - strtotime((string) $booking['scheduled_start'])) / 60));
    }

    $elapsedMinutes = 0;
    $dbNowRow = adminFetchOne($db, 'SELECT NOW() AS now_ts');
    $dbNowTime = (string) ($dbNowRow['now_ts'] ?? date('Y-m-d H:i:s'));
    if (!empty($arrivalTime)) {
        $timerEnd = !empty($booking['exit_time']) ? strtotime((string) $booking['exit_time']) : strtotime($dbNowTime);
        $timerStart = strtotime((string) $arrivalTime);
        if ($timerStart > 0 && $timerEnd > $timerStart) {
            $elapsedMinutes = (int) floor(($timerEnd - $timerStart) / 60);
        }
    }

    ParkingWorkflow::syncLiveStateByBookingId($db, (string) $booking['booking_id']);

    sendSuccess('Booking found for QR.', [
        'booking_id' => $booking['booking_id'],
        'booking_code' => $booking['booking_code'],
        'user_id' => $booking['user_id'],
        'user_name' => $booking['user_name'],
        'owner_name' => $booking['user_name'],
        'phone' => $booking['phone'],
        'vehicle_id' => $booking['vehicle_id'],
        'vehicle_number' => $booking['vehicle_number'],
        'vehicle_type' => $booking['vehicle_type'],
        'type' => $booking['vehicle_type'],
        'model' => $booking['model'],
        'color' => $booking['color'],
        'zone' => $booking['zone_name'] ?: $booking['zone_id'],
        'zone_id' => $booking['zone_id'],
        'slot' => !empty($booking['slot_number']) ? ('Slot ' . $booking['slot_number']) : $booking['slot_id'],
        'slot_id' => $booking['slot_id'],
        'slot_number' => $booking['slot_number'] !== null ? (int) $booking['slot_number'] : null,
        'start_time' => $booking['scheduled_start'] ?? null,
        'end_time' => $booking['scheduled_end'] ?? null,
        'booking_time' => $booking['booked_at'] ?: $booking['scheduled_start'],
        'payment_status' => $booking['payment_status'],
        'arrival_status' => $booking['parking_status'] ?? 'paid',
        'parking_status' => $booking['parking_status'] ?? 'paid',
        'status' => $booking['status'],
        'arrival_time' => $booking['arrival_time'] ?? null,
        'exit_time' => $booking['exit_time'] ?? null,
        'extra_charge' => isset($booking['extra_charge']) ? (float) $booking['extra_charge'] : 0.0,
        'final_payment_status' => $booking['final_payment_status'] ?? 'not_required',
        'timer' => [
            'booked_minutes' => $bookedMinutes,
            'elapsed_minutes' => $elapsedMinutes,
            'overstay_minutes' => max(0, $elapsedMinutes - $bookedMinutes),
        ],
        'booking' => [
            'id' => $booking['booking_id'],
            'code' => $booking['booking_code'],
            'status' => $booking['status'],
            'parking_status' => $booking['parking_status'] ?? 'paid',
            'payment_status' => $booking['payment_status'],
            'booking_time' => $booking['booked_at'] ?: $booking['scheduled_start'],
        ],
    ]);
} catch (Throwable $e) {
    error_log('Get booking by QR error: ' . $e->getMessage());
    sendError('Failed to process scanned QR.', 500);
}
