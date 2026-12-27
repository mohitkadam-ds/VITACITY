-- VITACITY - Auth Schema Updates (MySQL)
-- Safe to run after importing schema.sql

ALTER TABLE users
    ADD COLUMN IF NOT EXISTS password_hash VARCHAR(255) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS emergency_contact_name VARCHAR(255) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS emergency_contact_phone VARCHAR(20) DEFAULT NULL;

CREATE TABLE IF NOT EXISTS user_sessions (
    id CHAR(36) PRIMARY KEY,
    user_id CHAR(36) NOT NULL,
    session_token VARCHAR(255) NOT NULL UNIQUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    last_active TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);
