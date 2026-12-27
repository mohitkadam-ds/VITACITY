-- VITACITY Admin Control System Upgrade
-- Mirrors the runtime bootstrap in private/includes/db.php

ALTER TABLE users MODIFY COLUMN role VARCHAR(50) NOT NULL DEFAULT 'user';
UPDATE users SET role = 'super_admin' WHERE role = 'admin';
CREATE INDEX idx_users_role_status ON users(role, status);

ALTER TABLE iot_devices
    ADD COLUMN connection_status VARCHAR(20) NOT NULL DEFAULT 'online' AFTER device_status,
    ADD COLUMN last_offline_at DATETIME DEFAULT NULL AFTER last_seen;
CREATE INDEX idx_iot_devices_connection_status ON iot_devices(connection_status, last_seen);

ALTER TABLE admin_logs
    ADD COLUMN ip_address VARCHAR(45) DEFAULT NULL AFTER details,
    ADD COLUMN user_agent VARCHAR(255) DEFAULT NULL AFTER ip_address,
    ADD COLUMN route VARCHAR(255) DEFAULT NULL AFTER user_agent,
    ADD COLUMN context_json JSON DEFAULT NULL AFTER route;
CREATE INDEX idx_admin_logs_action_created ON admin_logs(action, created_at);
CREATE INDEX idx_admin_logs_admin_created ON admin_logs(admin_id, created_at);

ALTER TABLE admin_alerts
    ADD COLUMN title VARCHAR(255) DEFAULT NULL AFTER type,
    ADD COLUMN zone_id VARCHAR(10) DEFAULT NULL AFTER related_id,
    ADD COLUMN source_table VARCHAR(100) DEFAULT NULL AFTER zone_id,
    ADD COLUMN event_key VARCHAR(191) DEFAULT NULL AFTER source_table,
    ADD COLUMN metadata_json JSON DEFAULT NULL AFTER event_key,
    ADD COLUMN updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at;
CREATE INDEX idx_admin_alerts_status_created ON admin_alerts(status, created_at);
CREATE INDEX idx_admin_alerts_type_related ON admin_alerts(type, related_id);
CREATE UNIQUE INDEX uq_admin_alerts_event_key ON admin_alerts(event_key);

CREATE TABLE IF NOT EXISTS notification_logs (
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
);
CREATE INDEX idx_notification_logs_event_status ON notification_logs(event_type, status, created_at);
