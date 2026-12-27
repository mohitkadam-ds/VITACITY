<?php

class ParkingWorkflow
{
    private static function tableExists(PDO $db, string $table): bool
    {
        $stmt = $db->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name LIMIT 1');
        $stmt->execute(['table_name' => $table]);
        return (bool) $stmt->fetchColumn();
    }

    private static function columnExists(PDO $db, string $table, string $column): bool
    {
        $stmt = $db->prepare('
            SELECT 1
            FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND table_name = :table_name
              AND column_name = :column_name
            LIMIT 1
        ');
        $stmt->execute([
            'table_name' => $table,
            'column_name' => $column,
        ]);

        return (bool) $stmt->fetchColumn();
    }

    private static function liveStateColumns(PDO $db): array
    {
        static $cache = null;

        if ($cache !== null) {
            return $cache;
        }

        $cache = [];
        if (!self::tableExists($db, 'vitacity_live_state')) {
            return $cache;
        }

        $stmt = $db->query("
            SELECT column_name
            FROM information_schema.columns
            WHERE table_schema = DATABASE()
              AND table_name = 'vitacity_live_state'
        ");
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) ($row['column_name'] ?? '');
            if ($name !== '') {
                $cache[$name] = true;
            }
        }

        return $cache;
    }

    private static function mapArrivalStatus(string $parkingStatus, string $bookingStatus): string
    {
        if (in_array($parkingStatus, ['arrived', 'active', 'occupied', 'exited', 'overstay'], true)) {
            return 'arrived';
        }
        if (in_array($bookingStatus, ['active', 'completed'], true)) {
            return 'arrived';
        }

        return 'not_arrived';
    }

    private static function mapOccupancyStatus(string $paymentStatus, string $parkingStatus, string $bookingStatus): string
    {
        if (in_array($parkingStatus, ['exited', 'completed'], true) || $bookingStatus === 'completed') {
            return 'available';
        }
        if ($parkingStatus === 'overstay') {
            return 'overstay';
        }
        if (in_array($parkingStatus, ['arrived', 'active', 'occupied'], true) || $bookingStatus === 'active') {
            return 'occupied';
        }
        if ($paymentStatus === 'paid') {
            return 'reserved';
        }

        return 'available';
    }

    private static function mapLedStatus(string $occupancyStatus): string
    {
        return match ($occupancyStatus) {
            'available' => 'green',
            'reserved' => 'yellow',
            'occupied' => 'orange',
            'overstay' => 'red',
            default => 'green',
        };
    }

