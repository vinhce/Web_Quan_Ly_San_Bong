-- Migration 028: SePay/VietQR Payment Hardening & Pitch Maintenance Booking Protection
-- Idempotent MySQL 8.0+ migration

SET @db_name := DATABASE();

-- 1. Bookings: lock deposit_rate, track cumulative points_awarded_amount, and maintenance flags
SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'deposit_rate');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `deposit_rate` INT NOT NULL DEFAULT 30 AFTER `deposit_amount`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'points_awarded_amount');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `points_awarded_amount` INT NOT NULL DEFAULT 0 AFTER `points_awarded`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'maintenance_affected');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `maintenance_affected` TINYINT(1) NOT NULL DEFAULT 0 AFTER `gift_deducted`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'maintenance_reason');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `maintenance_reason` VARCHAR(255) NULL DEFAULT NULL AFTER `maintenance_affected`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND COLUMN_NAME = 'rescheduled_from_booking_id');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bookings` ADD COLUMN `rescheduled_from_booking_id` INT NULL DEFAULT NULL AFTER `maintenance_reason`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bookings' AND INDEX_NAME = 'idx_bookings_maintenance_affected');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE `bookings` ADD INDEX `idx_bookings_maintenance_affected` (`maintenance_affected`, `booking_date`)', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. Bank transactions: preserve gateway env, account_number, and original_booking_code
SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bank_transactions' AND COLUMN_NAME = 'raw_gateway_env');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bank_transactions` ADD COLUMN `raw_gateway_env` VARCHAR(20) NULL DEFAULT NULL AFTER `gateway`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bank_transactions' AND COLUMN_NAME = 'account_number');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bank_transactions` ADD COLUMN `account_number` VARCHAR(50) NULL DEFAULT NULL AFTER `raw_gateway_env`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @col_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bank_transactions' AND COLUMN_NAME = 'original_booking_code');
SET @ddl := IF(@col_exists = 0, 'ALTER TABLE `bank_transactions` ADD COLUMN `original_booking_code` VARCHAR(32) NULL DEFAULT NULL AFTER `matched_booking_code`', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bank_transactions' AND INDEX_NAME = 'idx_bank_tx_env_status');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE `bank_transactions` ADD INDEX `idx_bank_tx_env_status` (`raw_gateway_env`, `match_status`, `created_at`)', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx_exists := (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = @db_name AND TABLE_NAME = 'bank_transactions' AND INDEX_NAME = 'idx_bank_tx_original_code');
SET @ddl := IF(@idx_exists = 0, 'ALTER TABLE `bank_transactions` ADD INDEX `idx_bank_tx_original_code` (`original_booking_code`)', 'SELECT 1');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. Backfill points_awarded_amount for existing bookings where points were already awarded
UPDATE `bookings`
SET `points_awarded_amount` = LEAST(`paid_amount`, `total_price`)
WHERE `points_awarded` = 1
  AND `points_awarded_amount` = 0
  AND `paid_amount` > 0;
