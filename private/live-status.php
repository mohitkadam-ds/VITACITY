<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'live-status';
include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Field Operations</div>
        <h1>Live Parking Status</h1>
        <p>Instant occupancy view across all managed zones with live changes pushed from the city event stream.</p>
    </div>
    <div class="page-actions">
        <div class="live-chip" id="liveStatusChip"><span class="status-dot"></span><span>Loading live status</span></div>
    </div>
</div>

<div class="status-grid" id="statusGrid"></div>

<div id="statusFallback" class="empty-state" style="display:none;">No data available.</div>

<script>document.body.dataset.liveStream = 'off';</script>
<script src="<?= htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/js/live-status-page.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>

<?php include __DIR__ . '/includes/footer.php'; ?>
