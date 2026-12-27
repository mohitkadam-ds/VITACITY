<?php
/**
 * Legacy auth dispatcher kept for compatibility.
 * Preferred endpoints:
 * POST /api/auth/register.php
 * POST /api/auth/login.php
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$defaultOrigin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
$origin = $_SERVER['HTTP_ORIGIN'] ?? $defaultOrigin;
if (parse_url($origin, PHP_URL_HOST) !== parse_url($defaultOrigin, PHP_URL_HOST)) {
    $origin = $defaultOrigin;
}

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: ' . $origin);
header('Vary: Origin');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    exit(0);
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendJSON([
        'success' => false,
        'error' => 'Method not allowed',
    ], 405);
}

$action = trim((string) ($_GET['action'] ?? ''));
$input = getJSONInput();
$clientIp = adminCurrentIp();
adminApplyRateLimit($db, 'legacy-auth:' . ($action !== '' ? $action : 'unknown'), 20, 300, $clientIp);

if ($action === 'register') {
    $fullName = trim((string) ($input['full_name'] ?? ''));
    $email = trim((string) ($input['email'] ?? ''));
    $phone = trim((string) ($input['phone'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $emergencyName = trim((string) ($input['emergency_contact_name'] ?? ''));
    $emergencyPhone = trim((string) ($input['emergency_contact_phone'] ?? ''));
    $membershipTier = trim((string) ($input['membership_tier'] ?? 'Bronze'));

    if ($fullName === '' || $email === '' || $phone === '' || $password === '') {
        sendJSON(['success' => false, 'error' => 'Missing required fields'], 400);
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sendJSON(['success' => false, 'error' => 'Invalid email format'], 400);
    }
    if (!preg_match('/^[6-9]\d{9}$/', $phone)) {
        sendJSON(['success' => false, 'error' => 'Invalid phone number'], 400);
    }
    if (strlen($password) < 8) {
        sendJSON(['success' => false, 'error' => 'Password must be at least 8 characters'], 400);
    }

    try {
        $existing = adminFetchOne(
            'SELECT id FROM users WHERE email = :email OR phone = :phone LIMIT 1',
            ['email' => $email, 'phone' => $phone]
        );
        if ($existing) {
            sendJSON(['success' => false, 'error' => 'User already exists with this email or phone'], 400);
        }

        $userId = adminGenerateUuid($db);
        $vehicleId = adminGenerateUuid($db);
        $hashedPassword = password_hash($password, PASSWORD_BCRYPT, ['cost' => vitacityPasswordHashCost()]);

        $db->beginTransaction();
        adminExec('
            INSERT INTO users (
                id, email, full_name, phone, password_hash,
                emergency_contact_name, emergency_contact_phone,
                tier, role, reward_points, status
            ) VALUES (
                :id, :email, :name, :phone, :password,
                :emergency_name, :emergency_phone,
                :tier, "user", 0, "active"
            )
        ', [
            'id' => $userId,
            'email' => $email,
            'name' => $fullName,
            'phone' => $phone,
            'password' => $hashedPassword,
            'emergency_name' => $emergencyName !== '' ? $emergencyName : null,
            'emergency_phone' => $emergencyPhone !== '' ? $emergencyPhone : null,
            'tier' => $membershipTier,
        ]);

        adminExec('
            INSERT INTO vehicles (
                id, user_id, license_plate, vehicle_type, model, color, qr_code, total_trips, status
            ) VALUES (
                :id, :user_id, :license_plate, "Four-Wheeler", "Demo Vehicle", "Silver", :qr_code, 0, "active"
            )
        ', [
            'id' => $vehicleId,
            'user_id' => $userId,
            'license_plate' => 'TMP' . substr(preg_replace('/\D/', '', $phone), -4) . strtoupper(substr(md5($userId), 0, 2)),
            'qr_code' => 'VH-' . strtoupper(substr(md5($vehicleId), 0, 10)),
        ]);
        $db->commit();

        sendJSON([
            'success' => true,
            'user_id' => $userId,
            'user_name' => $fullName,
            'email' => $email,
            'phone' => $phone,
            'membership_tier' => $membershipTier,
            'reward_points' => 0,
            'emergency_contact_name' => $emergencyName,
            'emergency_contact_phone' => $emergencyPhone,
            'vehicle_id' => $vehicleId,
        ]);
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('Legacy register error: ' . $e->getMessage());
        sendJSON(['success' => false, 'error' => 'Registration failed'], 500);
    }
}

if ($action === 'login') {
    $loginId = trim((string) ($input['login_id'] ?? ($input['email'] ?? ($input['phone'] ?? ''))));
    $password = (string) ($input['password'] ?? '');

    if ($loginId === '' || $password === '') {
        sendJSON(['success' => false, 'error' => 'Missing credentials'], 400);
    }

    if (adminIsLoginBlocked($db, 'legacy_auth_login', $loginId, $clientIp, 5, 900)) {
        sendJSON(['success' => false, 'error' => 'Too many login attempts. Try again later.'], 429);
    }

    try {
        $user = adminFetchOne('
            SELECT
                u.id,
                u.email,
                u.full_name,
                u.phone,
                u.password_hash,
                u.tier,
                u.reward_points,
                u.status,
                u.emergency_contact_name,
                u.emergency_contact_phone,
                (
                    SELECT v.id
                    FROM vehicles v
                    WHERE v.user_id = u.id AND v.status = "active"
                    ORDER BY v.registered_at ASC
                    LIMIT 1
                ) AS vehicle_id
            FROM users u
            WHERE u.email = :login_email OR u.phone = :login_phone
            LIMIT 1
        ', [
            'login_email' => $loginId,
            'login_phone' => $loginId,
        ]);

        if (!$user) {
            adminRecordLoginAttempt($db, 'legacy_auth_login', $loginId, $clientIp, false);
            sendJSON(['success' => false, 'error' => 'User not found'], 404);
        }
        if (($user['status'] ?? 'active') !== 'active') {
            adminRecordLoginAttempt($db, 'legacy_auth_login', $loginId, $clientIp, false);
            sendJSON(['success' => false, 'error' => 'Account is not active'], 403);
        }
        if (empty($user['password_hash']) || !password_verify($password, $user['password_hash'])) {
            adminRecordLoginAttempt($db, 'legacy_auth_login', $loginId, $clientIp, false);
            sendJSON(['success' => false, 'error' => 'Invalid password'], 401);
        }

        if (password_needs_rehash($user['password_hash'], PASSWORD_BCRYPT, ['cost' => vitacityPasswordHashCost()])) {
            adminExec('UPDATE users SET password_hash = :password_hash, updated_at = NOW() WHERE id = :id', [
                'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => vitacityPasswordHashCost()]),
                'id' => $user['id'],
            ]);
        }

        adminClearLoginAttempts($db, 'legacy_auth_login', $loginId, $clientIp);
        adminRecordLoginAttempt($db, 'legacy_auth_login', $loginId, $clientIp, true);

        sendJSON([
            'success' => true,
            'user_id' => $user['id'],
            'full_name' => $user['full_name'],
            'email' => $user['email'],
            'phone' => $user['phone'],
            'tier' => $user['tier'] ?? 'Bronze',
            'reward_points' => (int) ($user['reward_points'] ?? 0),
            'emergency_contact_name' => $user['emergency_contact_name'] ?? '',
            'emergency_contact_phone' => $user['emergency_contact_phone'] ?? '',
            'vehicle_id' => $user['vehicle_id'] ?? null,
        ]);
    } catch (Throwable $e) {
        error_log('Legacy login error: ' . $e->getMessage());
        sendJSON(['success' => false, 'error' => 'Login failed'], 500);
    }
}

sendJSON([
    'success' => false,
    'error' => 'Invalid action. Use ?action=register or ?action=login',
], 400);
