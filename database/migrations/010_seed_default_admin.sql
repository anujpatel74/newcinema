-- ========================================================
-- CINEMA BOOKING MIGRATION 010
-- Ensures superadmin 'anujdeva' exists (and updates legacy 'anujdev' if present).
-- Fully idempotent for repeated runs via database/migrate.php.
-- ========================================================

UPDATE `admins`
SET `username` = 'anujdeva',
    `email`    = 'anujdeva@cinemabooking.com',
    `password` = '$2y$10$KyHNjdU.wsZjIERXzCyFGeISHQjPsm7hbqPqSEAhr0nwN3Ecmztci',
    `role`     = 'superadmin',
    `status`   = 'active'
WHERE `username` = 'anujdev'
  AND NOT EXISTS (
      SELECT 1 FROM (
          SELECT `id` FROM `admins` WHERE `username` = 'anujdeva' OR `email` = 'anujdeva@cinemabooking.com'
      ) AS `existing_target`
  );

INSERT INTO `admins` (`username`, `full_name`, `email`, `password`, `role`, `status`)
VALUES ('anujdeva', 'Anuj Dev', 'anujdeva@cinemabooking.com', '$2y$10$KyHNjdU.wsZjIERXzCyFGeISHQjPsm7hbqPqSEAhr0nwN3Ecmztci', 'superadmin', 'active')
ON DUPLICATE KEY UPDATE
    `username` = VALUES(`username`),
    `password` = VALUES(`password`),
    `role`     = 'superadmin',
    `status`   = 'active';
