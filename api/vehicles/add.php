<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendError('POST required.', 405);
}

function vitacityVehicleQrImageUrl(string $payload): string
{
    return 'https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
        'size' => '320x320',
        'data' => $payload,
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

function vitacityNormalizeVehicleType(string $value): string
{
    $normalized = strtoupper(trim($value));
    if ($normalized === '2W' || $normalized === '2-WHEELER' || $normalized === '2 WHEELER') {
        return '2W';
    }
    if ($normalized === '4W' || $normalized === '4-WHEELER' || $normalized === '4 WHEELER') {
        return '4W';
    }

    return '';
}

function vitacityEnsureVehicleRegistrationSchema(PDO $db): void
{
    if (!adminTableExists($db, 'vehicles')) {
        adminExec($db, "
            CREATE TABLE vehicles (
                id CHAR(36) PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                license_plate VARCHAR(20) NOT NULL UNIQUE,
                vehicle_number VARCHAR(20) DEFAULT NULL,
                vehicle_type VARCHAR(50) NOT NULL,
                model VARCHAR(100) DEFAULT NULL,
                color VARCHAR(50) DEFAULT NULL,
                qr_code VARCHAR(120) DEFAULT NULL,
                qr_code_path VARCHAR(255) DEFAULT NULL,
                total_trips INT NOT NULL DEFAULT 0,
                status VARCHAR(50) NOT NULL DEFAULT 'active',
                registered_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_vehicles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    adminEnsureColumn($db, 'vehicles', 'vehicle_number', 'VARCHAR(20) NULL AFTER license_plate');
    adminEnsureColumn($db, 'vehicles', 'created_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP AFTER registered_at');
    adminEnsureColumn($db, 'vehicles', 'qr_code_path', 'VARCHAR(255) NULL AFTER qr_code');
    adminEnsureIndex($db, 'vehicles', 'idx_vehicles_number', 'INDEX idx_vehicles_number (vehicle_number)');
}

try {
    vitacityEnsureVehicleRegistrationSchema($db);

    $hasVehicleNumberColumn = adminColumnExists($db, 'vehicles', 'vehicle_number');
    $hasCreatedAtColumn = adminColumnExists($db, 'vehicles', 'created_at');
    $hasQrCodePathColumn = adminColumnExists($db, 'vehicles', 'qr_code_path');

    $input = getJSONInput();
    if (!$input) {
        $input = $_POST;
    }

    $vehicleNumber = strtoupper(preg_replace('/\s+/', '', trim((string) ($input['vehicle_number'] ?? ''))));
    $vehicleType = vitacityNormalizeVehicleType((string) ($input['vehicle_type'] ?? ''));
    $model = trim((string) ($input['model'] ?? ''));
    $color = trim((string) ($input['color'] ?? ''));

    if ($vehicleNumber === '') {
        sendError('Vehicle number is required.', 400);
    }
    if (!preg_match('/^[A-Z0-9-]{4,20}$/', $vehicleNumber)) {
        sendError('Vehicle number format is invalid.', 400);
    }
    if ($vehicleType === '') {
        sendError('Vehicle type must be 2W or 4W.', 400);
    }

    $duplicateWhere = $hasVehicleNumberColumn
        ? 'license_plate = :vehicle_number_plate OR vehicle_number = :vehicle_number_value'
        : 'license_plate = :vehicle_number_plate';

    $existing = adminFetchOne($db, "
        SELECT id, user_id
        FROM vehicles
        WHERE {$duplicateWhere}
        LIMIT 1
    ", [
        'vehicle_number_plate' => $vehicleNumber,
        'vehicle_number_value' => $vehicleNumber,
    ]);

    if ($existing) {
        if ((string) ($existing['user_id'] ?? '') === $currentUserId) {
            sendError('Vehicle is already registered for your account.', 409);
        }
        sendError('Vehicle number is already registered.', 409);
    }

    $vehicleId = adminGenerateUuid($db);
    if ($vehicleId === '') {
        throw new RuntimeException('Unable to allocate vehicle ID.');
    }

    $qrPayload = vitacityVehicleQrPayload($vehicleId, $vehicleNumber, $currentUserId);
    if ($qrPayload === '') {
        throw new RuntimeException('Unable to encode vehicle QR payload.');
    }
    $qrImageUrl = vitacityVehicleQrImageUrl($qrPayload);

    $columns = [
        'id',
        'user_id',
        'license_plate',
        'vehicle_type',
        'model',
        'color',
        'qr_code',
        'total_trips',
        'status',
        'registered_at',
    ];
    $values = [
        ':id',
        ':user_id',
        ':license_plate',
        ':vehicle_type',
        ':model',
        ':color',
        ':qr_code',
        '0',
        "'active'",
        'NOW()',
    ];

    if ($hasVehicleNumberColumn) {
        $columns[] = 'vehicle_number';
        $values[] = ':vehicle_number';
    }
    if ($hasCreatedAtColumn) {
        $columns[] = 'created_at';
        $values[] = 'NOW()';
    }
    if ($hasQrCodePathColumn) {
        $columns[] = 'qr_code_path';
        $values[] = ':qr_code_path';
    }

    adminExec($db, sprintf(
        'INSERT INTO vehicles (%s) VALUES (%s)',
        implode(', ', $columns),
        implode(', ', $values)
    ), [
        'id' => $vehicleId,
        'user_id' => $currentUserId,
        'license_plate' => $vehicleNumber,
        'vehicle_number' => $vehicleNumber,
        'vehicle_type' => $vehicleType,
        'model' => $model !== '' ? $model : null,
        'color' => $color !== '' ? $color : null,
        'qr_code' => $qrPayload,
        'qr_code_path' => $qrImageUrl,
    ]);

    sendSuccess('Vehicle added successfully.', [
        'vehicle_id' => $vehicleId,
        'qr_payload' => $qrPayload,
        'qr_image_url' => $qrImageUrl,
        'vehicle' => [
            'id' => $vehicleId,
            'vehicle_number' => $vehicleNumber,
            'type' => $vehicleType,
            'model' => $model,
            'color' => $color,
        ],
    ], 201);
} catch (Throwable $e) {
    error_log('Vehicle add error: ' . $e->getMessage());
    sendError('Failed to register vehicle.', 500);
}