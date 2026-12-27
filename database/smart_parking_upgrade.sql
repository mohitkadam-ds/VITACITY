-- Smart Parking + QR + Emergency Upgrade (safe for existing DBs)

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

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'emergency_contacts'
          AND column_name = 'priority'
    ),
    'SELECT 1',
    'ALTER TABLE emergency_contacts ADD COLUMN priority VARCHAR(20) DEFAULT ''normal'' AFTER relation'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'user_qr'
          AND index_name = 'idx_user_qr_user'
    ),
    'SELECT 1',
    'CREATE INDEX idx_user_qr_user ON user_qr(user_id)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'emergency_contacts'
          AND index_name = 'idx_emergency_contacts_user'
    ),
    'SELECT 1',
    'CREATE INDEX idx_emergency_contacts_user ON emergency_contacts(user_id)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'parking_reports'
          AND index_name = 'idx_parking_reports_user'
    ),
    'SELECT 1',
    'CREATE INDEX idx_parking_reports_user ON parking_reports(reported_user_id)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'parking_reports'
          AND index_name = 'idx_parking_reports_reporter'
    ),
    'SELECT 1',
    'CREATE INDEX idx_parking_reports_reporter ON parking_reports(reported_by)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'parking_reports'
          AND index_name = 'idx_parking_reports_slot'
    ),
    'SELECT 1',
    'CREATE INDEX idx_parking_reports_slot ON parking_reports(slot_id)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'user_live_locations'
          AND index_name = 'uq_user_live_locations_user'
    ),
    'SELECT 1',
    'CREATE UNIQUE INDEX uq_user_live_locations_user ON user_live_locations(user_id)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'user_live_locations'
          AND index_name = 'idx_user_live_locations_user_time'
    ),
    'SELECT 1',
    'CREATE INDEX idx_user_live_locations_user_time ON user_live_locations(user_id, recorded_at)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
