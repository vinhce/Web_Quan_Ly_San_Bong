-- Migration 027: Pending Refund Workflow ("Chờ hoàn cọc") & Manager Refund Limit
-- Idempotent MySQL 8.0+ migration

SET @db_name := DATABASE();

-- 1. Add refund workflow columns to bookings
SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_status');
SET @ddl := IF(@col_exists = 0, "ALTER TABLE `bookings` ADD COLUMN `refund_status` ENUM('none','pending','done') NOT NULL DEFAULT 'none' AFTER `refund_amount`", 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_bank_name');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `refund_bank_name` VARCHAR(80) NULL DEFAULT NULL AFTER `refund_status`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_account_no');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `refund_account_no` VARCHAR(30) NULL DEFAULT NULL AFTER `refund_bank_name`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_account_name');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `refund_account_name` VARCHAR(100) NULL DEFAULT NULL AFTER `refund_account_no`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_requested_at');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `refund_requested_at` DATETIME NULL DEFAULT NULL AFTER `refund_account_name`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_done_at');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `refund_done_at` DATETIME NULL DEFAULT NULL AFTER `refund_requested_at`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_done_by');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `refund_done_by` INT NULL DEFAULT NULL AFTER `refund_done_at`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'refund_transfer_ref');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `refund_transfer_ref` VARCHAR(100) NULL DEFAULT NULL AFTER `refund_done_by`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Add index on (refund_status, refund_requested_at)
SET @idx_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND INDEX_NAME = 'idx_bookings_refund_status');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE `bookings` ADD INDEX `idx_bookings_refund_status` (`refund_status`, `refund_requested_at`)', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Seed default manager refund limit (500,000 VND)
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('manager_refund_limit_vnd', '500000');

-- 4. Backfill legacy refunded bookings safely
UPDATE `bookings`
SET `refund_status` = 'done'
WHERE `refund_status` = 'none'
  AND `payment_status` LIKE 'Đã hoàn cọc%';
