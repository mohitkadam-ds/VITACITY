<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

const ADMIN_SESSION_TIMEOUT = 1800;

function adminStartSecureSession(): void
{
    if (function_exists('vitacityStartSecureSession')) {
        vitacityStartSecureSession();
        return;
    }

    if (session_status() === PHP_SESSION_NONE) {
        $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

        session_name((string) vitacityConfig('SESSION_NAME', 'VITACITYSESSID'));
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');

        $configuredPath = trim((string) vitacityConfig('SESSION_SAVE_PATH', ''));
        $sessionPath = $configuredPath !== '' ? rtrim($configuredPath, '\\/') : (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tmp_sessions');
        if (!is_dir($sessionPath) && !@mkdir($sessionPath, 0770, true) && !is_dir($sessionPath)) {
            throw new RuntimeException('Unable to initialize admin session directory.');
        }

        session_save_path($sessionPath);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure' => $secure,
        ]);

        session_start();
    }
}

function adminNormalizeRole(?string $role): string
{
    $normalized = strtolower(trim((string) $role));
    return match ($normalized) {
        'admin' => 'super_admin',
        'super_admin', 'traffic_officer', 'support_staff' => $normalized,
        default => 'user',
    };
}

function adminCurrentRole(): string
{
    return adminNormalizeRole($_SESSION['admin_role'] ?? null);
}

function adminAllRoles(): array
{
    return ['super_admin', 'traffic_officer', 'support_staff'];
}

function adminRoleLabel(string $role): string
{
    return ucwords(str_replace('_', ' ', adminNormalizeRole($role)));
}

function adminDefaultAllowedRoles(string $scriptName): array
{
    $map = [
        'dashboard.php' => adminAllRoles(),
        'alerts.php' => adminAllRoles(),
        'live-status.php' => ['super_admin', 'traffic_officer'],
        'map.php' => ['super_admin', 'traffic_officer'],
        'vehicle-tracking.php' => ['super_admin', 'traffic_officer'],
        'devices.php' => ['super_admin', 'traffic_officer'],
        'parking.php' => ['super_admin', 'traffic_officer'],
        'executive-analytics.php' => ['super_admin', 'traffic_officer'],
        'users.php' => ['super_admin'],
        'payments.php' => ['super_admin'],
        'memberships.php' => ['super_admin'],
        'logs.php' => ['super_admin'],
        'complaints.php' => ['super_admin', 'support_staff'],
        'logout.php' => adminAllRoles(),
    ];

    return $map[$scriptName] ?? adminAllRoles();
}

function adminDestroySession(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

function adminReleaseSessionLock(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function adminRespondDenied(bool $api, int $status, string $message): void
{
    if ($api) {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode(['status' => 'error', 'message' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($status === 401) {
        header('Location: /VITACITY/private/login.php?reason=' . urlencode($message));
        exit;
    }

    http_response_code($status);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><title>Access denied</title><link rel="stylesheet" href="' . htmlspecialchars(adminAssetUrl('/VITACITY/private/assets/css/admin.css'), ENT_QUOTES, 'UTF-8') . '"></head><body><div class="login-shell"><div class="login-panel login-card"><h1>Access denied</h1><p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p><a class="ghost" href="/VITACITY/private/dashboard.php">Return to dashboard</a></div></div></body></html>';
    exit;
}

function adminIsSessionValid(): bool
{
    if (empty($_SESSION['admin_logged_in']) || empty($_SESSION['admin_id'])) {
        return false;
    }

    $lastActivity = (int) ($_SESSION['last_activity'] ?? 0);
    if ($lastActivity > 0 && (time() - $lastActivity) > ADMIN_SESSION_TIMEOUT) {
        return false;
    }

    $storedAgent = (string) ($_SESSION['admin_user_agent'] ?? '');
    $storedIp = (string) ($_SESSION['admin_ip_address'] ?? '');
    if ($storedAgent === '' || $storedIp === '') {
        return false;
    }

    return hash_equals($storedAgent, adminCurrentUserAgent()) && hash_equals($storedIp, adminCurrentIp());
}

function adminRefreshSessionActivity(): void
{
    $_SESSION['last_activity'] = time();
    $lastRegeneratedAt = (int) ($_SESSION['session_regenerated_at'] ?? 0);
    if ($lastRegeneratedAt === 0 || (time() - $lastRegeneratedAt) >= 300) {
        session_regenerate_id(true);
        $_SESSION['session_regenerated_at'] = time();
    }
}

function adminIssueSession(array $user): void
{
    adminStartSecureSession();
    session_regenerate_id(true);
    $_SESSION['admin_logged_in'] = true;
    $_SESSION['admin_role'] = adminNormalizeRole($user['role'] ?? 'super_admin');
    $_SESSION['admin_id'] = $user['id'];
    $_SESSION['admin_name'] = $user['full_name'] ?? 'Administrator';
    $_SESSION['admin_email'] = $user['email'] ?? '';
    $_SESSION['admin_user_agent'] = adminCurrentUserAgent();
    $_SESSION['admin_ip_address'] = adminCurrentIp();
    $_SESSION['last_activity'] = time();
    $_SESSION['session_regenerated_at'] = time();
}

function adminCsrfToken(): string
{
    adminStartSecureSession();
    if (empty($_SESSION['admin_csrf_token'])) {
        $_SESSION['admin_csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['admin_csrf_token'];
}

function adminCsrfField(): string
{
    return '<input type="hidden" name="_csrf" value="' . htmlspecialchars(adminCsrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function adminRequireCsrf(bool $api = false): void
{
    $token = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $expected = $_SESSION['admin_csrf_token'] ?? '';
    if (!$token || !$expected || !hash_equals((string) $expected, (string) $token)) {
        adminRespondDenied($api, 419, 'CSRF validation failed.');
    }
}

function adminAssetUrl(string $webPath): string
{
    $pathOnly = (string) (parse_url($webPath, PHP_URL_PATH) ?? $webPath);
    $projectRoot = dirname(__DIR__, 2);
    $relativePath = preg_replace('#^/VITACITY/#', '', str_replace('\\', '/', $pathOnly));
    $filePath = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $relativePath);
    $version = is_file($filePath) ? (string) filemtime($filePath) : (string) time();
    return $webPath . (str_contains($webPath, '?') ? '&' : '?') . 'v=' . rawurlencode($version);
}

function adminRequireAccess(?array $allowedRoles = null, bool $api = false): void
{
    adminStartSecureSession();

    if (!adminIsSessionValid()) {
        adminDestroySession();
        adminRespondDenied($api, 401, 'Session expired. Please sign in again.');
    }

    adminRefreshSessionActivity();
    $_SESSION['admin_role'] = adminNormalizeRole($_SESSION['admin_role'] ?? '');

    $allowedRoles ??= adminDefaultAllowedRoles(basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')));
    if (!in_array(adminCurrentRole(), $allowedRoles, true)) {
        adminRespondDenied($api, 403, 'Your role does not have permission for this module.');
    }

    if ($api) {
        adminReleaseSessionLock();
    }
}

adminSendSecurityHeaders(false);
adminStartSecureSession();

$scriptPath = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$scriptName = basename($scriptPath);
if (str_contains($scriptPath, '/private/') && $scriptName !== 'login.php') {
    adminRequireAccess($requiredRoles ?? null, false);
}
