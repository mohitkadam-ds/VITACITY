SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'bookings'
          AND column_name = 'payment_method'
    ),
    'SELECT 1',
    'ALTER TABLE bookings ADD COLUMN payment_method VARCHAR(50) NULL AFTER payment_status'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'bookings'
          AND column_name = 'transaction_id'
    ),
    'SELECT 1',
    'ALTER TABLE bookings ADD COLUMN transaction_id VARCHAR(100) NULL AFTER payment_method'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'bookings'
          AND column_name = 'payment_completed_at'
    ),
    'SELECT 1',
    'ALTER TABLE bookings ADD COLUMN payment_completed_at DATETIME NULL AFTER transaction_id'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'bookings'
          AND column_name = 'receipt_number'
    ),
    'SELECT 1',
    'ALTER TABLE bookings ADD COLUMN receipt_number VARCHAR(50) NULL AFTER payment_completed_at'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'bookings'
          AND column_name = 'receipt_generated_at'
    ),
    'SELECT 1',
    'ALTER TABLE bookings ADD COLUMN receipt_generated_at DATETIME NULL AFTER receipt_number'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'ai_predictions'
          AND column_name = 'prediction_window_minutes'
    ),
    'SELECT 1',
    'ALTER TABLE ai_predictions ADD COLUMN prediction_window_minutes INT NULL AFTER prediction_for'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'ai_predictions'
          AND column_name = 'gps_density_input'
    ),
    'SELECT 1',
    'ALTER TABLE ai_predictions ADD COLUMN gps_density_input INT NULL AFTER prediction_window_minutes'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'ai_predictions'
          AND column_name = 'parking_occupancy_input'
    ),
    'SELECT 1',
    'ALTER TABLE ai_predictions ADD COLUMN parking_occupancy_input DECIMAL(5,2) NULL AFTER gps_density_input'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'ai_predictions'
          AND column_name = 'booking_rate_input'
    ),
    'SELECT 1',
    'ALTER TABLE ai_predictions ADD COLUMN booking_rate_input DECIMAL(8,2) NULL AFTER parking_occupancy_input'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.columns
        WHERE table_schema = DATABASE()
          AND table_name = 'ai_predictions'
          AND column_name = 'avg_vehicle_speed_input'
    ),
    'SELECT 1',
    'ALTER TABLE ai_predictions ADD COLUMN avg_vehicle_speed_input DECIMAL(6,2) NULL AFTER booking_rate_input'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.tables
        WHERE table_schema = DATABASE()
          AND table_name = 'parking_payments'
    ),
    'ALTER TABLE parking_payments MODIFY COLUMN payment_method ENUM(''UPI'',''card'',''cash'',''wallet'',''netbanking'',''rewards'') NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS device_logs (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    device_id VARCHAR(50) DEFAULT NULL,
    slot_id VARCHAR(50) DEFAULT NULL,
    transaction_id VARCHAR(100) DEFAULT NULL,
    status_code CHAR(1) NOT NULL,
    mapped_status VARCHAR(50) NOT NULL,
    sensor_event VARCHAR(50) DEFAULT NULL,
    payload_json JSON DEFAULT NULL,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_device_logs_device_time (device_id, recorded_at),
    KEY idx_device_logs_slot_time (slot_id, recorded_at),
    KEY idx_device_logs_tx (transaction_id)
);

CREATE TABLE IF NOT EXISTS parking_payment_set (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id CHAR(36) NOT NULL,
    transaction_id VARCHAR(100) NOT NULL,
    amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    payment_method VARCHAR(50) NOT NULL,
    payment_status VARCHAR(50) NOT NULL DEFAULT 'paid',
    payment_time DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_payment_set_transaction (transaction_id),
    KEY idx_payment_set_booking (booking_id),
    KEY idx_payment_set_time (payment_time)
);

CREATE TABLE IF NOT EXISTS parking_violation (
    id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    booking_id CHAR(36) DEFAULT NULL,
    transaction_id VARCHAR(100) DEFAULT NULL,
    slot_id VARCHAR(50) DEFAULT NULL,
    vehicle_id VARCHAR(50) DEFAULT NULL,
    violation_type VARCHAR(50) NOT NULL,
    fine_amount DECIMAL(10,2) DEFAULT NULL,
    status VARCHAR(50) NOT NULL DEFAULT 'pending',
    detected_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_parking_violation_tx (transaction_id),
    KEY idx_parking_violation_slot_time (slot_id, detected_at)
);

UPDATE bookings
SET
    transaction_id = COALESCE(transaction_id, CONCAT('TXN-', UPPER(REPLACE(id, '-', '')))),
    payment_method = COALESCE(payment_method, 'upi'),
    payment_completed_at = COALESCE(payment_completed_at, COALESCE(actual_start, scheduled_start, created_at))
