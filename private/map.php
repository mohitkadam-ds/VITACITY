<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'map';
$pageStyles = '<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin=""/>';
include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Geospatial Operations</div>
        <h1>Live Smart City Map</h1>
        <p>Command-room view of zones, slot availability, devices, congestion heat, and live enforcement incidents.</p>
    </div>
    <div class="page-actions">
        <div class="live-chip" id="mapLiveChip"><span class="status-dot"></span><span>Loading map data</span></div>
    </div>
</div>

<div class="card">
    <div class="layer-controls" id="mapControls">
        <label class="layer-toggle"><input type="checkbox" id="toggleZones" checked> Zones</label>
        <label class="layer-toggle"><input type="checkbox" id="toggleSlots" checked> Slots</label>
        <label class="layer-toggle"><input type="checkbox" id="toggleAvailable" checked> Available slots</label>
        <label class="layer-toggle"><input type="checkbox" id="toggleDevices" checked> Devices</label>
        <label class="layer-toggle"><input type="checkbox" id="toggleViolations" checked> Violations</label>
        <label class="layer-toggle"><input type="checkbox" id="toggleHeatmap" checked> Congestion heatmap</label>
    </div>
</div>

<div class="map-layout">
    <div class="map-shell">
        <div id="cityMap" class="map-container"></div>
    </div>
    <div class="hero-card detail-panel">
        <div>
            <div class="eyebrow">Live Details</div>
            <h3 class="section-title" id="detailTitle">Citywide Snapshot</h3>
            <div class="stat-label" id="detailSubtitle">Click a zone, slot, device, or violation marker for operational details.</div>
        </div>
        <div class="detail-list" id="mapSummary"></div>
        <div class="detail-list" id="mapDetailRows"></div>
    </div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<script src="https://unpkg.com/leaflet.heat/dist/leaflet-heat.js"></script>
<script>document.body.dataset.liveStream = 'off';</script>
<script src="<?= htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/js/map-page.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
