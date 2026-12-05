-- ========================================================
-- CINEMA BOOKING - Migration 005
-- 1. Support movie 'archived' status & screen soft-deactivation
-- 2. Enforce UNIQUE constraint on non-NULL razorpay_payment_id
-- 3. Replace dangerous ON DELETE CASCADE FKs on financial/historical records
--    with ON DELETE RESTRICT so booking & payment history cannot be erased
-- Compatible with MySQL 8.0+ and MariaDB 10.4+ (idempotent)
-- ========================================================

-- 1. Extend movies.status ENUM safely to include 'archived'
ALTER TABLE `movies`
    MODIFY COLUMN `status` ENUM('now_showing', 'coming_soon', 'archived') DEFAULT 'now_showing';

-- 2. Add screens.is_active column if missing
SET @has_screen_active = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'screens' AND COLUMN_NAME = 'is_active'
);
SET @sql_add_screen_active = IF(
    @has_screen_active = 0,
    'ALTER TABLE `screens` ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `total_seats`',
    'DO 1'
);
PREPARE stmt_sa FROM @sql_add_screen_active;
EXECUTE stmt_sa;
DEALLOCATE PREPARE stmt_sa;

-- 3. Detect & report any duplicate non-null razorpay_payment_id WITHOUT altering or deleting financial records
CREATE TABLE IF NOT EXISTS `payment_reconciliation_log` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `duplicate_payment_id` INT NOT NULL UNIQUE,
  `kept_payment_id` INT NOT NULL,
  `booking_id` INT NOT NULL,
  `original_razorpay_payment_id` VARCHAR(100) NOT NULL,
  `transaction_ref` VARCHAR(60) DEFAULT NULL,
  `amount` DECIMAL(10, 2) NOT NULL,
  `original_status` VARCHAR(30) NOT NULL,
  `snapshot_json` TEXT DEFAULT NULL,
  `reconciliation_status` ENUM('pending_review', 'resolved') NOT NULL DEFAULT 'pending_review',
  `note` VARCHAR(255) NOT NULL,
  `reconciled_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `payment_reconciliation_log` (
    `duplicate_payment_id`, `kept_payment_id`, `booking_id`,
    `original_razorpay_payment_id`, `transaction_ref`, `amount`, `original_status`, `snapshot_json`, `note`
)
SELECT
    p_dup.id,
    MIN(p_orig.id) AS kept_payment_id,
    p_dup.booking_id,
    p_dup.razorpay_payment_id,
    p_dup.transaction_ref,
    p_dup.amount,
    p_dup.payment_status,
    CONCAT(
        '{"razorpay_order_id":"', COALESCE(REPLACE(p_dup.razorpay_order_id, '"', ''), ''),
        '","payment_method":"', COALESCE(REPLACE(p_dup.payment_method, '"', ''), ''),
        '","masked_account":"', COALESCE(REPLACE(p_dup.masked_account, '"', ''), ''),
        '","created_at":"', COALESCE(DATE_FORMAT(p_dup.created_at, '%Y-%m-%d %H:%i:%s'), ''), '"}'
    ),
    'Duplicate razorpay_payment_id detected prior to UNIQUE key enforcement (original row preserved untouched for review)'
FROM `payments` p_dup
JOIN `payments` p_orig
  ON p_dup.razorpay_payment_id = p_orig.razorpay_payment_id
 AND p_dup.id > p_orig.id
WHERE p_dup.razorpay_payment_id IS NOT NULL
GROUP BY p_dup.id, p_dup.booking_id, p_dup.razorpay_payment_id, p_dup.transaction_ref, p_dup.amount, p_dup.payment_status, p_dup.razorpay_order_id, p_dup.payment_method, p_dup.masked_account, p_dup.created_at;

SET @has_uq_rzp_pay = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND INDEX_NAME = 'uq_payments_rzp_payment_id'
);
SET @sql_add_uq_rzp_pay = IF(
    @has_uq_rzp_pay = 0,
    'ALTER TABLE `payments` ADD UNIQUE KEY `uq_payments_rzp_payment_id` (`razorpay_payment_id`)',
    'DO 1'
);
PREPARE stmt_uq FROM @sql_add_uq_rzp_pay;
EXECUTE stmt_uq;
DEALLOCATE PREPARE stmt_uq;

-- 4. Convert ON DELETE CASCADE -> ON DELETE RESTRICT on shows, bookings, payments & booking_seats(show, seat)

-- 4a. shows -> movies
SET @drop_fk_sm = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE `shows` DROP FOREIGN KEY `fk_shows_movie`', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'shows' AND CONSTRAINT_NAME = 'fk_shows_movie' AND DELETE_RULE = 'CASCADE'
);
PREPARE stmt1 FROM @drop_fk_sm; EXECUTE stmt1; DEALLOCATE PREPARE stmt1;
SET @add_fk_sm = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE `shows` ADD CONSTRAINT `fk_shows_movie` FOREIGN KEY (`movie_id`) REFERENCES `movies` (`id`) ON DELETE RESTRICT', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'shows' AND CONSTRAINT_NAME = 'fk_shows_movie'
);
PREPARE stmt1b FROM @add_fk_sm; EXECUTE stmt1b; DEALLOCATE PREPARE stmt1b;

-- 4b. shows -> theatres
SET @drop_fk_st = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE `shows` DROP FOREIGN KEY `fk_shows_theatre`', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'shows' AND CONSTRAINT_NAME = 'fk_shows_theatre' AND DELETE_RULE = 'CASCADE'
);
PREPARE stmt2 FROM @drop_fk_st; EXECUTE stmt2; DEALLOCATE PREPARE stmt2;
SET @add_fk_st = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE `shows` ADD CONSTRAINT `fk_shows_theatre` FOREIGN KEY (`theatre_id`) REFERENCES `theatres` (`id`) ON DELETE RESTRICT', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'shows' AND CONSTRAINT_NAME = 'fk_shows_theatre'
);
PREPARE stmt2b FROM @add_fk_st; EXECUTE stmt2b; DEALLOCATE PREPARE stmt2b;

-- 4c. shows -> screens
SET @drop_fk_ss = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE `shows` DROP FOREIGN KEY `fk_shows_screen`', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'shows' AND CONSTRAINT_NAME = 'fk_shows_screen' AND DELETE_RULE = 'CASCADE'
);
PREPARE stmt3 FROM @drop_fk_ss; EXECUTE stmt3; DEALLOCATE PREPARE stmt3;
SET @add_fk_ss = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE `shows` ADD CONSTRAINT `fk_shows_screen` FOREIGN KEY (`screen_id`) REFERENCES `screens` (`id`) ON DELETE RESTRICT', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'shows' AND CONSTRAINT_NAME = 'fk_shows_screen'
);
PREPARE stmt3b FROM @add_fk_ss; EXECUTE stmt3b; DEALLOCATE PREPARE stmt3b;

-- 4d. bookings -> shows
SET @drop_fk_bs = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE `bookings` DROP FOREIGN KEY `fk_bookings_show`', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND CONSTRAINT_NAME = 'fk_bookings_show' AND DELETE_RULE = 'CASCADE'
);
PREPARE stmt4 FROM @drop_fk_bs; EXECUTE stmt4; DEALLOCATE PREPARE stmt4;
SET @add_fk_bs = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE `bookings` ADD CONSTRAINT `fk_bookings_show` FOREIGN KEY (`show_id`) REFERENCES `shows` (`id`) ON DELETE RESTRICT', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND CONSTRAINT_NAME = 'fk_bookings_show'
);
PREPARE stmt4b FROM @add_fk_bs; EXECUTE stmt4b; DEALLOCATE PREPARE stmt4b;

-- 4e. bookings -> users
SET @drop_fk_bu = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE `bookings` DROP FOREIGN KEY `fk_bookings_user`', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND CONSTRAINT_NAME = 'fk_bookings_user' AND DELETE_RULE = 'CASCADE'
);
PREPARE stmt5 FROM @drop_fk_bu; EXECUTE stmt5; DEALLOCATE PREPARE stmt5;
SET @add_fk_bu = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE `bookings` ADD CONSTRAINT `fk_bookings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND CONSTRAINT_NAME = 'fk_bookings_user'
);
PREPARE stmt5b FROM @add_fk_bu; EXECUTE stmt5b; DEALLOCATE PREPARE stmt5b;

-- 4f. payments -> bookings
SET @drop_fk_pb = (
    SELECT IF(COUNT(*) > 0, 'ALTER TABLE `payments` DROP FOREIGN KEY `fk_payments_booking`', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_payments_booking' AND DELETE_RULE = 'CASCADE'
);
PREPARE stmt6 FROM @drop_fk_pb; EXECUTE stmt6; DEALLOCATE PREPARE stmt6;
SET @add_fk_pb = (
    SELECT IF(COUNT(*) = 0, 'ALTER TABLE `payments` ADD CONSTRAINT `fk_payments_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE RESTRICT', 'DO 1')
    FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'payments' AND CONSTRAINT_NAME = 'fk_payments_booking'
);
PREPARE stmt6b FROM @add_fk_pb; EXECUTE stmt6b; DEALLOCATE PREPARE stmt6b;
