<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../require_auth.php';

header('Content-Type: application/json; charset=utf-8');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'OPTIONS') {
    exit(0);
}

if ($method === 'POST') {
    $user = vitacityRequireUser();
    $input = getJSONInput();
    $licensePlate = strtoupper(trim((string) ($input['license_plate'] ?? '')));
    $vehicleId = trim((string) ($input['vehicle_id'] ?? ''));

    if ($licensePlate === '' || strlen($licensePlate) > 20 || !preg_match('/^[A-Z0-9 -]+$/', $licensePlate)) {
        sendError('A valid license plate is required.', 400);
    }

    try {
        $qrCode = 'VTC-QR-' . strtoupper(bin2hex(random_bytes(8)));
        if ($vehicleId !== '') {
            $stmt = adminExec($db, '
                UPDATE vehicles
                SET qr_code = :qr
                WHERE id = :id AND user_id = :user_id
            ', [
                'qr' => $qrCode,
                'id' => $vehicleId,
                'user_id' => $user['id'],
            ]);
            if ($stmt->rowCount() < 1) {
                sendError('Vehicle not found for this account.', 404);
            }
        } else {
            $existing = adminFetchOne($db, 'SELECT id FROM vehicles WHERE license_plate = :plate LIMIT 1', [
                'plate' => $licensePlate,
            ]);
            if ($existing) {
                sendError('Vehicle already registered.', 409);
            }

            $newVehicleId = adminFetchOne($db, 'SELECT UUID() AS id')['id'] ?? null;
            if (!$newVehicleId) {
                sendError('Could not create vehicle.', 500);
            }

            adminExec($db, '
                INSERT INTO vehicles (id, user_id, license_plate, vehicle_type, qr_code, status)
                VALUES (:id, :user_id, :plate, :type, :qr, "active")
            ', [
                'id' => $newVehicleId,
                'user_id' => $user['id'],
                'plate' => $licensePlate,
                'type' => trim((string) ($input['vehicle_type'] ?? 'Two-Wheeler')) ?: 'Two-Wheeler',
                'qr' => $qrCode,
            ]);
        }

        $qrImageUrl = 'https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
            'size' => '300x300',
            'data' => $qrCode,
            'format' => 'png',
        ]);

        sendSuccess('QR code generated successfully.', [
            'qr_code' => $qrCode,
            'qr_image_url' => $qrImageUrl,
            'license_plate' => $licensePlate,
            'download_url' => $qrImageUrl,
        ]);
    } catch (Throwable $e) {
        error_log('Vehicle QR generation failed: ' . $e->getMessage());
        sendError('QR generation failed.', 500);
    }
}

if ($method === 'GET') {
    $requiredRoles = ['super_admin', 'traffic_officer', 'support_staff'];
    require_once __DIR__ . '/../admin/bootstrap.php';

    $qrCode = trim((string) ($_GET['code'] ?? ($_GET['qr_code'] ?? '')));
    if ($qrCode === '') {
        sendError('QR code parameter required.', 400);
    }

    try {
        $vehicle = adminFetchOne($db, '
            SELECT v.id, v.license_plate, v.vehicle_type, v.model, v.color, v.qr_code, v.total_trips, v.status,
                   u.id AS user_id, u.full_name, u.phone, u.email, u.reward_points
            FROM vehicles v
            INNER JOIN users u ON u.id = v.user_id
            WHERE v.qr_code = :qr
            LIMIT 1
        ', ['qr' => $qrCode]);

        if (!$vehicle) {
            sendError('Vehicle not found.', 404);
        }

        $activeBooking = adminFetchOne($db, "
            SELECT b.booking_code, b.scheduled_start, b.scheduled_end, b.status,
                   z.name AS zone_name, ps.slot_number
            FROM bookings b
            LEFT JOIN zones z ON z.id = b.zone_id
            LEFT JOIN parking_slots ps ON ps.id = b.slot_id
            WHERE b.vehicle_id = :vehicle_id AND b.status IN ('active', 'pending')
            ORDER BY b.created_at DESC
            LIMIT 1
        ", ['vehicle_id' => $vehicle['id']]);

        $violations = adminFetchAll($db, "
            SELECT c.complaint_code, c.type, c.title, c.created_at, c.status
            FROM complaints c
            INNER JOIN bookings b ON b.zone_id = c.zone_id
            WHERE b.vehicle_id = :vehicle_id AND c.type LIKE '%Wrong Parking%'
            ORDER BY c.created_at DESC
            LIMIT 5
        ", ['vehicle_id' => $vehicle['id']]);

        sendSuccess('QR scanned successfully.', [
            'vehicle' => [
                'id' => $vehicle['id'],
                'license_plate' => $vehicle['license_plate'],
                'vehicle_type' => $vehicle['vehicle_type'],
                'model' => $vehicle['model'],
                'color' => $vehicle['color'],
                'qr_code' => $vehicle['qr_code'],
                'total_trips' => (int) $vehicle['total_trips'],
                'status' => $vehicle['status'],
            ],
            'owner' => [
                'user_id' => $vehicle['user_id'],
                'name' => $vehicle['full_name'],
                'phone' => $vehicle['phone'],
                'email' => $vehicle['email'],
                'reward_points' => (int) $vehicle['reward_points'],
            ],
            'active_booking' => $activeBooking ?: null,
            'violations' => $violations,
        ]);
    } catch (Throwable $e) {
        error_log('QR scan failed: ' . $e->getMessage());
        sendError('QR scan failed.', 500);
    }
}

sendError('Method not allowed.', 405);