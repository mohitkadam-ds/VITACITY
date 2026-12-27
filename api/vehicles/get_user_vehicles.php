<?php
declare(strict_types=1);

require_once __DIR__ . '/../require_auth.php';

$currentUser = vitacityRequireUser();
$currentUserId = (string) $currentUser['id'];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    sendError('GET required.', 405);
}

function vitacityVehicleListQrPayload(string $vehicleId, string $vehicleNumber, string $userId): string
{
    return (string) json_encode([
        'vehicle_id' => $vehicleId,
        'vehicle_number' => $vehicleNumber,
        'user_id' => $userId,
    ], JSON_UNESCAPED_SLASHES);
}

function vitacityVehicleListQrImageUrl(string $payload): string
{
    return 'https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
        'size' => '320x320',
        'data' => $payload,
        'format' => 'png',
    ]);
}

try {
    if (!adminTableExists($db, 'vehicles')) {
        sendSuccess('No vehicles found.', [
            'vehicles' => [],
            'total' => 0,
        ]);
    }

    adminEnsureColumn($db, 'vehicles', 'vehicle_number', 'VARCHAR(20) NULL AFTER license_plate');
    adminEnsureColumn($db, 'vehicles', 'created_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP AFTER registered_at');
    adminEnsureColumn($db, 'vehicles', 'qr_code_path', 'VARCHAR(255) NULL AFTER qr_code');

    $rows = adminFetchAll($db, "
        SELECT
            id,
            user_id,
            license_plate,
            vehicle_number,
            vehicle_type,
            model,
            color,
            qr_code,
            qr_code_path,
            status,
            registered_at,
            created_at
        FROM vehicles
        WHERE user_id = :user_id AND status = 'active'
        ORDER BY COALESCE(created_at, registered_at) DESC
    ", [
        'user_id' => $currentUserId,
    ]);

    $vehicles = [];
    foreach ($rows as $row) {
        $vehicleNumber = strtoupper(trim((string) ($row['vehicle_number'] ?? '')));
        if ($vehicleNumber === '') {
            $vehicleNumber = strtoupper(trim((string) ($row['license_plate'] ?? '')));
        }

        $payload = vitacityVehicleListQrPayload((string) $row['id'], $vehicleNumber, $currentUserId);
        $imageUrl = vitacityVehicleListQrImageUrl($payload);

        if ((string) ($row['qr_code'] ?? '') !== $payload || (string) ($row['qr_code_path'] ?? '') !== $imageUrl) {
            adminExec($db, 'UPDATE vehicles SET qr_code = :qr_code, qr_code_path = :qr_code_path WHERE id = :id', [
                'qr_code' => $payload,
                'qr_code_path' => $imageUrl,
                'id' => $row['id'],
            ]);
        }

        $vehicles[] = [
            'id' => $row['id'],
            'vehicle_number' => $vehicleNumber,
            'type' => $row['vehicle_type'],
            'vehicle_type' => $row['vehicle_type'],
            'model' => $row['model'],
            'color' => $row['color'],
            'qr_payload' => $payload,
            'qr_image_url' => $imageUrl,
            'qr_code_path' => $imageUrl,
            'created_at' => $row['created_at'] ?: $row['registered_at'],
        ];
    }

    sendSuccess('Vehicles loaded successfully.', [
        'vehicles' => $vehicles,
        'total' => count($vehicles),
    ]);
} catch (Throwable $e) {
    error_log('Get user vehicles error: ' . $e->getMessage());
    sendError('Failed to load vehicles.', 500);
}