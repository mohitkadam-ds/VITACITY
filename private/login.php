<?php
require_once __DIR__ . '/includes/auth.php';

if (!empty($_SESSION['admin_logged_in']) && adminCurrentRole() !== 'user') {
    header('Location: /VITACITY/private/dashboard.php');
    exit;
}

$error = trim((string) ($_GET['reason'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    adminRequireCsrf();

    $loginId = trim((string) ($_POST['login_id'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $ipAddress = adminCurrentIp();

    if ($loginId === '' || $password === '') {
        $error = 'Email/phone and password are required.';
    } elseif (adminIsLoginBlocked($db, 'admin_portal', $loginId, $ipAddress)) {
        $error = 'Too many failed login attempts. Try again in 15 minutes.';
    } else {
        $user = adminFetchOne($db, "
            SELECT id, full_name, email, phone, password_hash, role, status
            FROM users
            WHERE email = :login_email OR phone = :login_phone
            LIMIT 1
        ", [
            'login_email' => $loginId,
            'login_phone' => $loginId,
        ]);

        $role = adminNormalizeRole($user['role'] ?? null);
        if (!$user || empty($user['password_hash']) || !password_verify($password, $user['password_hash'])) {
            adminRecordLoginAttempt($db, 'admin_portal', $loginId, $ipAddress, false);
            $error = 'Invalid credentials.';
        } elseif (($user['status'] ?? 'active') !== 'active') {
            adminRecordLoginAttempt($db, 'admin_portal', $loginId, $ipAddress, false);
            $error = 'Account is not active.';
        } elseif (!in_array($role, adminAllRoles(), true)) {
            adminRecordLoginAttempt($db, 'admin_portal', $loginId, $ipAddress, false);
            $error = 'This account is not authorized for admin access.';
        } else {
            adminClearLoginAttempts($db, 'admin_portal', $loginId, $ipAddress);
            adminRecordLoginAttempt($db, 'admin_portal', $loginId, $ipAddress, true);
            $user['role'] = $role;
            adminIssueSession($user);
            adminLog($db, 'admin_login', 'Administrator signed in', ['role' => $role]);
            header('Location: /VITACITY/private/dashboard.php');
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>VITACITY Admin Login</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link rel="stylesheet" href="<?= htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/css/admin.css'), ENT_QUOTES, 'UTF-8'); ?>">
</head>
<body>
<div class="login-shell">
    <div class="login-panel login-panel-brand">
        <div class="brand-chip">Government Smart Mobility Grid</div>
        <h1>VITACITY Control System</h1>
        <p>Secure command access for parking operations, incident response, device monitoring, and citizen support workflows.</p>
        <div class="login-highlights">
            <div class="highlight-card"><strong>Traffic Command</strong><span>Real-time zone occupancy, device health, and violation intelligence.</span></div>
            <div class="highlight-card"><strong>Citizen Services</strong><span>Complaint resolution, payment oversight, and searchable vehicle history.</span></div>
            <div class="highlight-card"><strong>Secure Sessions</strong><span>Session rotation, inactivity timeout, CSRF protection, rate limiting, and fingerprint validation.</span></div>
        </div>
    </div>
    <form class="login-panel login-card" method="POST">
        <?php echo adminCsrfField(); ?>
        <div class="login-brand">
            <div class="brand-icon"><i class="fa-solid fa-city"></i></div>
            <div>
                <h2>Admin Sign In</h2>
                <small class="stat-label">Authorized roles: Super Admin, Traffic Officer, Support Staff</small>
            </div>
        </div>
        <p class="stat-label">Use your government operations credentials to access the control room.</p>
        <?php if ($error !== ''): ?><div class="card surface-danger"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
        <div class="form-grid single-column">
            <div><label>Email or Phone</label><input type="text" name="login_id" placeholder="admin@vitacity.local" required></div>
            <div><label>Password</label><input type="password" name="password" placeholder="••••••••" required></div>
        </div>
        <div class="login-actions">
            <button class="primary" type="submit"><i class="fa-solid fa-lock"></i> Secure Login</button>
            <a class="ghost" href="/VITACITY/public/index.html">Back to Public</a>
        </div>
        <div class="login-meta">Sessions expire after 30 minutes of inactivity and are bound to your browser signature and network address.</div>
    </form>
</div>
</body>
</html>
