<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'dashboard';
$pageStyles = <<<'HTML'
<style>
#dashboardRoot .skeleton-block,
#dashboardRoot .skeleton-row td,
#dashboardRoot .chart-loading {
    position: relative;
    overflow: hidden;
}

#dashboardRoot .skeleton-block {
    border-radius: 12px;
    min-height: 20px;
    color: transparent;
    background: rgba(255, 255, 255, 0.08);
}

#dashboardRoot .metric-value.skeleton-block {
    min-height: 42px;
    width: 72%;
}

#dashboardRoot .metric-trend.skeleton-block {
    min-height: 34px;
    width: 88%;
}

#dashboardRoot .skeleton-block::after,
#dashboardRoot .skeleton-row td::after,
#dashboardRoot .chart-loading::after {
    content: '';
    position: absolute;
    inset: 0;
    transform: translateX(-100%);
    background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.18), transparent);
    animation: dashboardShimmer 1.3s linear infinite;
}

#dashboardRoot .skeleton-row td {
    height: 22px;
    color: transparent;
    background: rgba(255, 255, 255, 0.04);
}

#dashboardRoot .chart-shell {
    position: relative;
    min-height: 280px;
}

#dashboardRoot .chart-shell canvas {
    opacity: 0;
    transition: opacity 180ms ease;
}

#dashboardRoot .chart-shell.is-ready canvas {
    opacity: 1;
}

#dashboardRoot .chart-loading {
    position: absolute;
    inset: 22px;
    border-radius: 18px;
    background: rgba(255, 255, 255, 0.04);
    display: grid;
    place-items: center;
    color: var(--text-secondary);
    border: 1px solid rgba(157, 176, 195, 0.08);
}

#dashboardRoot .chart-shell.is-ready .chart-loading {
    display: none;
}

@keyframes dashboardShimmer {
    100% {
        transform: translateX(100%);
    }
}
</style>
HTML;
include __DIR__ . '/includes/header.php';
?>

<div id="dashboardRoot">
<div class="page-title">
    <div>
        <div class="eyebrow">Unified Operations View</div>
        <h1>Smart City Command Center</h1>
        <p>Real-time intelligence for occupancy, enforcement, payments, device health, and citizen support across the VITACITY network.</p>
    </div>
    <div class="page-actions">
        <div class="live-chip" id="liveModeChip"><span class="status-dot"></span><span>Loading command feed</span></div>
        <a class="ghost" href="/VITACITY/private/executive-analytics.php"><i class="fa-solid fa-chart-line"></i> Executive Analytics</a>
        <a class="ghost" href="/VITACITY/private/map.php"><i class="fa-solid fa-map-location-dot"></i> Open Live Map</a>
    </div>
</div>

<div class="grid grid-4" id="metricGrid">
    <div class="metric-card"><div class="kpi-icon"><i class="fa-solid fa-users"></i></div><div class="metric-label">Registered Citizens</div><div class="metric-value skeleton-block" data-metric="users">0</div><div class="metric-trend skeleton-block" data-trend="users">Citizen registry</div></div>
    <div class="metric-card"><div class="kpi-icon"><i class="fa-solid fa-car-side"></i></div><div class="metric-label">Active Vehicles</div><div class="metric-value skeleton-block" data-metric="vehicles">0</div><div class="metric-trend skeleton-block" data-trend="vehicles">Mobility inventory</div></div>
    <div class="metric-card"><div class="kpi-icon"><i class="fa-solid fa-square-parking"></i></div><div class="metric-label">Active Parking Sessions</div><div class="metric-value skeleton-block" data-metric="active_parking">0</div><div class="metric-trend skeleton-block" data-trend="active_parking">Reserved and occupied sessions</div></div>
    <div class="metric-card"><div class="kpi-icon"><i class="fa-solid fa-indian-rupee-sign"></i></div><div class="metric-label">Revenue Today</div><div class="metric-value skeleton-block" data-metric="revenue_today">Rs 0</div><div class="metric-trend skeleton-block" data-trend="revenue_today">Daily collections</div></div>
    <div class="metric-card"><div class="kpi-icon"><i class="fa-solid fa-triangle-exclamation"></i></div><div class="metric-label">Violations and Reports</div><div class="metric-value skeleton-block" data-metric="violations">0</div><div class="metric-trend skeleton-block" data-trend="violations">Enforcement queue</div></div>
    <div class="metric-card"><div class="kpi-icon"><i class="fa-solid fa-microchip"></i></div><div class="metric-label">Offline Devices</div><div class="metric-value skeleton-block" data-metric="offline_devices">0</div><div class="metric-trend skeleton-block" data-trend="offline_devices">Telemetry monitor</div></div>
</div>

