<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../../lib/user_qr.php';

vitacityRequireUser();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$payload = $method === 'POST' ? getJSONInput() : $_GET;
if (!$payload && $method === 'POST') {
    $payload = $_POST;
}
$qrRaw = trim((string) ($payload['qr_code'] ?? ($payload['code'] ?? ($payload['token'] ?? ''))));

if ($qrRaw === '') {
    sendError('No QR provided.', 400);
}

function vitacityParseVehiclePayload(string $raw): array
{
    $vehicleId = '';
    $vehicleNumber = '';

    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $vehicleId = trim((string) ($decoded['vehicle_id'] ?? ''));
        $vehicleNumber = strtoupper(trim((string) ($decoded['vehicle_number'] ?? '')));
    }

    return [
        'vehicle_id' => $vehicleId,
        'vehicle_number' => $vehicleNumber,
    ];
}

function vitacityVehicleLookupById(string $vehicleId, string $vehicleNumberSelect): ?array
{
    global $db;

    return adminFetchOne($db, "
        SELECT
            v.id AS vehicle_id,
            v.user_id,
            v.license_plate,
            {$vehicleNumberSelect},
            v.vehicle_type,
            v.model,
            v.color,
            v.status,
            v.qr_code,
            u.full_name,
            u.phone
        FROM vehicles v
        INNER JOIN users u ON u.id = v.user_id
        WHERE v.id = :vehicle_id
        LIMIT 1
    ", ['vehicle_id' => $vehicleId]);
}

function vitacityVehicleLookupByNumberOrQr(string $value, bool $hasVehicleNumberColumn, string $vehicleNumberSelect): ?array
{
    global $db;

    $whereSql = $hasVehicleNumberColumn
        ? 'v.qr_code = :qr_value OR v.license_plate = :vehicle_number_plate OR v.vehicle_number = :vehicle_number_value'
        : 'v.qr_code = :qr_value OR v.license_plate = :vehicle_number_plate';

    return adminFetchOne($db, "
        SELECT
            v.id AS vehicle_id,
            v.user_id,
            v.license_plate,
            {$vehicleNumberSelect},
            v.vehicle_type,
            v.model,
            v.color,
            v.status,
            v.qr_code,
            u.full_name,
            u.phone
        FROM vehicles v
        INNER JOIN users u ON u.id = v.user_id
        WHERE {$whereSql}
        LIMIT 1
    ", [
        'qr_value' => $value,
        'vehicle_number_plate' => strtoupper($value),
        'vehicle_number_value' => strtoupper($value),
    ]);
}

