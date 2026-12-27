<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}
if (function_exists('mb_http_output')) {
    mb_http_output('UTF-8');
}

function adminRequestExpectsJson(): bool
{
    if (defined('VITACITY_EXPECT_JSON') && VITACITY_EXPECT_JSON) {
        return true;
    }

    $uri = strtolower((string) ($_SERVER['REQUEST_URI'] ?? ''));
    return $uri !== '' && str_contains($uri, '/api/');
}

function adminFatalResponse(string $message, int $statusCode = 500): void
{
    http_response_code($statusCode);

    if (adminRequestExpectsJson()) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success' => false,
            'message' => $message,
            'data' => [],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    echo $message;
    exit;
}

$dbDriver = strtolower((string) vitacityConfig('DB_DRIVER', 'mysql'));
$dbHost = (string) vitacityConfig('DB_HOST', '127.0.0.1');
$dbPort = (string) vitacityConfig('DB_PORT', '3306');
$dbName = (string) vitacityConfig('DB_NAME', 'vitacity');
$dbUser = (string) vitacityConfig('DB_USER', '');
$dbPass = (string) vitacityConfig('DB_PASS', '');

if ($dbDriver !== 'mysql') {
    adminFatalResponse('Unsupported database driver.', 500);
}

try {
    $connectTimeout = max(1, (int) vitacityConfig('DB_CONNECT_TIMEOUT', '3'));
    $db = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $dbHost, $dbPort, $dbName),
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => $connectTimeout,
        ]
    );
} catch (PDOException $e) {
    error_log('[ADMIN_DB] ' . $e->getMessage());
    adminFatalResponse('Database connection failed.', 500);
}

function adminStatementTimeoutMs(): int
{
    $configured = (int) vitacityConfig('DB_STATEMENT_TIMEOUT_MS', '1200');
    if ($configured < 250) {
        return 250;
    }
    if ($configured > 10000) {
        return 10000;
    }
    return $configured;
}

function adminConfigureConnection(PDO $db): void
{
    try {
        $db->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
        $db->exec('SET CHARACTER SET utf8mb4');
        $db->exec('SET collation_connection = utf8mb4_unicode_ci');
    } catch (Throwable $e) {
        // Charset is already set via DSN on most environments.
    }

    try {
        $db->exec('SET SESSION innodb_lock_wait_timeout = 5');
    } catch (Throwable $e) {
        error_log('[ADMIN_DB] Failed to set innodb_lock_wait_timeout: ' . $e->getMessage());
    }

    try {
        $db->exec('SET SESSION MAX_EXECUTION_TIME = ' . adminStatementTimeoutMs());
    } catch (Throwable $e) {
        // Not available on every server build.
    }
}

function adminApplyStatementHint(string $sql): string
{
    $trimmed = ltrim($sql);
    if ($trimmed === '') {
        return $sql;
    }

    if (!preg_match('/^(SELECT|WITH)\b/i', $trimmed)) {
        return $sql;
    }

    if (stripos($trimmed, 'MAX_EXECUTION_TIME(') !== false) {
        return $sql;
    }

    return sprintf('/*+ MAX_EXECUTION_TIME(%d) */ %s', adminStatementTimeoutMs(), $trimmed);
}

adminConfigureConnection($db);

function adminLogDbError(string $operation, string $sql, array $params, Throwable $e): void
{
    error_log('[ADMIN_DB_QUERY] ' . json_encode([
        'operation' => $operation,
        'message' => $e->getMessage(),
        'sql' => preg_replace('/\s+/', ' ', trim($sql)),
        'param_keys' => array_map(static fn($key) => is_int($key) ? 'position' : (string) $key, array_keys($params)),
        'path' => adminRequestPath(),
        'ip' => adminCurrentIp(),
    ], JSON_UNESCAPED_SLASHES));
}

function adminDefaultDb(): PDO
{
    global $db;
    if (!isset($db) || !$db instanceof PDO) {
        throw new RuntimeException('Shared PDO connection is not available.');
    }
    return $db;
}

function adminResolveQueryContext(mixed $dbOrSql, mixed $sqlOrParams = null, mixed $paramsMaybe = null): array
{
    if ($dbOrSql instanceof PDO) {
        return [
            $dbOrSql,
            (string) ($sqlOrParams ?? ''),
            is_array($paramsMaybe) ? $paramsMaybe : [],
        ];
    }

    return [
        adminDefaultDb(),
        (string) $dbOrSql,
        is_array($sqlOrParams) ? $sqlOrParams : [],
    ];
}

function adminFetchAll(mixed $dbOrSql, mixed $sqlOrParams = null, mixed $paramsMaybe = null): array
{
    [$pdo, $sql, $params] = adminResolveQueryContext($dbOrSql, $sqlOrParams, $paramsMaybe);
    $sql = adminApplyStatementHint($sql);
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Throwable $e) {
        adminLogDbError('fetchAll', $sql, $params, $e);
        throw $e;
    }
}

function adminFetchOne(mixed $dbOrSql, mixed $sqlOrParams = null, mixed $paramsMaybe = null): ?array
{
    [$pdo, $sql, $params] = adminResolveQueryContext($dbOrSql, $sqlOrParams, $paramsMaybe);
    $sql = adminApplyStatementHint($sql);
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Throwable $e) {
        adminLogDbError('fetchOne', $sql, $params, $e);
        throw $e;
    }
}