WHERE payment_status = 'paid';

UPDATE ai_predictions
SET prediction_window_minutes = CASE
    WHEN ABS(TIMESTAMPDIFF(MINUTE, predicted_at, prediction_for) - 30) <= 20 THEN 30
    WHEN ABS(TIMESTAMPDIFF(MINUTE, predicted_at, prediction_for) - 60) <= 35 THEN 60
    ELSE 180
END
WHERE prediction_window_minutes IS NULL
  AND prediction_for IS NOT NULL
  AND predicted_at IS NOT NULL;

INSERT INTO device_logs (device_id, slot_id, transaction_id, status_code, mapped_status, sensor_event, payload_json, recorded_at)
SELECT
    psl.device_id,
    psl.slot_id,
    NULL,
    CASE
        WHEN psl.sensor_event = 'vehicle_detected' THEN 'C'
        WHEN psl.sensor_event = 'slot_reserved' THEN 'A'
        ELSE 'B'
    END,
    CASE
        WHEN psl.sensor_event = 'vehicle_detected' THEN 'occupied'
        WHEN psl.sensor_event = 'slot_reserved' THEN 'allocated_unoccupied'
        ELSE 'empty'
    END,
    psl.sensor_event,
    JSON_OBJECT('migrated_from', 'parking_sensor_logs', 'sensor_value', psl.sensor_value),
    psl.recorded_at
FROM parking_sensor_logs psl
WHERE EXISTS (
    SELECT 1
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name = 'parking_sensor_logs'
)
  AND NOT EXISTS (
      SELECT 1
      FROM device_logs dl
      WHERE dl.device_id <=> psl.device_id
        AND dl.slot_id <=> psl.slot_id
        AND dl.sensor_event <=> psl.sensor_event
        AND dl.recorded_at = psl.recorded_at
  );

INSERT INTO parking_payment_set (booking_id, transaction_id, amount, payment_method, payment_status, payment_time, created_at)
SELECT
    pp.session_id,
    pp.payment_id,
    COALESCE(pp.amount, 0),
    LOWER(COALESCE(pp.payment_method, 'upi')),
    COALESCE(pp.payment_status, 'paid'),
    pp.payment_time,
    COALESCE(pp.payment_time, NOW())
FROM parking_payments pp
WHERE EXISTS (
    SELECT 1
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name = 'parking_payments'
)
  AND pp.session_id IS NOT NULL
  AND NOT EXISTS (
      SELECT 1
      FROM parking_payment_set pps
      WHERE pps.transaction_id = pp.payment_id
  );

INSERT INTO parking_violation (booking_id, transaction_id, slot_id, vehicle_id, violation_type, fine_amount, status, detected_at)
SELECT
    pe.session_id,
    pe.session_id,
    pe.slot_id,
    pe.vehicle_id,
    pe.violation_type,
    pe.fine_amount,
    pe.status,
    pe.detected_at
FROM parking_enforcement pe
WHERE EXISTS (
    SELECT 1
    FROM information_schema.tables
    WHERE table_schema = DATABASE()
      AND table_name = 'parking_enforcement'
)
  AND NOT EXISTS (
      SELECT 1
      FROM parking_violation pv
      WHERE pv.booking_id <=> pe.session_id
        AND pv.slot_id <=> pe.slot_id
        AND pv.violation_type = pe.violation_type
        AND pv.detected_at = pe.detected_at
  );

DELETE ap1
FROM ai_predictions ap1
INNER JOIN ai_predictions ap2
    ON ap1.zone_id = ap2.zone_id
   AND ap1.prediction_type = ap2.prediction_type
   AND ap1.prediction_window_minutes = ap2.prediction_window_minutes
   AND (
       ap1.predicted_at < ap2.predicted_at
       OR (ap1.predicted_at = ap2.predicted_at AND ap1.id < ap2.id)
   )
WHERE ap1.prediction_window_minutes IS NOT NULL;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'bookings'
          AND index_name = 'idx_bookings_transaction_id'
    ),
    'SELECT 1',
    'ALTER TABLE bookings ADD UNIQUE INDEX idx_bookings_transaction_id (transaction_id)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'ai_predictions'
          AND index_name = 'idx_predictions_zone_window'
    ),
    'SELECT 1',
    'ALTER TABLE ai_predictions ADD UNIQUE INDEX idx_predictions_zone_window (zone_id, prediction_type, prediction_window_minutes)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @sql = IF(
    EXISTS (
        SELECT 1
        FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'ai_predictions'
          AND index_name = 'idx_predictions_predicted_at'
    ),
    'SELECT 1',
    'ALTER TABLE ai_predictions ADD INDEX idx_predictions_predicted_at (predicted_at)'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
