-- VITACITY IoT live-state upgrade (safe additive migration)
-- Notes:
-- 1) Extends existing tables without removing or renaming anything.
-- 2) Creates vitacity_live_state if missing.
-- 3) Uses triggers + procedures to auto-sync live state from existing flows.

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- STEP 2: Extend parking_slots safely
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'parking_slots' AND COLUMN_NAME = 'iot_device_id') = 0,
    'ALTER TABLE parking_slots ADD COLUMN iot_device_id VARCHAR(50) NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'parking_slots' AND COLUMN_NAME = 'led_color') = 0,
    'ALTER TABLE parking_slots ADD COLUMN led_color ENUM(''green'',''yellow'',''red'',''purple'',''white'',''off'') NOT NULL DEFAULT ''green''',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'parking_slots' AND COLUMN_NAME = 'occupancy_status') = 0,
    'ALTER TABLE parking_slots ADD COLUMN occupancy_status ENUM(''available'',''reserved'',''occupied'',''overstay'',''maintenance'') NOT NULL DEFAULT ''available''',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'parking_slots' AND COLUMN_NAME = 'last_updated') = 0,
    'ALTER TABLE parking_slots ADD COLUMN last_updated TIMESTAMP NULL DEFAULT NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- STEP 3: Extend bookings safely
SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'payment_status') = 0,
    'ALTER TABLE bookings ADD COLUMN payment_status ENUM(''pending'',''paid'',''failed'') NOT NULL DEFAULT ''pending''',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'arrival_status') = 0,
    'ALTER TABLE bookings ADD COLUMN arrival_status ENUM(''not_arrived'',''arrived'') NOT NULL DEFAULT ''not_arrived''',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'start_time') = 0,
    'ALTER TABLE bookings ADD COLUMN start_time DATETIME NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql := IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'end_time') = 0,
    'ALTER TABLE bookings ADD COLUMN end_time DATETIME NULL',
    'SELECT 1'
);
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- Keep legacy/new time columns aligned for existing rows.
UPDATE bookings
SET
    start_time = COALESCE(start_time, scheduled_start),
    end_time = COALESCE(end_time, scheduled_end),
    arrival_status = CASE
        WHEN COALESCE(arrival_time, actual_start) IS NOT NULL THEN 'arrived'
        WHEN LOWER(COALESCE(parking_status, '')) IN ('arrived', 'occupied', 'active') THEN 'arrived'
        ELSE 'not_arrived'
    END;