    public static function syncLiveStateByBookingId(PDO $db, string $bookingId): void
    {
        $bookingId = trim($bookingId);
        if ($bookingId === '') {
            return;
        }

        if (!self::tableExists($db, 'vitacity_live_state')) {
            return;
        }

        try {
            $columns = self::liveStateColumns($db);
            if (!$columns || !isset($columns['booking_id'])) {
                return;
            }

            $parkingStatusSelect = self::columnExists($db, 'bookings', 'parking_status') ? 'b.parking_status' : "''";
            $arrivalTimeSelect = self::columnExists($db, 'bookings', 'arrival_time') ? 'b.arrival_time' : 'NULL';
            $exitTimeSelect = self::columnExists($db, 'bookings', 'exit_time') ? 'b.exit_time' : 'NULL';
            $extraChargeSelect = self::columnExists($db, 'bookings', 'extra_charge') ? 'b.extra_charge' : '0.00';

            $booking = adminFetchOne($db, "
                SELECT
                    b.id,
                    b.booking_code,
                    b.user_id,
                    b.vehicle_id,
                    b.slot_id,
                    b.zone_id,
                    b.scheduled_start,
                    b.scheduled_end,
                    b.actual_start,
                    b.actual_end,
                    b.payment_status,
                    b.status,
                    {$parkingStatusSelect} AS parking_status,
                    {$arrivalTimeSelect} AS arrival_time,
                    {$exitTimeSelect} AS exit_time,
                    {$extraChargeSelect} AS extra_charge,
                    b.total_cost,
                    u.full_name AS user_name,
                    u.phone AS user_phone,
                    COALESCE(NULLIF(v.vehicle_number, ''), v.license_plate) AS vehicle_number,
                    ps.slot_number
                FROM bookings b
                LEFT JOIN users u ON u.id = b.user_id
                LEFT JOIN vehicles v ON v.id = b.vehicle_id
                LEFT JOIN parking_slots ps ON ps.id = b.slot_id
                WHERE b.id = :booking_lookup OR b.booking_code = :booking_lookup
                ORDER BY CASE WHEN b.id = :booking_lookup THEN 0 ELSE 1 END
                LIMIT 1
            ", ['booking_lookup' => $bookingId]);

            if (!$booking) {
                error_log('Invalid booking_id for live_state: ' . $bookingId);
                return;
            }

            $resolvedBookingId = trim((string) ($booking['id'] ?? ''));
            if ($resolvedBookingId === '') {
                error_log('Invalid booking_id for live_state');
                return;
            }

            $slotId = (string) ($booking['slot_id'] ?? '');
            $deviceId = null;
            if ($slotId !== '') {
                $device = self::findDeviceForSlot($db, $slotId);
                $deviceId = $device['device_id'] ?? null;
            }

            $paymentStatus = strtolower(trim((string) ($booking['payment_status'] ?? 'pending')));
            if ($paymentStatus === '') {
                $paymentStatus = 'pending';
            }
            $parkingStatus = strtolower(trim((string) ($booking['parking_status'] ?? '')));
            $bookingStatus = strtolower(trim((string) ($booking['status'] ?? 'pending')));

            $arrivalStatus = self::mapArrivalStatus($parkingStatus, $bookingStatus);
            $occupancyStatus = self::mapOccupancyStatus($paymentStatus, $parkingStatus, $bookingStatus);
            $ledStatus = self::mapLedStatus($occupancyStatus);

            $payload = [
                'user_id' => $booking['user_id'] ?? null,
                'user_name' => $booking['user_name'] ?? null,
                'user_phone' => $booking['user_phone'] ?? null,
                'vehicle_id' => $booking['vehicle_id'] ?? null,
                'vehicle_number' => $booking['vehicle_number'] ?? null,
                'booking_id' => $resolvedBookingId,
                'booking_code' => $booking['booking_code'] ?? null,
                'slot_id' => $booking['slot_id'] ?? null,
                'slot_number' => isset($booking['slot_number']) ? (int) $booking['slot_number'] : null,
                'zone_id' => $booking['zone_id'] ?? null,
                'device_id' => $deviceId,
                'payment_status' => $paymentStatus,
                'arrival_status' => $arrivalStatus,
                'occupancy_status' => $occupancyStatus,
                'led_status' => $ledStatus,
                'start_time' => $booking['scheduled_start'] ?? null,
                'end_time' => $booking['scheduled_end'] ?? null,
                'check_in_time' => $booking['arrival_time'] ?? $booking['actual_start'] ?? null,
                'check_out_time' => $booking['exit_time'] ?? $booking['actual_end'] ?? null,
                'amount' => isset($booking['total_cost']) ? (float) $booking['total_cost'] : null,
                'fine_amount' => isset($booking['extra_charge']) ? (float) $booking['extra_charge'] : 0.0,
            ];

            $filtered = [];
            foreach ($payload as $column => $value) {
                if (isset($columns[$column])) {
                    $filtered[$column] = $value;
                }
            }

            if (!isset($filtered['booking_id'])) {
                return;
            }

            $existing = adminFetchOne($db, '
                SELECT id
                FROM vitacity_live_state
                WHERE booking_id = :booking_id
                LIMIT 1
            ', [
                'booking_id' => (string) $filtered['booking_id'],
            ]);

            if ($existing) {
                $set = [];
                $params = [];

                foreach ($filtered as $column => $value) {
                    if (in_array($column, ['id', 'booking_id'], true)) {
                        continue;
                    }
                    $placeholder = 'v_' . $column;
                    $set[] = "{$column} = :{$placeholder}";
                    if ($column === 'led_status' && (($filtered['occupancy_status'] ?? '') === 'available')) {
                        $params[$placeholder] = 'green';
                    } else {
                        $params[$placeholder] = $value;
                    }
                }
                if (isset($columns['last_updated'])) {
                    $set[] = 'last_updated = NOW()';
                }

                if ($set) {
                    $where = 'id = :row_id';
                    $params['row_id'] = $existing['id'];

                    $slotIdForWhere = trim((string) ($filtered['slot_id'] ?? ''));
                    if ($slotIdForWhere !== '' && isset($columns['slot_id'])) {
                        $where = 'slot_id = :where_slot_id';
                        $params['where_slot_id'] = $slotIdForWhere;
                        if (isset($columns['booking_id'])) {
                            $where .= ' AND booking_id = :where_booking_id';
                            $params['where_booking_id'] = (string) ($filtered['booking_id'] ?? '');
                        }
                    }

                    adminExec($db, 'UPDATE vitacity_live_state SET ' . implode(', ', $set) . ' WHERE ' . $where, $params);
                }
            } else {
                $insertColumns = [];
                $insertValues = [];
                $params = [];

                foreach ($filtered as $column => $value) {
                    if ($column === 'id') {
                        continue;
                    }
                    $placeholder = 'v_' . $column;
                    $insertColumns[] = $column;
                    $insertValues[] = ':' . $placeholder;
                    $params[$placeholder] = $value;
                }

                if ($insertColumns) {
                    adminExec(
                        $db,
                        'INSERT INTO vitacity_live_state (' . implode(', ', $insertColumns) . ') VALUES (' . implode(', ', $insertValues) . ')',
                        $params
                    );
                }
            }

            error_log('Inserted into vitacity_live_state: ' . $bookingId);
        } catch (Throwable $e) {
            error_log('Live state sync failed for booking ' . $bookingId . ': ' . $e->getMessage());
        }
    }

