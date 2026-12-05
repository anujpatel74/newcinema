-- ========================================================
-- CINEMA BOOKING - Migration 006
-- Drop redundant single-column indexes that duplicate UNIQUE keys
-- (reduces INSERT/UPDATE index maintenance overhead safely)
-- Compatible with MySQL 8.0+ and MariaDB 10.4+ (idempotent)
-- ========================================================

-- 1. Drop redundant users.idx_user_email (email already has UNIQUE constraint)
SET @has_idx_user_email = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND INDEX_NAME = 'idx_user_email'
);
SET @sql_drop_user_email = IF(
    @has_idx_user_email > 0,
    'ALTER TABLE `users` DROP INDEX `idx_user_email`',
    'DO 1'
);
PREPARE stmt_u FROM @sql_drop_user_email; EXECUTE stmt_u; DEALLOCATE PREPARE stmt_u;

-- 2. Drop redundant movies.idx_movies_slug (slug already has UNIQUE constraint)
SET @has_idx_movies_slug = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'movies' AND INDEX_NAME = 'idx_movies_slug'
);
SET @sql_drop_movies_slug = IF(
    @has_idx_movies_slug > 0,
    'ALTER TABLE `movies` DROP INDEX `idx_movies_slug`',
    'DO 1'
);
PREPARE stmt_m FROM @sql_drop_movies_slug; EXECUTE stmt_m; DEALLOCATE PREPARE stmt_m;

-- 3. Drop redundant bookings.idx_bookings_ref (booking_reference already has UNIQUE constraint)
SET @has_idx_bookings_ref = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bookings' AND INDEX_NAME = 'idx_bookings_ref'
);
SET @sql_drop_bookings_ref = IF(
    @has_idx_bookings_ref > 0,
    'ALTER TABLE `bookings` DROP INDEX `idx_bookings_ref`',
    'DO 1'
);
PREPARE stmt_b FROM @sql_drop_bookings_ref; EXECUTE stmt_b; DEALLOCATE PREPARE stmt_b;
