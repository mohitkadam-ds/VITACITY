<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../require_auth.php';
require_once __DIR__ . '/../../lib/user_qr.php';

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        exit(0);
    }

    vitacityStartSecureSession();

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        sendError('Method not allowed.', 405);
    }

    vitacityApplyApiRateLimit('auth_register', 10, 60);

    $input = getJSONInput();
    if (!$input) {
        $input = $_POST;
    }

    $fullName = trim((string) ($input['full_name'] ?? ''));
    $email = trim((string) ($input['email'] ?? ''));
    $phone = trim((string) ($input['phone'] ?? ''));
    $password = (string) ($input['password'] ?? '');
    $emergencyName = trim((string) ($input['emergency_contact_name'] ?? ''));
    $emergencyPhone = trim((string) ($input['emergency_contact_phone'] ?? ''));
    $membershipTier = trim((string) ($input['membership_tier'] ?? 'Bronze'));

    if ($fullName === '' || $email === '' || $phone === '' || $password === '') {
        sendError('Missing required fields.', 400);
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        sendError('Invalid email format.', 400);
    }

    if (!preg_match('/^[6-9]\d{9}$/', $phone)) {
        sendError('Invalid phone number.', 400);
    }

    if (strlen($password) < 8) {
        sendError('Password must be at least 8 characters.', 400);
    }

    $db->beginTransaction();

    $existing = adminFetchOne($db, 'SELECT id FROM users WHERE email = :email OR phone = :phone LIMIT 1', [
        'email' => $email,
        'phone' => $phone,
    ]);
    if ($existing) {
        $db->rollBack();
        sendError('User already exists.', 409);
    }

    $userId = adminGenerateUuid($db);
    $vehicleId = adminGenerateUuid($db);
    $hashedPassword = password_hash($password, PASSWORD_BCRYPT, ['cost' => vitacityPasswordHashCost()]);

    adminExec($db, "
        INSERT INTO users (
            id, email, full_name, phone, password_hash, emergency_contact_name, emergency_contact_phone, tier, role, reward_points, status
        ) VALUES (
            :id, :email, :name, :phone, :password, :emergency_name, :emergency_phone, :tier, 'user', 0, 'active'
        )
    ", [
        'id' => $userId,
        'email' => $email,
        'name' => $fullName,
        'phone' => $phone,
        'password' => $hashedPassword,
        'emergency_name' => $emergencyName ?: null,
        'emergency_phone' => $emergencyPhone ?: null,
        'tier' => $membershipTier ?: 'Bronze',
    ]);

    $defaultPlate = 'TMP' . substr(preg_replace('/\D/', '', $phone), -4) . strtoupper(substr(md5($userId), 0, 2));
    adminExec($db, "
        INSERT INTO vehicles (
            id, user_id, license_plate, vehicle_type, model, color, qr_code, total_trips, status
        ) VALUES (
            :id, :user_id, :license_plate, 'Four-Wheeler', 'Demo Vehicle', 'Silver', :qr_code, 0, 'active'
        )
    ", [
        'id' => $vehicleId,
        'user_id' => $userId,
        'license_plate' => $defaultPlate,
        'qr_code' => 'VH-' . strtoupper(substr(md5($vehicleId), 0, 10)),
    ]);

    $userQr = vitacityEnsureUserQr($userId);
    $db->commit();

    $sessionUser = vitacityIssueUserSession([
        'id' => $userId,
        'role' => 'user',
    ] + (vitacityLoadUserById($userId) ?? []));

    vitacityReleaseSessionLock();
    sendSuccess('Registration successful.', [
        'user' => $sessionUser,
        'qr' => [
            'token' => $userQr['qr_token'] ?? null,
            'image_url' => !empty($userQr['qr_token'])
                ? ('https://api.qrserver.com/v1/create-qr-code/?' . http_build_query([
                    'size' => '320x320',
                    'data' => $userQr['qr_token'],
                    'format' => 'png',
                ]))
                : null,
        ],
    ], 201);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('Registration error: ' . $e->getMessage());
    sendError('Registration failed. Please try again.', 500);
}

