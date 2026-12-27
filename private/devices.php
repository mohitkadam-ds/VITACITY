<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'devices';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireCsrf();
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'add_device') {
        $deviceId = trim((string) ($_POST['device_id'] ?? ''));
        $zoneId = trim((string) ($_POST['zone_id'] ?? ''));
        $deviceType = trim((string) ($_POST['device_type'] ?? 'parking_sensor'));
        $firmware = trim((string) ($_POST['firmware_version'] ?? ''));

        if ($deviceId === '' || $zoneId === '') {
            $error = 'Device ID and zone are required.';
        } else {
            $ok = adminExec($db, "
                INSERT INTO iot_devices (device_id, zone_id, device_status, connection_status, firmware_version, device_type, installed_at, created_at)
                VALUES (:device_id, :zone_id, 'not_in_use', 'online', :firmware, :device_type, NOW(), NOW())
            ", [
                'device_id' => $deviceId,
                'zone_id' => $zoneId,
                'firmware' => $firmware,
                'device_type' => $deviceType,
            ]);
            if ($ok) {
                adminLog($db, 'device_added', 'Device registered', ['device_id' => $deviceId, 'zone_id' => $zoneId]);
                $message = 'Device added successfully.';
            } else {
                $error = 'Failed to add device.';
            }
        }
    }

    if ($action === 'assign_device') {
        $deviceId = trim((string) ($_POST['assign_device_id'] ?? ''));
        $slotId = trim((string) ($_POST['slot_id'] ?? ''));
        if ($deviceId === '' || $slotId === '') {
            $error = 'Device and slot are required.';
        } else {
            $slot = adminFetchOne($db, 'SELECT zone_id FROM parking_slots WHERE id = :id LIMIT 1', ['id' => $slotId]);
            if (!$slot) {
                $error = 'Slot not found.';
            } else {
                adminExec($db, "
                    UPDATE iot_devices
                    SET device_parking_location = :slot_id, zone_id = :zone_id, device_status = 'in_use', connection_status = 'online'
                    WHERE device_id = :device_id
                ", [
                    'slot_id' => $slotId,
                    'zone_id' => $slot['zone_id'],
                    'device_id' => $deviceId,
                ]);
                adminExec($db, 'INSERT INTO device_allotment (device_id, slot_id, assigned_at) VALUES (:device_id, :slot_id, NOW())', [
                    'device_id' => $deviceId,
                    'slot_id' => $slotId,
                ]);
                adminLog($db, 'device_assigned', 'Device assigned to slot', ['device_id' => $deviceId, 'slot_id' => $slotId]);
                $message = 'Device assigned successfully.';
            }
        }
    }
}

$devices = adminFetchAll($db, "
    SELECT d.device_id, d.device_status, d.connection_status, d.device_type, d.firmware_version, d.last_seen,
           d.device_parking_location, d.zone_id, z.name AS zone_name, ps.slot_number
    FROM iot_devices d
    LEFT JOIN zones z ON BINARY d.zone_id = BINARY z.id
    LEFT JOIN parking_slots ps ON BINARY d.device_parking_location = BINARY ps.id
    ORDER BY d.created_at DESC
");
$zones = adminFetchAll($db, 'SELECT id, name FROM zones ORDER BY id');
$slots = adminFetchAll($db, 'SELECT id, zone_id, slot_number, state FROM parking_slots ORDER BY zone_id, slot_number');

include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">IoT Fleet Control</div>
        <h1>Device Configuration</h1>
        <p>Register sensors, bind them to parking assets, and monitor live connectivity for field maintenance teams.</p>
    </div>
</div>

<?php if ($message !== ''): ?><div class="surface-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="surface-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<div class="grid grid-3">
    <div class="card">
        <h3>Add New Device</h3>
        <form method="POST" class="form-grid" data-auto-csrf="true">
            <?php echo adminCsrfField(); ?>
            <input type="hidden" name="action" value="add_device">
            <div><label>Device ID</label><input type="text" name="device_id" required></div>
            <div><label>Zone</label><select name="zone_id" required><option value="">Select Zone</option><?php foreach ($zones as $zone): ?><option value="<?php echo htmlspecialchars($zone['id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($zone['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
            <div><label>Device Type</label><input type="text" name="device_type" value="parking_sensor"></div>
            <div><label>Firmware Version</label><input type="text" name="firmware_version" placeholder="v1.0.0"></div>
            <div><button class="primary" type="submit">Add Device</button></div>
        </form>
    </div>
    <div class="card">
        <h3>Assign Device to Slot</h3>
        <form method="POST" class="form-grid" data-auto-csrf="true">
            <?php echo adminCsrfField(); ?>
            <input type="hidden" name="action" value="assign_device">
            <div><label>Device</label><select name="assign_device_id" required><option value="">Select Device</option><?php foreach ($devices as $device): ?><option value="<?php echo htmlspecialchars($device['device_id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($device['device_id'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
            <div><label>Slot</label><select name="slot_id" required><option value="">Select Slot</option><?php foreach ($slots as $slot): ?><option value="<?php echo htmlspecialchars($slot['id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($slot['zone_id'] . ' - Slot ' . $slot['slot_number'] . ' (' . $slot['state'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
            <div><button class="primary" type="submit">Assign Device</button></div>
        </form>
    </div>
    <div class="hero-card">
        <div class="eyebrow">Connection Snapshot</div>
        <div class="detail-list">
            <div class="detail-row"><span>Online devices</span><strong><?php echo count(array_filter($devices, static fn($device) => ($device['connection_status'] ?? 'online') !== 'offline')); ?></strong></div>
            <div class="detail-row"><span>Offline devices</span><strong><?php echo count(array_filter($devices, static fn($device) => ($device['connection_status'] ?? 'online') === 'offline')); ?></strong></div>
            <div class="detail-row"><span>Assigned sensors</span><strong><?php echo count(array_filter($devices, static fn($device) => !empty($device['device_parking_location']))); ?></strong></div>
        </div>
    </div>
</div>

<div class="table-card">
    <div class="table-header">
        <div><h3>IoT Devices</h3><small class="stat-label">Live inventory with connection health and slot assignment</small></div>
        <input type="text" placeholder="Search devices" data-table-search="deviceTable">
    </div>
    <div class="table-wrap">
        <table data-table id="deviceTable" data-page-size="10">
            <thead><tr><th>Device ID</th><th>Zone</th><th>Slot</th><th>Usage</th><th>Connection</th><th>Last Seen</th><th>Firmware</th></tr></thead>
            <tbody>
            <?php foreach ($devices as $device): ?>
                <tr>
                    <td><?php echo htmlspecialchars($device['device_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($device['zone_name'] ?? $device['zone_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($device['device_parking_location'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><span class="badge-pill <?php echo ($device['device_status'] ?? '') === 'in_use' ? 'success' : 'info'; ?>"><?php echo htmlspecialchars($device['device_status'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td><span class="badge-pill <?php echo ($device['connection_status'] ?? 'online') === 'offline' ? 'danger' : 'success'; ?>"><?php echo htmlspecialchars($device['connection_status'] ?? 'online', ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td><?php echo htmlspecialchars($device['last_seen'] ?? 'N/A', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($device['firmware_version'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="deviceTable"></div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
