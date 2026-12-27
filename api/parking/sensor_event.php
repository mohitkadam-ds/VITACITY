<?php
declare(strict_types=1);

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../../lib/parking_workflow.php';

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: ' . (((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost')));
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Device-Token');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendJSON(['success' => false, 'error' => 'POST required'], 405);
}

$configuredDeviceToken = trim((string) vitacityConfig('DEVICE_API_TOKEN', ''));
$providedDeviceToken = trim((string) ($_SERVER['HTTP_X_DEVICE_TOKEN'] ?? ''));
if ($configuredDeviceToken === '' || $providedDeviceToken === '' || !hash_equals($configuredDeviceToken, $providedDeviceToken)) {
    sendJSON(['success' => false, 'error' => 'Device authentication failed.'], 401);
}
$input = getJSONInput();
$deviceId = trim((string) ($input['device_id'] ?? ''));
$statusCode = strtoupper(trim((string) ($input['status_code'] ?? '')));
$connectionStatus = strtolower(trim((string) ($input['connection_status'] ?? '')));
$onlineFlag = $input['online'] ?? null;
$batteryLevel = isset($input['battery_level']) ? (int) $input['battery_level'] : null;
$signalStrength = isset($input['signal_strength']) ? (int) $input['signal_strength'] : null;
$deviceTemperature = isset($input['device_temperature']) ? (float) $input['device_temperature'] : null;

if ($connectionStatus === '' && is_bool($onlineFlag)) {
    $connectionStatus = $onlineFlag ? 'online' : 'offline';
}

try {
    if ($deviceId !== '') {
        $device = adminFetchOne($db, 'SELECT device_id, zone_id, last_seen, connection_status FROM iot_devices WHERE device_id = :device_id LIMIT 1', [
            'device_id' => $deviceId,
        ]);

        if ($connectionStatus === 'offline') {
            adminExec($db, "
                UPDATE iot_devices
                SET connection_status = 'offline', last_offline_at = NOW()
                WHERE device_id = :device_id
            ", ['device_id' => $deviceId]);

            $recentOffline = adminFetchOne($db, "
                SELECT id
                FROM admin_alerts
                WHERE type = 'device_offline'
                  AND related_id = :device_id
                  AND created_at >= DATE_SUB(NOW(), INTERVAL 60 MINUTE)
                LIMIT 1
            ", ['device_id' => $deviceId]);

            if (!$recentOffline) {
                adminCreateAlert(
                    $db,
                    'device_offline',
                    'IoT device offline',
                    sprintf('Device %s in zone %s stopped reporting telemetry.', $deviceId, $device['zone_id'] ?? 'unknown'),
                    'high',
                    $deviceId,
                    $device['zone_id'] ?? null,
                    'iot_devices',
                    'device_offline:' . $deviceId . ':' . date('YmdH'),
                    [
                        'last_seen' => $device['last_seen'] ?? null,
                        'battery_level' => $batteryLevel,
                        'signal_strength' => $signalStrength,
                    ]
                );
            }
        } else {
            adminExec($db, "
                UPDATE iot_devices
                SET connection_status = 'online', last_seen = NOW()
                WHERE device_id = :device_id
            ", ['device_id' => $deviceId]);
        }

        if (adminTableExists($db, 'device_heartbeat') && ($batteryLevel !== null || $signalStrength !== null || $deviceTemperature !== null)) {
            adminExec($db, "
                INSERT INTO device_heartbeat (device_id, battery_level, signal_strength, device_temperature, recorded_at)
                VALUES (:device_id, :battery_level, :signal_strength, :device_temperature, NOW())
            ", [
                'device_id' => $deviceId,
                'battery_level' => $batteryLevel,
                'signal_strength' => $signalStrength,
                'device_temperature' => $deviceTemperature,
            ]);
        }
    }

    if ($statusCode === '') {
        sendJSON([
            'success' => true,
            'message' => 'Device heartbeat processed successfully',
            'data' => [
                'device_id' => $deviceId !== '' ? $deviceId : null,
                'connection_status' => $connectionStatus !== '' ? $connectionStatus : 'online',
            ],
        ]);
    }

    $db->beginTransaction();
    $result = ParkingWorkflow::applySensorEvent($db, $input);

    if (!empty($input['violation_type'])) {
        $violationType = trim((string) $input['violation_type']);
        $booking = null;
        if (!empty($result['booking_id'])) {
            $booking = adminFetchOne($db, 'SELECT user_id, vehicle_id, zone_id FROM bookings WHERE id = :id LIMIT 1', ['id' => $result['booking_id']]);
        }

        adminExec($db, "
            INSERT INTO parking_violation (
                booking_id, transaction_id, slot_id, vehicle_id, violation_type, fine_amount, status, detected_at
            ) VALUES (
                :booking_id, :transaction_id, :slot_id, :vehicle_id, :violation_type, :fine_amount, :status, NOW()
            )
        ", [
            'booking_id' => $result['booking_id'] ?? null,
            'transaction_id' => $result['transaction_id'] ?? null,
            'slot_id' => $result['slot_id'] ?? null,
            'vehicle_id' => $booking['vehicle_id'] ?? null,
            'violation_type' => $violationType,
            'fine_amount' => isset($input['fine_amount']) ? (float) $input['fine_amount'] : null,
            'status' => trim((string) ($input['violation_status'] ?? 'pending')),
        ]);

        $violationId = (string) $db->lastInsertId();
        adminCreateAlert(
            $db,
            'parking_violation',
            'Parking violation detected',
            sprintf('Violation %s recorded for slot %s.', strtoupper($violationType), $result['slot_id'] ?? 'unknown'),
            'high',
            $violationId,
            $booking['zone_id'] ?? null,
            'parking_violation',
            'parking_violation:' . $violationId,
            [
                'transaction_id' => $result['transaction_id'] ?? null,
                'device_id' => $deviceId !== '' ? $deviceId : null,
            ]
        );

        if (!empty($booking['user_id'])) {
            adminCreateNotification(
                $db,
                'violation_recorded',
                'Parking violation recorded',
                'A parking violation has been recorded against your active parking session.',
                'user',
                $booking['user_id'],
                'system',
                [
                    'violation_id' => $violationId,
                    'violation_type' => $violationType,
                    'slot_id' => $result['slot_id'] ?? null,
                ]
            );
        }

        $result['violation_id'] = $violationId;
    }

    $db->commit();

    sendJSON([
        'success' => true,
        'message' => 'Sensor event applied successfully',
        'data' => $result,
    ]);
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }

    error_log('Sensor event error [api/parking/sensor_event.php]: ' . $e->getMessage());
    sendJSON([
        'success' => false,
        'error' => 'Failed to process sensor event',
        'message' => $e->getMessage(),
    ], 500);
}

