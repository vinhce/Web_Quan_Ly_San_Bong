-- Migration 029: Atomic Active Slot Unique Key, Anti-Fake-Hold IP Tracking, One-Time Grace Extension & Release Buffer Settings
-- Idempotent MySQL 8.0+ migration

SET @db_name := DATABASE();

-- 1. Bookings: client_ip, grace_extended, grace_extended_at
SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'client_ip');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `client_ip` VARCHAR(45) NULL DEFAULT NULL AFTER `phone`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'grace_extended');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `grace_extended` TINYINT(1) NOT NULL DEFAULT 0 AFTER `expires_at`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'grace_extended_at');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `grace_extended_at` DATETIME NULL DEFAULT NULL AFTER `grace_extended`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Bookings: generated active_slot_key + unique index for single-winner slot protection
SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'active_slot_key');
SET @ddl := IF(
    @col_exists = 0,
    'ALTER TABLE `bookings` ADD COLUMN `active_slot_key` VARCHAR(64) GENERATED ALWAYS AS (CASE WHEN `status` NOT IN (''Đã hủy'', ''Khách chưa đến'') AND `payment_status` NOT IN (''Đã hủy'', ''Tịch thu cọc 30%'', ''Đã hoàn cọc 100%'', ''Đã hoàn cọc 50%'', ''Chờ hoàn cọc 100%'', ''Chờ hoàn cọc 50%'', ''Bảo lưu cọc 30%'', ''Phạt 50% cọc'') THEN CONCAT(`pitch_id`, ''|'', DATE_FORMAT(`booking_date`, ''%Y-%m-%d''), ''|'', `slot_id`) ELSE NULL END) VIRTUAL AFTER `grace_extended_at`',
    'SELECT 1'
);
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND INDEX_NAME = 'uniq_bookings_active_slot_key');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE `bookings` ADD UNIQUE INDEX `uniq_bookings_active_slot_key` (`active_slot_key`)', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND INDEX_NAME = 'idx_bookings_client_ip_pending');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE `bookings` ADD INDEX `idx_bookings_client_ip_pending` (`client_ip`, `status`, `payment_status`)', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Settings: default hold_minutes = 10 (upgrade from 15 or insert if missing) + short hold / grace / buffer defaults
UPDATE `settings`
SET `setting_value` = '10'
WHERE `setting_key` = 'hold_minutes'
  AND `setting_value` = '15';

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
('hold_minutes', '10'),
('short_hold_minutes', '5'),
('short_hold_before_hours', '2'),
('grace_minutes', '5'),
('release_buffer_minutes', '2');
