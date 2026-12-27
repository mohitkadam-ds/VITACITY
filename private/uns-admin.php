<?php
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/../uns/engine/analytics_engine.php';
$activePage = 'uns-admin';

$engine = new UNSAnalyticsEngine($db);
$engine->ensureAgenticTables();

$activeUsers = 0;
$decisions = [];
$clusters = [];
$recentLogs = [];
$zoneSummaries = [];
$feedbackRows = [];
$highCount = 0;
$mediumCount = 0;
$lowCount = 0;

if (adminTableExists($db, 'user_gps_logs')) {
    $row = adminFetchOne($db, "SELECT COUNT(DISTINCT user_id) AS active_users FROM user_gps_logs WHERE consent_flag = 1 AND timestamp >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)");
    $activeUsers = (int) ($row['active_users'] ?? 0);

    $recentLogs = adminFetchAll($db, "
        SELECT user_id, latitude, longitude, speed, zone_id, timestamp
        FROM user_gps_logs
        WHERE consent_flag = 1
        ORDER BY timestamp DESC
        LIMIT 150
    ");
}

if (adminTableExists($db, 'uns_decisions')) {
    $decisions = adminFetchAll($db, "
        SELECT id, zone_id, decision_timestamp, predicted_for, congestion_level, confidence_score,
               predicted_occupancy_percent, gps_density, booking_rate_per_hour, action_status
        FROM uns_decisions
        ORDER BY decision_timestamp DESC
        LIMIT 150
    ");

    foreach ($decisions as $prediction) {
        $level = strtolower((string) ($prediction['congestion_level'] ?? 'low'));
        if (in_array($level, ['high', 'critical'], true)) {
            $highCount++;
        } elseif ($level === 'medium') {
            $mediumCount++;
        } else {
            $lowCount++;
        }
    }
}

if (adminTableExists($db, 'uns_clusters')) {
    $clusters = adminFetchAll($db, "
        SELECT cluster_id, latitude, longitude, density, created_at
        FROM uns_clusters
        ORDER BY created_at DESC, density DESC
        LIMIT 120
    ");
}

if (adminTableExists($db, 'uns_feedback_loop')) {
    $feedbackRows = adminFetchAll($db, "
        SELECT decision_id, zone_id, evaluation_timestamp, predicted_congestion_level,
               actual_congestion_level, error_margin, reinforcement_score
        FROM uns_feedback_loop
        ORDER BY evaluation_timestamp DESC
        LIMIT 120
    ");
}

$snapshots = $engine->getZoneSnapshots();
$latestByZone = [];
foreach ($decisions as $decision) {
    $zoneId = (string) ($decision['zone_id'] ?? '');
    if ($zoneId !== '' && !isset($latestByZone[$zoneId])) {
        $latestByZone[$zoneId] = $decision;
    }
}

foreach ($snapshots as $zoneId => $snapshot) {
    $decision = $latestByZone[$zoneId] ?? null;
    $zoneSummaries[] = [
        'zone_id' => $zoneId,
        'zone_name' => $snapshot['zone_name'],
        'occupancy_percent' => $snapshot['occupancy_percent'],
        'gps_density' => $snapshot['gps_density'],
        'congestion_level' => strtolower((string) ($decision['congestion_level'] ?? $snapshot['stored_congestion_level'] ?? 'low')),
        'confidence_score' => isset($decision['confidence_score']) ? (float) $decision['confidence_score'] : 0,
        'decision_timestamp' => $decision['decision_timestamp'] ?? null
    ];
}

include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Urban Nervous System</div>
        <h1>UNS Agentic Admin Panel</h1>
        <p>Monitor observer-memory-decision-action-learning pipeline health in real time.</p>
    </div>
    <div class="page-actions">
        <a class="ghost" href="/VITACITY/public/uns/uns-dashboard.html" target="_blank" rel="noopener">Open Public UNS</a>
        <a class="ghost" href="/VITACITY/public/uns/uns-map.html" target="_blank" rel="noopener">Open Live Map</a>
    </div>
</div>

<div class="stats-grid">
    <div class="stat-card">
        <span class="stat-label">Active GPS Users (15m)</span>
        <span class="stat-value"><?php echo number_format($activeUsers); ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">High/Critical Decisions</span>
        <span class="stat-value"><?php echo number_format($highCount); ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Medium Decisions</span>
        <span class="stat-value"><?php echo number_format($mediumCount); ?></span>
    </div>
    <div class="stat-card">
        <span class="stat-label">Low Decisions</span>
        <span class="stat-value"><?php echo number_format($lowCount); ?></span>
    </div>
</div>

<div class="table-card">
    <div class="table-header">
        <div>
            <h3>Zone Intelligence</h3>
            <small class="stat-label">Live occupancy, density, and decision confidence by zone</small>
        </div>
        <input type="text" placeholder="Search zone" data-table-search="unsZoneTable">
    </div>
    <div class="table-wrap">
        <table data-table id="unsZoneTable" data-page-size="10">
            <thead>
            <tr>
                <th>Zone</th>
                <th>Occupancy %</th>
                <th>GPS Density</th>
                <th>Congestion</th>
                <th>Confidence</th>
                <th>Updated</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$zoneSummaries): ?>
                <tr><td colspan="6">No zone intelligence records available.</td></tr>
            <?php endif; ?>
            <?php foreach ($zoneSummaries as $zoneRow): ?>
                <?php $level = strtolower((string) ($zoneRow['congestion_level'] ?? 'low')); ?>
                <tr>
                    <td><?php echo htmlspecialchars((string) ($zoneRow['zone_name'] ?? $zoneRow['zone_id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars(number_format((float) ($zoneRow['occupancy_percent'] ?? 0), 2), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($zoneRow['gps_density'] ?? 0), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td>
                        <span class="badge-pill <?php echo in_array($level, ['high', 'critical'], true) ? 'danger' : ($level === 'medium' ? 'warning' : 'success'); ?>">
                            <?php echo htmlspecialchars(strtoupper($level), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    </td>
                    <td><?php echo htmlspecialchars(number_format((float) ($zoneRow['confidence_score'] ?? 0), 4), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($zoneRow['decision_timestamp'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="unsZoneTable"></div>
</div>

<div class="table-card">
    <div class="table-header">
        <div>
            <h3>Decision Logs</h3>
            <small class="stat-label">Latest outputs of decision agent</small>
        </div>
        <input type="text" placeholder="Search zone" data-table-search="unsDecisionTable">
    </div>
    <div class="table-wrap">
        <table data-table id="unsDecisionTable" data-page-size="10">
            <thead>
            <tr>
                <th>Decision ID</th>
                <th>Zone</th>
                <th>Congestion</th>
                <th>Confidence</th>
                <th>Pred. Occupancy</th>
                <th>Action Status</th>
                <th>Predicted For</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$decisions): ?>
                <tr><td colspan="7">No decisions available yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($decisions as $row): ?>
                <?php $level = strtolower((string) ($row['congestion_level'] ?? 'low')); ?>
                <tr>
                    <td><?php echo htmlspecialchars((string) ($row['id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($row['zone_id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td>
                        <span class="badge-pill <?php echo in_array($level, ['high', 'critical'], true) ? 'danger' : ($level === 'medium' ? 'warning' : 'success'); ?>">
                            <?php echo htmlspecialchars(strtoupper($level), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    </td>
                    <td><?php echo htmlspecialchars(number_format((float) ($row['confidence_score'] ?? 0), 4), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars(number_format((float) ($row['predicted_occupancy_percent'] ?? 0), 2), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($row['action_status'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($row['predicted_for'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="unsDecisionTable"></div>
</div>

<div class="table-card">
    <div class="table-header">
        <div>
            <h3>Learning Feedback Loop</h3>
            <small class="stat-label">Prediction vs actual outcome evaluation</small>
        </div>
        <input type="text" placeholder="Search zone" data-table-search="unsFeedbackTable">
    </div>
    <div class="table-wrap">
        <table data-table id="unsFeedbackTable" data-page-size="10">
            <thead>
            <tr>
                <th>Decision ID</th>
                <th>Zone</th>
                <th>Predicted</th>
                <th>Actual</th>
                <th>Error Margin</th>
                <th>Reinforcement</th>
                <th>Evaluated At</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$feedbackRows): ?>
                <tr><td colspan="7">No learning feedback entries yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($feedbackRows as $feedback): ?>
                <tr>
                    <td><?php echo htmlspecialchars((string) ($feedback['decision_id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($feedback['zone_id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars(strtoupper((string) ($feedback['predicted_congestion_level'] ?? '-')), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars(strtoupper((string) ($feedback['actual_congestion_level'] ?? '-')), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars(number_format((float) ($feedback['error_margin'] ?? 0), 2), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars(number_format((float) ($feedback['reinforcement_score'] ?? 0), 4), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($feedback['evaluation_timestamp'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="unsFeedbackTable"></div>
</div>

<div class="table-card">
    <div class="table-header">
        <div>
            <h3>Recent GPS Stream Logs</h3>
            <small class="stat-label">Latest GPS feed from users with consent</small>
        </div>
        <input type="text" placeholder="Search user id" data-table-search="unsLogTable">
    </div>
    <div class="table-wrap">
        <table data-table id="unsLogTable" data-page-size="10">
            <thead>
            <tr>
                <th>User ID</th>
                <th>Zone</th>
                <th>Latitude</th>
                <th>Longitude</th>
                <th>Speed</th>
                <th>Timestamp</th>
            </tr>
            </thead>
            <tbody>
            <?php if (!$recentLogs): ?>
                <tr><td colspan="6">No GPS logs available.</td></tr>
            <?php endif; ?>
            <?php foreach ($recentLogs as $log): ?>
                <tr>
                    <td><?php echo htmlspecialchars((string) ($log['user_id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($log['zone_id'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($log['latitude'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($log['longitude'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($log['speed'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars((string) ($log['timestamp'] ?? '-'), ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="unsLogTable"></div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