function adminExec(mixed $dbOrSql, mixed $sqlOrParams = null, mixed $paramsMaybe = null): PDOStatement
{
    [$pdo, $sql, $params] = adminResolveQueryContext($dbOrSql, $sqlOrParams, $paramsMaybe);
    $sql = adminApplyStatementHint($sql);
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (Throwable $e) {
        adminLogDbError('exec', $sql, $params, $e);
        throw $e;
    }
}

function adminCurrentIp(): string
{
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? null,
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
        $_SERVER['REMOTE_ADDR'] ?? null,
    ];

    foreach ($candidates as $candidate) {
        if (!$candidate) {
            continue;
        }

        $ip = trim(explode(',', (string) $candidate)[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }

    return '0.0.0.0';
}

function adminCurrentUserAgent(): string
{
    return substr(trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown')), 0, 255);
}

function adminRequestPath(): string
{
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? '');
    return substr($path, 0, 255);
}

function adminGenerateUuid(PDO $db): string
{
    $row = adminFetchOne($db, 'SELECT UUID() AS id');
    return (string) ($row['id'] ?? '');
}

function adminTableExists(PDO $db, string $table): bool
{
    $row = adminFetchOne(
        $db,
        'SELECT 1 AS present FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name LIMIT 1',
        ['table_name' => $table]
    );
    return !empty($row);
}

function adminColumnExists(PDO $db, string $table, string $column): bool
{
    $row = adminFetchOne(
        $db,
        'SELECT 1 AS present FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name LIMIT 1',
        ['table_name' => $table, 'column_name' => $column]
    );
    return !empty($row);
}

function adminIndexExists(PDO $db, string $table, string $index): bool
{
    $row = adminFetchOne(
        $db,
        'SELECT 1 AS present FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :table_name AND index_name = :index_name LIMIT 1',
        ['table_name' => $table, 'index_name' => $index]
    );
    return !empty($row);
}

function adminMysqlErrorCode(PDOException $e): int
{
    return isset($e->errorInfo[1]) ? (int) $e->errorInfo[1] : (int) $e->getCode();
}

function adminEnsureColumn(PDO $db, string $table, string $column, string $definition): void
{
    if (adminColumnExists($db, $table, $column)) {
        return;
    }

    try {
        adminExec($db, "ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    } catch (PDOException $e) {
        if (adminMysqlErrorCode($e) !== 1060) {
            throw $e;
        }
    }
}

function adminEnsureIndex(PDO $db, string $table, string $index, string $definition): void
{
    if (adminIndexExists($db, $table, $index)) {
        return;
    }

    try {
        $stmt = $db->prepare("ALTER TABLE {$table} ADD {$definition}");
        $stmt->execute();
    } catch (PDOException $e) {
        if (adminMysqlErrorCode($e) !== 1061 && !adminIndexExists($db, $table, $index)) {
            throw $e;
        }
    }
}

function adminCacheDirectory(): string
{
    static $directory = null;

    if ($directory !== null) {
        return $directory;
    }

    $directory = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'tmp_cache';
    if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
        throw new RuntimeException('Failed to create cache directory: ' . $directory);
    }

    return $directory;
}

function adminCacheFilePath(string $key): string
{
    return adminCacheDirectory() . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.cache';
}

function adminCacheGet(string $key): mixed
{
    $memory =& $GLOBALS['admin_cache_memory'];
    if (!is_array($memory)) {
        $memory = [];
    }
    $now = time();

    if (array_key_exists($key, $memory)) {
        $entry = $memory[$key];
        if (($entry['expires_at'] ?? 0) >= $now) {
            return $entry['value'] ?? null;
        }
        unset($memory[$key]);
    }

    if (function_exists('apcu_fetch') && filter_var((string) ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)) {
        $success = false;
        $entry = apcu_fetch('vitacity:' . $key, $success);
        if ($success && is_array($entry) && ($entry['expires_at'] ?? 0) >= $now) {
            $memory[$key] = $entry;
            return $entry['value'] ?? null;
        }
    }

    $path = adminCacheFilePath($key);
    if (!is_file($path)) {
        return null;
    }

    $payload = @unserialize((string) file_get_contents($path));
    if (!is_array($payload) || ($payload['expires_at'] ?? 0) < $now) {
        @unlink($path);
        return null;
    }

    $memory[$key] = $payload;
    return $payload['value'] ?? null;
}

function adminCacheSet(string $key, mixed $value, int $ttlSeconds): mixed
{
    $memory =& $GLOBALS['admin_cache_memory'];
    if (!is_array($memory)) {
        $memory = [];
    }

    if ($ttlSeconds <= 0) {
        return $value;
    }

    $entry = [
        'expires_at' => time() + $ttlSeconds,
        'value' => $value,
    ];
    $memory[$key] = $entry;

    if (function_exists('apcu_store') && filter_var((string) ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)) {
        @apcu_store('vitacity:' . $key, $entry, $ttlSeconds);
    }

    file_put_contents(adminCacheFilePath($key), serialize($entry), LOCK_EX);
    return $value;
}

function adminCacheDelete(string $key): void
{
    $memory =& $GLOBALS['admin_cache_memory'];
    if (is_array($memory) && array_key_exists($key, $memory)) {
        unset($memory[$key]);
    }

    if (function_exists('apcu_delete') && filter_var((string) ini_get('apc.enabled'), FILTER_VALIDATE_BOOLEAN)) {
        @apcu_delete('vitacity:' . $key);
    }

    $path = adminCacheFilePath($key);
    if (is_file($path)) {
        @unlink($path);
    }
}

function adminCacheRemember(string $key, int $ttlSeconds, callable $resolver): mixed
{
    $cached = adminCacheGet($key);
    if ($cached !== null) {
        return $cached;
    }

    return adminCacheSet($key, $resolver(), $ttlSeconds);
}
function adminSendSecurityHeaders(bool $api = false): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) {
        return;
    }

    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(self), camera=(), microphone=()');
    header('X-XSS-Protection: 1; mode=block');
    header('Cross-Origin-Resource-Policy: same-origin');

    $connectSrc = "'self' https://api.qrserver.com https://*.tile.openstreetmap.org https://tile.openstreetmap.org https://unpkg.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com";
    $imgSrc = "'self' data: blob: https://api.qrserver.com https://*.tile.openstreetmap.org https://tile.openstreetmap.org";

    if ($api) {
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'; connect-src {$connectSrc}; img-src {$imgSrc}; style-src 'none'; script-src 'none'; font-src 'none'; base-uri 'self'; form-action 'self'");
        return;
    }

    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'; script-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://unpkg.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com https://unpkg.com; font-src 'self' https://fonts.gstatic.com https://cdnjs.cloudflare.com; connect-src {$connectSrc}; img-src {$imgSrc}");
}

