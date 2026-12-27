<?php
require_once __DIR__ . '/includes/auth.php';
$activePage = 'users';

$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireCsrf();
    $action = trim((string) ($_POST['action'] ?? ''));

    if ($action === 'update_user') {
        $userId = trim((string) ($_POST['user_id'] ?? ''));
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $tier = trim((string) ($_POST['tier'] ?? 'Bronze'));
        $status = trim((string) ($_POST['status'] ?? 'active'));
        $role = adminNormalizeRole(trim((string) ($_POST['role'] ?? 'user')));

        if ($userId === '' || $fullName === '' || $phone === '') {
            $error = 'User ID, name, and phone are required.';
        } else {
            adminExec($db, 'UPDATE users SET full_name = :name, phone = :phone, tier = :tier, status = :status, role = :role WHERE id = :id', [
                'name' => $fullName,
                'phone' => $phone,
                'tier' => $tier,
                'status' => $status,
                'role' => $role,
                'id' => $userId,
            ]);
            adminLog($db, 'user_updated', 'User updated by admin', ['user_id' => $userId, 'role' => $role, 'status' => $status]);
            $message = 'User updated successfully.';
        }
    }

    if ($action === 'deactivate_user') {
        $userId = trim((string) ($_POST['user_id'] ?? ''));
        if ($userId !== '') {
            adminExec($db, "UPDATE users SET status = 'inactive', updated_at = NOW() WHERE id = :id", ['id' => $userId]);
            adminLog($db, 'user_deactivated', 'User deactivated by admin', ['user_id' => $userId]);
            $message = 'User deactivated.';
        }
    }
}

$editUser = null;
if (!empty($_GET['edit'] ?? null)) {
    $editUser = adminFetchOne($db, 'SELECT * FROM users WHERE id = :id LIMIT 1', ['id' => $_GET['edit'] ?? null]);
}

$users = adminFetchAll($db, "
    SELECT u.*, mp.name AS plan_name, um.ends_at AS plan_end
    FROM users u
    LEFT JOIN user_membership um ON um.user_id = u.id AND um.status = 'active'
    LEFT JOIN membership_plans mp ON mp.id = um.plan_id
    ORDER BY u.created_at DESC
");

include __DIR__ . '/includes/header.php';
?>

<div class="page-title">
    <div>
        <div class="eyebrow">Identity & Access</div>
        <h1>User Management</h1>
        <p>Manage citizens and operational roles from a single secure control surface.</p>
    </div>
    <div class="page-actions">
        <a class="ghost export-button" href="/VITACITY/api/admin/export.php?type=users&from=<?php echo urlencode(date('Y-m-01')); ?>&to=<?php echo urlencode(date('Y-m-d')); ?>"><i class="fa-solid fa-file-export"></i> Export CSV</a>
    </div>
</div>

<?php if ($message !== ''): ?><div class="surface-success"><?php echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="surface-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>

<div class="card">
    <h3><?php echo $editUser ? 'Edit User' : 'Select a user to edit'; ?></h3>
    <?php if ($editUser): ?>
        <form method="POST" class="form-grid" data-auto-csrf="true">
            <?php echo adminCsrfField(); ?>
            <input type="hidden" name="action" value="update_user">
            <input type="hidden" name="user_id" value="<?php echo htmlspecialchars($editUser['id'], ENT_QUOTES, 'UTF-8'); ?>">
            <div><label>Full name</label><input type="text" name="full_name" value="<?php echo htmlspecialchars($editUser['full_name'], ENT_QUOTES, 'UTF-8'); ?>" required></div>
            <div><label>Phone</label><input type="text" name="phone" value="<?php echo htmlspecialchars($editUser['phone'], ENT_QUOTES, 'UTF-8'); ?>" required></div>
            <div><label>Tier</label><select name="tier"><?php foreach (['Bronze', 'Silver', 'Gold', 'Platinum'] as $tier): ?><option value="<?php echo $tier; ?>" <?php echo ($editUser['tier'] ?? '') === $tier ? 'selected' : ''; ?>><?php echo $tier; ?></option><?php endforeach; ?></select></div>
            <div><label>Status</label><select name="status"><option value="active" <?php echo ($editUser['status'] ?? '') === 'active' ? 'selected' : ''; ?>>Active</option><option value="inactive" <?php echo ($editUser['status'] ?? '') === 'inactive' ? 'selected' : ''; ?>>Inactive</option></select></div>
            <div><label>Role</label><select name="role"><option value="user" <?php echo adminNormalizeRole($editUser['role'] ?? '') === 'user' ? 'selected' : ''; ?>>Citizen User</option><option value="super_admin" <?php echo adminNormalizeRole($editUser['role'] ?? '') === 'super_admin' ? 'selected' : ''; ?>>Super Admin</option><option value="traffic_officer" <?php echo adminNormalizeRole($editUser['role'] ?? '') === 'traffic_officer' ? 'selected' : ''; ?>>Traffic Officer</option><option value="support_staff" <?php echo adminNormalizeRole($editUser['role'] ?? '') === 'support_staff' ? 'selected' : ''; ?>>Support Staff</option></select></div>
            <div><button class="primary" type="submit">Save Changes</button></div>
        </form>
    <?php else: ?>
        <p class="stat-label">Use the table below to open a profile for editing.</p>
    <?php endif; ?>
</div>

<div class="table-card">
    <div class="table-header">
        <div><h3>All Users</h3><small class="stat-label">Edit memberships, roles, and account state</small></div>
        <input type="text" placeholder="Search users" data-table-search="userTable">
    </div>
    <div class="table-wrap">
        <table data-table id="userTable" data-page-size="12">
            <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th>Role</th><th>Tier</th><th>Membership</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
            <?php foreach ($users as $user): ?>
                <tr>
                    <td><?php echo htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($user['phone'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><span class="badge-pill info"><?php echo htmlspecialchars(adminRoleLabel($user['role']), ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td><?php echo htmlspecialchars($user['tier'], ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><?php echo htmlspecialchars($user['plan_name'] ?? 'None', ENT_QUOTES, 'UTF-8'); ?></td>
                    <td><span class="badge-pill <?php echo ($user['status'] ?? '') === 'active' ? 'success' : 'danger'; ?>"><?php echo htmlspecialchars($user['status'], ENT_QUOTES, 'UTF-8'); ?></span></td>
                    <td>
                        <div class="toolbar">
                            <a class="ghost" href="/VITACITY/private/users.php?edit=<?php echo urlencode($user['id']); ?>">Edit</a>
                            <form method="POST" data-auto-csrf="true">
                                <?php echo adminCsrfField(); ?>
                                <input type="hidden" name="action" value="deactivate_user">
                                <input type="hidden" name="user_id" value="<?php echo htmlspecialchars($user['id'], ENT_QUOTES, 'UTF-8'); ?>">
                                <button class="ghost" type="submit">Deactivate</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="table-pagination" data-table-pagination="userTable"></div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
