<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'parking';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireCsrf();
    $slotId = trim((string) ($_POST['slot_id'] ?? ''));
    $state = trim((string) ($_POST['state'] ?? ''));
    if ($slotId === '' || $state === '') {
        $error = 'Slot and state are required.';
    } else {
        adminExec($db, 'UPDATE parking_slots SET state = :state, updated_at = NOW() WHERE id = :id', ['state' => $state, 'id' => $slotId]);
        adminLog($db, 'parking_slot_updated', 'Slot updated manually', ['slot_id' => $slotId, 'state' => $state]);
        $message = 'Slot updated successfully.';
    }
}

$slots = adminFetchAll($db, "
    SELECT ps.id, ps.zone_id, ps.slot_number, ps.slot_type, ps.state, ps.sensor_status, z.name AS zone_name
    FROM parking_slots ps
    LEFT JOIN zones z ON ps.zone_id = z.id
    ORDER BY ps.zone_id, ps.slot_number
");
$zones = adminFetchAll($db, 'SELECT id, name FROM zones ORDER BY id');

include __DIR__ . '/includes/header.php';
?>

<style>
#slotTable .badge-pill.success {
    background: rgba(22, 163, 74, 0.16);
    color: #dcfce7;
    border-color: rgba(22, 163, 74, 0.36);
}
#slotTable .badge-pill.warn {
    background: rgba(250, 204, 21, 0.16);
    color: #fef08a;
    border-color: rgba(250, 204, 21, 0.36);
}
#slotTable .badge-pill.danger {
    background: rgba(249, 115, 22, 0.16);
    color: #ffedd5;
    border-color: rgba(249, 115, 22, 0.36);
}
</style>
<div class="page-title">
    <div>
        <div class="eyebrow">Parking Operations</div>
        <h1>Parking Management</h1>
        <p>Monitor bay-level occupancy and intervene manually when the control room needs to override live slot state.</p>
    </div>
    <div class="page-actions">
        <a class="ghost export-button" href="/VITACITY/api/admin/export.php?type=parking&from=<?php echo urlencode(date('Y-m-01')); ?>&to=<?php echo urlencode(date('Y-m-d')); ?>"><i class="fa-solid fa-file-export"></i> Export CSV</a>
        <a class="ghost export-button" href="/VITACITY/api/admin/export.php?type=parking&format=pdf&from=<?php echo urlencode(date('Y-m-01')); ?>&to=<?php echo urlencode(date('Y-m-d')); ?>"><i class="fa-solid fa-file-pdf"></i> Export PDF</a>
    </div>
</div>

<?php if ($message !== ''): ?><div class="surface-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="surface-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<div class="card">
    <h3>Manual Slot Override</h3>
    <form method="POST" class="form-grid" data-auto-csrf="true">
        <?php echo adminCsrfField(); ?>
        <div><label>Slot</label><select name="slot_id" required><option value="">Select Slot</option><?php foreach ($slots as $slot): ?><option value="<?php echo htmlspecialchars($slot['id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($slot['zone_id'] . ' - ' . $slot['slot_number'] . ' (' . $slot['state'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
        <div><label>New state</label><select name="state" required><option value="available">Available</option><option value="occupied">Occupied</option><option value="reserved">Reserved</option><option value="maintenance">Maintenance</option></select></div>
        <div><button class="primary" type="submit">Update Slot</button></div>
    </form>
</div>

<div class="table-card">
    <div class="table-header">
        <div><h3>Parking Slots</h3><small class="stat-label">Filter by zone, state, or keyword</small></div>
        <div class="toolbar">
            <select id="zoneFilter"><option value="all">All Zones</option><?php foreach ($zones as $zone): ?><option value="<?php echo htmlspecialchars($zone['id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($zone['name'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select>
            <select id="stateFilter"><option value="all">All States</option><option value="available">Available</option><option value="occupied">Occupied</option><option value="reserved">Reserved</option><option value="maintenance">Maintenance</option></select>
            <input type="text" placeholder="Search slots" data-table-search="slotTable">
        </div>
    </div>
    <div class="table-wrap">
        <table data-table id="slotTable" data-page-size="12">
            <thead><tr><th>Zone</th><th>Slot</th><th>Type</th><th>State</th><th>Sensor</th></tr></thead>
            <tbody>
            <?php foreach ($slots as $slot): ?>
                <tr data-zone="<?php echo htmlspecialchars($slot['zone_id'], ENT_QUOTES, 'UTF-8'); ?>" data-state="<?php echo htmlspecialchars($slot['state'], ENT_QUOTES, 'UTF-8'); ?>">
                    <td><?php echo htmlspecialchars($slot['zone_name'] ?? $slot['zone_id'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) $slot['slot_number'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($slot['slot_type'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><span class="badge-pill <?php echo $slot['state'] === 'available' ? 'success' : ($slot['state'] === 'occupied' ? 'danger' : ($slot['state'] === 'reserved' ? 'warn' : 'info')); ?>"><?php echo htmlspecialchars($slot['state'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td><?php echo !empty($slot['sensor_status']) ? 'Active' : 'Offline'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="slotTable"></div>
</div>

<script>
const zoneFilter = document.getElementById('zoneFilter');
const stateFilter = document.getElementById('stateFilter');
const rows = Array.from(document.querySelectorAll('#slotTable tbody tr'));
const table = document.getElementById('slotTable');

function applySlotFilters() {
    const zone = zoneFilter.value;
    const state = stateFilter.value;
    rows.forEach((row) => {
        const matchZone = zone === 'all' || row.dataset.zone === zone;
        const matchState = state === 'all' || row.dataset.state === state;
        row.dataset.externalHidden = matchZone && matchState ? '0' : '1';
    });
    table.dispatchEvent(new Event('table:refresh'));
}

zoneFilter.addEventListener('change', applySlotFilters);
stateFilter.addEventListener('change', applySlotFilters);
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