function adminRateLimitKey(string $scope, ?string $identifier = null): string
{
    $baseIdentifier = $identifier ?: (adminCurrentIp() . '|' . adminCurrentUserAgent());
    return hash('sha256', $scope . '|' . $baseIdentifier);
}

function adminApplyRateLimit(PDO $db, string $scope, int $maxAttempts, int $windowSeconds, ?string $identifier = null): void
{
    $key = adminRateLimitKey($scope, $identifier);
    $row = adminFetchOne($db, '
        SELECT COUNT(*) AS total
        FROM api_rate_limits
        WHERE rate_key = :rate_key
          AND created_at >= DATE_SUB(NOW(), INTERVAL :window SECOND)
    ', [
        'rate_key' => $key,
        'window' => $windowSeconds,
    ]);

    if ((int) ($row['total'] ?? 0) >= $maxAttempts) {
        http_response_code(429);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'status' => 'error',
            'message' => 'Rate limit exceeded. Please slow down.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    adminExec($db, '
        INSERT INTO api_rate_limits (rate_key, scope, identifier, created_at)
        VALUES (:rate_key, :scope, :identifier, NOW())
    ', [
        'rate_key' => $key,
        'scope' => $scope,
        'identifier' => $identifier ?: adminCurrentIp(),
    ]);
}

function adminIsLoginBlocked(PDO $db, string $scope, string $identifier, string $ipAddress, int $maxAttempts = 5, int $windowSeconds = 900): bool
{
    $row = adminFetchOne($db, '
        SELECT COUNT(*) AS total
        FROM login_attempts
        WHERE scope = :scope
          AND identifier = :identifier
          AND ip_address = :ip_address
          AND success = 0
          AND attempted_at >= DATE_SUB(NOW(), INTERVAL :window SECOND)
    ', [
        'scope' => $scope,
        'identifier' => $identifier,
        'ip_address' => $ipAddress,
        'window' => $windowSeconds,
    ]);

    return (int) ($row['total'] ?? 0) >= $maxAttempts;
}

function adminRecordLoginAttempt(PDO $db, string $scope, string $identifier, string $ipAddress, bool $success): void
{
    adminExec($db, '
        INSERT INTO login_attempts (scope, identifier, ip_address, success, attempted_at)
        VALUES (:scope, :identifier, :ip_address, :success, NOW())
    ', [
        'scope' => $scope,
        'identifier' => $identifier,
        'ip_address' => $ipAddress,
        'success' => $success ? 1 : 0,
    ]);
}

function adminClearLoginAttempts(PDO $db, string $scope, string $identifier, string $ipAddress): void
{
    adminExec($db, '
        DELETE FROM login_attempts
        WHERE scope = :scope AND identifier = :identifier AND ip_address = :ip_address
    ', [
        'scope' => $scope,
        'identifier' => $identifier,
        'ip_address' => $ipAddress,
    ]);
}

