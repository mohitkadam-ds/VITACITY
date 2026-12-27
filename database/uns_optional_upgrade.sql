-- Optional additive upgrade for richer UNS learning telemetry.
-- Safe to apply only if you want ai_learning_data to store explicit density and congestion fields.

ALTER TABLE ai_learning_data ADD COLUMN IF NOT EXISTS time_of_day TIME NULL AFTER hour_of_day;
ALTER TABLE ai_learning_data ADD COLUMN IF NOT EXISTS density INT NULL AFTER avg_duration_minutes;
ALTER TABLE ai_learning_data ADD COLUMN IF NOT EXISTS occupancy DECIMAL(5, 2) NULL AFTER density;
ALTER TABLE ai_learning_data ADD COLUMN IF NOT EXISTS congestion_level VARCHAR(50) NULL AFTER occupancy;