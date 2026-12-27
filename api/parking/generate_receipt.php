<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../../lib/parking_workflow.php';
require_once __DIR__ . '/../../lib/simple_pdf.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendError('Method not allowed.', 405);
}

$bookingId = trim((string) ($_GET['booking_id'] ?? ''));
$bookingCode = trim((string) ($_GET['booking_code'] ?? ''));

if ($bookingId === '' && $bookingCode === '') {
    sendError('booking_id or booking_code is required.', 400);
}

try {
    $receipt = ParkingWorkflow::receiptData($db, [
        'booking_id' => $bookingId,
        'booking_code' => $bookingCode,
    ]);

    if (!$receipt) {
        sendError('Booking not found.', 404);
    }
    if ((string) ($receipt['user_id'] ?? '') !== $currentUserId) {
        sendError('You are not authorized to access this receipt.', 403);
    }

    $entryTime = $receipt['actual_start'] ?: ($receipt['arrival_time'] ?? $receipt['scheduled_start']);
    $exitTime = $receipt['actual_end'] ?: ($receipt['exit_time'] ?? $receipt['scheduled_end']);
    $durationMinutes = (int) ($receipt['duration_minutes'] ?? 0);

    if ($durationMinutes <= 0 && $entryTime && $exitTime) {
        $entry = new DateTimeImmutable($entryTime);
        $exit = new DateTimeImmutable($exitTime);
        $durationMinutes = max(0, (int) (($exit->getTimestamp() - $entry->getTimestamp()) / 60));
    }

    $durationDisplay = sprintf('%d hr %d min', intdiv($durationMinutes, 60), $durationMinutes % 60);
    $receiptNumber = $receipt['receipt_number'] ?: ('RCT-' . strtoupper(substr(str_replace('-', '', $receipt['id']), 0, 10)));

    $vehicleNumber = trim((string) ($receipt['vehicle_number'] ?? ''));
    if ($vehicleNumber === '') {
        $vehicleNumber = (string) ($receipt['license_plate'] ?? 'NA');
    }

    $extraCharge = isset($receipt['extra_charge']) ? (float) $receipt['extra_charge'] : 0.0;
    $baseAmount = (float) ($receipt['total_cost'] ?? 0);
    $finalAmount = $baseAmount + $extraCharge;

    $receiptQrPayload = (string) json_encode([
        'booking_id' => $receipt['id'],
        'vehicle_id' => $receipt['vehicle_id'] ?? null,
        'vehicle_number' => $vehicleNumber,
        'user_name' => $receipt['customer_name'] ?? '',
        'phone' => (string) ($currentUser['phone'] ?? ''),
        'zone' => trim((string) ($receipt['zone_name'] ?? '')) !== '' ? $receipt['zone_name'] : ($receipt['zone_id'] ?? null),
        'slot' => !empty($receipt['slot_number']) ? ('Slot ' . $receipt['slot_number']) : ($receipt['slot_id'] ?? null),
        'start_time' => $receipt['scheduled_start'] ?? null,
        'end_time' => $receipt['scheduled_end'] ?? null,
        'status' => (string) ($receipt['payment_status'] ?? 'paid'),
        'user_id' => $receipt['user_id'] ?? null,
    ], JSON_UNESCAPED_SLASHES);

    $db->prepare("UPDATE bookings SET receipt_number = COALESCE(receipt_number, :receipt_number), receipt_generated_at = COALESCE(receipt_generated_at, NOW()), updated_at = NOW() WHERE id = :booking_id")
        ->execute([
            'receipt_number' => $receiptNumber,
            'booking_id' => $receipt['id'],
        ]);

    $pdf = SimplePdfDocument::renderReceipt([
        'title' => 'VITACITY Parking Receipt',
        'subtitle' => 'Smart Parking + AI Platform',
        'receipt_number' => $receiptNumber,
        'issued_at' => date('Y-m-d H:i:s'),
        'currency' => 'INR',
        'amount' => number_format($finalAmount, 2),
        'sections' => [
            [
                'title' => 'Customer & Vehicle',
                'items' => [
                    ['label' => 'Customer Name', 'value' => $receipt['customer_name']],
                    ['label' => 'Vehicle Number', 'value' => $vehicleNumber],
                    ['label' => 'Vehicle Type', 'value' => (string) ($receipt['vehicle_type'] ?? 'NA')],
                    ['label' => 'Booking Code', 'value' => $receipt['booking_code']],
                ],
            ],
            [
                'title' => 'Parking Details',
                'items' => [
                    ['label' => 'Parking Zone', 'value' => $receipt['zone_name'] . ' (' . $receipt['zone_id'] . ')'],
                    ['label' => 'Slot', 'value' => $receipt['slot_id'] . ' / Slot ' . $receipt['slot_number']],
                    ['label' => 'Booking Time', 'value' => ($receipt['booked_at'] ?: $receipt['created_at'])],
                    ['label' => 'Start Time', 'value' => ($receipt['scheduled_start'] ?: $entryTime ?: 'NA')],
                    ['label' => 'End Time', 'value' => ($receipt['scheduled_end'] ?: $exitTime ?: 'NA')],
                    ['label' => 'Entry Time', 'value' => ($entryTime ?: 'NA')],
                    ['label' => 'Exit Time', 'value' => ($exitTime ?: 'NA')],
                    ['label' => 'Total Duration', 'value' => $durationDisplay],
                    ['label' => 'Arrival Status', 'value' => (string) ($receipt['parking_status'] ?? $receipt['status'] ?? 'paid')],
                ],
            ],
            [
                'title' => 'Payment',
                'items' => [
                    ['label' => 'Base Amount', 'value' => number_format($baseAmount, 2)],
                    ['label' => 'Extra Charge', 'value' => number_format($extraCharge, 2)],
                    ['label' => 'Final Amount', 'value' => number_format($finalAmount, 2)],
                    ['label' => 'Payment Method', 'value' => strtoupper((string) ($receipt['payment_method'] ?: 'UPI'))],
                    ['label' => 'Transaction ID', 'value' => ($receipt['transaction_id'] ?: 'NA')],
                    ['label' => 'Final Payment Status', 'value' => (string) ($receipt['final_payment_status'] ?? 'not_required')],
                    ['label' => 'Payment Completed', 'value' => ($receipt['payment_completed_at'] ?: ($receipt['updated_at'] ?? 'NA'))],
                ],
            ],
            [
                'title' => 'Receipt QR Payload',
                'items' => [
                    ['label' => 'QR JSON', 'value' => $receiptQrPayload],
                ],
            ],
        ],
    ]);

    $filename = 'VITACITY-Receipt-' . preg_replace('/[^A-Za-z0-9\-]/', '', (string) $receipt['booking_code']) . '.pdf';
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
} catch (Throwable $e) {
    error_log('Receipt generation error: ' . $e->getMessage());
    sendError('Failed to generate receipt.', 500);
}
