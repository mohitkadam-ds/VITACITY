<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'alerts';
include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Event-Driven Alerts</div>
        <h1>Operational Alerts</h1>
        <p>Every alert in this queue is generated at the moment the underlying event occurs. This feed is fetch-only and updates instantly from the live stream.</p>
    </div>
    <div class="page-actions">
        <div class="live-chip" id="alertsLiveChip"><span class="status-dot"></span><span>Loading alerts feed</span></div>
        <button class="ghost" type="button" id="refreshAlerts"><i class="fa-solid fa-rotate"></i> Refresh</button>
    </div>
</div>

<div class="card">
    <div class="form-grid">
        <div>
            <label>Severity</label>
            <select id="alertSeverity">
                <option value="all">All severities</option>
                <option value="low">Low</option>
                <option value="medium">Medium</option>
                <option value="high">High</option>
                <option value="critical">Critical</option>
            </select>
        </div>
        <div>
            <label>Status</label>
            <select id="alertStatus">
                <option value="all">All states</option>
                <option value="unread">Unread</option>
                <option value="read">Read</option>
            </select>
        </div>
        <div>
            <label>Type</label>
            <select id="alertType">
                <option value="all">All types</option>
                <option value="complaint_created">Complaint Created</option>
                <option value="parking_report">Parking Report</option>
                <option value="parking_violation">Parking Violation</option>
                <option value="device_offline">Device Offline</option>
                <option value="payment_failed">Payment Failed</option>
            </select>
        </div>
    </div>
</div>

<div class="card">
    <h3>Alert Feed</h3>
    <div class="alert-list" id="alertList"></div>
    <p id="alertEmpty" class="stat-label" style="display:none;">No alerts match the current filter.</p>
</div>

<script>document.body.dataset.liveStream = 'off';</script>
<script src="<?= htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/js/alerts-page.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
