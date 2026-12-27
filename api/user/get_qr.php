<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../../lib/user_qr.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (!in_array(($_SERVER['REQUEST_METHOD'] ?? 'GET'), ['GET', 'POST'], true)) {
    sendError('Method not allowed.', 405);
}

function buildQrImageUrl(string $token): string
{
    return 'https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
        'size' => '320x320',
        'data' => $token,
        'format' => 'png',
    ]);
}

function vitacityVehicleQrPayload(string $vehicleId, string $vehicleNumber, string $userId): string
{
    return (string) json_encode([
        'vehicle_id' => $vehicleId,
        'vehicle_number' => $vehicleNumber,
        'user_id' => $userId,
    ], JSON_UNESCAPED_SLASHES);
}

try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $input = $method === 'POST' ? getJSONInput() : $_GET;
    if (!$input && $method === 'POST') {
        $input = $_POST;
    }

    $requestedVehicleId = trim((string) ($input['vehicle_id'] ?? ($currentUser['vehicle_id'] ?? '')));
    $qr = vitacityEnsureUserQr($currentUserId);

    $hasVehicleNumberColumn = adminColumnExists($db, 'vehicles', 'vehicle_number');
    $vehicleNumberSelect = $hasVehicleNumberColumn ? 'vehicle_number' : 'NULL AS vehicle_number';
    $vehicleRows = adminFetchAll(
        $db,
        "SELECT id, license_plate, {$vehicleNumberSelect}, vehicle_type, model, color, status, qr_code, qr_code_path
         FROM vehicles
         WHERE user_id = :user_id AND status = 'active'
         ORDER BY registered_at DESC",
        ['user_id' => $currentUserId]
    );

    $vehicle = null;
    $vehicleQrPayload = null;
    $vehicleNumber = null;
    $vehiclesPayload = [];
    foreach ($vehicleRows as $row) {
        $number = trim((string) ($row['vehicle_number'] ?? ''));
        if ($number === '') {
            $number = trim((string) ($row['license_plate'] ?? ''));
        }

        $rowPayload = vitacityVehicleQrPayload((string) $row['id'], $number, $currentUserId);
        $rowQrImageUrl = buildQrImageUrl($rowPayload);

        if (trim((string) ($row['qr_code'] ?? '')) !== $rowPayload || trim((string) ($row['qr_code_path'] ?? '')) !== $rowQrImageUrl) {
            adminExec($db, 'UPDATE vehicles SET qr_code = :qr_code, qr_code_path = :qr_code_path WHERE id = :id', [
                'qr_code' => $rowPayload,
                'qr_code_path' => $rowQrImageUrl,
                'id' => $row['id'],
            ]);
            $row['qr_code'] = $rowPayload;
            $row['qr_code_path'] = $rowQrImageUrl;
        }

        if ($vehicle === null) {
            $vehicle = $row;
            $vehicleQrPayload = $rowPayload;
            $vehicleNumber = $number;
        }
        if ($requestedVehicleId !== '' && (string) $row['id'] === $requestedVehicleId) {
            $vehicle = $row;
            $vehicleQrPayload = $rowPayload;
            $vehicleNumber = $number;
        }

        $vehiclesPayload[] = [
            'vehicle_id' => (string) $row['id'],
            'vehicle_number' => $number,
            'type' => (string) ($row['vehicle_type'] ?? ''),
            'color' => (string) ($row['color'] ?? ''),
        ];
    }

    $contacts = adminFetchAll(
        $db,
        "SELECT id, contact_name, contact_number, relation, priority FROM emergency_contacts WHERE user_id = :user_id ORDER BY created_at DESC",
        ['user_id' => $currentUserId]
    );

    $primaryEmergency = null;
    if (!empty($contacts)) {
        $primaryEmergency = [
            'name' => (string) ($contacts[0]['contact_name'] ?? ''),
            'phone' => (string) ($contacts[0]['contact_number'] ?? ''),
        ];
    } elseif (trim((string) ($currentUser['emergency_contact_name'] ?? '')) !== '' || trim((string) ($currentUser['emergency_contact_phone'] ?? '')) !== '') {
        $primaryEmergency = [
            'name' => (string) ($currentUser['emergency_contact_name'] ?? ''),
            'phone' => (string) ($currentUser['emergency_contact_phone'] ?? ''),
        ];
    }

    $activeBookings = [];
    if (adminTableExists($db, 'bookings')) {
        $activeBookings = adminFetchAll(
            $db,
            "
                SELECT
                    b.id AS booking_id,
                    b.zone_id,
                    b.slot_id,
                    b.scheduled_start,
                    b.scheduled_end,
                    b.payment_status,
                    b.status,
                    z.name AS zone_name,
                    ps.slot_number
                FROM bookings b
                LEFT JOIN zones z ON z.id = b.zone_id
                LEFT JOIN parking_slots ps ON ps.id = b.slot_id
                WHERE b.user_id = :user_id
                  AND b.payment_status = 'paid'
                  AND b.status IN ('pending', 'confirmed', 'reserved', 'active')
                ORDER BY COALESCE(b.scheduled_start, b.created_at) DESC
                LIMIT 10
            ",
            ['user_id' => $currentUserId]
        );
    }

    $identityPayload = [
        'user' => [
            'id' => $currentUserId,
            'name' => (string) ($currentUser['full_name'] ?? ''),
            'email' => (string) ($currentUser['email'] ?? ''),
            'phone' => (string) ($currentUser['phone'] ?? ''),
        ],
        'vehicles' => $vehiclesPayload,
        'emergency_contact' => $primaryEmergency ?? ['name' => '', 'phone' => ''],
        'active_bookings' => array_map(static function (array $booking): array {
            $zoneLabel = trim((string) ($booking['zone_name'] ?? ''));
            if ($zoneLabel === '') {
                $zoneLabel = (string) ($booking['zone_id'] ?? '');
            }

            $slotLabel = (string) ($booking['slot_id'] ?? '');
            if (!empty($booking['slot_number'])) {
                $slotLabel = 'Slot ' . $booking['slot_number'];
            }

            return [
                'booking_id' => (string) ($booking['booking_id'] ?? ''),
                'zone' => $zoneLabel,
                'slot' => $slotLabel,
                'start_time' => (string) ($booking['scheduled_start'] ?? ''),
                'end_time' => (string) ($booking['scheduled_end'] ?? ''),
                'status' => (string) ($booking['payment_status'] ?? 'paid'),
            ];
        }, $activeBookings),
    ];

    $identityQrPayload = (string) json_encode($identityPayload, JSON_UNESCAPED_SLASHES);
    $activeToken = $identityQrPayload !== '' ? $identityQrPayload : ($vehicleQrPayload ?: (string) $qr['qr_token']);

    sendSuccess('User QR loaded.', [
        'token' => $activeToken,
        'qr_image_url' => buildQrImageUrl($activeToken),
        'user_qr_token' => $qr['qr_token'],
        'identity_qr_payload' => $identityQrPayload,
        'vehicle_qr_payload' => $vehicleQrPayload,
        'vehicle_id' => $vehicle['id'] ?? null,
        'user' => vitacityUserPayload($currentUser),
        'vehicles' => $vehiclesPayload,
        'emergency_contact' => $primaryEmergency ?? ['name' => '', 'phone' => ''],
        'active_bookings' => $identityPayload['active_bookings'],
        'vehicle' => $vehicle ? [
            'id' => $vehicle['id'],
            'vehicle_number' => $vehicleNumber,
            'license_plate' => $vehicle['license_plate'],
            'type' => $vehicle['vehicle_type'],
            'vehicle_type' => $vehicle['vehicle_type'],
            'model' => $vehicle['model'],
            'color' => $vehicle['color'],
            'status' => $vehicle['status'],
            'qr_code' => $vehicle['qr_code'],
            'qr_code_path' => $vehicle['qr_code_path'] ?? null,
        ] : null,
        'emergency_contacts' => array_map(static function (array $row): array {
            return [
                'id' => $row['id'],
                'name' => $row['contact_name'],
                'phone' => $row['contact_number'],
                'relation' => $row['relation'],
                'priority' => $row['priority'] ?? 'normal',
            ];
        }, $contacts),
    ]);
} catch (Throwable $e) {
    error_log('User QR error: ' . $e->getMessage());
    sendError('Failed to process QR request.', 500);
}
