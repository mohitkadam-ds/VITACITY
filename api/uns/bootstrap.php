<?php
ini_set('display_errors', '0');
error_reporting(E_ALL);
header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once __DIR__ . '/../db.php';

global $db;
$conn = $db;

function unsJsonResponse(array $payload, int $code = 200): void
{
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code($code);
    if (function_exists('vitacityLogApi')) {
        vitacityLogApi('response', [
            'status' => $code,
            'payload_bytes' => strlen((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        ]);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function unsTableExists(PDO $conn, string $table): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :table_name LIMIT 1');
    $stmt->execute(['table_name' => $table]);
    return (bool) $stmt->fetchColumn();
}

function unsNormalizePredictions(array $rows): array
{
    return array_map(static function (array $row): array {
        return [
            'zone_id' => $row['zone_id'] ?? null,
            'prediction_for' => $row['prediction_for'] ?? null,
            'prediction_window_minutes' => isset($row['prediction_window_minutes']) ? intval($row['prediction_window_minutes']) : null,
            'predicted_congestion_level' => strtoupper($row['predicted_congestion_level'] ?? 'LOW'),
            'confidence_score' => isset($row['confidence_score']) ? floatval($row['confidence_score']) : 0.0,
            'predicted_occupancy_percent' => isset($row['predicted_occupancy_percent']) ? intval($row['predicted_occupancy_percent']) : null,
            'gps_density_input' => isset($row['gps_density_input']) ? intval($row['gps_density_input']) : null,
            'parking_occupancy_input' => isset($row['parking_occupancy_input']) ? floatval($row['parking_occupancy_input']) : null,
            'booking_rate_input' => isset($row['booking_rate_input']) ? floatval($row['booking_rate_input']) : null,
            'avg_vehicle_speed_input' => isset($row['avg_vehicle_speed_input']) ? floatval($row['avg_vehicle_speed_input']) : null
        ];
    }, $rows);
}

function unsPredictionWindowsForHours(int $hoursAhead): array
{
    $windows = [30, 60, 180];
    return array_values(array_filter($windows, static fn(int $minutes): bool => $minutes <= ($hoursAhead * 60)));
}

function unsPredictionsNeedRefresh(PDO $conn, int $hoursAhead = 3): bool
{
    if (!unsTableExists($conn, 'zones') || !unsTableExists($conn, 'ai_predictions')) {
        return false;
    }

    $windows = unsPredictionWindowsForHours($hoursAhead);
    if (!$windows) {
        return false;
    }

    $zoneCount = (int) $conn->query("SELECT COUNT(*) FROM zones WHERE status = 'active'")->fetchColumn();
    if ($zoneCount === 0) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($windows), '?'));
    $sql = "
        SELECT COUNT(*) AS forecast_count
        FROM ai_predictions
        WHERE predicted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
          AND prediction_for >= NOW()
          AND prediction_window_minutes IN ($placeholders)
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute($windows);
    $forecastCount = (int) $stmt->fetchColumn();

    return $forecastCount < ($zoneCount * count($windows));
}

function unsEnsureModuleTables(PDO $conn): void
{
    $conn->exec("
        CREATE TABLE IF NOT EXISTS uns_logs (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id VARCHAR(50),
            latitude DECIMAL(10,7) NOT NULL,
            longitude DECIMAL(10,7) NOT NULL,
            speed FLOAT DEFAULT NULL,
            recorded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_uns_logs_recorded_at (recorded_at),
            INDEX idx_uns_logs_user_id (user_id),
            INDEX idx_uns_logs_lat_lng (latitude, longitude)
        )
    ");

    $conn->exec("
        CREATE TABLE IF NOT EXISTS uns_predictions (
            id INT AUTO_INCREMENT PRIMARY KEY,
            zone VARCHAR(100),
            congestion_level ENUM('low','medium','high') DEFAULT 'low',
            confidence FLOAT DEFAULT 0.0,
            predicted_at DATETIME,
            INDEX idx_uns_predictions_zone (zone),
            INDEX idx_uns_predictions_predicted_at (predicted_at)
        )
    ");

    $conn->exec("
        CREATE TABLE IF NOT EXISTS uns_clusters (
            id INT AUTO_INCREMENT PRIMARY KEY,
            cluster_id INT,
            latitude DECIMAL(10,7) NOT NULL,
            longitude DECIMAL(10,7) NOT NULL,
            density INT DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_uns_clusters_cluster (cluster_id),
            INDEX idx_uns_clusters_created_at (created_at)
        )
    ");
}

function unsEnsureAgenticTables(PDO $conn): void
{
    require_once __DIR__ . '/../../uns/engine/analytics_engine.php';
    $engine = new UNSAnalyticsEngine($conn);
    $engine->ensureAgenticTables();
}

function unsHaversineKm(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadius = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) ** 2
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadius * $c;
}

function unsNearestZone(PDO $conn, float $lat, float $lng): ?array
{
    if (!unsTableExists($conn, 'zones')) {
        return null;
    }

    $zones = $conn->query("SELECT id, name, latitude, longitude FROM zones WHERE status = 'active'")
        ->fetchAll(PDO::FETCH_ASSOC);

    $nearest = null;
    $bestDistance = PHP_FLOAT_MAX;
    foreach ($zones as $zone) {
        if (!isset($zone['latitude'], $zone['longitude'])) {
            continue;
        }
        $distance = unsHaversineKm($lat, $lng, (float) $zone['latitude'], (float) $zone['longitude']);
        if ($distance < $bestDistance) {
            $bestDistance = $distance;
            $nearest = $zone;
        }
    }

    if ($nearest) {
        $nearest['distance_km'] = round($bestDistance, 3);
    }

    return $nearest;
}

function unsRuleCongestion(?float $speed, int $nearbyUsers, ?DateTimeInterface $at = null): array
{
    $now = $at ? DateTimeImmutable::createFromInterface($at) : new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata'));
    $hour = (int) $now->format('G');
    $rushHour = ($hour >= 8 && $hour <= 11) || ($hour >= 17 && $hour <= 20);

    $congestion = 'low';
    $confidence = 0.55;
    if ($rushHour) {
        $congestion = 'high';
        $confidence = 0.78;
    } elseif (($speed !== null && $speed < 10.0) && $nearbyUsers >= 8) {
        $congestion = 'high';
        $confidence = 0.74;
    } elseif (($speed !== null && $speed < 20.0) || $nearbyUsers >= 5) {
        $congestion = 'medium';
        $confidence = 0.64;
    }

    return [
        'congestion' => $congestion,
        'confidence' => round($confidence, 2),
        'rule_hour' => $hour,
        'rush_hour' => $rushHour
    ];
}

function unsSettingsPath(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'uns_settings.json';
}

function unsLoadSettings(): array
{
    static $settings = null;
    if (is_array($settings)) {
        return $settings;
    }

    $path = unsSettingsPath();
    if (!is_file($path)) {
        $settings = [];
        return $settings;
    }

    $raw = @file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') {
        $settings = [];
        return $settings;
    }

    $decoded = json_decode($raw, true);
    $settings = is_array($decoded) ? $decoded : [];
    return $settings;
}

function unsResolveOrsApiKey(): string
{
    return trim((string) vitacityConfig('OPENROUTESERVICE_API_KEY', ''));
}

function unsSchemaMutationEnabled(): bool
{
    $unsFlag = strtolower(trim((string) vitacityConfig('ENABLE_UNS_SCHEMA_BOOTSTRAP', '')));
    if ($unsFlag !== '') {
        return in_array($unsFlag, ['1', 'true', 'yes', 'on'], true);
    }

    $globalFlag = strtolower(trim((string) vitacityConfig('ENABLE_RUNTIME_SCHEMA_MUTATION', '')));
    if ($globalFlag !== '') {
        return in_array($globalFlag, ['1', 'true', 'yes', 'on'], true);
    }

    return !vitacityIsProduction();
}

if (unsSchemaMutationEnabled()) {
    try {
        unsEnsureModuleTables($conn);
        unsEnsureAgenticTables($conn);
    } catch (Throwable $e) {
        error_log('UNS table ensure warning [api/uns/bootstrap.php]: ' . $e->getMessage());
    }
}


