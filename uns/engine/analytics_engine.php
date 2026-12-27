<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Kolkata');

require_once __DIR__ . '/../../api/db.php';

class UNSAnalyticsEngine
{
    private PDO $db;
    private DateTimeZone $timezone;

    /** @var array<string, bool> */
    private array $tableCache = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
        $this->timezone = new DateTimeZone('Asia/Kolkata');
    }

    public static function fromGlobals(): self
    {
        global $db;
        return new self($db);
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->timezone);
    }

    public function timestamp(string $modifier = 'now'): string
    {
        $current = $this->now();
        if ($modifier !== 'now') {
            $current = $current->modify($modifier);
        }
        return $current->format('Y-m-d H:i:s');
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function execute(string $sql, array $params = []): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    public function uuid(): string
    {
        $row = $this->fetchOne('SELECT UUID() AS id');
        return (string) ($row['id'] ?? '');
    }

    public function tableExists(string $table): bool
    {
        if (array_key_exists($table, $this->tableCache)) {
            return $this->tableCache[$table];
        }
        $exists = adminTableExists($this->db, $table);
        $this->tableCache[$table] = $exists;
        return $exists;
    }

    public function ensureAgenticTables(): void
    {
        if (!$this->tableExists('user_gps_logs')) {
            $this->db->exec("CREATE TABLE user_gps_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id VARCHAR(50) NOT NULL,
                latitude DECIMAL(10,7) NOT NULL,
                longitude DECIMAL(10,7) NOT NULL,
                speed DECIMAL(6,2) DEFAULT NULL,
                zone_id VARCHAR(10) DEFAULT NULL,
                timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                consent_flag TINYINT(1) NOT NULL DEFAULT 1,
                INDEX idx_user_gps_logs_user_time (user_id, timestamp),
                INDEX idx_user_gps_logs_zone_time (zone_id, timestamp),
                INDEX idx_user_gps_logs_geo_time (latitude, longitude, timestamp),
                INDEX idx_user_gps_logs_consent_time (consent_flag, timestamp)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->tableCache['user_gps_logs'] = true;
        }

        if (!$this->tableExists('uns_agent_logs')) {
            $this->db->exec("CREATE TABLE uns_agent_logs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                run_id CHAR(36) NOT NULL,
                agent_name VARCHAR(50) NOT NULL,
                zone_id VARCHAR(10) DEFAULT NULL,
                event_type VARCHAR(80) NOT NULL,
                severity ENUM('info','warning','high','critical','error') NOT NULL DEFAULT 'info',
                payload_json JSON DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_uns_agent_logs_run (run_id),
                INDEX idx_uns_agent_logs_agent_time (agent_name, created_at),
                INDEX idx_uns_agent_logs_zone_time (zone_id, created_at),
                INDEX idx_uns_agent_logs_severity_time (severity, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->tableCache['uns_agent_logs'] = true;
        }
        if (!$this->tableExists('uns_decisions')) {
            $this->db->exec("CREATE TABLE uns_decisions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                run_id CHAR(36) NOT NULL,
                zone_id VARCHAR(10) NOT NULL,
                decision_timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                predicted_for DATETIME NOT NULL,
                congestion_level ENUM('low','medium','high','critical') NOT NULL DEFAULT 'low',
                confidence_score DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
                congestion_score DECIMAL(6,2) NOT NULL DEFAULT 0.00,
                predicted_occupancy_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                gps_density INT NOT NULL DEFAULT 0,
                booking_rate_per_hour DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                slot_occupancy_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                payment_rate_per_hour DECIMAL(8,2) NOT NULL DEFAULT 0.00,
                recommended_actions JSON DEFAULT NULL,
                anomaly_flags JSON DEFAULT NULL,
                action_status ENUM('pending','executed','failed','skipped') NOT NULL DEFAULT 'pending',
                execution_notes TEXT DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_uns_decisions_run (run_id),
                INDEX idx_uns_decisions_zone_predicted_for (zone_id, predicted_for),
                INDEX idx_uns_decisions_level_created (congestion_level, created_at),
                INDEX idx_uns_decisions_action_status (action_status, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->tableCache['uns_decisions'] = true;
        }

        if (!$this->tableExists('uns_feedback_loop')) {
            $this->db->exec("CREATE TABLE uns_feedback_loop (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                decision_id BIGINT UNSIGNED NOT NULL,
                zone_id VARCHAR(10) NOT NULL,
                evaluation_timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                predicted_congestion_level ENUM('low','medium','high','critical') NOT NULL,
                actual_congestion_level ENUM('low','medium','high','critical') NOT NULL,
                predicted_occupancy_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                actual_occupancy_percent DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                error_margin DECIMAL(6,2) NOT NULL DEFAULT 0.00,
                confidence_score DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
                reinforcement_score DECIMAL(6,4) NOT NULL DEFAULT 0.0000,
                weight_adjustment_json JSON DEFAULT NULL,
                notes TEXT DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_uns_feedback_decision (decision_id),
                INDEX idx_uns_feedback_zone_time (zone_id, evaluation_timestamp),
                INDEX idx_uns_feedback_reinforcement (reinforcement_score, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $this->tableCache['uns_feedback_loop'] = true;
        }

        if ($this->tableExists('uns_feedback_loop') && $this->tableExists('uns_decisions')) {
            $fkExists = $this->fetchOne("SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'uns_feedback_loop' AND CONSTRAINT_NAME = 'fk_uns_feedback_decision' LIMIT 1");
            if (!$fkExists) {
                try {
                    $this->db->exec("ALTER TABLE uns_feedback_loop ADD CONSTRAINT fk_uns_feedback_decision FOREIGN KEY (decision_id) REFERENCES uns_decisions(id) ON DELETE CASCADE");
                } catch (Throwable $e) {
                    error_log('UNS FK bootstrap warning [fk_uns_feedback_decision]: ' . $e->getMessage());
                }
            }
        }


        if ($this->tableExists('ai_predictions')) {
            adminEnsureColumn($this->db, 'ai_predictions', 'prediction_window_minutes', 'INT NULL AFTER prediction_for');
            adminEnsureColumn($this->db, 'ai_predictions', 'gps_density_input', 'INT NULL AFTER prediction_window_minutes');
            adminEnsureColumn($this->db, 'ai_predictions', 'parking_occupancy_input', 'DECIMAL(5,2) NULL AFTER gps_density_input');
            adminEnsureColumn($this->db, 'ai_predictions', 'booking_rate_input', 'DECIMAL(8,2) NULL AFTER parking_occupancy_input');
            adminEnsureColumn($this->db, 'ai_predictions', 'avg_vehicle_speed_input', 'DECIMAL(6,2) NULL AFTER booking_rate_input');
            adminEnsureIndex($this->db, 'ai_predictions', 'idx_predictions_zone_window', 'UNIQUE INDEX idx_predictions_zone_window (zone_id, prediction_type, prediction_window_minutes)');
            adminEnsureIndex($this->db, 'ai_predictions', 'idx_predictions_prediction_for', 'INDEX idx_predictions_prediction_for (prediction_for)');
            adminEnsureIndex($this->db, 'ai_predictions', 'idx_predictions_predicted_at', 'INDEX idx_predictions_predicted_at (predicted_at)');
        }

        if ($this->tableExists('ai_actions')) {
            adminEnsureIndex($this->db, 'ai_actions', 'idx_actions_zone_created_at', 'INDEX idx_actions_zone_created_at (zone_id, created_at)');
        }
    }

    public function getActiveZones(): array
    {
        if (!$this->tableExists('zones')) {
            return [];
        }

        return $this->fetchAll("SELECT id, name, latitude, longitude, total_slots, base_price_per_hour, dynamic_price_per_hour, congestion_level FROM zones WHERE status = 'active' ORDER BY id");
    }

    public function getZoneSnapshots(): array
    {
        $zones = $this->getActiveZones();
        if (!$zones) {
            return [];
        }

        $occupancyRows = $this->tableExists('parking_slots')
            ? $this->fetchAll("SELECT zone_id, COUNT(*) AS configured_slots, SUM(CASE WHEN state='occupied' THEN 1 ELSE 0 END) AS occupied_slots, SUM(CASE WHEN state='available' THEN 1 ELSE 0 END) AS available_slots, SUM(CASE WHEN state='reserved' THEN 1 ELSE 0 END) AS reserved_slots, SUM(CASE WHEN state='maintenance' OR sensor_status=0 THEN 1 ELSE 0 END) AS maintenance_slots FROM parking_slots GROUP BY zone_id")
            : [];

        $bookingRows = $this->tableExists('bookings')
            ? $this->fetchAll("SELECT zone_id, COUNT(*) AS recent_bookings, SUM(CASE WHEN status IN ('active','reserved','pending','confirmed') THEN 1 ELSE 0 END) AS active_bookings FROM bookings WHERE created_at >= :threshold GROUP BY zone_id", ['threshold' => $this->timestamp('-60 minutes')])
            : [];

        $complaintRows = $this->tableExists('complaints')
            ? $this->fetchAll("SELECT zone_id, COUNT(*) AS recent_complaints FROM complaints WHERE created_at >= :threshold GROUP BY zone_id", ['threshold' => $this->timestamp('-24 hours')])
            : [];

        $paymentRows = $this->recentPaymentsByZone(60);
        $gpsRows = $this->recentGpsByZone(10);

        $occMap = [];
        foreach ($occupancyRows as $row) {
            $occMap[(string) $row['zone_id']] = $row;
        }
        $bookingMap = [];
        foreach ($bookingRows as $row) {
            $bookingMap[(string) $row['zone_id']] = $row;
        }
        $paymentMap = [];
        foreach ($paymentRows as $row) {
            $paymentMap[(string) $row['zone_id']] = $row;
        }
        $gpsMap = [];
        foreach ($gpsRows as $row) {
            $gpsMap[(string) $row['zone_id']] = $row;
        }
        $complaintMap = [];
        foreach ($complaintRows as $row) {
            $complaintMap[(string) $row['zone_id']] = $row;
        }

        $snapshots = [];
        foreach ($zones as $zone) {
            $zoneId = (string) $zone['id'];
            $occ = $occMap[$zoneId] ?? [];
            $book = $bookingMap[$zoneId] ?? [];
            $pay = $paymentMap[$zoneId] ?? [];
            $gps = $gpsMap[$zoneId] ?? [];
            $cmp = $complaintMap[$zoneId] ?? [];

            $totalSlots = max((int) ($zone['total_slots'] ?? 0), (int) ($occ['configured_slots'] ?? 0));
            $occupied = (int) ($occ['occupied_slots'] ?? 0);
            $available = (int) ($occ['available_slots'] ?? max(0, $totalSlots - $occupied));
            $occupancyPercent = $totalSlots > 0 ? round(($occupied / $totalSlots) * 100, 2) : 0.0;

            $snapshots[$zoneId] = [
                'zone_id' => $zoneId,
                'zone_name' => (string) $zone['name'],
                'latitude' => isset($zone['latitude']) ? (float) $zone['latitude'] : null,
                'longitude' => isset($zone['longitude']) ? (float) $zone['longitude'] : null,
                'base_price' => (float) ($zone['base_price_per_hour'] ?? 0),
                'dynamic_price' => (float) ($zone['dynamic_price_per_hour'] ?? $zone['base_price_per_hour'] ?? 0),
                'stored_congestion_level' => strtolower((string) ($zone['congestion_level'] ?? 'low')),
                'total_slots' => $totalSlots,
                'occupied_slots' => $occupied,
                'available_slots' => $available,
                'reserved_slots' => (int) ($occ['reserved_slots'] ?? 0),
                'maintenance_slots' => (int) ($occ['maintenance_slots'] ?? 0),
                'occupancy_percent' => $occupancyPercent,
                'gps_density' => (int) ($gps['gps_density'] ?? 0),
                'avg_speed' => isset($gps['avg_speed']) ? round((float) $gps['avg_speed'], 2) : null,
                'recent_bookings' => round((float) ($book['recent_bookings'] ?? 0), 2),
                'active_bookings' => (int) ($book['active_bookings'] ?? 0),
                'recent_payments' => round((float) ($pay['recent_payments'] ?? 0), 2),
                'payment_amount' => round((float) ($pay['payment_amount'] ?? 0), 2),
                'recent_complaints' => (int) ($cmp['recent_complaints'] ?? 0)
            ];
        }

        return $snapshots;
    }
    private function recentPaymentsByZone(int $minutes): array
    {
        $threshold = $this->timestamp('-' . max(1, $minutes) . ' minutes');

        if ($this->tableExists('parking_payment_set') && $this->tableExists('bookings')) {
            return $this->fetchAll("SELECT b.zone_id, COUNT(*) AS recent_payments, COALESCE(SUM(pps.amount),0) AS payment_amount FROM parking_payment_set pps INNER JOIN bookings b ON b.id = pps.booking_id WHERE COALESCE(pps.payment_time, pps.created_at) >= :threshold GROUP BY b.zone_id", ['threshold' => $threshold]);
        }

        if ($this->tableExists('parking_payments') && $this->tableExists('bookings')) {
            return $this->fetchAll("SELECT b.zone_id, COUNT(*) AS recent_payments, COALESCE(SUM(pp.amount),0) AS payment_amount FROM parking_payments pp INNER JOIN bookings b ON b.id = pp.session_id WHERE pp.payment_time >= :threshold GROUP BY b.zone_id", ['threshold' => $threshold]);
        }

        return [];
    }

    private function recentGpsByZone(int $minutes): array
    {
        $threshold = $this->timestamp('-' . max(1, $minutes) . ' minutes');

        if ($this->tableExists('user_gps_logs')) {
            return $this->fetchAll("SELECT zone_id, COUNT(*) AS sample_count, COUNT(DISTINCT user_id) AS gps_density, AVG(speed) AS avg_speed FROM user_gps_logs WHERE zone_id IS NOT NULL AND consent_flag = 1 AND timestamp >= :threshold GROUP BY zone_id", ['threshold' => $threshold]);
        }

        if ($this->tableExists('user_locations')) {
            return $this->fetchAll("SELECT zone_id, COUNT(*) AS sample_count, COUNT(DISTINCT user_id) AS gps_density, AVG(speed) AS avg_speed FROM user_locations WHERE zone_id IS NOT NULL AND timestamp >= :threshold GROUP BY zone_id", ['threshold' => $threshold]);
        }

        return [];
    }

    public function historicalPattern(string $zoneId, int $dayOfWeek, int $hourOfDay): array
    {
        $pattern = ['avg_occupancy' => null, 'avg_bookings' => null, 'pattern_strength' => 0.55, 'avg_error' => null];

        if ($this->tableExists('ai_learning_data')) {
            $row = $this->fetchOne("SELECT AVG(avg_occupancy) AS avg_occupancy, AVG(total_bookings) AS avg_bookings, AVG(pattern_strength) AS pattern_strength FROM ai_learning_data WHERE zone_id = :zone_id AND day_of_week = :day_of_week AND hour_of_day = :hour_of_day AND aggregated_for >= :window_start", [
                'zone_id' => $zoneId,
                'day_of_week' => $dayOfWeek,
                'hour_of_day' => $hourOfDay,
                'window_start' => $this->now()->modify('-21 days')->format('Y-m-d')
            ]) ?: [];

            $pattern['avg_occupancy'] = isset($row['avg_occupancy']) ? (float) $row['avg_occupancy'] : null;
            $pattern['avg_bookings'] = isset($row['avg_bookings']) ? (float) $row['avg_bookings'] : null;
            $pattern['pattern_strength'] = isset($row['pattern_strength']) ? max(0.1, min(0.99, (float) $row['pattern_strength'])) : 0.55;
        }

        if ($this->tableExists('uns_feedback_loop') && $this->tableExists('uns_decisions')) {
            $errorRow = $this->fetchOne("SELECT AVG(f.error_margin) AS avg_error FROM uns_feedback_loop f INNER JOIN uns_decisions d ON d.id = f.decision_id WHERE d.zone_id = :zone_id AND f.created_at >= :threshold", [
                'zone_id' => $zoneId,
                'threshold' => $this->timestamp('-72 hours')
            ]);
            $pattern['avg_error'] = isset($errorRow['avg_error']) ? (float) $errorRow['avg_error'] : null;
        }

        return $pattern;
    }

    public function adaptiveWeights(string $zoneId): array
    {
        $weights = ['gps' => 0.34, 'booking' => 0.24, 'occupancy' => 0.30, 'payment' => 0.12];

        if (!$this->tableExists('uns_feedback_loop') || !$this->tableExists('uns_decisions')) {
            return $weights;
        }

        $row = $this->fetchOne("SELECT AVG(f.actual_occupancy_percent - f.predicted_occupancy_percent) AS occupancy_bias, AVG(f.error_margin) AS avg_error FROM uns_feedback_loop f INNER JOIN uns_decisions d ON d.id = f.decision_id WHERE d.zone_id = :zone_id AND f.created_at >= :threshold", [
            'zone_id' => $zoneId,
            'threshold' => $this->timestamp('-72 hours')
        ]) ?: [];

        $bias = (float) ($row['occupancy_bias'] ?? 0);
        $avgError = (float) ($row['avg_error'] ?? 0);

        if ($bias > 8.0) {
            $weights['occupancy'] += 0.05;
            $weights['booking'] += 0.03;
            $weights['gps'] -= 0.04;
            $weights['payment'] -= 0.04;
        } elseif ($bias < -8.0) {
            $weights['gps'] += 0.04;
            $weights['payment'] += 0.03;
            $weights['occupancy'] -= 0.05;
            $weights['booking'] -= 0.02;
        }

        if ($avgError > 18.0) {
            $weights['occupancy'] += 0.02;
            $weights['gps'] += 0.02;
            $weights['booking'] -= 0.02;
            $weights['payment'] -= 0.02;
        }

        foreach ($weights as $key => $weight) {
            $weights[$key] = max(0.05, min(0.65, $weight));
        }
        $sum = array_sum($weights);
        foreach ($weights as $key => $weight) {
            $weights[$key] = round($weight / $sum, 4);
        }
        return $weights;
    }

    public function buildDecision(string $zoneId, array $snapshot, array $memory, array $anomalies): array
    {
        $weights = $this->adaptiveWeights($zoneId);

        $gpsDensity = (int) ($snapshot['gps_density'] ?? 0);
        $bookingRate = (float) ($snapshot['recent_bookings'] ?? 0);
        $occupancy = (float) ($snapshot['occupancy_percent'] ?? 0);
        $paymentRate = (float) ($snapshot['recent_payments'] ?? 0);
        $avgSpeed = isset($snapshot['avg_speed']) ? (float) $snapshot['avg_speed'] : null;

        $gpsScore = min(100.0, $gpsDensity * 10.0);
        $bookingScore = min(100.0, $bookingRate * 12.0);
        $occupancyScore = min(100.0, max($occupancy, (float) ($memory['avg_occupancy'] ?? $occupancy)));
        $paymentScore = min(100.0, ($paymentRate * 14.0) + min(25.0, ((float) ($snapshot['payment_amount'] ?? 0)) / 20.0));
        $speedPenalty = $avgSpeed === null ? 45.0 : max(0.0, 100.0 - min(100.0, $avgSpeed * 3.8));
        $anomalyBoost = count($anomalies) * 5.5;

        $score = (($gpsScore * $weights['gps']) + ($bookingScore * $weights['booking']) + ($occupancyScore * $weights['occupancy']) + ($paymentScore * $weights['payment']) + ($speedPenalty * 0.08)) + $anomalyBoost;
        $score = round(max(1.0, min(99.0, $score)), 2);

        $predictedOccupancy = round(min(99.0, max(3.0, ($occupancy * 0.62) + ($gpsScore * 0.18) + ($bookingScore * 0.14) + ($paymentScore * 0.06))), 2);

        $level = 'low';
        if ($score >= 86 || $predictedOccupancy >= 92) {
            $level = 'critical';
        } elseif ($score >= 70 || $predictedOccupancy >= 82) {
            $level = 'high';
        } elseif ($score >= 48 || $predictedOccupancy >= 62) {
            $level = 'medium';
        }

        $dataCoverage = 0.52 + ($gpsDensity > 0 ? 0.10 : 0.0) + ($bookingRate > 0 ? 0.10 : 0.0) + ($paymentRate > 0 ? 0.08 : 0.0) + ($avgSpeed !== null ? 0.08 : 0.0);
        $dataCoverage -= min(0.12, (count($anomalies) * 0.025));
        $confidence = round(max(0.45, min(0.97, $dataCoverage)), 4);

        return [
            'zone_id' => $zoneId,
            'zone_name' => $snapshot['zone_name'] ?? $zoneId,
            'congestion_level' => $level,
            'congestion_score' => $score,
            'confidence_score' => $confidence,
            'predicted_occupancy_percent' => $predictedOccupancy,
            'gps_density' => $gpsDensity,
            'booking_rate_per_hour' => round($bookingRate, 2),
            'slot_occupancy_percent' => round($occupancy, 2),
            'payment_rate_per_hour' => round($paymentRate, 2),
            'avg_vehicle_speed' => $avgSpeed,
            'recommended_actions' => $this->recommendedActions($snapshot, $level, $predictedOccupancy, $anomalies),
            'anomaly_flags' => array_values($anomalies),
            'weights' => $weights
        ];
    }

    private function recommendedActions(array $snapshot, string $level, float $predictedOccupancy, array $anomalies): array
    {
        $actions = [];
        if (in_array($level, ['high', 'critical'], true)) {
            $actions[] = ['type' => 'update_zone_pricing', 'priority' => 'high', 'details' => ['price_multiplier' => $level === 'critical' ? 1.55 : 1.28]];
            $actions[] = ['type' => 'trigger_alert', 'priority' => 'high', 'details' => ['title' => 'Congestion escalation detected', 'message' => sprintf('Projected occupancy %.1f%% in %s.', $predictedOccupancy, (string) ($snapshot['zone_name'] ?? 'zone'))]];
            $actions[] = ['type' => 'suggest_rerouting', 'priority' => 'high', 'details' => ['reason' => 'Driver diversion required to protect zone throughput.']];
        } elseif ($level === 'medium') {
            $actions[] = ['type' => 'broadcast_advisory', 'priority' => 'medium', 'details' => ['message' => 'Medium congestion expected.']];
        } else {
            $basePrice = (float) ($snapshot['base_price'] ?? 0);
            $dynamic = (float) ($snapshot['dynamic_price'] ?? $basePrice);
            if ($dynamic > ($basePrice * 1.1)) {
                $actions[] = ['type' => 'normalize_zone_pricing', 'priority' => 'info', 'details' => ['target_price' => round($basePrice, 2)]];
            }
        }

        if ($anomalies) {
            $actions[] = ['type' => 'dispatch_field_check', 'priority' => 'medium', 'details' => ['anomalies' => array_values($anomalies)]];
        }

        return $actions;
    }
    public function persistDecision(string $runId, array $decision, int $windowMinutes = 30): int
    {
        $predictionFor = $this->now()->modify('+' . max(5, $windowMinutes) . ' minutes')->format('Y-m-d H:i:s');

        $this->execute("INSERT INTO uns_decisions (run_id, zone_id, decision_timestamp, predicted_for, congestion_level, confidence_score, congestion_score, predicted_occupancy_percent, gps_density, booking_rate_per_hour, slot_occupancy_percent, payment_rate_per_hour, recommended_actions, anomaly_flags, action_status) VALUES (:run_id, :zone_id, :decision_timestamp, :predicted_for, :congestion_level, :confidence_score, :congestion_score, :predicted_occupancy_percent, :gps_density, :booking_rate_per_hour, :slot_occupancy_percent, :payment_rate_per_hour, :recommended_actions, :anomaly_flags, 'pending')", [
            'run_id' => $runId,
            'zone_id' => $decision['zone_id'],
            'decision_timestamp' => $this->timestamp(),
            'predicted_for' => $predictionFor,
            'congestion_level' => $decision['congestion_level'],
            'confidence_score' => $decision['confidence_score'],
            'congestion_score' => $decision['congestion_score'],
            'predicted_occupancy_percent' => $decision['predicted_occupancy_percent'],
            'gps_density' => $decision['gps_density'],
            'booking_rate_per_hour' => $decision['booking_rate_per_hour'],
            'slot_occupancy_percent' => $decision['slot_occupancy_percent'],
            'payment_rate_per_hour' => $decision['payment_rate_per_hour'],
            'recommended_actions' => json_encode($decision['recommended_actions'] ?? [], JSON_UNESCAPED_SLASHES),
            'anomaly_flags' => json_encode($decision['anomaly_flags'] ?? [], JSON_UNESCAPED_SLASHES)
        ]);

        $decisionId = (int) $this->db->lastInsertId();

        $this->upsertPrediction((string) $decision['zone_id'], 'uns_congestion_forecast', $windowMinutes, $predictionFor, (float) $decision['confidence_score'], (int) round((float) $decision['predicted_occupancy_percent']), (string) $decision['congestion_level'], [
            'gps_density' => (int) $decision['gps_density'],
            'parking_occupancy' => (float) $decision['slot_occupancy_percent'],
            'booking_rate' => (float) $decision['booking_rate_per_hour'],
            'avg_vehicle_speed' => isset($decision['avg_vehicle_speed']) ? (float) $decision['avg_vehicle_speed'] : null
        ]);

        $normalizedLevel = $decision['congestion_level'] === 'critical' ? 'high' : (string) $decision['congestion_level'];
        $this->recordZoneCongestion((string) $decision['zone_id'], (int) round((float) $decision['congestion_score']), $normalizedLevel, 'agentic_uns_decision');

        return $decisionId;
    }

    public function upsertPrediction(string $zoneId, string $predictionType, int $predictionWindowMinutes, string $predictionFor, float $confidence, int $occupancyPercent, string $congestionLevel, array $inputs = []): void
    {
        if (!$this->tableExists('ai_predictions')) {
            return;
        }

        $existing = $this->fetchOne('SELECT id FROM ai_predictions WHERE zone_id = :zone_id AND prediction_type = :prediction_type AND prediction_window_minutes = :prediction_window_minutes LIMIT 1', [
            'zone_id' => $zoneId,
            'prediction_type' => $predictionType,
            'prediction_window_minutes' => $predictionWindowMinutes
        ]);

        $params = [
            'prediction_for' => $predictionFor,
            'confidence_score' => $confidence,
            'predicted_occupancy_percent' => $occupancyPercent,
            'predicted_congestion_level' => strtolower($congestionLevel),
            'gps_density_input' => $inputs['gps_density'] ?? null,
            'parking_occupancy_input' => $inputs['parking_occupancy'] ?? null,
            'booking_rate_input' => $inputs['booking_rate'] ?? null,
            'avg_vehicle_speed_input' => $inputs['avg_vehicle_speed'] ?? null,
            'predicted_at' => $this->timestamp()
        ];

        if ($existing) {
            $this->execute('UPDATE ai_predictions SET prediction_for = :prediction_for, confidence_score = :confidence_score, predicted_occupancy_percent = :predicted_occupancy_percent, predicted_congestion_level = :predicted_congestion_level, gps_density_input = :gps_density_input, parking_occupancy_input = :parking_occupancy_input, booking_rate_input = :booking_rate_input, avg_vehicle_speed_input = :avg_vehicle_speed_input, predicted_at = :predicted_at WHERE id = :id', $params + ['id' => $existing['id']]);
            return;
        }

        $this->execute('INSERT INTO ai_predictions (id, prediction_type, zone_id, predicted_at, prediction_for, prediction_window_minutes, confidence_score, predicted_occupancy_percent, predicted_congestion_level, gps_density_input, parking_occupancy_input, booking_rate_input, avg_vehicle_speed_input) VALUES (:id, :prediction_type, :zone_id, :predicted_at, :prediction_for, :prediction_window_minutes, :confidence_score, :predicted_occupancy_percent, :predicted_congestion_level, :gps_density_input, :parking_occupancy_input, :booking_rate_input, :avg_vehicle_speed_input)', $params + [
            'id' => $this->uuid(),
            'prediction_type' => $predictionType,
            'zone_id' => $zoneId,
            'prediction_window_minutes' => $predictionWindowMinutes
        ]);
    }

    public function recordZoneCongestion(string $zoneId, int $density, string $level, string $source = 'agentic_uns'): void
    {
        if (!$this->tableExists('zone_congestion')) {
            return;
        }

        $timestamp = $this->timestamp();
        $this->execute('INSERT INTO zone_congestion (id, zone_id, density, congestion_level, source, timestamp) VALUES (:id, :zone_id, :density, :congestion_level, :source, :timestamp)', [
            'id' => $this->uuid(),
            'zone_id' => $zoneId,
            'density' => max(0, min(100, $density)),
            'congestion_level' => strtolower($level),
            'source' => $source,
            'timestamp' => $timestamp
        ]);

        if ($this->tableExists('zones')) {
            $this->execute('UPDATE zones SET congestion_level = :congestion_level, updated_at = :updated_at WHERE id = :zone_id', [
                'zone_id' => $zoneId,
                'congestion_level' => ucfirst(strtolower($level)),
                'updated_at' => $timestamp
            ]);
        }
    }

    public function logAgent(string $runId, string $agentName, string $eventType, array $payload = [], ?string $zoneId = null, string $severity = 'info'): void
    {
        if (!$this->tableExists('uns_agent_logs')) {
            return;
        }

        $this->execute('INSERT INTO uns_agent_logs (run_id, agent_name, zone_id, event_type, severity, payload_json, created_at) VALUES (:run_id, :agent_name, :zone_id, :event_type, :severity, :payload_json, :created_at)', [
            'run_id' => $runId,
            'agent_name' => $agentName,
            'zone_id' => $zoneId,
            'event_type' => $eventType,
            'severity' => $severity,
            'payload_json' => json_encode($payload, JSON_UNESCAPED_SLASHES),
            'created_at' => $this->timestamp()
        ]);
    }

    public function recordIncident(?string $zoneId, string $description, string $severity, string $incidentType, string $createdBy = 'agentic_uns'): bool
    {
        if (!$this->tableExists('traffic_incidents')) {
            return false;
        }

        $existing = $this->fetchOne("SELECT id FROM traffic_incidents WHERE ((zone_id = :zone_id_match) OR (zone_id IS NULL AND :zone_id_null IS NULL)) AND incident_type = :incident_type AND timestamp >= :threshold LIMIT 1", [
            'zone_id_match' => $zoneId,
            'zone_id_null' => $zoneId,
            'incident_type' => $incidentType,
            'threshold' => $this->timestamp('-25 minutes')
        ]);
        if ($existing) {
            return false;
        }

        $this->execute('INSERT INTO traffic_incidents (id, zone_id, description, severity, incident_type, created_by, timestamp) VALUES (:id, :zone_id, :description, :severity, :incident_type, :created_by, :timestamp)', [
            'id' => $this->uuid(),
            'zone_id' => $zoneId,
            'description' => $description,
            'severity' => $severity,
            'incident_type' => $incidentType,
            'created_by' => $createdBy,
            'timestamp' => $this->timestamp()
        ]);
        return true;
    }

    public function recordAlert(string $alertType, string $severity, ?string $zoneId, string $title, string $message, string $status = 'active'): bool
    {
        if (!$this->tableExists('alerts')) {
            return false;
        }

        $existing = $this->fetchOne("SELECT id FROM alerts WHERE alert_type = :alert_type AND ((zone_id = :zone_id_match) OR (zone_id IS NULL AND :zone_id_null IS NULL)) AND title = :title AND status = 'active' AND created_at >= :threshold LIMIT 1", [
            'alert_type' => $alertType,
            'zone_id_match' => $zoneId,
            'zone_id_null' => $zoneId,
            'title' => $title,
            'threshold' => $this->timestamp('-20 minutes')
        ]);
        if ($existing) {
            return false;
        }

        $this->execute('INSERT INTO alerts (id, alert_type, severity, zone_id, title, message, status, created_at) VALUES (:id, :alert_type, :severity, :zone_id, :title, :message, :status, :created_at)', [
            'id' => $this->uuid(),
            'alert_type' => $alertType,
            'severity' => $severity,
            'zone_id' => $zoneId,
            'title' => $title,
            'message' => $message,
            'status' => $status,
            'created_at' => $this->timestamp()
        ]);
        return true;
    }

    public function recordAction(string $actionType, ?string $zoneId, string $description, string $triggeredBy, string $status = 'executed'): bool
    {
        if (!$this->tableExists('ai_actions')) {
            return false;
        }

        $this->execute('INSERT INTO ai_actions (id, action_type, zone_id, action_description, triggered_by, status, executed_at, created_at) VALUES (:id, :action_type, :zone_id, :action_description, :triggered_by, :status, :executed_at, :created_at)', [
            'id' => $this->uuid(),
            'action_type' => $actionType,
            'zone_id' => $zoneId,
            'action_description' => $description,
            'triggered_by' => $triggeredBy,
            'status' => $status,
            'executed_at' => $this->timestamp(),
            'created_at' => $this->timestamp()
        ]);
        return true;
    }
    public function latestCongestionRows(): array
    {
        if (!$this->tableExists('zone_congestion')) {
            return [];
        }

        $rows = $this->fetchAll('SELECT zc.* FROM zone_congestion zc INNER JOIN (SELECT zone_id, MAX(timestamp) AS latest_ts FROM zone_congestion GROUP BY zone_id) latest ON latest.zone_id = zc.zone_id AND latest.latest_ts = zc.timestamp');
        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['zone_id']] = $row;
        }
        return $map;
    }

    public function getLatestPredictions(?string $zoneId = null, int $hoursAhead = 3): array
    {
        if (!$this->tableExists('ai_predictions')) {
            return [];
        }

        $currentTime = $this->timestamp();
        $upperBound = $this->timestamp('+' . max(1, $hoursAhead) . ' hours');

        $params = ['inner_current_time' => $currentTime, 'inner_upper_bound' => $upperBound, 'outer_current_time' => $currentTime, 'outer_upper_bound' => $upperBound];
        $latestSubquery = 'SELECT zone_id, prediction_window_minutes, MAX(predicted_at) AS latest_predicted_at FROM ai_predictions WHERE prediction_for >= :inner_current_time AND prediction_for <= :inner_upper_bound';

        if ($zoneId) {
            $latestSubquery .= ' AND zone_id = :inner_zone_id';
            $params['inner_zone_id'] = $zoneId;
            $params['outer_zone_id'] = $zoneId;
        }

        $latestSubquery .= ' GROUP BY zone_id, prediction_window_minutes';
        $sql = 'SELECT ap.* FROM ai_predictions ap INNER JOIN (' . $latestSubquery . ') latest ON latest.zone_id = ap.zone_id AND latest.prediction_window_minutes = ap.prediction_window_minutes AND latest.latest_predicted_at = ap.predicted_at WHERE ap.prediction_for >= :outer_current_time AND ap.prediction_for <= :outer_upper_bound';
        if ($zoneId) {
            $sql .= ' AND ap.zone_id = :outer_zone_id';
        }
        $sql .= ' ORDER BY ap.zone_id, ap.prediction_window_minutes';

        return $this->fetchAll($sql, $params);
    }

    public function getRecentDecisions(int $limit = 20, ?string $zoneId = null): array
    {
        if (!$this->tableExists('uns_decisions')) {
            return [];
        }

        $sql = 'SELECT * FROM uns_decisions WHERE 1 = 1';
        $params = [];
        if ($zoneId) {
            $sql .= ' AND zone_id = :zone_id';
            $params['zone_id'] = $zoneId;
        }
        $sql .= ' ORDER BY decision_timestamp DESC LIMIT ' . max(1, min(200, $limit));
        return $this->fetchAll($sql, $params);
    }

    public function getPendingRunDecisions(string $runId): array
    {
        if (!$this->tableExists('uns_decisions')) {
            return [];
        }
        return $this->fetchAll("SELECT * FROM uns_decisions WHERE run_id = :run_id AND action_status = 'pending' ORDER BY id ASC", ['run_id' => $runId]);
    }

    public function markDecisionStatus(int $decisionId, string $status, string $notes = ''): void
    {
        if (!$this->tableExists('uns_decisions')) {
            return;
        }
        $normalized = in_array($status, ['pending', 'executed', 'failed', 'skipped'], true) ? $status : 'pending';
        $this->execute('UPDATE uns_decisions SET action_status = :status, execution_notes = :notes, updated_at = :updated_at WHERE id = :id', [
            'status' => $normalized,
            'notes' => $notes,
            'updated_at' => $this->timestamp(),
            'id' => $decisionId
        ]);
    }

    public function findAlternativeZone(string $excludedZoneId): ?array
    {
        $snapshots = $this->getZoneSnapshots();
        $latestDecisions = [];
        foreach ($this->getRecentDecisions(120) as $decision) {
            $zoneId = (string) ($decision['zone_id'] ?? '');
            if ($zoneId !== '' && !isset($latestDecisions[$zoneId])) {
                $latestDecisions[$zoneId] = $decision;
            }
        }

        $candidates = [];
        foreach ($snapshots as $zoneId => $snapshot) {
            if ($zoneId === $excludedZoneId || (int) ($snapshot['available_slots'] ?? 0) <= 0) {
                continue;
            }

            $decision = $latestDecisions[$zoneId] ?? null;
            $predicted = strtolower((string) ($decision['congestion_level'] ?? $snapshot['stored_congestion_level'] ?? 'low'));
            $penalty = ['low' => 0, 'medium' => 12, 'high' => 28, 'critical' => 40];
            $score = (((int) $snapshot['available_slots']) * 3.5) + max(0, 100 - (float) $snapshot['occupancy_percent']) - ($penalty[$predicted] ?? 16);

            $candidates[] = [
                'zone_id' => $zoneId,
                'name' => (string) ($snapshot['zone_name'] ?? $zoneId),
                'available_slots' => (int) ($snapshot['available_slots'] ?? 0),
                'occupancy_percent' => round((float) ($snapshot['occupancy_percent'] ?? 0), 2),
                'predicted_congestion_level' => strtoupper($predicted),
                'dynamic_price' => round((float) ($snapshot['dynamic_price'] ?? 0), 2),
                'route_score' => round($score, 2)
            ];
        }

        usort($candidates, static fn(array $a, array $b): int => $b['route_score'] <=> $a['route_score']);
        return $candidates[0] ?? null;
    }

    public function learningCandidates(int $limit = 40): array
    {
        if (!$this->tableExists('uns_decisions')) {
            return [];
        }

        return $this->fetchAll("SELECT d.* FROM uns_decisions d WHERE d.predicted_for <= :threshold AND NOT EXISTS (SELECT 1 FROM uns_feedback_loop f WHERE f.decision_id = d.id) ORDER BY d.predicted_for ASC LIMIT " . max(1, min(200, $limit)), ['threshold' => $this->timestamp('-15 minutes')]);
    }

    public function actualOutcomeForZone(string $zoneId): array
    {
        $snapshot = $this->getZoneSnapshots()[$zoneId] ?? ['occupancy_percent' => 0, 'gps_density' => 0, 'recent_bookings' => 0];
        $latest = $this->latestCongestionRows();

        $level = strtolower((string) ($latest[$zoneId]['congestion_level'] ?? 'low'));
        $occupancy = (float) ($snapshot['occupancy_percent'] ?? 0);
        if ($level === 'low') {
            if ($occupancy >= 90) {
                $level = 'critical';
            } elseif ($occupancy >= 80) {
                $level = 'high';
            } elseif ($occupancy >= 60) {
                $level = 'medium';
            }
        }

        return [
            'actual_congestion_level' => $level,
            'actual_occupancy_percent' => round($occupancy, 2),
            'gps_density' => (int) ($snapshot['gps_density'] ?? 0),
            'booking_rate_per_hour' => round((float) ($snapshot['recent_bookings'] ?? 0), 2)
        ];
    }

    public function hasFeedbackForDecision(int $decisionId): bool
    {
        if (!$this->tableExists('uns_feedback_loop')) {
            return false;
        }
        return $this->fetchOne('SELECT id FROM uns_feedback_loop WHERE decision_id = :decision_id LIMIT 1', ['decision_id' => $decisionId]) !== null;
    }

    public function recordFeedback(array $decision, array $actual): ?array
    {
        if (!$this->tableExists('uns_feedback_loop')) {
            return null;
        }

        $decisionId = (int) ($decision['id'] ?? 0);
        if ($decisionId <= 0 || $this->hasFeedbackForDecision($decisionId)) {
            return null;
        }

        $predOcc = (float) ($decision['predicted_occupancy_percent'] ?? 0);
        $actOcc = (float) ($actual['actual_occupancy_percent'] ?? 0);
        $error = round(abs($actOcc - $predOcc), 2);
        $confidence = (float) ($decision['confidence_score'] ?? 0.5);
        $reinforcement = round(max(0.0, min(1.0, 1.0 - ($error / 100.0))) * (0.4 + ($confidence * 0.6)), 4);

        $weightAdjustment = [
            'gps_bias' => round(((int) ($actual['gps_density'] ?? 0)) - ((int) ($decision['gps_density'] ?? 0)), 2),
            'booking_bias' => round(((float) ($actual['booking_rate_per_hour'] ?? 0)) - ((float) ($decision['booking_rate_per_hour'] ?? 0)), 2),
            'occupancy_bias' => round($actOcc - $predOcc, 2)
        ];

        $this->execute('INSERT INTO uns_feedback_loop (decision_id, zone_id, evaluation_timestamp, predicted_congestion_level, actual_congestion_level, predicted_occupancy_percent, actual_occupancy_percent, error_margin, confidence_score, reinforcement_score, weight_adjustment_json, notes, created_at) VALUES (:decision_id, :zone_id, :evaluation_timestamp, :predicted_congestion_level, :actual_congestion_level, :predicted_occupancy_percent, :actual_occupancy_percent, :error_margin, :confidence_score, :reinforcement_score, :weight_adjustment_json, :notes, :created_at)', [
            'decision_id' => $decisionId,
            'zone_id' => $decision['zone_id'],
            'evaluation_timestamp' => $this->timestamp(),
            'predicted_congestion_level' => $decision['congestion_level'],
            'actual_congestion_level' => $actual['actual_congestion_level'],
            'predicted_occupancy_percent' => $predOcc,
            'actual_occupancy_percent' => $actOcc,
            'error_margin' => $error,
            'confidence_score' => $confidence,
            'reinforcement_score' => $reinforcement,
            'weight_adjustment_json' => json_encode($weightAdjustment, JSON_UNESCAPED_SLASHES),
            'notes' => $error > 20 ? 'High prediction error observed; adaptive reweighting suggested.' : 'Prediction within acceptable bounds.',
            'created_at' => $this->timestamp()
        ]);

        return ['decision_id' => $decisionId, 'zone_id' => $decision['zone_id'], 'error_margin' => $error, 'reinforcement_score' => $reinforcement, 'predicted_congestion_level' => $decision['congestion_level'], 'actual_congestion_level' => $actual['actual_congestion_level'], 'weight_adjustment' => $weightAdjustment];
    }

    public function getRecentIncidents(?string $zoneId = null, int $limit = 20): array
    {
        if (!$this->tableExists('traffic_incidents')) {
            return [];
        }
        $sql = 'SELECT * FROM traffic_incidents WHERE 1 = 1';
        $params = [];
        if ($zoneId) {
            $sql .= ' AND zone_id = :zone_id';
            $params['zone_id'] = $zoneId;
        }
        $sql .= ' ORDER BY timestamp DESC LIMIT ' . max(1, min(200, $limit));
        return $this->fetchAll($sql, $params);
    }

    public function getRecentActions(?string $zoneId = null, int $limit = 20): array
    {
        if (!$this->tableExists('ai_actions')) {
            return [];
        }
        $sql = 'SELECT * FROM ai_actions WHERE 1 = 1';
        $params = [];
        if ($zoneId) {
            $sql .= ' AND zone_id = :zone_id';
            $params['zone_id'] = $zoneId;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . max(1, min(200, $limit));
        return $this->fetchAll($sql, $params);
    }

    public function getActiveAlerts(?string $zoneId = null, int $limit = 20): array
    {
        if (!$this->tableExists('alerts')) {
            return [];
        }
        $sql = "SELECT * FROM alerts WHERE status = 'active'";
        $params = [];
        if ($zoneId) {
            $sql .= ' AND zone_id = :zone_id';
            $params['zone_id'] = $zoneId;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . max(1, min(200, $limit));
        return $this->fetchAll($sql, $params);
    }

    public function getRecentFeedback(int $limit = 50, ?string $zoneId = null): array
    {
        if (!$this->tableExists('uns_feedback_loop')) {
            return [];
        }
        $sql = 'SELECT * FROM uns_feedback_loop WHERE 1 = 1';
        $params = [];
        if ($zoneId) {
            $sql .= ' AND zone_id = :zone_id';
            $params['zone_id'] = $zoneId;
        }
        $sql .= ' ORDER BY created_at DESC LIMIT ' . max(1, min(500, $limit));
        return $this->fetchAll($sql, $params);
    }

    public function decisionHealthSummary(): array
    {
        if (!$this->tableExists('uns_decisions')) {
            return ['decision_count_24h' => 0, 'high_or_critical_24h' => 0, 'pending_actions' => 0, 'avg_confidence_24h' => 0.0, 'avg_error_24h' => 0.0, 'agent_events_1h' => 0];
        }

        $decision = $this->fetchOne("SELECT COUNT(*) AS decision_count_24h, SUM(CASE WHEN congestion_level IN ('high','critical') THEN 1 ELSE 0 END) AS high_or_critical_24h, SUM(CASE WHEN action_status = 'pending' THEN 1 ELSE 0 END) AS pending_actions, AVG(confidence_score) AS avg_confidence_24h FROM uns_decisions WHERE created_at >= :threshold", ['threshold' => $this->timestamp('-24 hours')]) ?: [];
        $avgError = 0.0;
        if ($this->tableExists('uns_feedback_loop')) {
            $errorRow = $this->fetchOne('SELECT AVG(error_margin) AS avg_error_24h FROM uns_feedback_loop WHERE created_at >= :threshold', ['threshold' => $this->timestamp('-24 hours')]);
            $avgError = round((float) ($errorRow['avg_error_24h'] ?? 0), 2);
        }
        $eventCount = 0;
        if ($this->tableExists('uns_agent_logs')) {
            $eventRow = $this->fetchOne('SELECT COUNT(*) AS total FROM uns_agent_logs WHERE created_at >= :threshold', ['threshold' => $this->timestamp('-60 minutes')]);
            $eventCount = (int) ($eventRow['total'] ?? 0);
        }

        return [
            'decision_count_24h' => (int) ($decision['decision_count_24h'] ?? 0),
            'high_or_critical_24h' => (int) ($decision['high_or_critical_24h'] ?? 0),
            'pending_actions' => (int) ($decision['pending_actions'] ?? 0),
            'avg_confidence_24h' => round((float) ($decision['avg_confidence_24h'] ?? 0), 4),
            'avg_error_24h' => $avgError,
            'agent_events_1h' => $eventCount
        ];
    }
}



