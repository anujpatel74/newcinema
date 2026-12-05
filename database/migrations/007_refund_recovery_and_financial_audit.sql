-- ========================================================
-- CINEMA BOOKING - Migration 007
-- Razorpay Refund Failure Recovery & Pending Refund Audit Table
-- Non-destructive & idempotent.
-- ========================================================

-- 1. Extend bookings.payment_status and payments.payment_status ENUMs with 'refund_pending'
ALTER TABLE `bookings`
    MODIFY COLUMN `payment_status` ENUM('created', 'pending', 'paid', 'failed', 'refund_pending', 'refunded') DEFAULT 'pending';

ALTER TABLE `payments`
    MODIFY COLUMN `payment_status` ENUM('created', 'pending', 'success', 'failed', 'refund_pending', 'refunded') DEFAULT 'pending';

-- 2. Ensure payment_reconciliation_log exists for pre-005 upgraded deployments as well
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

-- 3. Dedicated idempotent payment_refunds recovery & audit table
CREATE TABLE IF NOT EXISTS `payment_refunds` (
  `id` INT AUTO_INCREMENT PRIMARY KEY,
  `booking_id` INT NOT NULL,
  `payment_id` INT NOT NULL,
  `razorpay_payment_id` VARCHAR(100) DEFAULT NULL UNIQUE,
  `razorpay_refund_id` VARCHAR(100) DEFAULT NULL UNIQUE,
  `refund_amount` DECIMAL(10, 2) NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'INR',
  `refund_status` ENUM('refund_pending', 'processed', 'failed') NOT NULL DEFAULT 'refund_pending',
  `reason` VARCHAR(120) NOT NULL DEFAULT 'booking_cancellation',
  `failure_reason` TEXT DEFAULT NULL,
  `attempt_count` INT NOT NULL DEFAULT 0,
  `last_attempted_at` DATETIME DEFAULT NULL,
  `confirmed_at` DATETIME DEFAULT NULL,
  `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_pr_booking` (`booking_id`),
  INDEX `idx_pr_status` (`refund_status`),
  CONSTRAINT `fk_pr_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE RESTRICT,
  CONSTRAINT `fk_pr_payment` FOREIGN KEY (`payment_id`) REFERENCES `payments` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
