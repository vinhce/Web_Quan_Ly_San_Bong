-- Migration 030: Drop retired Waitlist & Team Bill Splits tables, settings, audit logs and notification logs
-- Idempotent on MySQL 8.4+ and MariaDB 10.x

SET @db_name := DATABASE();

-- 1. Conditionally drop foreign keys on team_bill_splits and waitlist before dropping tables
SET @fk_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = @db_name
      AND TABLE_NAME = 'team_bill_splits'
      AND CONSTRAINT_NAME = 'fk_team_split_booking'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @ddl := IF(@fk_exists > 0, 'ALTER TABLE `team_bill_splits` DROP FOREIGN KEY `fk_team_split_booking`', 'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = @db_name
      AND TABLE_NAME = 'waitlist'
      AND CONSTRAINT_NAME = 'fk_waitlist_pitch'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @ddl := IF(@fk_exists > 0, 'ALTER TABLE `waitlist` DROP FOREIGN KEY `fk_waitlist_pitch`', 'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @fk_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = @db_name
      AND TABLE_NAME = 'waitlist'
      AND CONSTRAINT_NAME = 'fk_waitlist_slot'
      AND CONSTRAINT_TYPE = 'FOREIGN KEY'
);
SET @ddl := IF(@fk_exists > 0, 'ALTER TABLE `waitlist` DROP FOREIGN KEY `fk_waitlist_slot`', 'DO 0');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 2. Drop retired tables
DROP TABLE IF EXISTS `team_bill_splits`;
DROP TABLE IF EXISTS `waitlist`;

-- 3. Remove retired waitlist setting keys
SET @tbl_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'settings'
);
SET @ddl := IF(
    @tbl_exists > 0,
    'DELETE FROM `settings` WHERE `setting_key` IN (''waitlist_hold_minutes'', ''tg_event_waitlist'')',
    'DO 0'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 4. Remove retired WAITLIST_* audit search tokens, audit reviews, and audit logs
SET @tbl_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'audit_search_tokens'
);
SET @al_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'audit_logs'
);
SET @ddl := IF(
    @tbl_exists > 0 AND @al_exists > 0,
    'DELETE FROM `audit_search_tokens` WHERE `log_id` IN (SELECT `id` FROM `audit_logs` WHERE `action` IN (''WAITLIST_ASSIGN'', ''WAITLIST_CANCEL'', ''WAITLIST_NOTIFIED'', ''WAITLIST_HOLD_EXPIRED''))',
    'DO 0'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @tbl_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'audit_reviews'
);
SET @ddl := IF(
    @tbl_exists > 0 AND @al_exists > 0,
    'DELETE FROM `audit_reviews` WHERE `log_id` IN (SELECT `id` FROM `audit_logs` WHERE `action` IN (''WAITLIST_ASSIGN'', ''WAITLIST_CANCEL'', ''WAITLIST_NOTIFIED'', ''WAITLIST_HOLD_EXPIRED''))',
    'DO 0'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @ddl := IF(
    @al_exists > 0,
    'DELETE FROM `audit_logs` WHERE `action` IN (''WAITLIST_ASSIGN'', ''WAITLIST_CANCEL'', ''WAITLIST_NOTIFIED'', ''WAITLIST_HOLD_EXPIRED'')',
    'DO 0'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 5. Remove retired waitlist notification logs
SET @tbl_exists := (
    SELECT COUNT(*)
    FROM INFORMATION_SCHEMA.TABLES
    WHERE TABLE_SCHEMA = @db_name
      AND TABLE_NAME = 'notification_logs'
);
SET @ddl := IF(
    @tbl_exists > 0,
    'DELETE FROM `notification_logs` WHERE `event_type` IN (''waitlist_notify'', ''waitlist'', ''tg_waitlist'')',
    'DO 0'
);
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
