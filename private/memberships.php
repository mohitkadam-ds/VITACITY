<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'memberships';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireCsrf();
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'add_plan') {
        $name = trim((string) ($_POST['name'] ?? ''));
        $price = (float) ($_POST['price'] ?? 0);
        $duration = (int) ($_POST['duration_days'] ?? 30);
        $benefits = trim((string) ($_POST['benefits'] ?? ''));
        if ($name === '') {
            $error = 'Plan name is required.';
        } else {
            adminExec($db, 'INSERT INTO membership_plans (name, price, duration_days, benefits, status) VALUES (:name, :price, :duration, :benefits, "active")', [
                'name' => $name,
                'price' => $price,
                'duration' => $duration,
                'benefits' => $benefits,
            ]);
            adminLog($db, 'membership_plan_created', 'Membership plan created', ['name' => $name]);
            $message = 'Membership plan created.';
        }
    }

    if ($action === 'assign_plan') {
        $userId = trim((string) ($_POST['user_id'] ?? ''));
        $planId = (int) ($_POST['plan_id'] ?? 0);
        if ($userId === '' || $planId === 0) {
            $error = 'User and plan are required.';
        } else {
            $plan = adminFetchOne($db, 'SELECT * FROM membership_plans WHERE id = :id LIMIT 1', ['id' => $planId]);
            if (!$plan) {
                $error = 'Plan not found.';
            } else {
                $start = date('Y-m-d');
                $end = date('Y-m-d', strtotime('+' . (int) $plan['duration_days'] . ' days'));
                adminExec($db, "UPDATE user_membership SET status = 'expired', updated_at = NOW() WHERE user_id = :user_id", ['user_id' => $userId]);
                adminExec($db, 'INSERT INTO user_membership (user_id, plan_id, starts_at, ends_at, status) VALUES (:user_id, :plan_id, :starts_at, :ends_at, "active")', [
                    'user_id' => $userId,
                    'plan_id' => $planId,
                    'starts_at' => $start,
                    'ends_at' => $end,
                ]);
                adminExec($db, 'UPDATE users SET tier = :tier WHERE id = :id', ['tier' => $plan['name'], 'id' => $userId]);
                adminLog($db, 'membership_assigned', 'Membership plan assigned', ['user_id' => $userId, 'plan_id' => $planId]);
                $message = 'Membership assigned.';
            }
        }
    }

    if ($action === 'toggle_plan') {
        $planId = (int) ($_POST['plan_id'] ?? 0);
        $status = trim((string) ($_POST['status'] ?? 'active'));
        if ($planId > 0) {
            adminExec($db, 'UPDATE membership_plans SET status = :status WHERE id = :id', ['status' => $status, 'id' => $planId]);
            adminLog($db, 'membership_plan_toggled', 'Membership plan status changed', ['plan_id' => $planId, 'status' => $status]);
            $message = 'Plan status updated.';
        }
    }
}

