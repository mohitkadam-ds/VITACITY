<?php
declare(strict_types=1);

function adminPageCacheKey(string $suffix): string
{
    return 'admin:pages:' . $suffix;
}

function adminAlertsData(PDO $db, array $filters = []): array
{
    $severity = trim((string) ($filters['severity'] ?? 'all'));
    $status = trim((string) ($filters['status'] ?? 'all'));
    $type = trim((string) ($filters['type'] ?? 'all'));

    $where = [];
    $params = [];

    if ($severity !== 'all') {
        $where[] = 'severity = :severity';
        $params['severity'] = $severity;
    }
    if ($status !== 'all') {
        $where[] = 'status = :status';
        $params['status'] = $status;
    }
    if ($type !== 'all') {
        $where[] = 'type = :type';
        $params['type'] = $type;
    }

    $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
    $rows = adminFetchAll($db, "
        SELECT id, type, title, message, severity, status, related_id, zone_id, source_table, event_key, metadata_json, created_at, updated_at
        FROM admin_alerts
        {$whereSql}
        ORDER BY created_at DESC
        LIMIT 150
    ", $params);

    return [
        'status' => 'success',
        'alerts' => $rows,
        'meta' => [
            'count' => count($rows),
            'filters' => [
                'severity' => $severity,
                'status' => $status,
                'type' => $type,
            ],
        ],
    ];
}

function adminAlertsSnapshot(PDO $db, bool $forceRefresh = false): array
{
    $cacheKey = adminPageCacheKey('alerts:snapshot:v1');
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 2, static function () use ($db): array {
        $row = adminFetchOne($db, '
            SELECT COUNT(*) AS unread_count, MAX(id) AS latest_id, MAX(updated_at) AS latest_at
            FROM admin_alerts
            WHERE status = "unread"
        ');
        $payload = [
            'unread_count' => (int) ($row['unread_count'] ?? 0),
            'latest_id' => (int) ($row['latest_id'] ?? 0),
            'latest_at' => $row['latest_at'] ?? null,
            'timestamp' => date(DATE_ATOM),
        ];
        $payload['revision'] = sha1(json_encode($payload, JSON_UNESCAPED_SLASHES));
        return $payload;
    });
}

function adminLiveStatusData(PDO $db, bool $forceRefresh = false): array
{
    $cacheKey = adminPageCacheKey('live-status:data:v1');
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 5, static function () use ($db): array {
        $rows = adminFetchAll($db, "
            SELECT z.id, z.name, z.latitude, z.longitude,
                   COUNT(ps.id) AS total_slots,
                   SUM(CASE WHEN ps.state IN ('occupied','reserved') THEN 1 ELSE 0 END) AS occupied,
                   SUM(CASE WHEN ps.state = 'available' THEN 1 ELSE 0 END) AS available,
                   SUM(CASE WHEN ps.state = 'maintenance' THEN 1 ELSE 0 END) AS maintenance,
                   MAX(ps.updated_at) AS latest_at
            FROM zones z
            LEFT JOIN parking_slots ps ON ps.zone_id = z.id
            GROUP BY z.id, z.name, z.latitude, z.longitude
            ORDER BY z.id
        ");

        $zones = [];
        foreach ($rows as $row) {
            $total = (int) ($row['total_slots'] ?? 0);
            $occupied = (int) ($row['occupied'] ?? 0);
            $available = (int) ($row['available'] ?? 0);
            $maintenance = (int) ($row['maintenance'] ?? 0);
            $zones[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'latitude' => isset($row['latitude']) ? (float) $row['latitude'] : null,
                'longitude' => isset($row['longitude']) ? (float) $row['longitude'] : null,
                'total_slots' => $total,
                'occupied' => $occupied,
                'available' => $available,
                'maintenance' => $maintenance,
                'occupancy' => $total > 0 ? round(($occupied / $total) * 100, 1) : 0,
                'latest_at' => $row['latest_at'] ?? null,
            ];
        }

        return [
            'status' => 'success',
            'zones' => $zones,
            'meta' => [
                'count' => count($zones),
                'generated_at' => date(DATE_ATOM),
            ],
        ];
    });
}

function adminLiveStatusSnapshot(PDO $db, bool $forceRefresh = false): array
{
    $cacheKey = adminPageCacheKey('live-status:snapshot:v1');
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 2, static function () use ($db): array {
        $data = adminLiveStatusData($db, true);
        $payload = [
            'zone_count' => count($data['zones'] ?? []),
            'latest_at' => null,
            'occupancy_hash' => sha1(json_encode(array_map(static fn(array $zone): array => [
                'id' => $zone['id'],
                'occupancy' => $zone['occupancy'],
                'occupied' => $zone['occupied'],
                'available' => $zone['available'],
                'maintenance' => $zone['maintenance'],
            ], $data['zones'] ?? []), JSON_UNESCAPED_SLASHES)),
            'timestamp' => date(DATE_ATOM),
        ];
        foreach ($data['zones'] ?? [] as $zone) {
            if (!empty($zone['latest_at']) && ($payload['latest_at'] === null || $zone['latest_at'] > $payload['latest_at'])) {
                $payload['latest_at'] = $zone['latest_at'];
            }
        }
        $payload['revision'] = sha1(json_encode($payload, JSON_UNESCAPED_SLASHES));
        return $payload;
    });
}

