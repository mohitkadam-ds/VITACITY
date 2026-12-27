-- Agentic UNS upgrade migration
-- Adds required GPS stream and agentic learning tables.

CREATE TABLE IF NOT EXISTS user_gps_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(50) NOT NULL,
    latitude DECIMAL(10, 7) NOT NULL,
    longitude DECIMAL(10, 7) NOT NULL,
    speed DECIMAL(6, 2) DEFAULT NULL,
    zone_id VARCHAR(10) DEFAULT NULL,
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    consent_flag TINYINT(1) NOT NULL DEFAULT 1,
    INDEX idx_user_gps_logs_user_time (user_id, timestamp),
    INDEX idx_user_gps_logs_zone_time (zone_id, timestamp),
    INDEX idx_user_gps_logs_geo_time (latitude, longitude, timestamp),
    INDEX idx_user_gps_logs_consent_time (consent_flag, timestamp)
);

CREATE TABLE IF NOT EXISTS uns_agent_logs (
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
    INDEX idx_uns_agent_logs_zone_time (zone_id, created_at)
);

CREATE TABLE IF NOT EXISTS uns_decisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    run_id CHAR(36) NOT NULL,
    zone_id VARCHAR(10) NOT NULL,
    decision_timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    predicted_for DATETIME NOT NULL,
    congestion_level ENUM('low','medium','high','critical') NOT NULL DEFAULT 'low',
    confidence_score DECIMAL(5, 4) NOT NULL DEFAULT 0.0000,
    congestion_score DECIMAL(6, 2) NOT NULL DEFAULT 0.00,
    predicted_occupancy_percent DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    gps_density INT NOT NULL DEFAULT 0,
    booking_rate_per_hour DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
    slot_occupancy_percent DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    payment_rate_per_hour DECIMAL(8, 2) NOT NULL DEFAULT 0.00,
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
);

CREATE TABLE IF NOT EXISTS uns_feedback_loop (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    decision_id BIGINT UNSIGNED NOT NULL,
    zone_id VARCHAR(10) NOT NULL,
    evaluation_timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    predicted_congestion_level ENUM('low','medium','high','critical') NOT NULL,
    actual_congestion_level ENUM('low','medium','high','critical') NOT NULL,
    predicted_occupancy_percent DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    actual_occupancy_percent DECIMAL(5, 2) NOT NULL DEFAULT 0.00,
    error_margin DECIMAL(6, 2) NOT NULL DEFAULT 0.00,
    confidence_score DECIMAL(5, 4) NOT NULL DEFAULT 0.0000,
    reinforcement_score DECIMAL(6, 4) NOT NULL DEFAULT 0.0000,
    weight_adjustment_json JSON DEFAULT NULL,
    notes TEXT DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_uns_feedback_decision FOREIGN KEY (decision_id) REFERENCES uns_decisions(id) ON DELETE CASCADE,
    UNIQUE KEY uq_uns_feedback_decision (decision_id),
    INDEX idx_uns_feedback_zone_time (zone_id, evaluation_timestamp),
    INDEX idx_uns_feedback_reinforcement (reinforcement_score, created_at)
);

ALTER TABLE ai_predictions ADD COLUMN IF NOT EXISTS prediction_window_minutes INT NULL AFTER prediction_for;
ALTER TABLE ai_predictions ADD COLUMN IF NOT EXISTS gps_density_input INT NULL AFTER prediction_window_minutes;
ALTER TABLE ai_predictions ADD COLUMN IF NOT EXISTS parking_occupancy_input DECIMAL(5,2) NULL AFTER gps_density_input;
ALTER TABLE ai_predictions ADD COLUMN IF NOT EXISTS booking_rate_input DECIMAL(8,2) NULL AFTER parking_occupancy_input;
ALTER TABLE ai_predictions ADD COLUMN IF NOT EXISTS avg_vehicle_speed_input DECIMAL(6,2) NULL AFTER booking_rate_input;

CREATE UNIQUE INDEX IF NOT EXISTS idx_predictions_zone_window ON ai_predictions(zone_id, prediction_type, prediction_window_minutes);
CREATE INDEX IF NOT EXISTS idx_predictions_prediction_for ON ai_predictions(prediction_for);
CREATE INDEX IF NOT EXISTS idx_predictions_predicted_at ON ai_predictions(predicted_at);
