<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function vitacitySessionTimeoutSeconds(): int
{
    return max(900, (int) vitacityConfig('USER_SESSION_TIMEOUT', '43200'));
}

function vitacitySessionCookiePath(): string
{
    $basePath = vitacityAppBasePath();
    return $basePath === '/' ? '/' : $basePath;
}

function vitacitySessionDirectory(): string
{
    $configured = trim((string) vitacityConfig('SESSION_SAVE_PATH', ''));
    if ($configured !== '') {
        $directory = rtrim($configured, '\\/');
    } else {
        $directory = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tmp_sessions';
    }

    if (!is_dir($directory) && !@mkdir($directory, 0770, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to initialize session directory.');
    }

    return $directory;
}

function vitacitySessionFingerprint(): string
{
    return hash('sha256', substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown'), 0, 255));
}

function vitacityStartSecureSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_name((string) vitacityConfig('SESSION_NAME', 'VITACITYSESSID'));
    session_save_path(vitacitySessionDirectory());

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => vitacitySessionCookiePath(),
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();
}

function vitacityReleaseSessionLock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function vitacityUserPayload(array $user): array
{
    return [
        'id' => $user['id'],
        'full_name' => $user['full_name'],
        'email' => $user['email'],
        'phone' => $user['phone'],
        'role' => $user['role'] ?? 'user',
        'tier' => $user['tier'] ?? 'Bronze',
        'reward_points' => (int) ($user['reward_points'] ?? 0),
        'status' => $user['status'] ?? 'active',
        'emergency_contact_name' => $user['emergency_contact_name'] ?? '',
        'emergency_contact_phone' => $user['emergency_contact_phone'] ?? '',
        'vehicle_id' => $user['vehicle_id'] ?? null,
    ];
}

function vitacityLoadUserById(string $userId): ?array
{
    global $db;

    return adminFetchOne($db, '
        SELECT
            u.id,
            u.email,
            u.full_name,
            u.phone,
            u.role,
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
        WHERE u.id = :user_id
        LIMIT 1
    ', [
        'user_id' => $userId,
    ]);
}

function vitacityIssueUserSession(array $user): array
{
    vitacityStartSecureSession();
    session_regenerate_id(true);

    $_SESSION['vitacity_user'] = [
        'id' => $user['id'],
        'role' => $user['role'] ?? 'user',
        'last_activity' => time(),
        'fingerprint' => vitacitySessionFingerprint(),
        'issued_at' => time(),
    ];

    return vitacityUserPayload(vitacityLoadUserById((string) $user['id']) ?? $user);
}

function vitacityClearUserSession(bool $destroyIfEmpty = false): void
{
    vitacityStartSecureSession();

    unset($_SESSION['vitacity_user']);

    $hasAdminSession = !empty($_SESSION['admin_logged_in']);
    if (!$destroyIfEmpty && $hasAdminSession) {
        session_regenerate_id(true);
        return;
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

function vitacityCurrentUser(): ?array
{
    vitacityStartSecureSession();

    $auth = $_SESSION['vitacity_user'] ?? null;
    if (!is_array($auth) || empty($auth['id'])) {
        return null;
    }

    $lastActivity = (int) ($auth['last_activity'] ?? 0);
    if ($lastActivity > 0 && (time() - $lastActivity) > vitacitySessionTimeoutSeconds()) {
        vitacityClearUserSession();
        return null;
    }

    if (!hash_equals((string) ($auth['fingerprint'] ?? ''), vitacitySessionFingerprint())) {
        vitacityClearUserSession();
        return null;
    }

    $user = vitacityLoadUserById((string) $auth['id']);
    if (!$user || ($user['status'] ?? 'active') !== 'active') {
        vitacityClearUserSession();
        return null;
    }

    $_SESSION['vitacity_user']['last_activity'] = time();
    return $user;
}

function vitacityRequireUser(): array
{
    $user = vitacityCurrentUser();
    if (!$user) {
        sendError('Authentication required.', 401);
    }

    vitacityReleaseSessionLock();
    return $user;
}

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    sendError('Direct access is not allowed.', 403);
}