$plans = adminFetchAll($db, 'SELECT * FROM membership_plans ORDER BY price ASC');
$users = adminFetchAll($db, 'SELECT id, full_name, email, tier FROM users ORDER BY full_name');
$memberships = adminFetchAll($db, "
    SELECT um.id, u.full_name, u.email, mp.name AS plan_name, um.starts_at, um.ends_at, um.status
    FROM user_membership um
    LEFT JOIN users u ON um.user_id = u.id
    LEFT JOIN membership_plans mp ON mp.id = um.plan_id
    ORDER BY um.created_at DESC
");

include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Subscriptions</div>
        <h1>Memberships</h1>
        <p>Create tier plans, assign them to citizens, and manage plan availability from the command portal.</p>
    </div>
</div>

<?php if ($message !== ''): ?><div class="surface-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="surface-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<div class="grid grid-3">
    <div class="card">
        <h3>Create Plan</h3>
        <form method="POST" class="form-grid" data-auto-csrf="true">
            <?php echo adminCsrfField(); ?>
            <input type="hidden" name="action" value="add_plan">
            <div><label>Name</label><input type="text" name="name" required></div>
            <div><label>Price (Rs)</label><input type="number" step="0.01" name="price" value="0"></div>
            <div><label>Duration (days)</label><input type="number" name="duration_days" value="30"></div>
            <div style="grid-column: 1 / -1;"><label>Benefits</label><textarea name="benefits" rows="3"></textarea></div>
            <div><button class="primary" type="submit">Create Plan</button></div>
        </form>
    </div>
    <div class="card">
        <h3>Assign Plan</h3>
        <form method="POST" class="form-grid" data-auto-csrf="true">
            <?php echo adminCsrfField(); ?>
            <input type="hidden" name="action" value="assign_plan">
            <div><label>User</label><select name="user_id" required><option value="">Select User</option><?php foreach ($users as $user): ?><option value="<?php echo htmlspecialchars($user['id'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($user['full_name'] . ' (' . $user['email'] . ')', ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
            <div><label>Plan</label><select name="plan_id" required><option value="">Select Plan</option><?php foreach ($plans as $plan): ?><option value="<?php echo (int) $plan['id']; ?>"><?php echo htmlspecialchars($plan['name'] . ' - Rs ' . $plan['price'], ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
            <div><button class="primary" type="submit">Assign</button></div>
        </form>
    </div>
    <div class="hero-card">
        <div class="eyebrow">Plan Snapshot</div>
        <div class="detail-list">
            <div class="detail-row"><span>Active plans</span><strong><?php echo count(array_filter($plans, static fn($plan) => ($plan['status'] ?? '') === 'active')); ?></strong></div>
            <div class="detail-row"><span>Assigned memberships</span><strong><?php echo count(array_filter($memberships, static fn($membership) => ($membership['status'] ?? '') === 'active')); ?></strong></div>
        </div>
    </div>
</div>

<div class="table-card">
    <div class="table-header"><div><h3>Plans</h3><small class="stat-label">Toggle plan availability</small></div></div>
    <div class="table-wrap">
        <table data-table id="planTable" data-page-size="8">
            <thead><tr><th>Name</th><th>Price</th><th>Duration</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
            <?php foreach ($plans as $plan): ?>
                <tr>
                    <td><?php echo htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo 'Rs ' . number_format((float) $plan['price'], 2); ?></td>
                    <td><?php echo (int) $plan['duration_days']; ?> days</td>
                    <td><span class="badge-pill info"><?php echo htmlspecialchars($plan['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td>
                        <form method="POST" data-auto-csrf="true">
                            <?php echo adminCsrfField(); ?>
                            <input type="hidden" name="action" value="toggle_plan">
                            <input type="hidden" name="plan_id" value="<?php echo (int) $plan['id']; ?>">
                            <input type="hidden" name="status" value="<?php echo ($plan['status'] ?? '') === 'active' ? 'inactive' : 'active'; ?>">
                            <button class="ghost" type="submit"><?php echo ($plan['status'] ?? '') === 'active' ? 'Deactivate' : 'Activate'; ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="planTable"></div>
</div>

<div class="table-card">
    <div class="table-header">
        <div><h3>User Memberships</h3><small class="stat-label">Track current subscriptions</small></div>
        <input type="text" placeholder="Search memberships" data-table-search="membershipTable">
    </div>
    <div class="table-wrap">
        <table data-table id="membershipTable" data-page-size="10">
            <thead><tr><th>User</th><th>Email</th><th>Plan</th><th>Start</th><th>End</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($memberships as $membership): ?>
                <tr>
                    <td><?php echo htmlspecialchars($membership['full_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($membership['email'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($membership['plan_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($membership['starts_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($membership['ends_at'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><span class="badge-pill info"><?php echo htmlspecialchars($membership['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="membershipTable"></div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
