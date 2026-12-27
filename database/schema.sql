-- VITACITY DATABASE SCHEMA
-- MySQL 8+ compatible

CREATE TABLE IF NOT EXISTS users (
    id CHAR(36) PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    full_name VARCHAR(255) NOT NULL,
    phone VARCHAR(20) NOT NULL UNIQUE,
    password_hash VARCHAR(255) DEFAULT NULL,
    emergency_contact_name VARCHAR(255) DEFAULT NULL,
    emergency_contact_phone VARCHAR(20) DEFAULT NULL,
    role ENUM('user','admin') NOT NULL DEFAULT 'user',
    reward_points INT NOT NULL DEFAULT 0,
    tier VARCHAR(50) NOT NULL DEFAULT 'Bronze',
    status VARCHAR(50) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS zones (
    id VARCHAR(10) PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    latitude DECIMAL(10, 8) NOT NULL,
    longitude DECIMAL(11, 8) NOT NULL,
    total_slots INT NOT NULL,
    base_price_per_hour DECIMAL(10, 2) NOT NULL,
    dynamic_price_per_hour DECIMAL(10, 2) DEFAULT NULL,
    congestion_level VARCHAR(50) NOT NULL DEFAULT 'Low',
    rating DECIMAL(3, 2) NOT NULL DEFAULT 4.00,
    status VARCHAR(50) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS parking_slots (
    id VARCHAR(50) PRIMARY KEY,
    zone_id VARCHAR(10) NOT NULL,
    slot_number INT NOT NULL,
    slot_type VARCHAR(50) NOT NULL DEFAULT 'Standard',
    state VARCHAR(50) NOT NULL DEFAULT 'available',
    sensor_status TINYINT(1) NOT NULL DEFAULT 1,
    qr_code VARCHAR(100) DEFAULT NULL UNIQUE,
    last_occupied_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_slots_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS vehicles (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    license_plate VARCHAR(20) NOT NULL UNIQUE,
    vehicle_number VARCHAR(20) DEFAULT NULL,
    vehicle_type VARCHAR(50) NOT NULL,
    model VARCHAR(100) DEFAULT NULL,
    color VARCHAR(50) DEFAULT NULL,
    qr_code VARCHAR(100) DEFAULT NULL UNIQUE,
    qr_code_path VARCHAR(255) DEFAULT NULL,
    total_trips INT NOT NULL DEFAULT 0,
    status VARCHAR(50) NOT NULL DEFAULT 'active',
    registered_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_vehicles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS bookings (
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
    hourly_rate DECIMAL(10, 2) NOT NULL,
    total_cost DECIMAL(10, 2) DEFAULT NULL,
    payment_status VARCHAR(50) NOT NULL DEFAULT 'pending',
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
);

CREATE TABLE IF NOT EXISTS complaints (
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
    ai_category VARCHAR(100) DEFAULT NULL,
    ai_priority VARCHAR(50) DEFAULT NULL,
    requires_maintenance TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_complaints_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_complaints_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE CASCADE,
    CONSTRAINT fk_complaints_slot FOREIGN KEY (slot_id) REFERENCES parking_slots(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS complaint_patterns (
    id CHAR(36) PRIMARY KEY,
    zone_id VARCHAR(10) DEFAULT NULL,
    slot_id VARCHAR(50) DEFAULT NULL,
    complaint_type VARCHAR(100) DEFAULT NULL,
    occurrence_count INT NOT NULL DEFAULT 1,
    last_occurrence DATETIME DEFAULT NULL,
    pattern_detected TINYINT(1) NOT NULL DEFAULT 0,
    maintenance_required TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS ai_predictions (
    id CHAR(36) PRIMARY KEY,
    prediction_type VARCHAR(100) NOT NULL,
    zone_id VARCHAR(10) DEFAULT NULL,
    predicted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    prediction_for DATETIME NOT NULL,
    confidence_score DECIMAL(5, 4) DEFAULT NULL,
    predicted_occupancy_percent INT DEFAULT NULL,
    predicted_congestion_level VARCHAR(50) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_predictions_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS ai_actions (
    id CHAR(36) PRIMARY KEY,
    action_type VARCHAR(100) NOT NULL,
    zone_id VARCHAR(10) DEFAULT NULL,
    action_description TEXT NOT NULL,
    triggered_by VARCHAR(100) DEFAULT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'pending',
    executed_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_actions_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS ai_learning_data (
    id CHAR(36) PRIMARY KEY,
    zone_id VARCHAR(10) DEFAULT NULL,
    day_of_week INT DEFAULT NULL,
    hour_of_day INT DEFAULT NULL,
    is_weekend TINYINT(1) NOT NULL DEFAULT 0,
    avg_occupancy DECIMAL(5, 2) DEFAULT NULL,
    avg_duration_minutes INT DEFAULT NULL,
    total_bookings INT NOT NULL DEFAULT 0,
    total_complaints INT NOT NULL DEFAULT 0,
    pattern_strength DECIMAL(5, 4) DEFAULT NULL,
    aggregated_for DATE NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_learning_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS alerts (
    id CHAR(36) PRIMARY KEY,
    alert_type VARCHAR(100) NOT NULL,
    severity VARCHAR(50) NOT NULL,
    zone_id VARCHAR(10) DEFAULT NULL,
    title VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_alerts_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS user_sessions (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    session_token VARCHAR(255) NOT NULL UNIQUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    last_active TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS user_locations (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    zone_id VARCHAR(10) DEFAULT NULL,
    latitude DECIMAL(10, 8) NOT NULL,
    longitude DECIMAL(11, 8) NOT NULL,
    speed DECIMAL(6, 2) DEFAULT NULL,
    timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_locations_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS zone_congestion (
    id CHAR(36) PRIMARY KEY,
    zone_id VARCHAR(10) NOT NULL,
    density INT NOT NULL DEFAULT 0,
    congestion_level VARCHAR(50) NOT NULL DEFAULT 'low',
    source VARCHAR(100) NOT NULL DEFAULT 'gps',
    timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_zone_congestion_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS traffic_incidents (
    id CHAR(36) PRIMARY KEY,
    zone_id VARCHAR(10) DEFAULT NULL,
    description TEXT NOT NULL,
    severity VARCHAR(50) NOT NULL DEFAULT 'info',
    incident_type VARCHAR(100) NOT NULL DEFAULT 'general',
    created_by VARCHAR(100) DEFAULT NULL,
    timestamp TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_incidents_zone FOREIGN KEY (zone_id) REFERENCES zones(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS user_qr (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    qr_token VARCHAR(120) NOT NULL UNIQUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_qr_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uq_user_qr_user (user_id)
);

CREATE TABLE IF NOT EXISTS emergency_contacts (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    contact_name VARCHAR(255) NOT NULL,
    contact_number VARCHAR(20) NOT NULL,
    relation VARCHAR(100) DEFAULT NULL,
    priority VARCHAR(20) DEFAULT 'normal',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_emergency_contacts_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS parking_reports (
    id CHAR(36) PRIMARY KEY,
    reported_user_id CHAR(36) NOT NULL,
    reported_by CHAR(36) DEFAULT NULL,
    slot_id VARCHAR(50) DEFAULT NULL,
    reason TEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_parking_reports_user FOREIGN KEY (reported_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_parking_reports_reporter FOREIGN KEY (reported_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_parking_reports_slot FOREIGN KEY (slot_id) REFERENCES parking_slots(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS user_live_locations (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    latitude DECIMAL(10, 8) NOT NULL,
    longitude DECIMAL(11, 8) NOT NULL,
    speed DECIMAL(6, 2) DEFAULT NULL,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_live_locations_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    UNIQUE KEY uq_user_live_locations_user (user_id)
);

CREATE TABLE IF NOT EXISTS user_gps_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id VARCHAR(50) NOT NULL,
    latitude DECIMAL(10, 7) NOT NULL,
    longitude DECIMAL(10, 7) NOT NULL,
    speed DECIMAL(6, 2) DEFAULT NULL,
    zone_id VARCHAR(10) DEFAULT NULL,
    timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    consent_flag TINYINT(1) NOT NULL DEFAULT 1
);

CREATE TABLE IF NOT EXISTS uns_agent_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    run_id CHAR(36) NOT NULL,
    agent_name VARCHAR(50) NOT NULL,
    zone_id VARCHAR(10) DEFAULT NULL,
    event_type VARCHAR(80) NOT NULL,
    severity ENUM('info','warning','high','critical','error') NOT NULL DEFAULT 'info',
    payload_json JSON DEFAULT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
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
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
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
    UNIQUE KEY uq_uns_feedback_decision (decision_id)
);

CREATE INDEX idx_bookings_user ON bookings(user_id);
CREATE INDEX idx_bookings_zone ON bookings(zone_id);
CREATE INDEX idx_bookings_status ON bookings(status);
CREATE INDEX idx_complaints_zone ON complaints(zone_id);
CREATE INDEX idx_complaints_status ON complaints(status);
CREATE INDEX idx_slots_zone ON parking_slots(zone_id);
CREATE INDEX idx_slots_state ON parking_slots(state);
CREATE INDEX idx_predictions_zone ON ai_predictions(zone_id);
CREATE INDEX idx_learning_zone ON ai_learning_data(zone_id);
CREATE INDEX idx_sessions_token ON user_sessions(session_token);
CREATE INDEX idx_sessions_user ON user_sessions(user_id);
CREATE INDEX idx_locations_zone_time ON user_locations(zone_id, timestamp);
CREATE INDEX idx_zone_congestion_zone_time ON zone_congestion(zone_id, timestamp);
CREATE INDEX idx_incidents_zone_time ON traffic_incidents(zone_id, timestamp);
CREATE INDEX idx_user_qr_user ON user_qr(user_id);
CREATE INDEX idx_emergency_contacts_user ON emergency_contacts(user_id);
CREATE INDEX idx_parking_reports_user ON parking_reports(reported_user_id);
CREATE INDEX idx_parking_reports_reporter ON parking_reports(reported_by);
CREATE INDEX idx_parking_reports_slot ON parking_reports(slot_id);
CREATE INDEX idx_user_live_locations_user_time ON user_live_locations(user_id, recorded_at);
CREATE INDEX idx_user_gps_logs_user_time ON user_gps_logs(user_id, timestamp);
CREATE INDEX idx_user_gps_logs_zone_time ON user_gps_logs(zone_id, timestamp);
CREATE INDEX idx_user_gps_logs_geo_time ON user_gps_logs(latitude, longitude, timestamp);
CREATE INDEX idx_user_gps_logs_consent_time ON user_gps_logs(consent_flag, timestamp);
CREATE INDEX idx_uns_agent_logs_run ON uns_agent_logs(run_id);
CREATE INDEX idx_uns_agent_logs_agent_time ON uns_agent_logs(agent_name, created_at);
CREATE INDEX idx_uns_agent_logs_zone_time ON uns_agent_logs(zone_id, created_at);
CREATE INDEX idx_uns_decisions_run ON uns_decisions(run_id);
CREATE INDEX idx_uns_decisions_zone_predicted_for ON uns_decisions(zone_id, predicted_for);
CREATE INDEX idx_uns_decisions_level_created ON uns_decisions(congestion_level, created_at);
CREATE INDEX idx_uns_decisions_action_status ON uns_decisions(action_status, created_at);
CREATE INDEX idx_uns_feedback_zone_time ON uns_feedback_loop(zone_id, evaluation_timestamp);
CREATE INDEX idx_uns_feedback_reinforcement ON uns_feedback_loop(reinforcement_score, created_at);

CREATE INDEX idx_vehicles_user_created ON vehicles(user_id, created_at);
CREATE INDEX idx_bookings_parking_status ON bookings(parking_status, created_at);
CREATE INDEX idx_bookings_vehicle_parking_status ON bookings(vehicle_id, parking_status);