try {
    $normalized = vitacityNormalizeUserQrToken($qrRaw);
    $parsedPayload = vitacityParseVehiclePayload($qrRaw);

    $hasVehicleNumberColumn = adminColumnExists($db, 'vehicles', 'vehicle_number');
    $vehicleNumberSelect = $hasVehicleNumberColumn ? 'v.vehicle_number' : 'NULL AS vehicle_number';

    $vehicleRow = null;
    $userRow = null;

    if ($parsedPayload['vehicle_id'] !== '') {
        $vehicleRow = vitacityVehicleLookupById($parsedPayload['vehicle_id'], $vehicleNumberSelect);
    }

    if (!$vehicleRow && $parsedPayload['vehicle_number'] !== '') {
        $vehicleRow = vitacityVehicleLookupByNumberOrQr($parsedPayload['vehicle_number'], $hasVehicleNumberColumn, $vehicleNumberSelect);
    }

    if (!$vehicleRow) {
        $vehicleRow = vitacityVehicleLookupByNumberOrQr($qrRaw, $hasVehicleNumberColumn, $vehicleNumberSelect);
    }

    if (!$vehicleRow && $normalized !== $qrRaw) {
        $vehicleRow = vitacityVehicleLookupByNumberOrQr($normalized, $hasVehicleNumberColumn, $vehicleNumberSelect);
    }

    if ($vehicleRow) {
        $userRow = [
            'id' => $vehicleRow['user_id'],
            'name' => (string) ($vehicleRow['full_name'] ?? ''),
            'phone' => (string) ($vehicleRow['phone'] ?? ''),
        ];
    }

    if (!$userRow) {
        $qrRow = adminFetchOne($db, "
            SELECT
                uq.user_id,
                uq.qr_token,
                u.full_name,
                u.phone
            FROM user_qr uq
            JOIN users u ON uq.user_id = u.id
            WHERE uq.qr_token = :token
            LIMIT 1
        ", ['token' => $normalized]);

        if ($qrRow) {
            $userRow = [
                'id' => $qrRow['user_id'],
                'name' => (string) ($qrRow['full_name'] ?? ''),
                'phone' => (string) ($qrRow['phone'] ?? ''),
            ];

            $userVehicleNumberSelect = $hasVehicleNumberColumn ? 'vehicle_number' : 'NULL AS vehicle_number';
            $vehicleRow = adminFetchOne($db, "
                SELECT
                    id AS vehicle_id,
                    user_id,
                    license_plate,
                    {$userVehicleNumberSelect},
                    vehicle_type,
                    model,
                    color,
                    status,
                    qr_code
                FROM vehicles
                WHERE user_id = :user_id AND status = 'active'
                ORDER BY registered_at DESC
                LIMIT 1
            ", ['user_id' => $qrRow['user_id']]);
        }
    }

    if (!$userRow) {
        sendError('QR not found.', 404);
    }

    $userId = (string) $userRow['id'];
    $contacts = adminFetchAll($db, "
        SELECT contact_name, contact_number, relation, priority
        FROM emergency_contacts
        WHERE user_id = :user_id
        ORDER BY created_at DESC
    ", ['user_id' => $userId]);

    $vehicleNumber = null;
    if ($vehicleRow) {
        $vehicleNumber = trim((string) ($vehicleRow['vehicle_number'] ?? ''));
        if ($vehicleNumber === '') {
            $vehicleNumber = (string) ($vehicleRow['license_plate'] ?? '');
        }
    }

    $ownerName = trim((string) ($userRow['name'] ?? ''));
    $phone = trim((string) ($userRow['phone'] ?? ''));

    sendSuccess('QR processed successfully.', [
        'qr_code' => $qrRaw,
        'vehicle_id' => $vehicleRow['vehicle_id'] ?? null,
        'vehicle_number' => $vehicleNumber !== '' ? $vehicleNumber : null,
        'owner_name' => $ownerName !== '' ? $ownerName : null,
        'phone' => $phone !== '' ? $phone : null,
        'type' => $vehicleRow['vehicle_type'] ?? null,
        'model' => $vehicleRow['model'] ?? null,
        'color' => $vehicleRow['color'] ?? null,
        'owner' => [
            'display_name' => $ownerName !== '' ? $ownerName : 'N/A',
        ],
        'user' => [
            'id' => $userId,
            'name' => $ownerName,
            'phone' => $phone,
        ],
        'vehicle' => [
            'id' => $vehicleRow['vehicle_id'] ?? null,
            'vehicle_number' => $vehicleNumber,
            'license_plate' => $vehicleRow['license_plate'] ?? null,
            'type' => $vehicleRow['vehicle_type'] ?? null,
            'vehicle_type' => $vehicleRow['vehicle_type'] ?? null,
            'model' => $vehicleRow['model'] ?? null,
            'color' => $vehicleRow['color'] ?? null,
            'status' => $vehicleRow['status'] ?? null,
            'qr_code' => $vehicleRow['qr_code'] ?? null,
        ],
        'emergency_contacts' => array_map(static function (array $row): array {
            return [
                'name' => $row['contact_name'],
                'phone' => $row['contact_number'],
                'relation' => $row['relation'],
                'priority' => $row['priority'] ?? 'normal',
            ];
        }, $contacts),
    ]);
} catch (Throwable $e) {
    error_log('QR process error: ' . $e->getMessage());
    sendError('Failed to process QR request.', 500);
}