function adminMapData(PDO $db, array $options = [], bool $forceRefresh = false): array
{
    $slotLimit = max(60, min(400, (int) ($options['slot_limit'] ?? 300)));
    $deviceLimit = max(40, min(250, (int) ($options['device_limit'] ?? 160)));
    $violationLimit = max(20, min(120, (int) ($options['violation_limit'] ?? 60)));
    $cacheKey = adminPageCacheKey(sprintf('map:data:v2:%d:%d:%d', $slotLimit, $deviceLimit, $violationLimit));
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 5, static function () use ($db, $slotLimit, $deviceLimit, $violationLimit): array {
        $hasIotDevices = adminTableExists($db, 'iot_devices');
        $hasParkingViolation = adminTableExists($db, 'parking_violation');

        $zones = adminFetchAll($db, '
            SELECT z.id, z.name, z.latitude, z.longitude, z.total_slots,
                   COALESCE(slot_stats.occupied, 0) AS occupied,
                   COALESCE(slot_stats.available, 0) AS available,
                   COALESCE(slot_stats.maintenance, 0) AS maintenance,
                   slot_stats.last_activity AS slot_last_activity
            FROM zones z
            LEFT JOIN (
                SELECT zone_id,
                       SUM(CASE WHEN state IN ("occupied", "reserved") THEN 1 ELSE 0 END) AS occupied,
                       SUM(CASE WHEN state = "available" THEN 1 ELSE 0 END) AS available,
                       SUM(CASE WHEN state = "maintenance" THEN 1 ELSE 0 END) AS maintenance,
                       MAX(updated_at) AS last_activity
                FROM parking_slots
                GROUP BY zone_id
            ) slot_stats ON slot_stats.zone_id = z.id
            ORDER BY z.id
        ');

        $deviceStatsByZone = [];
        if ($hasIotDevices) {
            $deviceStats = adminFetchAll($db, '
                SELECT zone_id,
                       COUNT(*) AS device_count,
                       SUM(CASE WHEN connection_status = "offline" OR last_seen IS NULL OR last_seen < DATE_SUB(NOW(), INTERVAL 10 MINUTE) THEN 1 ELSE 0 END) AS offline_devices,
                       MAX(COALESCE(last_offline_at, last_seen, created_at)) AS last_activity
                FROM iot_devices
                GROUP BY zone_id
            ');
            foreach ($deviceStats as $row) {
                $deviceStatsByZone[(string) $row['zone_id']] = $row;
            }
        }

        $violationStatsByZone = [];
        if ($hasParkingViolation) {
            $violationStats = adminFetchAll($db, '
                SELECT ps.zone_id,
                       COUNT(*) AS active_violations,
                       MAX(pv.detected_at) AS last_activity
                FROM parking_violation pv
                INNER JOIN parking_slots ps ON BINARY ps.id = BINARY pv.slot_id
                WHERE COALESCE(pv.status, "pending") <> "resolved"
                GROUP BY ps.zone_id
            ');
            foreach ($violationStats as $row) {
                $violationStatsByZone[(string) $row['zone_id']] = $row;
            }
        }

        $slots = $hasIotDevices
            ? adminFetchAll($db, "
                SELECT ps.id, ps.zone_id, ps.slot_number, ps.slot_type, ps.state, ps.sensor_status, ps.last_occupied_at, ps.updated_at,
                       z.name AS zone_name, z.latitude, z.longitude,
                       d.device_id, d.connection_status, d.last_seen, d.device_status
                FROM parking_slots ps
                LEFT JOIN zones z ON z.id = ps.zone_id
                LEFT JOIN iot_devices d ON BINARY d.device_parking_location = BINARY ps.id
                ORDER BY FIELD(ps.state, 'occupied', 'reserved', 'maintenance', 'available'), ps.updated_at DESC, ps.zone_id ASC, ps.slot_number ASC
                LIMIT {$slotLimit}
            ")
            : adminFetchAll($db, "
                SELECT ps.id, ps.zone_id, ps.slot_number, ps.slot_type, ps.state, ps.sensor_status, ps.last_occupied_at, ps.updated_at,
                       z.name AS zone_name, z.latitude, z.longitude,
                       NULL AS device_id, NULL AS connection_status, NULL AS last_seen, NULL AS device_status
                FROM parking_slots ps
                LEFT JOIN zones z ON z.id = ps.zone_id
                ORDER BY FIELD(ps.state, 'occupied', 'reserved', 'maintenance', 'available'), ps.updated_at DESC, ps.zone_id ASC, ps.slot_number ASC
                LIMIT {$slotLimit}
            ");

        $devices = $hasIotDevices
            ? adminFetchAll($db, "
                SELECT d.device_id, d.zone_id, d.device_parking_location, d.connection_status, d.last_seen, d.last_offline_at, d.device_type,
                       z.name AS zone_name, z.latitude, z.longitude, ps.slot_number
                FROM iot_devices d
                LEFT JOIN zones z ON BINARY z.id = BINARY d.zone_id
                LEFT JOIN parking_slots ps ON BINARY ps.id = BINARY d.device_parking_location
                ORDER BY CASE WHEN d.connection_status = 'offline' THEN 0 ELSE 1 END, COALESCE(d.last_seen, d.created_at) DESC
                LIMIT {$deviceLimit}
            ")
            : [];

        $violations = $hasParkingViolation
            ? adminFetchAll($db, "
                SELECT pv.id, pv.slot_id, pv.violation_type, pv.status, pv.fine_amount, pv.detected_at,
                       ps.zone_id, ps.slot_number, z.name AS zone_name, z.latitude, z.longitude,
                       COALESCE(NULLIF(v.vehicle_number, ''), v.license_plate) AS vehicle_number
                FROM parking_violation pv
                LEFT JOIN parking_slots ps ON BINARY ps.id = BINARY pv.slot_id
                LEFT JOIN zones z ON z.id = ps.zone_id
                LEFT JOIN vehicles v ON BINARY v.id = BINARY pv.vehicle_id
                ORDER BY pv.detected_at DESC
                LIMIT {$violationLimit}
            ")
            : [];

        $totalSlotCount = (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM parking_slots')['total'] ?? 0));
        $totalDeviceCount = $hasIotDevices ? (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM iot_devices')['total'] ?? 0)) : 0;
        $totalViolationCount = $hasParkingViolation ? (int) ((adminFetchOne($db, 'SELECT COUNT(*) AS total FROM parking_violation')['total'] ?? 0)) : 0;

        $zoneData = [];
        $heatmap = [];
        foreach ($zones as $zone) {
            $zoneId = (string) ($zone['id'] ?? '');
            $deviceStats = $deviceStatsByZone[$zoneId] ?? [];
            $violationStats = $violationStatsByZone[$zoneId] ?? [];

            $total = (int) ($zone['total_slots'] ?? 0);
            $occupied = (int) ($zone['occupied'] ?? 0);
            $available = (int) ($zone['available'] ?? 0);
            $maintenance = (int) ($zone['maintenance'] ?? 0);
            $occupancy = $total > 0 ? round(($occupied / $total) * 100, 1) : 0.0;
            $status = $occupancy >= 90 ? 'red' : ($occupancy >= 70 ? 'yellow' : 'green');

            $activityCandidates = array_values(array_filter([
                (string) ($zone['slot_last_activity'] ?? ''),
                (string) ($deviceStats['last_activity'] ?? ''),
                (string) ($violationStats['last_activity'] ?? ''),
            ], static fn(string $value): bool => $value !== ''));
            $lastActivity = $activityCandidates ? max($activityCandidates) : null;

            $zoneData[] = [
                'id' => $zone['id'],
                'name' => $zone['name'],
                'latitude' => isset($zone['latitude']) ? (float) $zone['latitude'] : null,
                'longitude' => isset($zone['longitude']) ? (float) $zone['longitude'] : null,
                'total_slots' => $total,
                'occupied' => $occupied,
                'available' => $available,
                'maintenance' => $maintenance,
                'occupancy' => $occupancy,
                'device_count' => (int) ($deviceStats['device_count'] ?? 0),
                'offline_devices' => (int) ($deviceStats['offline_devices'] ?? 0),
                'active_violations' => (int) ($violationStats['active_violations'] ?? 0),
                'last_activity' => $lastActivity,
                'status_color' => $status,
            ];
            if ($zone['latitude'] !== null && $zone['longitude'] !== null) {
                $heatmap[] = [(float) $zone['latitude'], (float) $zone['longitude'], max(0.15, min(1, $occupancy / 100))];
            }
        }

        $slotData = array_map(static function (array $slot): array {
            $offset = ((int) ($slot['slot_number'] ?? 0)) % 12;
            $latitude = isset($slot['latitude']) ? ((float) $slot['latitude'] + ($offset * 0.000035)) : null;
            $longitude = isset($slot['longitude']) ? ((float) $slot['longitude'] + ($offset * 0.000028)) : null;
            return [
                'id' => $slot['id'],
                'zone_id' => $slot['zone_id'],
                'zone_name' => $slot['zone_name'],
                'slot_number' => (int) $slot['slot_number'],
                'slot_type' => $slot['slot_type'],
                'state' => $slot['state'],
                'sensor_status' => (int) ($slot['sensor_status'] ?? 0),
                'last_activity' => $slot['last_occupied_at'] ?? $slot['updated_at'] ?? null,
                'device_id' => $slot['device_id'] ?? null,
                'device_status' => $slot['device_status'] ?? null,
                'connection_status' => $slot['connection_status'] ?? null,
                'last_seen' => $slot['last_seen'] ?? null,
                'latitude' => $latitude,
                'longitude' => $longitude,
            ];
        }, $slots);

        $deviceData = array_map(static function (array $device): array {
            return [
                'device_id' => $device['device_id'],
                'zone_id' => $device['zone_id'],
                'zone_name' => $device['zone_name'],
                'slot_id' => $device['device_parking_location'],
                'slot_number' => isset($device['slot_number']) ? (int) $device['slot_number'] : null,
                'connection_status' => $device['connection_status'] ?? 'online',
                'last_seen' => $device['last_seen'],
                'last_offline_at' => $device['last_offline_at'],
                'device_type' => $device['device_type'],
                'latitude' => isset($device['latitude']) ? (float) $device['latitude'] + 0.00014 : null,
                'longitude' => isset($device['longitude']) ? (float) $device['longitude'] - 0.00014 : null,
            ];
        }, $devices);

        $violationData = array_map(static function (array $violation) use (&$heatmap): array {
            $latitude = isset($violation['latitude']) ? (float) $violation['latitude'] + 0.0002 : null;
            $longitude = isset($violation['longitude']) ? (float) $violation['longitude'] + 0.00016 : null;
            if ($latitude !== null && $longitude !== null) {
                $heatmap[] = [$latitude, $longitude, 1];
            }
            return [
                'id' => $violation['id'],
                'slot_id' => $violation['slot_id'],
                'slot_number' => isset($violation['slot_number']) ? (int) $violation['slot_number'] : null,
                'zone_id' => $violation['zone_id'],
                'zone_name' => $violation['zone_name'],
                'violation_type' => $violation['violation_type'],
                'vehicle_number' => $violation['vehicle_number'] ?: 'Unknown vehicle',
                'fine_amount' => isset($violation['fine_amount']) ? (float) $violation['fine_amount'] : 0.0,
                'status' => $violation['status'],
                'detected_at' => $violation['detected_at'],
                'latitude' => $latitude,
                'longitude' => $longitude,
            ];
        }, $violations);

        return [
            'status' => 'success',
            'summary' => [
                'zones' => count($zoneData),
                'slots' => $totalSlotCount,
                'devices' => $totalDeviceCount,
                'offline_devices' => count(array_filter($deviceData, static fn(array $device): bool => $device['connection_status'] === 'offline')),
                'violations' => $totalViolationCount,
            ],
            'meta' => [
                'generated_at' => date(DATE_ATOM),
                'slot_limit' => $slotLimit,
                'device_limit' => $deviceLimit,
                'violation_limit' => $violationLimit,
                'slots_truncated' => $totalSlotCount > count($slotData),
                'devices_truncated' => $totalDeviceCount > count($deviceData),
                'violations_truncated' => $totalViolationCount > count($violationData),
            ],
            'zones' => $zoneData,
            'slots' => $slotData,
            'devices' => $deviceData,
            'violations' => $violationData,
            'heatmap' => $heatmap,
        ];
    });
}

function adminMapSnapshot(PDO $db, bool $forceRefresh = false): array
{
    $cacheKey = adminPageCacheKey('map:snapshot:v2');
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 2, static function () use ($db): array {
        $slotStats = adminFetchOne($db, '
            SELECT COUNT(*) AS total, MAX(updated_at) AS latest_at,
                   SUM(CASE WHEN state IN ("occupied", "reserved") THEN 1 ELSE 0 END) AS active_slots
            FROM parking_slots
        ');
        $deviceStats = adminTableExists($db, 'iot_devices')
            ? adminFetchOne($db, '
                SELECT COUNT(*) AS total, MAX(COALESCE(last_offline_at, last_seen, created_at)) AS latest_at,
                       SUM(CASE WHEN connection_status = "offline" OR last_seen IS NULL OR last_seen < DATE_SUB(NOW(), INTERVAL 10 MINUTE) THEN 1 ELSE 0 END) AS offline_devices
                FROM iot_devices
            ')
            : ['total' => 0, 'latest_at' => null, 'offline_devices' => 0];
        $violationStats = adminTableExists($db, 'parking_violation')
            ? adminFetchOne($db, 'SELECT COUNT(*) AS total, MAX(detected_at) AS latest_at FROM parking_violation')
            : ['total' => 0, 'latest_at' => null];

        $payload = [
            'slots_total' => (int) ($slotStats['total'] ?? 0),
            'active_slots' => (int) ($slotStats['active_slots'] ?? 0),
            'devices_total' => (int) ($deviceStats['total'] ?? 0),
            'offline_devices' => (int) ($deviceStats['offline_devices'] ?? 0),
            'violations_total' => (int) ($violationStats['total'] ?? 0),
            'latest_at' => max((string) ($slotStats['latest_at'] ?? ''), (string) ($deviceStats['latest_at'] ?? ''), (string) ($violationStats['latest_at'] ?? '')) ?: null,
            'timestamp' => date(DATE_ATOM),
        ];
        $payload['revision'] = sha1(json_encode($payload, JSON_UNESCAPED_SLASHES));
        return $payload;
    });
}

function adminVehicleLookupWhere(string $type): array
{
    if ($type === 'qr') {
        return [
            'sql' => 'v.qr_code = :query_qr OR uq.qr_token = :query_qr_token',
            'params' => ['query_qr', 'query_qr_token'],
        ];
    }
    if ($type === 'vehicle') {
        return [
            'sql' => "UPPER(REPLACE(COALESCE(v.license_plate, ''), ' ', '')) = :query_license_plate OR UPPER(REPLACE(COALESCE(v.vehicle_number, ''), ' ', '')) = :query_vehicle_number",
            'params' => ['query_license_plate', 'query_vehicle_number'],
        ];
    }

    return [
        'sql' => "v.qr_code = :query_qr OR uq.qr_token = :query_qr_token OR UPPER(REPLACE(COALESCE(v.license_plate, ''), ' ', '')) = :query_license_plate OR UPPER(REPLACE(COALESCE(v.vehicle_number, ''), ' ', '')) = :query_vehicle_number",
        'params' => ['query_qr', 'query_qr_token', 'query_license_plate', 'query_vehicle_number'],
    ];
}

function adminVehicleLookupData(PDO $db, string $type, string $query, bool $forceRefresh = false): array
{
    $query = trim($query);
    $type = strtolower(trim($type));
    if ($query === '') {
        return ['status' => 'success', 'vehicle' => null, 'bookings' => [], 'violations' => [], 'payments' => []];
    }

    $cacheKey = adminPageCacheKey('vehicle:' . sha1($type . '|' . $query));
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 5, static function () use ($db, $type, $query): array {
        $whereConfig = adminVehicleLookupWhere($type);
        $rawQuery = trim($query);
        $normalizedVehicleQuery = strtoupper(preg_replace('/\s+/', '', $rawQuery));
        $paramValues = [
            'query_qr' => $rawQuery,
            'query_qr_token' => $rawQuery,
            'query_license_plate' => $normalizedVehicleQuery,
            'query_vehicle_number' => $normalizedVehicleQuery,
        ];
        $params = [];
        foreach ($whereConfig['params'] as $param) {
            $params[$param] = $paramValues[$param] ?? $rawQuery;
        }

        $vehicle = adminFetchOne($db, "
            SELECT v.id, v.license_plate, v.vehicle_number, v.qr_code, v.vehicle_type, v.model, v.color, v.total_trips, v.status,
                   u.id AS user_id, u.full_name, u.email, u.phone, u.tier, u.status AS user_status,
                   uq.qr_token
            FROM vehicles v
            INNER JOIN users u ON u.id = v.user_id
            LEFT JOIN user_qr uq ON uq.user_id = u.id
            WHERE {$whereConfig['sql']}
            LIMIT 1
        ", $params);

        if (!$vehicle) {
            return ['status' => 'success', 'vehicle' => null, 'bookings' => [], 'violations' => [], 'payments' => []];
        }

        $vehicleId = trim((string) ($vehicle['id'] ?? ''));
        if ($vehicleId === '') {
            return ['status' => 'success', 'vehicle' => null, 'bookings' => [], 'violations' => [], 'payments' => []];
        }

        $linkedVehicleIds = [$vehicleId];
        $lookupNumber = strtoupper(preg_replace('/\s+/', '', (string) ($vehicle['vehicle_number'] ?: $vehicle['license_plate'])));
        if ($lookupNumber !== '') {
            $linkedRows = adminFetchAll($db, "
                SELECT id
                FROM vehicles
                WHERE UPPER(REPLACE(COALESCE(vehicle_number, ''), ' ', '')) = :vehicle_number_lookup
                   OR UPPER(REPLACE(COALESCE(license_plate, ''), ' ', '')) = :license_plate_lookup
                ORDER BY created_at DESC
                LIMIT 10
            ", [
                'vehicle_number_lookup' => $lookupNumber,
                'license_plate_lookup' => $lookupNumber,
            ]);
            foreach ($linkedRows as $linkedRow) {
                $linkedId = trim((string) ($linkedRow['id'] ?? ''));
                if ($linkedId !== '' && !in_array($linkedId, $linkedVehicleIds, true)) {
                    $linkedVehicleIds[] = $linkedId;
                }
            }
        }

        $buildVehicleInClause = static function (string $prefix, array $ids, array &$targetParams): string {
            $tokens = [];
            foreach ($ids as $index => $idValue) {
                $paramName = $prefix . '_' . $index;
                $tokens[] = ':' . $paramName;
                $targetParams[$paramName] = $idValue;
            }
            return implode(', ', $tokens);
        };

        $bookingParams = [];
        $bookingInClause = $buildVehicleInClause('booking_vehicle', $linkedVehicleIds, $bookingParams);
        $bookings = adminFetchAll($db, '
            SELECT b.id, b.booking_code, b.status, b.payment_status, b.total_cost, b.payment_method, b.transaction_id,
                   b.scheduled_start, b.scheduled_end, b.created_at, z.name AS zone_name, ps.slot_number
            FROM bookings b
            LEFT JOIN zones z ON z.id = b.zone_id
            LEFT JOIN parking_slots ps ON ps.id = b.slot_id
            WHERE b.vehicle_id IN (' . $bookingInClause . ')
            ORDER BY b.created_at DESC
            LIMIT 25
        ', $bookingParams);

        $violations = [];
        if (adminTableExists($db, 'parking_violation')) {
            $violationParams = [];
            $violationDirectIn = $buildVehicleInClause('violation_vehicle_direct', $linkedVehicleIds, $violationParams);
            $violationBookingIn = $buildVehicleInClause('violation_vehicle_booking', $linkedVehicleIds, $violationParams);
            $violations = adminFetchAll($db, '
                SELECT pv.id, pv.violation_type, pv.fine_amount, pv.status, pv.detected_at, pv.slot_id
                FROM parking_violation pv
                WHERE pv.vehicle_id IN (' . $violationDirectIn . ')
                   OR pv.booking_id IN (
                        SELECT b.id
                        FROM bookings b
                        WHERE b.vehicle_id IN (' . $violationBookingIn . ')
                   )
                ORDER BY pv.detected_at DESC
                LIMIT 25
            ', $violationParams);
        } elseif (adminTableExists($db, 'violations')) {
            $violationParams = [];
            $violationsIn = $buildVehicleInClause('violations_vehicle', $linkedVehicleIds, $violationParams);
            $violations = adminFetchAll($db, '
                SELECT id, violation_type, fine_amount, status, detected_at, slot_id
                FROM violations
                WHERE vehicle_id IN (' . $violationsIn . ')
                ORDER BY detected_at DESC
                LIMIT 25
            ', $violationParams);
        }

        $payments = [];
        if (adminTableExists($db, 'parking_payments')) {
            $hasBookingId = adminColumnExists($db, 'parking_payments', 'booking_id');
            $hasSessionId = adminColumnExists($db, 'parking_payments', 'session_id');
            $hasPaymentId = adminColumnExists($db, 'parking_payments', 'payment_id');
            $hasTransactionId = adminColumnExists($db, 'parking_payments', 'transaction_id');
            $hasPaymentTime = adminColumnExists($db, 'parking_payments', 'payment_time');
            $hasCreatedAt = adminColumnExists($db, 'parking_payments', 'created_at');

            $paymentClauses = [];
            $paymentParams = [];

            if ($hasBookingId) {
                $bookingIdIn = $buildVehicleInClause('payment_vehicle_booking', $linkedVehicleIds, $paymentParams);
                $paymentClauses[] = 'p.booking_id IN (SELECT b.id FROM bookings b WHERE b.vehicle_id IN (' . $bookingIdIn . '))';
            }
            if ($hasSessionId) {
                $sessionIn = $buildVehicleInClause('payment_vehicle_session', $linkedVehicleIds, $paymentParams);
                $paymentClauses[] = 'p.session_id IN (SELECT b.id FROM bookings b WHERE b.vehicle_id IN (' . $sessionIn . '))';
            }
            if ($hasPaymentId) {
                $transactionIn = $buildVehicleInClause('payment_vehicle_transaction', $linkedVehicleIds, $paymentParams);
                $paymentClauses[] = "p.payment_id IN (
                    SELECT b.transaction_id
                    FROM bookings b
                    WHERE b.vehicle_id IN ({$transactionIn})
                      AND b.transaction_id IS NOT NULL
                      AND b.transaction_id <> ''
                )";
            }
            if ($hasTransactionId) {
                $transactionIn = $buildVehicleInClause('payment_vehicle_transaction_col', $linkedVehicleIds, $paymentParams);
                $paymentClauses[] = "p.transaction_id IN (
                    SELECT b.transaction_id
                    FROM bookings b
                    WHERE b.vehicle_id IN ({$transactionIn})
                      AND b.transaction_id IS NOT NULL
                      AND b.transaction_id <> ''
                )";
            }

            if ($paymentClauses) {
                $paymentIdSelect = $hasPaymentId
                    ? 'p.payment_id'
                    : ($hasTransactionId
                        ? 'p.transaction_id AS payment_id'
                        : ($hasSessionId
                            ? 'p.session_id AS payment_id'
                            : ($hasBookingId ? 'p.booking_id AS payment_id' : "'NA' AS payment_id")));
                $paymentTimeSelect = $hasPaymentTime
                    ? 'p.payment_time'
                    : ($hasCreatedAt ? 'p.created_at AS payment_time' : 'NULL AS payment_time');
                $paymentOrderBy = $hasPaymentTime
                    ? 'p.payment_time'
                    : ($hasCreatedAt ? 'p.created_at' : 'p.amount');

                $payments = adminFetchAll($db, '
                    SELECT
                        ' . $paymentIdSelect . ',
                        p.amount,
                        p.payment_method,
                        p.payment_status,
                        ' . $paymentTimeSelect . '
                    FROM parking_payments p
                    WHERE ' . implode(' OR ', $paymentClauses) . '
                    ORDER BY ' . $paymentOrderBy . ' DESC
                    LIMIT 25
                ', $paymentParams);
            }
        }

        error_log('[VEHICLE_LOOKUP] Vehicle ID: ' . $vehicleId);
        error_log('[VEHICLE_LOOKUP] Bookings: ' . count($bookings));
        error_log('[VEHICLE_LOOKUP] Payments: ' . count($payments));
        error_log('[VEHICLE_LOOKUP] Violations: ' . count($violations));

        return [
            'status' => 'success',
            'vehicle' => $vehicle,
            'bookings' => $bookings ?: [],
            'violations' => $violations ?: [],
            'payments' => $payments ?: [],
        ];
    });
}

function adminVehicleLookupSnapshot(PDO $db, string $type, string $query, bool $forceRefresh = false): array
{
    $query = trim($query);
    if ($query === '') {
        return ['revision' => null, 'timestamp' => date(DATE_ATOM), 'query' => '', 'type' => $type];
    }

    $cacheKey = adminPageCacheKey('vehicle:snapshot:' . sha1($type . '|' . $query));
    if ($forceRefresh) {
        adminCacheDelete($cacheKey);
    }

    return adminCacheRemember($cacheKey, 2, static function () use ($db, $type, $query): array {
        $data = adminVehicleLookupData($db, $type, $query, true);
        $payload = [
            'type' => $type,
            'query' => $query,
            'vehicle_id' => $data['vehicle']['id'] ?? null,
            'booking_count' => count($data['bookings'] ?? []),
            'violation_count' => count($data['violations'] ?? []),
            'payment_count' => count($data['payments'] ?? []),
            'timestamp' => date(DATE_ATOM),
        ];
        $payload['revision'] = sha1(json_encode([
            'vehicle' => $data['vehicle']['id'] ?? null,
            'bookings' => array_map(static fn(array $row): array => [
                'id' => $row['id'] ?? null,
                'status' => $row['status'] ?? null,
                'created_at' => $row['created_at'] ?? null,
            ], $data['bookings'] ?? []),
            'violations' => array_map(static fn(array $row): array => [
                'id' => $row['id'] ?? null,
                'status' => $row['status'] ?? null,
                'detected_at' => $row['detected_at'] ?? null,
            ], $data['violations'] ?? []),
            'payments' => array_map(static fn(array $row): array => [
                'payment_id' => $row['payment_id'] ?? null,
                'payment_status' => $row['payment_status'] ?? null,
                'payment_time' => $row['payment_time'] ?? null,
            ], $data['payments'] ?? []),
        ], JSON_UNESCAPED_SLASHES));
        return $payload;
    });
}
