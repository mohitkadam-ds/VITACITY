<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'logs';

$filterAction = trim((string) ($_GET['action'] ?? ''));
$from = trim((string) ($_GET['from'] ?? date('Y-m-07')));
$to = trim((string) ($_GET['to'] ?? date('Y-m-d')));

$actions = adminFetchAll($db, 'SELECT DISTINCT action FROM admin_logs ORDER BY action');
$where = ['DATE(created_at) BETWEEN :from AND :to'];
$params = ['from' => $from, 'to' => $to];
if ($filterAction !== '') {
    $where[] = 'action = :action';
    $params['action'] = $filterAction;
}

$logs = adminFetchAll($db, 'SELECT id, admin_id, action, details, ip_address, user_agent, route, created_at FROM admin_logs WHERE ' . implode(' AND ', $where) . ' ORDER BY created_at DESC LIMIT 250', $params);

include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Governance & Audit</div>
        <h1>Admin Action Logs</h1>
        <p>Filter the operational audit trail by action and date range, with IP and browser context for every recorded admin action.</p>
    </div>
</div>

<div class="card">
    <form method="GET" class="form-grid">
        <div><label>Action</label><select name="action"><option value="">All actions</option><?php foreach ($actions as $action): ?><option value="<?php echo htmlspecialchars($action['action'], ENT_QUOTES, 'UTF-8'); ?>" <?php echo $filterAction === $action['action'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($action['action'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
        <div><label>From</label><input type="date" name="from" value="<?php echo htmlspecialchars($from, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div><label>To</label><input type="date" name="to" value="<?php echo htmlspecialchars($to, ENT_QUOTES, 'UTF-8'); ?>"></div>
        <div style="align-self:end;"><button class="primary" type="submit">Apply Filter</button></div>
    </form>
</div>

<div class="table-card">
    <div class="table-header">
        <div><h3>Audit Logs</h3><small class="stat-label">Latest administrator actions with source context</small></div>
        <input type="text" placeholder="Search logs" data-table-search="logTable">
    </div>
    <div class="table-wrap">
        <table data-table id="logTable" data-page-size="12">
            <thead><tr><th>Action</th><th>Details</th><th>Admin</th><th>IP</th><th>Browser</th><th>Route</th><th>Timestamp</th></tr></thead>
            <tbody>
            <?php foreach ($logs as $log): ?>
                <tr>
                    <td><span class="badge-pill info"><?php echo htmlspecialchars($log['action'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td><?php echo htmlspecialchars($log['details'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($log['admin_id'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($log['ip_address'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($log['user_agent'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($log['route'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($log['created_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="logTable"></div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
