-- ========================================================
-- CINEMA BOOKING MIGRATION 003
-- Razorpay Payment Integration & Seat Reservation Hold Expiry
-- ========================================================

-- Update bookings table
ALTER TABLE `bookings` MODIFY COLUMN `booking_status` ENUM('pending', 'confirmed', 'payment_failed', 'expired', 'cancelled') DEFAULT 'pending';

ALTER TABLE `bookings` MODIFY COLUMN `payment_status` ENUM('created', 'pending', 'paid', 'failed', 'refunded') DEFAULT 'pending';

-- Update payments table
ALTER TABLE `payments` MODIFY COLUMN `payment_method` VARCHAR(50) NOT NULL;

ALTER TABLE `payments` MODIFY COLUMN `payment_status` ENUM('created', 'pending', 'success', 'failed', 'refunded') DEFAULT 'pending';