    private static function normalizePaymentMethod(?string $paymentMethod): string
    {
        $normalized = strtolower(trim((string) $paymentMethod));
        return match ($normalized) {
            'upi' => 'UPI',
            'card' => 'card',
            'cash' => 'cash',
            'wallet' => 'wallet',
            'netbanking' => 'netbanking',
            'rewards' => 'rewards',
            default => 'UPI'
        };
    }

    private static function findDeviceForSlot(PDO $db, string $slotId): ?array
    {
        if (self::tableExists($db, 'iot_devices')) {
            $stmt = $db->prepare("
                SELECT device_id, zone_id
                FROM iot_devices
                WHERE device_parking_location = :slot_id
                ORDER BY COALESCE(last_seen, installed_at) DESC, created_at DESC
                LIMIT 1
            ");
            $stmt->execute(['slot_id' => $slotId]);
            $device = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($device) {
                return $device;
            }
        }

        if (self::tableExists($db, 'device_allotment')) {
            $stmt = $db->prepare("
                SELECT device_id
                FROM device_allotment
                WHERE slot_id = :slot_id
                ORDER BY assigned_at DESC, id DESC
                LIMIT 1
            ");
            $stmt->execute(['slot_id' => $slotId]);
            $device = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($device) {
                return $device;
            }
        }

        return null;
    }

    private static function logDeviceState(PDO $db, array $payload): void
    {
        $statusCode = strtoupper((string) ($payload['status_code'] ?? 'B'));
        $mappedStatus = match ($statusCode) {
            'A' => 'allocated_unoccupied',
            'C' => 'occupied',
            default => 'empty'
        };
        $sensorEvent = $payload['sensor_event'] ?? match ($statusCode) {
            'A' => 'slot_reserved',
            'C' => 'vehicle_detected',
            default => 'slot_free'
        };

        if (self::tableExists($db, 'device_logs')) {
            $stmt = $db->prepare("
                INSERT INTO device_logs (
                    device_id,
                    slot_id,
                    transaction_id,
                    status_code,
                    mapped_status,
                    sensor_event,
                    payload_json,
                    recorded_at
                ) VALUES (
                    :device_id,
                    :slot_id,
                    :transaction_id,
                    :status_code,
                    :mapped_status,
                    :sensor_event,
                    :payload_json,
                    NOW()
                )
            ");
            $stmt->execute([
                'device_id' => $payload['device_id'] ?? null,
                'slot_id' => $payload['slot_id'] ?? null,
                'transaction_id' => $payload['transaction_id'] ?? null,
                'status_code' => $statusCode,
                'mapped_status' => $mappedStatus,
                'sensor_event' => $sensorEvent,
                'payload_json' => json_encode($payload, JSON_UNESCAPED_SLASHES)
            ]);
        }

        if (self::tableExists($db, 'parking_sensor_logs')) {
            $stmt = $db->prepare("
                INSERT INTO parking_sensor_logs (
                    device_id,
                    slot_id,
                    sensor_event,
                    sensor_value,
                    recorded_at
                ) VALUES (
                    :device_id,
                    :slot_id,
                    :sensor_event,
                    :sensor_value,
                    NOW()
                )
            ");
            $stmt->execute([
                'device_id' => $payload['device_id'] ?? null,
                'slot_id' => $payload['slot_id'] ?? null,
                'sensor_event' => $sensorEvent,
                'sensor_value' => $statusCode === 'C' ? 1 : 0
            ]);
        }
    }

    public static function syncBookingAfterPayment(PDO $db, array $booking): array
    {
        $paymentMethod = self::normalizePaymentMethod($booking['payment_method'] ?? null);
        $device = self::findDeviceForSlot($db, $booking['slot_id']);
        $deviceId = $device['device_id'] ?? null;

        if (self::tableExists($db, 'parking_allotment')) {
            $stmt = $db->prepare("
                INSERT INTO parking_allotment (
                    transaction_id,
                    customer_id,
                    vehicle_id,
                    parking_lot_id,
                    zone_id,
                    parking_date,
                    parking_book_time,
                    parking_exit_time,
                    booked_duration_minutes,
                    actual_duration_minutes,
                    parking_status,
                    device_id,
                    created_at
                ) VALUES (
                    :transaction_id,
                    :customer_id,
                    :vehicle_id,
                    :parking_lot_id,
                    :zone_id,
                    :parking_date,
                    :parking_book_time,
                    :parking_exit_time,
                    :booked_duration_minutes,
                    NULL,
                    'allocated_unoccupied',
                    :device_id,
                    NOW()
                )
                ON DUPLICATE KEY UPDATE
                    customer_id = VALUES(customer_id),
                    vehicle_id = VALUES(vehicle_id),
                    parking_lot_id = VALUES(parking_lot_id),
                    zone_id = VALUES(zone_id),
                    parking_date = VALUES(parking_date),
                    parking_book_time = VALUES(parking_book_time),
                    parking_exit_time = VALUES(parking_exit_time),
                    booked_duration_minutes = VALUES(booked_duration_minutes),
                    parking_status = 'allocated_unoccupied',
                    device_id = VALUES(device_id)
            ");
            $stmt->execute([
                'transaction_id' => $booking['transaction_id'],
                'customer_id' => $booking['user_id'],
                'vehicle_id' => $booking['vehicle_id'],
                'parking_lot_id' => $booking['slot_id'],
                'zone_id' => $booking['zone_id'],
                'parking_date' => $booking['scheduled_start'],
                'parking_book_time' => $booking['scheduled_start'],
                'parking_exit_time' => $booking['scheduled_end'],
                'booked_duration_minutes' => $booking['duration_minutes'],
                'device_id' => $deviceId
            ]);
        }

        if (self::tableExists($db, 'device_allotment') && $deviceId !== null) {
            $stmt = $db->prepare("
                INSERT INTO device_allotment (
                    device_id,
                    slot_id,
                    assigned_at,
                    transaction_id,
                    customer_id
                ) VALUES (
                    :device_id,
                    :slot_id,
                    NOW(),
                    :transaction_id,
                    :customer_id
                )
            ");
            $stmt->execute([
                'device_id' => $deviceId,
                'slot_id' => $booking['slot_id'],
                'transaction_id' => $booking['transaction_id'],
                'customer_id' => $booking['user_id']
            ]);
        }

        if (self::tableExists($db, 'parking_payments')) {
            $stmt = $db->prepare("
                INSERT INTO parking_payments (
                    payment_id,
                    session_id,
                    amount,
                    payment_method,
                    payment_status,
                    payment_time
                ) VALUES (
                    :payment_id,
                    :session_id,
                    :amount,
                    :payment_method,
                    'paid',
                    NOW()
                )
                ON DUPLICATE KEY UPDATE
                    session_id = VALUES(session_id),
                    amount = VALUES(amount),
                    payment_method = VALUES(payment_method),
                    payment_status = 'paid',
                    payment_time = NOW()
            ");
            $stmt->execute([
                'payment_id' => $booking['transaction_id'],
                'session_id' => $booking['id'],
                'amount' => $booking['total_cost'],
                'payment_method' => $paymentMethod
            ]);
        }

        if (self::tableExists($db, 'parking_payment_set')) {
            $stmt = $db->prepare("
                INSERT INTO parking_payment_set (
                    booking_id,
                    transaction_id,
                    amount,
                    payment_method,
                    payment_status,
                    payment_time,
                    created_at
                ) VALUES (
                    :booking_id,
                    :transaction_id,
                    :amount,
                    :payment_method,
                    'paid',
                    NOW(),
                    NOW()
                )
                ON DUPLICATE KEY UPDATE
                    amount = VALUES(amount),
                    payment_method = VALUES(payment_method),
                    payment_status = 'paid',
                    payment_time = NOW()
            ");
            $stmt->execute([
                'booking_id' => $booking['id'],
                'transaction_id' => $booking['transaction_id'],
                'amount' => $booking['total_cost'],
                'payment_method' => strtolower($paymentMethod)
            ]);
        }

        self::logDeviceState($db, [
            'device_id' => $deviceId,
            'slot_id' => $booking['slot_id'],
            'transaction_id' => $booking['transaction_id'],
            'status_code' => 'A',
            'sensor_event' => 'slot_reserved',
            'source' => 'booking_confirmation'
        ]);

        return [
            'device_id' => $deviceId,
            'payment_method' => $paymentMethod,
            'iot_status_code' => 'A',
            'iot_status' => 'allocated_unoccupied',
            'led_color' => 'orange'
        ];
    }

    public static function applySensorEvent(PDO $db, array $event): array
    {
        $statusCode = strtoupper(trim((string) ($event['status_code'] ?? '')));
        if (!in_array($statusCode, ['A', 'B', 'C'], true)) {
            throw new InvalidArgumentException('Invalid status code. Use A, B, or C.');
        }

        $slotId = $event['slot_id'] ?? null;
        $deviceId = $event['device_id'] ?? null;
        $transactionId = $event['transaction_id'] ?? null;

        if ($slotId === null && $deviceId === null) {
            throw new InvalidArgumentException('Either slot_id or device_id is required.');
        }

        if ($slotId === null && self::tableExists($db, 'iot_devices')) {
            $stmt = $db->prepare('SELECT device_parking_location FROM iot_devices WHERE device_id = :device_id LIMIT 1');
            $stmt->execute(['device_id' => $deviceId]);
            $slotId = $stmt->fetchColumn() ?: null;
        }

        if ($slotId === null) {
            throw new InvalidArgumentException('Unable to resolve slot_id for sensor event.');
        }

        $mappedStatus = match ($statusCode) {
            'A' => ['parking_status' => 'allocated_unoccupied', 'slot_state' => 'reserved', 'booking_status' => 'confirmed', 'led_color' => 'orange'],
            'C' => ['parking_status' => 'occupied', 'slot_state' => 'occupied', 'booking_status' => 'active', 'led_color' => 'red'],
            default => ['parking_status' => 'empty', 'slot_state' => 'available', 'booking_status' => 'completed', 'led_color' => 'green'],
        };

        $db->prepare("
            UPDATE parking_slots
            SET
                state = :slot_state,
                last_occupied_at = CASE WHEN :occupied_state = 'occupied' THEN NOW() ELSE last_occupied_at END,
                updated_at = NOW()
            WHERE id = :slot_id
        ")->execute([
            'slot_state' => $mappedStatus['slot_state'],
            'occupied_state' => $mappedStatus['slot_state'],
            'slot_id' => $slotId
        ]);

        if (self::tableExists($db, 'parking_allotment')) {
            $sql = "
                UPDATE parking_allotment
                SET
                    parking_status = :parking_status,
                    actual_duration_minutes = CASE
                        WHEN :parking_status_compare_minutes = 'empty' AND parking_book_time IS NOT NULL
                            THEN TIMESTAMPDIFF(MINUTE, parking_book_time, NOW())
                        ELSE actual_duration_minutes
                    END,
                    parking_exit_time = CASE
                        WHEN :parking_status_compare_exit = 'empty' THEN NOW()
                        ELSE parking_exit_time
                    END
                WHERE parking_lot_id = :slot_id
            ";
            $params = [
                'parking_status' => $mappedStatus['parking_status'],
                'parking_status_compare_minutes' => $mappedStatus['parking_status'],
                'parking_status_compare_exit' => $mappedStatus['parking_status'],
                'slot_id' => $slotId
            ];
            if ($transactionId) {
                $sql .= ' AND transaction_id = :transaction_id';
                $params['transaction_id'] = $transactionId;
            }
            $sql .= ' ORDER BY created_at DESC LIMIT 1';
            $db->prepare($sql)->execute($params);
        }

        $bookingSql = "
            SELECT *
            FROM bookings
            WHERE slot_id = :slot_id
              AND payment_status = 'paid'
              AND status IN ('pending', 'confirmed', 'active')
        ";
        $bookingParams = ['slot_id' => $slotId];
        if ($transactionId) {
            $bookingSql .= ' AND transaction_id = :transaction_id';
            $bookingParams['transaction_id'] = $transactionId;
        }
        $bookingSql .= ' ORDER BY created_at DESC LIMIT 1';
        $stmt = $db->prepare($bookingSql);
        $stmt->execute($bookingParams);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;

        if ($booking) {
            if ($statusCode === 'C') {
                $db->prepare("
                    UPDATE bookings
                    SET
                        actual_start = COALESCE(actual_start, NOW()),
                        status = 'active',
                        updated_at = NOW()
                    WHERE id = :booking_id
                ")->execute(['booking_id' => $booking['id']]);
            } elseif ($statusCode === 'B') {
                $db->prepare("
                    UPDATE bookings
                    SET
                        actual_end = NOW(),
                        status = 'completed',
                        updated_at = NOW()
                    WHERE id = :booking_id
                ")->execute(['booking_id' => $booking['id']]);
            } else {
                $db->prepare("
                    UPDATE bookings
                    SET status = 'confirmed', updated_at = NOW()
                    WHERE id = :booking_id
                ")->execute(['booking_id' => $booking['id']]);
            }
        }

        self::logDeviceState($db, [
            'device_id' => $deviceId,
            'slot_id' => $slotId,
            'transaction_id' => $transactionId ?: ($booking['transaction_id'] ?? null),
            'status_code' => $statusCode,
            'sensor_event' => $event['sensor_event'] ?? null,
            'source' => $event['source'] ?? 'iot_sensor'
        ]);

        if (!empty($booking['id'])) {
            self::syncLiveStateByBookingId($db, (string) $booking['id']);
        }

        return [
            'slot_id' => $slotId,
            'device_id' => $deviceId,
            'transaction_id' => $transactionId ?: ($booking['transaction_id'] ?? null),
            'status_code' => $statusCode,
            'parking_status' => $mappedStatus['parking_status'],
            'slot_state' => $mappedStatus['slot_state'],
            'led_color' => $mappedStatus['led_color'],
            'booking_id' => $booking['id'] ?? null
        ];
    }

    public static function receiptData(PDO $db, array $filters): ?array
    {
        $conditions = [];
        $params = [];

        if (!empty($filters['booking_id'])) {
            $conditions[] = 'b.id = :booking_id';
            $params['booking_id'] = $filters['booking_id'];
        }

        if (!empty($filters['booking_code'])) {
            $conditions[] = 'b.booking_code = :booking_code';
            $params['booking_code'] = $filters['booking_code'];
        }

        if (!$conditions) {
            return null;
        }

        $sql = "
            SELECT
                b.*,
                u.full_name AS customer_name,
                v.license_plate,
                z.name AS zone_name,
                ps.slot_number
            FROM bookings b
            INNER JOIN users u ON u.id = b.user_id
            INNER JOIN vehicles v ON v.id = b.vehicle_id
            INNER JOIN zones z ON z.id = b.zone_id
            INNER JOIN parking_slots ps ON ps.id = b.slot_id
            WHERE " . implode(' OR ', $conditions) . "
            LIMIT 1
        ";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);
        $receipt = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if (!$receipt) {
            return null;
        }

        if (empty($receipt['payment_method']) && self::tableExists($db, 'parking_payments') && !empty($receipt['transaction_id'])) {
            $paymentStmt = $db->prepare('SELECT payment_method, payment_time FROM parking_payments WHERE payment_id = :payment_id LIMIT 1');
            $paymentStmt->execute(['payment_id' => $receipt['transaction_id']]);
            $payment = $paymentStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($payment) {
                $receipt['payment_method'] = $payment['payment_method'];
                $receipt['payment_completed_at'] = $receipt['payment_completed_at'] ?: $payment['payment_time'];
            }
        }

        return $receipt;
    }
}
