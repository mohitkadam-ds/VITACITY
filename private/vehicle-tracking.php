<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'vehicle-tracking';
include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Search & Trace</div>
        <h1>Vehicle Tracking Console</h1>
        <p>Locate a vehicle by QR token or registration number and inspect owner details, booking activity, violations, and payment trail.</p>
    </div>
</div>

<div class="search-shell">
    <div class="hero-card">
        <div class="eyebrow">Search Vehicle</div>
        <form id="vehicleLookupForm" class="form-grid single-column" data-auto-csrf="true">
            <div>
                <label>Search type</label>
                <select name="type">
                    <option value="auto">Auto detect</option>
                    <option value="qr">QR code</option>
                    <option value="vehicle">Vehicle number</option>
                </select>
            </div>
            <div>
                <label>QR code or vehicle number</label>
                <input type="text" name="query" placeholder="VH-123ABC or KA01AB1234" required>
            </div>
            <div>
                <button class="primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Search</button>
            </div>
        </form>
        <div class="detail-list" id="vehicleIdentity"></div>
    </div>

    <div class="grid">
        <div class="table-card">
            <div class="table-header"><div><h3>Booking History</h3><small class="stat-label">Most recent 25 sessions</small></div></div>
            <div class="table-wrap">
                <table>
                    <thead><tr><th>Booking</th><th>Zone</th><th>Status</th><th>Window</th><th>Amount</th></tr></thead>
                    <tbody id="bookingHistoryBody"></tbody>
                </table>
            </div>
        </div>
        <div class="grid grid-3">
            <div class="hero-card">
                <div class="eyebrow">Violations</div>
                <div class="detail-list" id="violationList"></div>
            </div>
            <div class="hero-card">
                <div class="eyebrow">Payments</div>
                <div class="detail-list" id="paymentList"></div>
            </div>
            <div class="hero-card">
                <div class="eyebrow">Status</div>
                <div id="lookupState" class="empty-state">Run a search to inspect a vehicle profile.</div>
            </div>
        </div>
    </div>
</div>

<script>document.body.dataset.liveStream = 'off';</script>
<script src="<?= htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/js/vehicle-tracking-page.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
