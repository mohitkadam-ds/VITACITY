-- Synthetic, non-destructive parking data for local development.
-- Import schema.sql first. This seed never deletes or updates existing rows.
-- Create an application user through the registration page; no credentials are seeded.

INSERT IGNORE INTO zones (
    id, name, latitude, longitude, total_slots, base_price_per_hour,
    dynamic_price_per_hour, congestion_level, rating, status
) VALUES
('D1', 'Demo Zone Alpha', 17.60000000, 75.85000000, 10, 20.00, 20.00, 'Low', 4.00, 'active'),
('D2', 'Demo Zone Bravo', 17.61000000, 75.86000000, 10, 25.00, 25.00, 'Medium', 4.00, 'active'),
('D3', 'Demo Zone Charlie', 17.62000000, 75.87000000, 10, 30.00, 30.00, 'Low', 4.00, 'active');

WITH RECURSIVE slot_numbers AS (
    SELECT 1 AS slot_num
    UNION ALL
    SELECT slot_num + 1 FROM slot_numbers WHERE slot_num < 10
)
INSERT IGNORE INTO parking_slots (
    id, zone_id, slot_number, slot_type, state, sensor_status, qr_code
)
SELECT
    CONCAT(z.id, '-S', LPAD(slot_numbers.slot_num, 3, '0')),
    z.id,
    slot_numbers.slot_num,
    CASE WHEN MOD(slot_numbers.slot_num, 5) = 0 THEN 'EV' ELSE 'Standard' END,
    CASE
        WHEN slot_numbers.slot_num <= 2 THEN 'occupied'
        WHEN slot_numbers.slot_num = 3 THEN 'reserved'
        ELSE 'available'
    END,
    1,
    CONCAT('DEMO-QR-', z.id, '-', LPAD(slot_numbers.slot_num, 3, '0'))
FROM zones z
JOIN slot_numbers ON slot_numbers.slot_num <= z.total_slots
WHERE z.id IN ('D1', 'D2', 'D3');