<div class="demo-shell">
    <div class="hero-card" id="demoTimelinePanel">
        <div class="eyebrow">Demo Mode</div>
        <h3 class="section-title">Commissioner Walkthrough</h3>
        <p class="stat-label">Run a staged incident simulation that writes into the real database, triggers real alerts, and updates the live dashboard without page refresh.</p>
        <div class="toolbar demo-controls">
            <button class="primary" type="button" id="playDemoButton"><i class="fa-solid fa-play"></i> Play</button>
            <button class="ghost" type="button" id="pauseDemoButton"><i class="fa-solid fa-pause"></i> Pause</button>
            <button class="ghost" type="button" id="nextDemoButton"><i class="fa-solid fa-forward-step"></i> Next</button>
            <span class="live-chip" id="demoStatusChip"><span class="status-dot"></span><span>Ready for showcase</span></span>
        </div>
        <div class="demo-timeline" id="demoTimeline"></div>
    </div>
    <div class="hero-card demo-narration" id="demoNarrationPanel">
        <div class="eyebrow">Guided Narration</div>
        <h3 class="section-title" id="demoNarrationTitle">Command story ready</h3>
        <p class="stat-label" id="demoNarrationText">Use Play for a full guided sequence, Pause to hold the storyline, or Next to advance one step at a time during the commissioner demo.</p>
        <div class="detail-list" id="demoNarrationMeta"></div>
    </div>
    <div class="hero-card" id="dashboardInsights">
        <div class="eyebrow">Operational Guidance</div>
        <h3 class="section-title">AI Action Board</h3>
        <div class="insights-grid">
            <div class="insight-card">
                <div class="metric-label">Peak Booking Windows</div>
                <div class="stat-value" id="peakWindow">--</div>
                <div class="stat-label" id="peakWindowMeta">Monitoring live flow</div>
            </div>
            <div class="insight-card">
                <div class="metric-label">Complaint Hotspot</div>
                <div class="stat-value" id="hotspotName">--</div>
                <div class="stat-label" id="hotspotMeta">No anomaly detected</div>
            </div>
            <div class="insight-card" style="grid-column: 1 / -1;">
                <div class="metric-label">Recommended Actions</div>
                <div class="detail-list" id="actionList"></div>
            </div>
        </div>
    </div>
</div>

<div class="hero-grid">
    <div class="hero-card" id="comparisonPanel">
        <div class="eyebrow">Live Comparison</div>
        <h3 class="section-title">Today vs Yesterday</h3>
        <div class="detail-list" id="comparisonList"></div>
    </div>
    <div class="hero-card" id="zoneSnapshotPanel">
        <div class="eyebrow">Map Readiness</div>
        <h3 class="section-title">Zone Snapshot</h3>
        <div class="detail-list" id="zoneSnapshot"></div>
    </div>
</div>

<div class="grid grid-3" id="dashboardCharts" data-chart-grid="true">
    <div class="chart-card chart-shell" data-chart-shell="occupancy">
        <div class="table-header"><div><h3>Zone Occupancy</h3><small class="stat-label">Live percentage by zone</small></div></div>
        <div class="chart-loading">Loading live occupancy</div>
        <canvas id="occupancyChart"></canvas>
    </div>
    <div class="chart-card chart-shell" data-chart-shell="revenue">
        <div class="table-header"><div><h3>Revenue Trend</h3><small class="stat-label">Last 7 operational days</small></div></div>
        <div class="chart-loading">Loading revenue trend</div>
        <canvas id="revenueChart"></canvas>
    </div>
    <div class="chart-card chart-shell" data-chart-shell="users">
        <div class="table-header"><div><h3>User Growth</h3><small class="stat-label">Citizen onboarding trend</small></div></div>
        <div class="chart-loading">Loading user growth</div>
        <canvas id="userChart"></canvas>
    </div>
</div>

<div class="grid grid-2">
    <div class="table-card">
        <div class="table-header"><div><h3>Latest Bookings</h3><small class="stat-label">Recent parking transactions</small></div></div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Code</th><th>User</th><th>Zone</th><th>Status</th><th>Amount</th></tr></thead>
                <tbody id="bookingTableBody"><tr class="skeleton-row"><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr><tr class="skeleton-row"><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr><tr class="skeleton-row"><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr></tbody>
            </table>
        </div>
    </div>
    <div class="table-card">
        <div class="table-header"><div><h3>Latest Complaints</h3><small class="stat-label">Citizen service queue</small></div></div>
        <div class="table-wrap">
            <table>
                <thead><tr><th>Code</th><th>Title</th><th>Zone</th><th>Status</th><th>Priority</th></tr></thead>
                <tbody id="complaintTableBody"><tr class="skeleton-row"><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr><tr class="skeleton-row"><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr><tr class="skeleton-row"><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td><td>&nbsp;</td></tr></tbody>
            </table>
        </div>
    </div>
</div>

<script src="<?= htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/js/dashboard-page.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>