function vitacityEnsureApplicationSchema(PDO $db): void
{
    if (!adminTableExists($db, 'users')) {
        adminExec($db, "
            CREATE TABLE users (
                id CHAR(36) PRIMARY KEY,
                email VARCHAR(255) NOT NULL UNIQUE,
                full_name VARCHAR(255) NOT NULL,
                phone VARCHAR(20) NOT NULL UNIQUE,
                password_hash VARCHAR(255) DEFAULT NULL,
                emergency_contact_name VARCHAR(255) DEFAULT NULL,
                emergency_contact_phone VARCHAR(20) DEFAULT NULL,
                role VARCHAR(50) NOT NULL DEFAULT 'user',
                reward_points INT NOT NULL DEFAULT 0,
                tier VARCHAR(50) NOT NULL DEFAULT 'Bronze',
                status VARCHAR(50) NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'zones')) {
        adminExec($db, "
            CREATE TABLE zones (
                id VARCHAR(10) PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                address VARCHAR(255) DEFAULT NULL,
                latitude DECIMAL(10,8) NOT NULL,
                longitude DECIMAL(11,8) NOT NULL,
                total_slots INT NOT NULL DEFAULT 0,
                base_price_per_hour DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                dynamic_price_per_hour DECIMAL(10,2) DEFAULT NULL,
                congestion_level VARCHAR(50) NOT NULL DEFAULT 'Low',
                rating DECIMAL(3,2) NOT NULL DEFAULT 4.00,
                status VARCHAR(50) NOT NULL DEFAULT 'active',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'parking_slots')) {
        adminExec($db, "
            CREATE TABLE parking_slots (
                id VARCHAR(50) PRIMARY KEY,
                zone_id VARCHAR(10) NOT NULL,
                slot_number INT NOT NULL,
                slot_type VARCHAR(50) NOT NULL DEFAULT 'Standard',
                state VARCHAR(50) NOT NULL DEFAULT 'available',
                sensor_status TINYINT(1) NOT NULL DEFAULT 1,
                qr_code VARCHAR(120) DEFAULT NULL,
                last_occupied_at TIMESTAMP NULL DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_slots_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'vehicles')) {
        adminExec($db, "
            CREATE TABLE vehicles (
                id CHAR(36) PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                license_plate VARCHAR(20) NOT NULL UNIQUE,
                vehicle_number VARCHAR(20) DEFAULT NULL,
                vehicle_type VARCHAR(50) NOT NULL,
                model VARCHAR(100) DEFAULT NULL,
                color VARCHAR(50) DEFAULT NULL,
                qr_code VARCHAR(120) DEFAULT NULL,
                qr_code_path VARCHAR(255) DEFAULT NULL,
                total_trips INT NOT NULL DEFAULT 0,
                status VARCHAR(50) NOT NULL DEFAULT 'active',
                registered_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_vehicles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'bookings')) {
        adminExec($db, "
            CREATE TABLE bookings (
                id CHAR(36) PRIMARY KEY,
                booking_code VARCHAR(20) NOT NULL UNIQUE,
                user_id CHAR(36) NOT NULL,
                vehicle_id CHAR(36) NOT NULL,
                zone_id VARCHAR(10) NOT NULL,
                slot_id VARCHAR(50) NOT NULL,
                booked_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                scheduled_start DATETIME DEFAULT NULL,
                actual_start DATETIME DEFAULT NULL,
                scheduled_end DATETIME DEFAULT NULL,
                actual_end DATETIME DEFAULT NULL,
                duration_minutes INT DEFAULT NULL,
                hourly_rate DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                total_cost DECIMAL(10,2) DEFAULT NULL,
                payment_status VARCHAR(50) NOT NULL DEFAULT 'pending',
                payment_method VARCHAR(50) DEFAULT NULL,
                transaction_id VARCHAR(100) DEFAULT NULL,
                payment_completed_at DATETIME DEFAULT NULL,
                receipt_number VARCHAR(50) DEFAULT NULL,
                receipt_generated_at DATETIME DEFAULT NULL,
                status VARCHAR(50) NOT NULL DEFAULT 'pending',
                parking_status VARCHAR(20) NOT NULL DEFAULT 'paid',
                arrival_time DATETIME DEFAULT NULL,
                exit_time DATETIME DEFAULT NULL,
                extra_charge DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                final_payment_status VARCHAR(20) NOT NULL DEFAULT 'not_required',
                final_transaction_id VARCHAR(100) DEFAULT NULL,
                final_payment_at DATETIME DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_bookings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_bookings_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(id) ON DELETE CASCADE,
                CONSTRAINT fk_bookings_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE CASCADE,
                CONSTRAINT fk_bookings_slot FOREIGN KEY (slot_id) REFERENCES parking_slots(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'complaints')) {
        adminExec($db, "
            CREATE TABLE complaints (
                id CHAR(36) PRIMARY KEY,
                complaint_code VARCHAR(20) NOT NULL UNIQUE,
                user_id CHAR(36) NOT NULL,
                zone_id VARCHAR(10) NOT NULL,
                slot_id VARCHAR(50) DEFAULT NULL,
                type VARCHAR(100) NOT NULL,
                title VARCHAR(255) NOT NULL,
                description TEXT NOT NULL,
                priority VARCHAR(50) NOT NULL DEFAULT 'Medium',
                status VARCHAR(50) NOT NULL DEFAULT 'open',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_complaints_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_complaints_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE CASCADE,
                CONSTRAINT fk_complaints_slot FOREIGN KEY (slot_id) REFERENCES parking_slots(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'user_qr')) {
        adminExec($db, "
            CREATE TABLE user_qr (
                id CHAR(36) PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                qr_token VARCHAR(120) NOT NULL UNIQUE,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_qr_user (user_id),
                CONSTRAINT fk_user_qr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'emergency_contacts')) {
        adminExec($db, "
            CREATE TABLE emergency_contacts (
                id CHAR(36) PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                contact_name VARCHAR(255) NOT NULL,
                contact_number VARCHAR(20) NOT NULL,
                relation VARCHAR(100) DEFAULT NULL,
                priority VARCHAR(20) DEFAULT 'normal',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_emergency_contacts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'parking_reports')) {
        adminExec($db, "
            CREATE TABLE parking_reports (
                id CHAR(36) PRIMARY KEY,
                reported_user_id CHAR(36) NOT NULL,
                reported_by CHAR(36) DEFAULT NULL,
                slot_id VARCHAR(50) DEFAULT NULL,
                reason TEXT NOT NULL,
                status VARCHAR(50) NOT NULL DEFAULT 'open',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT fk_parking_reports_user FOREIGN KEY (reported_user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_parking_reports_reporter FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE SET NULL,
                CONSTRAINT fk_parking_reports_slot FOREIGN KEY (slot_id) REFERENCES parking_slots(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'user_locations')) {
        adminExec($db, "
            CREATE TABLE user_locations (
                id CHAR(36) PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                zone_id VARCHAR(10) DEFAULT NULL,
                latitude DECIMAL(10,8) NOT NULL,
                longitude DECIMAL(11,8) NOT NULL,
                speed DECIMAL(6,2) DEFAULT NULL,
                timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
                CONSTRAINT fk_locations_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'zone_congestion')) {
        adminExec($db, "
            CREATE TABLE zone_congestion (
                id CHAR(36) PRIMARY KEY,
                zone_id VARCHAR(10) NOT NULL,
                density INT NOT NULL DEFAULT 0,
                congestion_level VARCHAR(50) NOT NULL DEFAULT 'low',
                source VARCHAR(100) NOT NULL DEFAULT 'gps',
                timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT fk_zone_congestion_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'user_live_locations')) {
        adminExec($db, "
            CREATE TABLE user_live_locations (
                id CHAR(36) PRIMARY KEY,
                user_id CHAR(36) NOT NULL,
                latitude DECIMAL(10,8) NOT NULL,
                longitude DECIMAL(11,8) NOT NULL,
                speed DECIMAL(6,2) DEFAULT NULL,
                recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_live_locations_user (user_id),
                CONSTRAINT fk_user_live_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'device_logs')) {
        adminExec($db, "
            CREATE TABLE device_logs (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                device_id VARCHAR(50) DEFAULT NULL,
                slot_id VARCHAR(50) DEFAULT NULL,
                transaction_id VARCHAR(100) DEFAULT NULL,
                status_code CHAR(1) NOT NULL,
                mapped_status VARCHAR(50) NOT NULL,
                sensor_event VARCHAR(50) DEFAULT NULL,
                payload_json JSON DEFAULT NULL,
                recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'parking_payment_set')) {
        adminExec($db, "
            CREATE TABLE parking_payment_set (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                booking_id CHAR(36) NOT NULL,
                transaction_id VARCHAR(100) NOT NULL,
                amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                payment_method VARCHAR(50) NOT NULL,
                payment_status VARCHAR(50) NOT NULL DEFAULT 'paid',
                payment_time DATETIME DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_payment_set_transaction (transaction_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    if (!adminTableExists($db, 'parking_violation')) {
        adminExec($db, "
            CREATE TABLE parking_violation (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                booking_id CHAR(36) DEFAULT NULL,
                transaction_id VARCHAR(100) DEFAULT NULL,
                slot_id VARCHAR(50) DEFAULT NULL,
                vehicle_id VARCHAR(50) DEFAULT NULL,
                violation_type VARCHAR(50) NOT NULL,
                fine_amount DECIMAL(10,2) DEFAULT NULL,
                status VARCHAR(50) NOT NULL DEFAULT 'pending',
                detected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }

    adminEnsureColumn($db, 'zones', 'address', 'VARCHAR(255) DEFAULT NULL AFTER name');
    adminEnsureColumn($db, 'vehicles', 'vehicle_number', 'VARCHAR(20) NULL AFTER license_plate');
    adminEnsureColumn($db, 'vehicles', 'created_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP AFTER registered_at');
    adminEnsureColumn($db, 'vehicles', 'qr_code_path', 'VARCHAR(255) NULL AFTER qr_code');
    adminEnsureColumn($db, 'bookings', 'payment_method', 'VARCHAR(50) NULL AFTER payment_status');
    adminEnsureColumn($db, 'bookings', 'transaction_id', 'VARCHAR(100) NULL AFTER payment_method');
    adminEnsureColumn($db, 'bookings', 'payment_completed_at', 'DATETIME NULL AFTER transaction_id');
    adminEnsureColumn($db, 'bookings', 'receipt_number', 'VARCHAR(50) NULL AFTER payment_completed_at');
    adminEnsureColumn($db, 'bookings', 'receipt_generated_at', 'DATETIME NULL AFTER receipt_number');
    adminEnsureColumn($db, 'bookings', 'parking_status', "VARCHAR(20) NOT NULL DEFAULT 'paid' AFTER status");
    adminEnsureColumn($db, 'bookings', 'arrival_time', 'DATETIME NULL AFTER parking_status');
    adminEnsureColumn($db, 'bookings', 'exit_time', 'DATETIME NULL AFTER arrival_time');
    adminEnsureColumn($db, 'bookings', 'extra_charge', 'DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER exit_time');
    adminEnsureColumn($db, 'bookings', 'final_payment_status', "VARCHAR(20) NOT NULL DEFAULT 'not_required' AFTER extra_charge");
    adminEnsureColumn($db, 'bookings', 'final_transaction_id', 'VARCHAR(100) NULL AFTER final_payment_status');
    adminEnsureColumn($db, 'bookings', 'final_payment_at', 'DATETIME NULL AFTER final_transaction_id');
    adminEnsureColumn($db, 'parking_reports', 'status', "VARCHAR(50) NOT NULL DEFAULT 'open' AFTER reason");
    adminEnsureColumn($db, 'parking_reports', 'updated_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at');

    adminEnsureIndex($db, 'parking_slots', 'idx_slots_zone_number', 'UNIQUE INDEX idx_slots_zone_number (zone_id, slot_number)');
    adminEnsureIndex($db, 'vehicles', 'idx_vehicles_user_status', 'INDEX idx_vehicles_user_status (user_id, status)');
    adminEnsureIndex($db, 'vehicles', 'idx_vehicles_number', 'INDEX idx_vehicles_number (vehicle_number)');
    adminEnsureIndex($db, 'vehicles', 'idx_vehicles_user_created', 'INDEX idx_vehicles_user_created (user_id, created_at)');
    adminEnsureIndex($db, 'bookings', 'idx_bookings_user_status', 'INDEX idx_bookings_user_status (user_id, status)');
    adminEnsureIndex($db, 'bookings', 'idx_bookings_transaction_id', 'UNIQUE INDEX idx_bookings_transaction_id (transaction_id)');
    adminEnsureIndex($db, 'bookings', 'idx_bookings_parking_status', 'INDEX idx_bookings_parking_status (parking_status, created_at)');
    adminEnsureIndex($db, 'bookings', 'idx_bookings_vehicle_parking_status', 'INDEX idx_bookings_vehicle_parking_status (vehicle_id, parking_status)');
    adminEnsureIndex($db, 'complaints', 'idx_complaints_user_status', 'INDEX idx_complaints_user_status (user_id, status)');
    adminEnsureIndex($db, 'user_qr', 'idx_user_qr_token', 'INDEX idx_user_qr_token (qr_token)');
    adminEnsureIndex($db, 'emergency_contacts', 'idx_emergency_contacts_user', 'INDEX idx_emergency_contacts_user (user_id)');
    adminEnsureIndex($db, 'parking_reports', 'idx_parking_reports_status_created', 'INDEX idx_parking_reports_status_created (status, created_at)');
    adminEnsureIndex($db, 'user_locations', 'idx_user_locations_zone_time', 'INDEX idx_user_locations_zone_time (zone_id, timestamp)');
    adminEnsureIndex($db, 'zone_congestion', 'idx_zone_congestion_zone_time', 'INDEX idx_zone_congestion_zone_time (zone_id, timestamp)');
    adminEnsureIndex($db, 'user_live_locations', 'idx_user_live_locations_recorded', 'INDEX idx_user_live_locations_recorded (recorded_at)');
    adminEnsureIndex($db, 'device_logs', 'idx_device_logs_slot_time', 'INDEX idx_device_logs_slot_time (slot_id, recorded_at)');
    adminEnsureIndex($db, 'parking_payment_set', 'idx_payment_set_booking', 'INDEX idx_payment_set_booking (booking_id)');
    adminEnsureIndex($db, 'parking_violation', 'idx_parking_violation_slot_time', 'INDEX idx_parking_violation_slot_time (slot_id, detected_at)');
}
function adminSchemaMutationEnabled(): bool
{
    static $enabled = null;
    if (is_bool($enabled)) {
        return $enabled;
    }

    $flag = strtolower(trim((string) vitacityConfig('ENABLE_RUNTIME_SCHEMA_MUTATION', '')));
    if ($flag !== '') {
        $enabled = in_array($flag, ['1', 'true', 'yes', 'on'], true);
        return $enabled;
    }

    $enabled = !vitacityIsProduction();
    return $enabled;
}
function adminEnsureSchema(PDO $db): void
{
    static $bootstrapped = false;
    $cacheKey = 'admin:schema:checked:v2';
    $cacheTtl = max(30, (int) vitacityConfig('DB_SCHEMA_CHECK_TTL', '300'));

    if (!adminSchemaMutationEnabled()) {
        return;
    }

    if ($bootstrapped) {
        return;
    }
    $bootstrapped = true;

    if (adminCacheGet($cacheKey) === true) {
        return;
    }

    vitacityEnsureApplicationSchema($db);

    if (adminTableExists($db, 'users')) {
        adminExec($db, "ALTER TABLE users MODIFY COLUMN role VARCHAR(50) NOT NULL DEFAULT 'user'");
        adminExec($db, "UPDATE users SET role = 'super_admin' WHERE role = 'admin'");
        adminEnsureIndex($db, 'users', 'idx_users_role_status', 'INDEX idx_users_role_status (role, status)');
        adminEnsureIndex($db, 'users', 'idx_users_created', 'INDEX idx_users_created (created_at)');
    }

    if (adminTableExists($db, 'bookings')) {
        adminEnsureIndex($db, 'bookings', 'idx_bookings_status', 'INDEX idx_bookings_status (status)');
        if (adminColumnExists($db, 'bookings', 'payment_completed_at')) {
            adminEnsureIndex($db, 'bookings', 'idx_payment_date', 'INDEX idx_payment_date (payment_completed_at)');
            adminEnsureIndex($db, 'bookings', 'idx_bookings_payment_status_completed', 'INDEX idx_bookings_payment_status_completed (payment_status, payment_completed_at)');
        }
        adminEnsureIndex($db, 'bookings', 'idx_bookings_status_scheduled_end', 'INDEX idx_bookings_status_scheduled_end (status, scheduled_end)');
        adminEnsureIndex($db, 'bookings', 'idx_bookings_created_at', 'INDEX idx_bookings_created_at (created_at)');
        adminEnsureIndex($db, 'bookings', 'idx_bookings_booked_at', 'INDEX idx_bookings_booked_at (booked_at)');
    }

    if (adminTableExists($db, 'parking_slots')) {
        adminEnsureIndex($db, 'parking_slots', 'idx_slots_zone', 'INDEX idx_slots_zone (zone_id)');
        adminEnsureIndex($db, 'parking_slots', 'idx_slots_zone_state', 'INDEX idx_slots_zone_state (zone_id, state)');
        adminEnsureIndex($db, 'parking_slots', 'idx_slots_updated_at', 'INDEX idx_slots_updated_at (updated_at)');
    }

    if (adminTableExists($db, 'complaints')) {
        adminEnsureIndex($db, 'complaints', 'idx_complaints_status_updated', 'INDEX idx_complaints_status_updated (status, updated_at)');
        adminEnsureIndex($db, 'complaints', 'idx_complaints_created', 'INDEX idx_complaints_created (created_at)');
    }

    if (adminTableExists($db, 'parking_violation')) {
        adminEnsureIndex($db, 'parking_violation', 'idx_parking_violation_detected', 'INDEX idx_parking_violation_detected (detected_at)');
    }

    if (adminTableExists($db, 'parking_reports')) {
        adminEnsureIndex($db, 'parking_reports', 'idx_parking_reports_created', 'INDEX idx_parking_reports_created (created_at)');
    }

    if (!adminTableExists($db, 'admin_alerts')) {
        adminExec($db, "
            CREATE TABLE admin_alerts (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                type VARCHAR(100) NOT NULL,
                title VARCHAR(255) DEFAULT NULL,
                message TEXT NOT NULL,
                severity ENUM('low','medium','high','critical') NOT NULL,
                status ENUM('unread','read') NOT NULL DEFAULT 'unread',
                related_id VARCHAR(100) DEFAULT NULL,
                zone_id VARCHAR(10) DEFAULT NULL,
                source_table VARCHAR(100) DEFAULT NULL,
                event_key VARCHAR(191) DEFAULT NULL,
                metadata_json JSON DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
    }

    adminEnsureColumn($db, 'admin_alerts', 'title', 'VARCHAR(255) DEFAULT NULL AFTER type');
    adminEnsureColumn($db, 'admin_alerts', 'zone_id', 'VARCHAR(10) DEFAULT NULL AFTER related_id');
    adminEnsureColumn($db, 'admin_alerts', 'source_table', 'VARCHAR(100) DEFAULT NULL AFTER zone_id');
    adminEnsureColumn($db, 'admin_alerts', 'event_key', 'VARCHAR(191) DEFAULT NULL AFTER source_table');
    adminEnsureColumn($db, 'admin_alerts', 'metadata_json', 'JSON DEFAULT NULL AFTER event_key');
    adminEnsureColumn($db, 'admin_alerts', 'updated_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at');
    adminEnsureIndex($db, 'admin_alerts', 'idx_admin_alerts_status_created', 'INDEX idx_admin_alerts_status_created (status, created_at)');
    adminEnsureIndex($db, 'admin_alerts', 'idx_admin_alerts_type_related', 'INDEX idx_admin_alerts_type_related (type, related_id)');
    adminEnsureIndex($db, 'admin_alerts', 'uq_admin_alerts_event_key', 'UNIQUE INDEX uq_admin_alerts_event_key (event_key)');

    if (!adminTableExists($db, 'admin_logs')) {
        adminExec($db, "
            CREATE TABLE admin_logs (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                admin_id CHAR(36) DEFAULT NULL,
                action VARCHAR(255) NOT NULL,
                details TEXT DEFAULT NULL,
                ip_address VARCHAR(45) DEFAULT NULL,
                user_agent VARCHAR(255) DEFAULT NULL,
                route VARCHAR(255) DEFAULT NULL,
                context_json JSON DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
    }

    adminEnsureColumn($db, 'admin_logs', 'ip_address', 'VARCHAR(45) DEFAULT NULL AFTER details');
    adminEnsureColumn($db, 'admin_logs', 'user_agent', 'VARCHAR(255) DEFAULT NULL AFTER ip_address');
    adminEnsureColumn($db, 'admin_logs', 'route', 'VARCHAR(255) DEFAULT NULL AFTER user_agent');
    adminEnsureColumn($db, 'admin_logs', 'context_json', 'JSON DEFAULT NULL AFTER route');
    adminEnsureIndex($db, 'admin_logs', 'idx_admin_logs_action_created', 'INDEX idx_admin_logs_action_created (action, created_at)');
    adminEnsureIndex($db, 'admin_logs', 'idx_admin_logs_admin_created', 'INDEX idx_admin_logs_admin_created (admin_id, created_at)');

    if (!adminTableExists($db, 'notification_logs')) {
        adminExec($db, "
            CREATE TABLE notification_logs (
                id CHAR(36) NOT NULL PRIMARY KEY,
                event_type VARCHAR(100) NOT NULL,
                channel VARCHAR(30) NOT NULL DEFAULT 'system',
                recipient_type VARCHAR(30) NOT NULL DEFAULT 'user',
                recipient_id VARCHAR(100) DEFAULT NULL,
                title VARCHAR(255) NOT NULL,
                message TEXT NOT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'logged',
                payload_json JSON DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                processed_at DATETIME DEFAULT NULL
            )
        ");
    }
    adminEnsureIndex($db, 'notification_logs', 'idx_notification_logs_event_status', 'INDEX idx_notification_logs_event_status (event_type, status, created_at)');

    if (!adminTableExists($db, 'api_rate_limits')) {
        adminExec($db, "
            CREATE TABLE api_rate_limits (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                rate_key CHAR(64) NOT NULL,
                scope VARCHAR(120) NOT NULL,
                identifier VARCHAR(255) DEFAULT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_api_rate_limits_lookup (rate_key, created_at),
                INDEX idx_api_rate_limits_scope (scope, created_at)
            )
        ");
    }

    if (!adminTableExists($db, 'login_attempts')) {
        adminExec($db, "
            CREATE TABLE login_attempts (
                id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                scope VARCHAR(50) NOT NULL,
                identifier VARCHAR(255) NOT NULL,
                ip_address VARCHAR(45) NOT NULL,
                success TINYINT(1) NOT NULL DEFAULT 0,
                attempted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_login_attempts_scope_identity (scope, identifier(120), ip_address, attempted_at)
            )
        ");
    }

    if (adminTableExists($db, 'iot_devices')) {
        adminEnsureColumn($db, 'iot_devices', 'connection_status', "VARCHAR(20) NOT NULL DEFAULT 'online' AFTER device_status");
        adminEnsureColumn($db, 'iot_devices', 'last_offline_at', 'DATETIME DEFAULT NULL AFTER last_seen');
        adminEnsureIndex($db, 'iot_devices', 'idx_iot_devices_connection_status', 'INDEX idx_iot_devices_connection_status (connection_status, last_seen)');
    }
    adminCacheSet($cacheKey, true, $cacheTtl);
}

function adminLog(PDO $db, string $action, string $details = '', array $context = []): void
{
    $adminId = $_SESSION['admin_id'] ?? null;
    if (!$adminId) {
        return;
    }

    adminExec($db, "
        INSERT INTO admin_logs (
            admin_id,
            action,
            details,
            ip_address,
            user_agent,
            route,
            context_json,
            created_at
        ) VALUES (
            :admin_id,
            :action,
            :details,
            :ip_address,
            :user_agent,
            :route,
            :context_json,
            NOW()
        )
    ", [
        'admin_id' => $adminId,
        'action' => $action,
        'details' => $details,
        'ip_address' => adminCurrentIp(),
        'user_agent' => adminCurrentUserAgent(),
        'route' => adminRequestPath(),
        'context_json' => $context ? json_encode($context, JSON_UNESCAPED_SLASHES) : null,
    ]);
}

function adminCreateAlert(
    PDO $db,
    string $type,
    string $title,
    string $message,
    string $severity,
    ?string $relatedId = null,
    ?string $zoneId = null,
    ?string $sourceTable = null,
    ?string $eventKey = null,
    array $metadata = []
): void {
    $existing = null;
    if ($eventKey !== null && $eventKey !== '') {
        $existing = adminFetchOne($db, 'SELECT id FROM admin_alerts WHERE event_key = :event_key LIMIT 1', [
            'event_key' => $eventKey,
        ]);
    }

    if ($existing) {
        adminExec($db, "
            UPDATE admin_alerts
            SET
                title = :title,
                message = :message,
                severity = :severity,
                status = 'unread',
                zone_id = :zone_id,
                source_table = :source_table,
                metadata_json = :metadata_json,
                updated_at = NOW()
            WHERE id = :id
        ", [
            'id' => $existing['id'],
            'title' => $title,
            'message' => $message,
            'severity' => $severity,
            'zone_id' => $zoneId,
            'source_table' => $sourceTable,
            'metadata_json' => $metadata ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : null,
        ]);
        return;
    }

    adminExec($db, "
        INSERT INTO admin_alerts (
            type,
            title,
            message,
            severity,
            status,
            related_id,
            zone_id,
            source_table,
            event_key,
            metadata_json,
            created_at,
            updated_at
        ) VALUES (
            :type,
            :title,
            :message,
            :severity,
            'unread',
            :related_id,
            :zone_id,
            :source_table,
            :event_key,
            :metadata_json,
            NOW(),
            NOW()
        )
    ", [
        'type' => $type,
        'title' => $title,
        'message' => $message,
        'severity' => $severity,
        'related_id' => $relatedId,
        'zone_id' => $zoneId,
        'source_table' => $sourceTable,
        'event_key' => $eventKey,
        'metadata_json' => $metadata ? json_encode($metadata, JSON_UNESCAPED_SLASHES) : null,
    ]);
}

function adminCreateNotification(
    PDO $db,
    string $eventType,
    string $title,
    string $message,
    string $recipientType = 'user',
    ?string $recipientId = null,
    string $channel = 'system',
    array $payload = []
): void {
    $id = adminGenerateUuid($db);
    if ($id === '') {
        return;
    }

    adminExec($db, "
        INSERT INTO notification_logs (
            id,
            event_type,
            channel,
            recipient_type,
            recipient_id,
            title,
            message,
            status,
            payload_json,
            created_at
        ) VALUES (
            :id,
            :event_type,
            :channel,
            :recipient_type,
            :recipient_id,
            :title,
            :message,
            'logged',
            :payload_json,
            NOW()
        )
    ", [
        'id' => $id,
        'event_type' => $eventType,
        'channel' => $channel,
        'recipient_type' => $recipientType,
        'recipient_id' => $recipientId,
        'title' => $title,
        'message' => $message,
        'payload_json' => $payload ? json_encode($payload, JSON_UNESCAPED_SLASHES) : null,
    ]);
}

if (adminSchemaMutationEnabled()) {
    adminEnsureSchema($db);
}























