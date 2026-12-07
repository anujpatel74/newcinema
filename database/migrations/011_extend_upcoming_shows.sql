-- ========================================================
-- CINEMA BOOKING MIGRATION 011
-- Extends upcoming showtimes across cities & now-showing titles (5-day window)
-- Safe & idempotent: preserves all existing shows, seats, and bookings.
-- ========================================================

-- Ensure Screen 7 exists for Theatre 6 (Prasads CineLux, Hyderabad) if missing
INSERT IGNORE INTO `screens` (`id`, `theatre_id`, `screen_name`, `screen_type`, `total_seats`)
SELECT 7, `id`, 'Screen 1 - IMAX Giant', 'IMAX Laser 3D', 60
FROM `theatres` WHERE `id` = 6;

INSERT IGNORE INTO `seats` (`screen_id`, `seat_row`, `seat_number`, `seat_code`, `seat_type`, `is_active`)
SELECT 7, `seat_row`, `seat_number`, `seat_code`, `seat_type`, `is_active`
FROM `seats` WHERE `screen_id` = 1 AND EXISTS (SELECT 1 FROM `screens` WHERE `id` = 7);

-- Seed 5-day rolling showtimes (today through +4 days) across Mumbai, Delhi NCR, Bengaluru, Hyderabad
INSERT INTO `shows` (`movie_id`, `theatre_id`, `screen_id`, `show_date`, `show_time`, `regular_price`, `premium_price`, `recliner_price`, `status`)
SELECT v.`movie_id`, v.`theatre_id`, v.`screen_id`, DATE_ADD(CURDATE(), INTERVAL d.`day_offset` DAY), v.`show_time`, v.`regular_price`, v.`premium_price`, v.`recliner_price`, 'active'
FROM (
    SELECT 0 AS day_offset
    UNION ALL SELECT 1
    UNION ALL SELECT 2
    UNION ALL SELECT 3
    UNION ALL SELECT 4
) AS d
CROSS JOIN (
    SELECT 1 AS movie_id, 1 AS theatre_id, 1 AS screen_id, '14:15:00' AS show_time, 250.00 AS regular_price, 360.00 AS premium_price, 520.00 AS recliner_price
    UNION ALL SELECT 1, 1, 1, '21:15:00', 280.00, 390.00, 560.00
    UNION ALL SELECT 2, 1, 2, '15:30:00', 240.00, 340.00, 500.00
    UNION ALL SELECT 2, 1, 2, '19:45:00', 260.00, 360.00, 540.00
    UNION ALL SELECT 3, 2, 3, '16:00:00', 200.00, 280.00, 450.00
    UNION ALL SELECT 3, 2, 3, '20:30:00', 220.00, 300.00, 480.00
    UNION ALL SELECT 4, 1, 2, '12:15:00', 210.00, 310.00, 460.00
    UNION ALL SELECT 5, 2, 3, '13:00:00', 190.00, 270.00, 420.00
    UNION ALL SELECT 1, 3, 4, '17:00:00', 250.00, 350.00, 500.00
    UNION ALL SELECT 2, 4, 5, '19:00:00', 260.00, 370.00, 540.00
    UNION ALL SELECT 1, 5, 6, '18:30:00', 250.00, 350.00, 520.00
    UNION ALL SELECT 3, 6, 7, '19:15:00', 230.00, 330.00, 490.00
) AS v
JOIN `movies` m ON m.`id` = v.`movie_id` AND m.`status` IN ('now_showing', 'coming_soon')
JOIN `theatres` t ON t.`id` = v.`theatre_id` AND t.`is_active` = 1
JOIN `screens` sc ON sc.`id` = v.`screen_id` AND sc.`is_active` = 1
WHERE NOT EXISTS (
    SELECT 1 FROM `shows` s
    WHERE s.`screen_id` = v.`screen_id`
      AND s.`show_date` = DATE_ADD(CURDATE(), INTERVAL d.`day_offset` DAY)
      AND s.`show_time` = v.`show_time`
);
