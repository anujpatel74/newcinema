-- ========================================================
-- CINEMA BOOKING - Migration 009
-- 1. Webhook event processing fencing token & attempt counter
-- 2. Refund uncertain_outcome tracking
-- 3. Immutable append-only payment_refund_history audit ledger
-- Non-destructive & idempotent.
-- ========================================================

-- 1. Add processing_token to razorpay_webhook_events for stale-worker fencing
SET @has_rwe_token = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'razorpay_webhook_events' AND COLUMN_NAME = 'processing_token'
);
SET @sql_add_rwe_token = IF(
    @has_rwe_token = 0,
    'ALTER TABLE `razorpay_webhook_events` ADD COLUMN `processing_token` VARCHAR(64) DEFAULT NULL AFTER `processing_status`',
    'DO 1'
);
PREPARE stmt_rwe_token FROM @sql_add_rwe_token;
EXECUTE stmt_rwe_token;
DEALLOCATE PREPARE stmt_rwe_token;

-- 2. Add attempt_count to razorpay_webhook_events
SET @has_rwe_attempts = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'razorpay_webhook_events' AND COLUMN_NAME = 'attempt_count'
);
SET @sql_add_rwe_attempts = IF(
    @has_rwe_attempts = 0,
    'ALTER TABLE `razorpay_webhook_events` ADD COLUMN `attempt_count` INT NOT NULL DEFAULT 0 AFTER `error_message`',
    'DO 1'
);
PREPARE stmt_rwe_attempts FROM @sql_add_rwe_attempts;
EXECUTE stmt_rwe_attempts;
DEALLOCATE PREPARE stmt_rwe_attempts;

-- 3. Track uncertain gateway outcomes cleanly on payment_refunds
SET @has_pr_uncertain = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_refunds' AND COLUMN_NAME = 'uncertain_outcome'
);
SET @sql_add_pr_uncertain = IF(
    @has_pr_uncertain = 0,
    'ALTER TABLE `payment_refunds` ADD COLUMN `uncertain_outcome` TINYINT(1) NOT NULL DEFAULT 0 AFTER `attempt_count`',
    'DO 1'
);
PREPARE stmt_pr_uncertain FROM @sql_add_pr_uncertain;
EXECUTE stmt_pr_uncertain;
DEALLOCATE PREPARE stmt_pr_uncertain;

-- 4. Immutable append-only refund transition & failure audit table (preserves refund history)
CREATE TABLE IF NOT EXISTS `payment_refund_history` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `payment_refund_id` INT NOT NULL,
  `booking_id` INT NOT NULL,
  `payment_id` INT NOT NULL,
  `razorpay_refund_id` VARCHAR(100) DEFAULT NULL,
  `event_source` ENUM('worker', 'webhook', 'cancel_flow', 'admin_retry', 'recovery') NOT NULL,
  `from_status` VARCHAR(30) DEFAULT NULL,
  `to_status` VARCHAR(30) NOT NULL,
  `amount` DECIMAL(10, 2) DEFAULT NULL,
  `currency` VARCHAR(10) DEFAULT NULL,
  `processing_token` VARCHAR(64) DEFAULT NULL,
  `note` VARCHAR(500) DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_prh_refund` (`payment_refund_id`),
  INDEX `idx_prh_booking` (`booking_id`),
  CONSTRAINT `fk_prh_refund` FOREIGN KEY (`payment_refund_id`) REFERENCES `payment_refunds` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
