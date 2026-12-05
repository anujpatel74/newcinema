-- ========================================================
-- CINEMA BOOKING - Migration 008
-- 1. Refund processing claim state & abandoned lock recovery columns
-- 2. Webhook Event Idempotency ledger (razorpay_webhook_events)
-- Non-destructive & idempotent.
-- ========================================================

-- 1. Add 'processing' state to payment_refunds.refund_status ENUM
ALTER TABLE `payment_refunds`
    MODIFY COLUMN `refund_status` ENUM('refund_pending', 'processing', 'processed', 'failed') NOT NULL DEFAULT 'refund_pending';

-- 2. Idempotently add processing_token column for atomic refund processing claims
SET @has_pr_token = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_refunds' AND COLUMN_NAME = 'processing_token'
);
SET @sql_add_pr_token = IF(
    @has_pr_token = 0,
    'ALTER TABLE `payment_refunds` ADD COLUMN `processing_token` VARCHAR(64) DEFAULT NULL AFTER `failure_reason`',
    'DO 1'
);
PREPARE stmt_pr_token FROM @sql_add_pr_token;
EXECUTE stmt_pr_token;
DEALLOCATE PREPARE stmt_pr_token;

-- 3. Idempotently add processing_started_at column for abandoned lock recovery
SET @has_pr_started = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payment_refunds' AND COLUMN_NAME = 'processing_started_at'
);
SET @sql_add_pr_started = IF(
    @has_pr_started = 0,
    'ALTER TABLE `payment_refunds` ADD COLUMN `processing_started_at` DATETIME DEFAULT NULL AFTER `processing_token`',
    'DO 1'
);
PREPARE stmt_pr_started FROM @sql_add_pr_started;
EXECUTE stmt_pr_started;
DEALLOCATE PREPARE stmt_pr_started;

-- 4. Webhook event idempotency table (preserves captured payments & tracks event status)
CREATE TABLE IF NOT EXISTS `razorpay_webhook_events` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `event_id` VARCHAR(120) NOT NULL UNIQUE,
  `event_type` VARCHAR(80) NOT NULL,
  `razorpay_payment_id` VARCHAR(100) DEFAULT NULL,
  `razorpay_order_id` VARCHAR(100) DEFAULT NULL,
  `processing_status` ENUM('processing', 'processed', 'ignored', 'failed') NOT NULL DEFAULT 'processing',
  `processing_started_at` DATETIME DEFAULT NULL,
  `error_message` VARCHAR(500) DEFAULT NULL,
  `processed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_rwe_type_status` (`event_type`, `processing_status`),
  INDEX `idx_rwe_payment` (`razorpay_payment_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
