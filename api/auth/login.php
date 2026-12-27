<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../require_auth.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        exit(0);
    }

    vitacityStartSecureSession();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        sendError('Method not allowed.', 405);
    }

    vitacityApplyApiRateLimit('auth_login', 20, 60);

    $input = getJSONInput();
    if (!$input) {
        $input = $_POST;
    }

    $loginId = trim((string) ($input['login_id'] ?? ($input['email'] ?? ($input['phone'] ?? ''))));
    $password = (string) ($input['password'] ?? '');
    $ipAddress = adminCurrentIp();

    if ($loginId === '' || $password === '') {
        sendError('Email or phone and password are required.', 400);
    }

    if (adminIsLoginBlocked($db, 'public_login', $loginId, $ipAddress)) {
        sendError('Too many failed login attempts. Try again later.', 429);
    }

    $user = adminFetchOne($db, "
        SELECT
            u.id,
            u.email,
            u.full_name,
            u.phone,
            u.password_hash,
            u.role,
            u.tier,
            u.reward_points,
            u.status,
            u.emergency_contact_name,
            u.emergency_contact_phone,
            (
                SELECT v.id
                FROM vehicles v
                WHERE v.user_id = u.id AND v.status = 'active'
                ORDER BY v.registered_at ASC
                LIMIT 1
            ) AS vehicle_id
        FROM users u
        WHERE u.email = :login_email OR u.phone = :login_phone
        LIMIT 1
    ", [
        'login_email' => $loginId,
        'login_phone' => $loginId,
    ]);

    if (!$user || empty($user['password_hash']) || !password_verify($password, $user['password_hash'])) {
        adminRecordLoginAttempt($db, 'public_login', $loginId, $ipAddress, false);
        sendError('Invalid credentials.', 401);
    }

    if (($user['status'] ?? 'active') !== 'active') {
        adminRecordLoginAttempt($db, 'public_login', $loginId, $ipAddress, false);
        sendError('Account is not active.', 403);
    }

    if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => vitacityPasswordHashCost()])) {
        adminExec($db, 'UPDATE users SET password_hash = :password_hash, updated_at = NOW() WHERE id = :id', [
            'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => vitacityPasswordHashCost()]),
            'id' => $user['id'],
        ]);
    }

    adminClearLoginAttempts($db, 'public_login', $loginId, $ipAddress);
    adminRecordLoginAttempt($db, 'public_login', $loginId, $ipAddress, true);

    $sessionUser = vitacityIssueUserSession($user);

    $normalizedRole = strtolower((string) ($user['role'] ?? 'user'));
    if (in_array($normalizedRole, ['admin', 'super_admin', 'traffic_officer', 'support_staff'], true)) {
        require_once __DIR__ . '/../../private/includes/auth.php';
        if (function_exists('adminIssueSession')) {
            $user['role'] = function_exists('adminNormalizeRole') ? adminNormalizeRole($user['role'] ?? 'user') : $normalizedRole;
            adminIssueSession($user);
        }
    }

    vitacityReleaseSessionLock();
    sendSuccess('Login successful.', [
        'user' => $sessionUser,
    ]);
} catch (Throwable $e) {
    error_log('Login error: ' . $e->getMessage());
    sendError('Could not login. Please try again.', 500);
}