-- STEP 4: Main integrated real-time table
CREATE TABLE IF NOT EXISTS vitacity_live_state (
    id INT AUTO_INCREMENT PRIMARY KEY,

    -- USER
    user_id VARCHAR(50),
    user_name VARCHAR(100),
    user_phone VARCHAR(20),

    -- VEHICLE
    vehicle_id VARCHAR(50),
    vehicle_number VARCHAR(20),

    -- BOOKING
    booking_id VARCHAR(50),
    booking_code VARCHAR(50),

    -- SLOT
    slot_id VARCHAR(50),
    slot_number INT,
    zone_id VARCHAR(10),

    -- DEVICE
    device_id VARCHAR(50),

    -- STATUS LOGIC
    payment_status ENUM('pending','paid','failed'),
    arrival_status ENUM('not_arrived','arrived'),
    occupancy_status ENUM('available','reserved','occupied','overstay'),

    -- TIME
    start_time DATETIME,
    end_time DATETIME,
    check_in_time DATETIME,
    check_out_time DATETIME,

    -- BILLING
    amount DECIMAL(10,2),
    fine_amount DECIMAL(10,2),

    -- SYSTEM
    last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,

    UNIQUE KEY uq_vitacity_live_state_booking_id (booking_id),
    INDEX idx_vitacity_live_state_user_id (user_id),
    INDEX idx_vitacity_live_state_vehicle_id (vehicle_id),
    INDEX idx_vitacity_live_state_slot_id (slot_id),
    INDEX idx_vitacity_live_state_device_id (device_id),
    INDEX idx_vitacity_live_state_booking_id (booking_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DELIMITER $$

DROP PROCEDURE IF EXISTS vitacity_sync_live_state_by_booking $$
CREATE PROCEDURE vitacity_sync_live_state_by_booking(IN p_booking_id VARCHAR(50))
sync_proc: BEGIN
    DECLARE v_exists INT DEFAULT 0;
    DECLARE v_user_id VARCHAR(50);
    DECLARE v_user_name VARCHAR(100);
    DECLARE v_user_phone VARCHAR(20);
    DECLARE v_vehicle_id VARCHAR(50);
    DECLARE v_vehicle_number VARCHAR(20);
    DECLARE v_booking_id VARCHAR(50);
    DECLARE v_booking_code VARCHAR(50);
    DECLARE v_slot_id VARCHAR(50);
    DECLARE v_slot_number INT;
    DECLARE v_zone_id VARCHAR(10);
    DECLARE v_device_id VARCHAR(50);
    DECLARE v_device_id_fallback VARCHAR(50);
    DECLARE v_has_device_location_column INT DEFAULT 0;
    DECLARE v_booking_payment_status VARCHAR(50);
    DECLARE v_payment_status_raw VARCHAR(50);
    DECLARE v_payment_status_final VARCHAR(20) DEFAULT 'pending';
    DECLARE v_arrival_status_raw VARCHAR(20);
    DECLARE v_arrival_status_final VARCHAR(20) DEFAULT 'not_arrived';
    DECLARE v_parking_status_raw VARCHAR(50);
    DECLARE v_booking_status_raw VARCHAR(50);
    DECLARE v_slot_state_raw VARCHAR(50);
    DECLARE v_start_time DATETIME;
    DECLARE v_end_time DATETIME;
    DECLARE v_check_in_time DATETIME;
    DECLARE v_check_out_time DATETIME;
    DECLARE v_amount DECIMAL(10,2) DEFAULT 0.00;
    DECLARE v_hourly_rate DECIMAL(10,2) DEFAULT 0.00;
    DECLARE v_fine_amount DECIMAL(10,2) DEFAULT 0.00;
    DECLARE v_occupancy_status_final VARCHAR(20) DEFAULT 'available';
    DECLARE v_overstay_minutes INT DEFAULT 0;
    DECLARE v_transaction_id VARCHAR(100);

    IF p_booking_id IS NULL OR TRIM(p_booking_id) = '' THEN
        LEAVE sync_proc;
    END IF;

    SELECT COUNT(*)
      INTO v_exists
      FROM bookings b
     WHERE b.id = p_booking_id;

    IF v_exists = 0 THEN
        DELETE FROM vitacity_live_state WHERE booking_id = p_booking_id;
        LEAVE sync_proc;
    END IF;

    SELECT
        CAST(b.user_id AS CHAR(50)),
        COALESCE(u.full_name, ''),
        COALESCE(u.phone, ''),
        CAST(b.vehicle_id AS CHAR(50)),
        LEFT(COALESCE(NULLIF(v.vehicle_number, ''), v.license_plate, ''), 20),
        CAST(b.id AS CHAR(50)),
        LEFT(COALESCE(b.booking_code, ''), 50),
        CAST(b.slot_id AS CHAR(50)),
        ps.slot_number,
        CAST(b.zone_id AS CHAR(10)),
        CAST(ps.iot_device_id AS CHAR(50)),
        COALESCE(LOWER(CAST(b.payment_status AS CHAR(50))), 'pending'),
        COALESCE(LOWER(CAST(b.arrival_status AS CHAR(20))), ''),
        COALESCE(LOWER(CAST(b.parking_status AS CHAR(50))), ''),
        COALESCE(LOWER(CAST(b.status AS CHAR(50))), ''),
        COALESCE(b.start_time, b.scheduled_start),
        COALESCE(b.end_time, b.scheduled_end),
        COALESCE(b.arrival_time, b.actual_start),
        COALESCE(b.exit_time, b.actual_end),
        COALESCE(b.total_cost, 0.00),
        COALESCE(b.hourly_rate, 0.00),
        COALESCE(LOWER(CAST(ps.state AS CHAR(50))), 'available'),
        CAST(b.transaction_id AS CHAR(100))
      INTO
        v_user_id, v_user_name, v_user_phone,
        v_vehicle_id, v_vehicle_number,
        v_booking_id, v_booking_code,
        v_slot_id, v_slot_number, v_zone_id,
        v_device_id,
        v_booking_payment_status, v_arrival_status_raw, v_parking_status_raw, v_booking_status_raw,
        v_start_time, v_end_time, v_check_in_time, v_check_out_time,
        v_amount, v_hourly_rate, v_slot_state_raw, v_transaction_id
      FROM bookings b
 LEFT JOIN users u ON u.id = b.user_id
 LEFT JOIN vehicles v ON v.id = b.vehicle_id
 LEFT JOIN parking_slots ps ON ps.id = b.slot_id
     WHERE b.id = p_booking_id
     LIMIT 1;

    IF (v_device_id IS NULL OR v_device_id = '') THEN
        SELECT COUNT(*)
          INTO v_has_device_location_column
          FROM information_schema.COLUMNS c
         WHERE c.TABLE_SCHEMA = DATABASE()
           AND c.TABLE_NAME = 'iot_devices'
           AND c.COLUMN_NAME = 'device_parking_location';

        IF v_has_device_location_column > 0 THEN
            SELECT CAST(d.device_id AS CHAR(50))
              INTO v_device_id_fallback
              FROM iot_devices d
             WHERE d.device_parking_location = v_slot_id
          ORDER BY COALESCE(d.last_seen, d.installed_at, d.created_at) DESC
             LIMIT 1;
            SET v_device_id = COALESCE(v_device_id_fallback, v_device_id);
        END IF;
    END IF;

    SET v_payment_status_raw = NULL;
    SELECT LOWER(CAST(pp.payment_status AS CHAR(20)))
      INTO v_payment_status_raw
      FROM parking_payments pp
     WHERE (pp.payment_id = v_transaction_id OR pp.session_id = v_booking_id)
  ORDER BY COALESCE(pp.payment_time, '1970-01-01 00:00:00') DESC
     LIMIT 1;

    SET v_payment_status_raw = COALESCE(NULLIF(v_payment_status_raw, ''), NULLIF(v_booking_payment_status, ''), 'pending');
    SET v_payment_status_final = CASE
        WHEN v_payment_status_raw = 'paid' THEN 'paid'
        WHEN v_payment_status_raw IN ('failed', 'refunded') THEN 'failed'
        ELSE 'pending'
    END;

    SET v_arrival_status_final = CASE
        WHEN v_arrival_status_raw = 'arrived' THEN 'arrived'
        WHEN v_check_in_time IS NOT NULL THEN 'arrived'
        WHEN v_parking_status_raw IN ('arrived', 'occupied', 'active') THEN 'arrived'
        ELSE 'not_arrived'
    END;

    SET v_occupancy_status_final = CASE
        WHEN v_check_out_time IS NOT NULL THEN 'available'
        WHEN v_booking_status_raw IN ('cancelled', 'expired') THEN 'available'
        WHEN v_parking_status_raw IN ('exited', 'completed', 'empty') THEN 'available'
        WHEN v_arrival_status_final = 'arrived' AND v_end_time IS NOT NULL AND v_end_time < NOW() THEN 'overstay'
        WHEN v_arrival_status_final = 'arrived' OR v_slot_state_raw = 'occupied' OR v_parking_status_raw = 'occupied' THEN 'occupied'
        WHEN v_payment_status_final = 'paid' THEN 'reserved'
        ELSE 'available'
    END;

    IF v_occupancy_status_final = 'overstay' AND v_end_time IS NOT NULL THEN
        SET v_overstay_minutes = TIMESTAMPDIFF(MINUTE, v_end_time, NOW());
        IF v_overstay_minutes < 0 THEN
            SET v_overstay_minutes = 0;
        END IF;
        SET v_fine_amount = ROUND((v_overstay_minutes / 60) * GREATEST(COALESCE(v_hourly_rate, 0.00), 0.00), 2);
    ELSE
        SET v_fine_amount = 0.00;
    END IF;

    -- Optional persistence: write overstay fine only when compatible table is present.
    IF v_occupancy_status_final = 'overstay'
       AND EXISTS (
            SELECT 1
              FROM information_schema.TABLES t
             WHERE t.TABLE_SCHEMA = DATABASE()
               AND t.TABLE_NAME = 'overstay_fines'
       )
       AND EXISTS (
            SELECT 1
              FROM information_schema.COLUMNS c
             WHERE c.TABLE_SCHEMA = DATABASE()
               AND c.TABLE_NAME = 'overstay_fines'
               AND c.COLUMN_NAME = 'booking_id'
       )
       AND EXISTS (
            SELECT 1
              FROM information_schema.COLUMNS c
             WHERE c.TABLE_SCHEMA = DATABASE()
               AND c.TABLE_NAME = 'overstay_fines'
               AND c.COLUMN_NAME = 'fine_amount'
       ) THEN
        BEGIN
            DECLARE CONTINUE HANDLER FOR SQLEXCEPTION BEGIN END;
            INSERT INTO overstay_fines (booking_id, fine_amount)
            VALUES (v_booking_id, v_fine_amount);
        END;
    END IF;

    INSERT INTO vitacity_live_state (
        user_id, user_name, user_phone,
        vehicle_id, vehicle_number,
        booking_id, booking_code,
        slot_id, slot_number, zone_id,
        device_id,
        payment_status, arrival_status, occupancy_status,
        start_time, end_time, check_in_time, check_out_time,
        amount, fine_amount
    ) VALUES (
        v_user_id, v_user_name, v_user_phone,
        v_vehicle_id, v_vehicle_number,
        v_booking_id, v_booking_code,
        v_slot_id, v_slot_number, v_zone_id,
        v_device_id,
        v_payment_status_final, v_arrival_status_final, v_occupancy_status_final,
        v_start_time, v_end_time, v_check_in_time, v_check_out_time,
        v_amount, v_fine_amount
    )
    ON DUPLICATE KEY UPDATE
        user_id = VALUES(user_id),
        user_name = VALUES(user_name),
        user_phone = VALUES(user_phone),
        vehicle_id = VALUES(vehicle_id),
        vehicle_number = VALUES(vehicle_number),
        booking_code = VALUES(booking_code),
        slot_id = VALUES(slot_id),
        slot_number = VALUES(slot_number),
        zone_id = VALUES(zone_id),
        device_id = VALUES(device_id),
        payment_status = VALUES(payment_status),
        arrival_status = VALUES(arrival_status),
        occupancy_status = VALUES(occupancy_status),
        start_time = VALUES(start_time),
        end_time = VALUES(end_time),
        check_in_time = VALUES(check_in_time),
        check_out_time = VALUES(check_out_time),
        amount = VALUES(amount),
        fine_amount = VALUES(fine_amount),
        last_updated = CURRENT_TIMESTAMP;

    IF v_slot_id IS NOT NULL AND v_slot_id <> '' THEN
        UPDATE parking_slots
           SET occupancy_status = v_occupancy_status_final,
               led_color = CASE
                    WHEN v_occupancy_status_final = 'available' THEN 'green'
                    WHEN v_occupancy_status_final = 'reserved' THEN 'yellow'
                    WHEN v_occupancy_status_final = 'occupied' THEN 'red'
                    WHEN v_occupancy_status_final = 'overstay' THEN 'purple'
                    ELSE led_color
               END,
               iot_device_id = COALESCE(NULLIF(iot_device_id, ''), v_device_id),
               last_updated = NOW()
         WHERE id = v_slot_id
           AND LOWER(COALESCE(state, '')) <> 'maintenance';
    END IF;
END $$

DROP PROCEDURE IF EXISTS vitacity_sync_live_state_by_payment $$
CREATE PROCEDURE vitacity_sync_live_state_by_payment(IN p_payment_id VARCHAR(50), IN p_session_id VARCHAR(50))
BEGIN
    DECLARE v_booking_id VARCHAR(50) DEFAULT NULL;

    IF p_session_id IS NOT NULL AND p_session_id <> '' THEN
        SELECT CAST(b.id AS CHAR(50))
          INTO v_booking_id
          FROM bookings b
         WHERE b.id = p_session_id
         LIMIT 1;
    END IF;

    IF (v_booking_id IS NULL OR v_booking_id = '') AND p_payment_id IS NOT NULL AND p_payment_id <> '' THEN
        SELECT CAST(b.id AS CHAR(50))
          INTO v_booking_id
          FROM bookings b
         WHERE b.transaction_id = p_payment_id
      ORDER BY b.created_at DESC
         LIMIT 1;
    END IF;

    IF v_booking_id IS NOT NULL AND v_booking_id <> '' THEN
        CALL vitacity_sync_live_state_by_booking(v_booking_id);
    END IF;
END $$

DROP PROCEDURE IF EXISTS vitacity_sync_live_state_full $$
CREATE PROCEDURE vitacity_sync_live_state_full()
BEGIN
    DECLARE done INT DEFAULT 0;
    DECLARE v_id VARCHAR(50);
    DECLARE cur CURSOR FOR SELECT CAST(id AS CHAR(50)) FROM bookings;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET done = 1;

    OPEN cur;
    read_loop: LOOP
        FETCH cur INTO v_id;
        IF done = 1 THEN
            LEAVE read_loop;
        END IF;
        CALL vitacity_sync_live_state_by_booking(v_id);
    END LOOP;
    CLOSE cur;
END $$

DROP TRIGGER IF EXISTS trg_bookings_bi_live_state_defaults $$
CREATE TRIGGER trg_bookings_bi_live_state_defaults
BEFORE INSERT ON bookings
FOR EACH ROW
BEGIN
    SET NEW.start_time = COALESCE(NEW.start_time, NEW.scheduled_start);
    SET NEW.end_time = COALESCE(NEW.end_time, NEW.scheduled_end);
    SET NEW.scheduled_start = COALESCE(NEW.scheduled_start, NEW.start_time);
    SET NEW.scheduled_end = COALESCE(NEW.scheduled_end, NEW.end_time);
    SET NEW.arrival_status = CASE
        WHEN COALESCE(NEW.arrival_time, NEW.actual_start) IS NOT NULL THEN 'arrived'
        WHEN LOWER(COALESCE(NEW.parking_status, '')) IN ('arrived', 'occupied', 'active') THEN 'arrived'
        ELSE 'not_arrived'
    END;
END $$

DROP TRIGGER IF EXISTS trg_bookings_bu_live_state_defaults $$
CREATE TRIGGER trg_bookings_bu_live_state_defaults
BEFORE UPDATE ON bookings
FOR EACH ROW
BEGIN
    SET NEW.start_time = COALESCE(NEW.start_time, NEW.scheduled_start);
    SET NEW.end_time = COALESCE(NEW.end_time, NEW.scheduled_end);
    SET NEW.scheduled_start = COALESCE(NEW.scheduled_start, NEW.start_time);
    SET NEW.scheduled_end = COALESCE(NEW.scheduled_end, NEW.end_time);
    SET NEW.arrival_status = CASE
        WHEN COALESCE(NEW.arrival_time, NEW.actual_start) IS NOT NULL THEN 'arrived'
        WHEN LOWER(COALESCE(NEW.parking_status, '')) IN ('arrived', 'occupied', 'active') THEN 'arrived'
        ELSE 'not_arrived'
    END;
END $$

DROP TRIGGER IF EXISTS trg_bookings_ai_live_state $$
CREATE TRIGGER trg_bookings_ai_live_state
AFTER INSERT ON bookings
FOR EACH ROW
BEGIN
    CALL vitacity_sync_live_state_by_booking(CAST(NEW.id AS CHAR(50)));
END $$

DROP TRIGGER IF EXISTS trg_bookings_au_live_state $$
CREATE TRIGGER trg_bookings_au_live_state
AFTER UPDATE ON bookings
FOR EACH ROW
BEGIN
    CALL vitacity_sync_live_state_by_booking(CAST(NEW.id AS CHAR(50)));
END $$

DROP TRIGGER IF EXISTS trg_parking_payments_ai_live_state $$
CREATE TRIGGER trg_parking_payments_ai_live_state
AFTER INSERT ON parking_payments
FOR EACH ROW
BEGIN
    CALL vitacity_sync_live_state_by_payment(CAST(NEW.payment_id AS CHAR(50)), CAST(NEW.session_id AS CHAR(50)));
END $$

DROP TRIGGER IF EXISTS trg_parking_payments_au_live_state $$
CREATE TRIGGER trg_parking_payments_au_live_state
AFTER UPDATE ON parking_payments
FOR EACH ROW
BEGIN
    CALL vitacity_sync_live_state_by_payment(CAST(NEW.payment_id AS CHAR(50)), CAST(NEW.session_id AS CHAR(50)));
END $$

DELIMITER ;

-- Backfill live-state rows for existing bookings.
CALL vitacity_sync_live_state_full();
