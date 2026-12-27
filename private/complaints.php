<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'complaints';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireCsrf();

    $complaintId = trim((string) ($_POST['complaint_id'] ?? ''));
    $status = trim((string) ($_POST['status'] ?? ''));

    if ($complaintId === '' || $status === '') {
        $error = 'Complaint and status are required.';
    } else {
        $complaint = adminFetchOne($db, 'SELECT complaint_code, user_id, zone_id, status FROM complaints WHERE id = :id LIMIT 1', ['id' => $complaintId]);
        if (!$complaint) {
            $error = 'Complaint not found.';
        } else {
            adminExec($db, 'UPDATE complaints SET status = :status, updated_at = NOW() WHERE id = :id', ['status' => $status, 'id' => $complaintId]);
            adminLog($db, 'complaint_updated', 'Complaint status updated', ['complaint_id' => $complaintId, 'status' => $status]);
            if ($status === 'resolved' && $complaint['status'] !== 'resolved') {
                adminCreateNotification(
                    $db,
                    'complaint_resolved',
                    'Complaint resolved',
                    sprintf('Complaint %s has been marked as resolved.', $complaint['complaint_code']),
                    'user',
                    $complaint['user_id'],
                    'system',
                    ['complaint_id' => $complaintId, 'zone_id' => $complaint['zone_id']]
                );
            }
            $message = 'Complaint updated successfully.';
        }
    }
}

$complaints = adminFetchAll($db, "
    SELECT c.id, c.complaint_code, c.title, c.type, c.priority, c.status, c.created_at, c.description,
           u.full_name, z.name AS zone_name
    FROM complaints c
    LEFT JOIN users u ON c.user_id = u.id
    LEFT JOIN zones z ON c.zone_id = z.id
    ORDER BY c.created_at DESC
");

include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Citizen Service Desk</div>
        <h1>Complaints & Reports</h1>
        <p>Track reported issues, update response status, and close the loop with event-backed notifications.</p>
    </div>
    <div class="page-actions">
        <a class="ghost export-button" href="/VITACITY/api/admin/export.php?type=complaints&from=<?php echo urlencode(date('Y-m-01')); ?>&to=<?php echo urlencode(date('Y-m-d')); ?>">
            <i class="fa-solid fa-file-export"></i> Export CSV
        </a>
    </div>
</div>

<?php if ($message !== ''): ?><div class="surface-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="surface-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<div class="table-card">
    <div class="table-header">
        <div>
            <h3>Complaint Queue</h3>
            <small class="stat-label">Role-scoped operations queue for support and administration teams</small>
        </div>
        <input type="text" placeholder="Search complaints" data-table-search="complaintTable">
    </div>
    <div class="table-wrap">
        <table data-table id="complaintTable" data-page-size="12">
            <thead>
                <tr>
                    <th>Code</th>
                    <th>Title</th>
                    <th>Zone</th>
                    <th>Priority</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($complaints as $complaint): ?>
                    <tr>
                        <td><?php echo htmlspecialchars($complaint['complaint_code'], ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><?php echo htmlspecialchars($complaint['title'], ENT_QUOTES, 'UTF-8'); ?><br><small class="stat-label"><?php echo htmlspecialchars($complaint['description'], ENT_QUOTES, 'UTF-8'); ?></small></td>
                        <td><?php echo htmlspecialchars($complaint['zone_name'] ?? '-', ENT_QUOTES, 'UTF-8'); ?></td>
                        <td><span class="badge-pill warn"><?php echo htmlspecialchars($complaint['priority'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                        <td><span class="badge-pill info"><?php echo htmlspecialchars($complaint['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                        <td>
                            <form method="POST" class="toolbar" data-auto-csrf="true">
                                <?php echo adminCsrfField(); ?>
                                <input type="hidden" name="complaint_id" value="<?php echo htmlspecialchars($complaint['id'], ENT_QUOTES, 'UTF-8'); ?>">
                                <select name="status">
                                    <option value="open" <?php echo $complaint['status'] === 'open' ? 'selected' : ''; ?>>Open</option>
                                    <option value="in_progress" <?php echo $complaint['status'] === 'in_progress' ? 'selected' : ''; ?>>In Progress</option>
                                    <option value="resolved" <?php echo $complaint['status'] === 'resolved' ? 'selected' : ''; ?>>Resolved</option>
                                </select>
                                <button class="primary" type="submit">Update</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="complaintTable"></div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
