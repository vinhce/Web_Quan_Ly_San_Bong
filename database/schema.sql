-- ===============================================================
-- CƠ SỞ DỮ LIỆU SÂN BÓNG PRO (quan_ly_san_bong)
-- Tối ưu bảo mật, chỉ mục (indexes) & ràng buộc toàn vẹn dữ liệu
-- ===============================================================

CREATE DATABASE IF NOT EXISTS `quan_ly_san_bong` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE `quan_ly_san_bong`;

-- 1. Bảng Người dùng & Phân quyền (Users & Auth)
CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(50) NOT NULL UNIQUE,
    `email` VARCHAR(100) NOT NULL UNIQUE,
    `phone` VARCHAR(20) NOT NULL,
    `full_name` VARCHAR(100) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('user', 'staff', 'manager', 'admin', 'walkin') NOT NULL DEFAULT 'user',
    `status` ENUM('active', 'locked') NOT NULL DEFAULT 'active',
    `must_change_password` TINYINT(1) NOT NULL DEFAULT 0,
    `points` INT NOT NULL DEFAULT 0,
    `customer_tier` VARCHAR(30) NOT NULL DEFAULT 'standard',
    `admin_note` TEXT NULL DEFAULT NULL,
    `version` INT NOT NULL DEFAULT 1,
    `totp_secret` VARCHAR(64) NULL DEFAULT NULL,
    `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `privacy_consent_at` DATETIME NULL DEFAULT NULL,
    `failed_attempts` INT NOT NULL DEFAULT 0,
    `lock_until` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_users_role` (`role`),
    INDEX `idx_users_email` (`email`),
    INDEX `idx_users_tier` (`customer_tier`),
    INDEX `idx_users_phone` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `password_resets` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `code_hash` CHAR(64) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `used_at` DATETIME DEFAULT NULL,
    `request_ip` VARCHAR(45) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_pw_reset_user_exp` (`user_id`, `expires_at`),
    INDEX `idx_pw_reset_created` (`created_at`),
    CONSTRAINT `fk_pw_resets_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Bảng Danh mục Sân bóng (Pitches)
CREATE TABLE IF NOT EXISTS `pitches` (
    `id` VARCHAR(20) PRIMARY KEY,
    `name` VARCHAR(100) NOT NULL,
    `type` INT NOT NULL COMMENT '5, 7 hoặc 11 người',
    `type_name` VARCHAR(50) NOT NULL,
    `size` VARCHAR(50) NOT NULL,
    `grass` VARCHAR(255) NOT NULL,
    `base_price` INT NOT NULL DEFAULT 0,
    `peak_price` INT NOT NULL DEFAULT 0,
    `weekend_price` INT NOT NULL DEFAULT 0,
    `status` VARCHAR(30) NOT NULL DEFAULT 'Hoạt động',
    `amenities_json` TEXT NULL,
    `variant` VARCHAR(50) NOT NULL DEFAULT 'standard',
    `description` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_pitches_type` (`type`),
    INDEX `idx_pitches_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Bảng Khung giờ đá (Time Slots)
CREATE TABLE IF NOT EXISTS `time_slots` (
    `id` VARCHAR(10) PRIMARY KEY,
    `slot_time` VARCHAR(50) NOT NULL,
    `start_time` VARCHAR(10) NOT NULL,
    `end_time` VARCHAR(10) NOT NULL,
    `is_peak` TINYINT(1) NOT NULL DEFAULT 0,
    `duration` DECIMAL(3,1) NOT NULL DEFAULT 1.0,
    INDEX `idx_slots_peak` (`is_peak`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Bảng Dịch vụ gia tăng (Extra Services)
CREATE TABLE IF NOT EXISTS `extra_services` (
    `id` VARCHAR(30) PRIMARY KEY,
    `name` VARCHAR(150) NOT NULL,
    `price` INT NOT NULL DEFAULT 0,
    `unit` VARCHAR(30) NOT NULL,
    `icon` VARCHAR(30) NOT NULL DEFAULT 'droplet',
    `stock_qty` INT NOT NULL DEFAULT 100,
    `min_stock_warning` INT NOT NULL DEFAULT 10,
    `track_inventory` TINYINT(1) NOT NULL DEFAULT 1,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Bảng Mã giảm giá (Vouchers)
CREATE TABLE IF NOT EXISTS `vouchers` (
    `code` VARCHAR(30) PRIMARY KEY,
    `description` VARCHAR(255) NOT NULL,
    `discount_type` ENUM('percent', 'fixed') NOT NULL DEFAULT 'percent',
    `discount_value` INT NOT NULL DEFAULT 0,
    `min_order` INT NOT NULL DEFAULT 0,
    `max_usage` INT NOT NULL DEFAULT 100,
    `used_count` INT NOT NULL DEFAULT 0,
    `max_per_user` INT NOT NULL DEFAULT 1,
    `valid_from` DATE NULL DEFAULT NULL,
    `valid_to` DATE NULL DEFAULT NULL,
    `pitch_type_limit` INT NULL DEFAULT NULL,
    `required_tier` VARCHAR(50) NULL DEFAULT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Bảng Đơn đặt sân (Bookings) - Chống IDOR, Double Booking, Race Condition
CREATE TABLE IF NOT EXISTS `bookings` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `code` VARCHAR(40) NOT NULL UNIQUE,
    `idempotency_key` VARCHAR(64) NULL DEFAULT NULL,
    `user_id` INT NULL DEFAULT NULL,
    `staff_id` INT NULL DEFAULT NULL,
    `customer_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(20) NOT NULL,
    `client_ip` VARCHAR(45) NULL DEFAULT NULL,
    `email` VARCHAR(100) NOT NULL DEFAULT 'khachhang@sanbongpro.vn',
    `pitch_id` VARCHAR(20) NOT NULL,
    `booking_date` DATE NOT NULL,
    `slot_id` VARCHAR(10) NOT NULL,
    `slot_time` VARCHAR(50) NOT NULL,
    `services_json` TEXT NULL,
    `voucher_code` VARCHAR(30) NULL DEFAULT NULL,
    `original_price` INT NOT NULL DEFAULT 0,
    `discount_amount` INT NOT NULL DEFAULT 0,
    `total_price` INT NOT NULL DEFAULT 0,
    `deposit_amount` INT NOT NULL DEFAULT 0,
    `deposit_rate` INT NOT NULL DEFAULT 30,
    `paid_amount` INT NOT NULL DEFAULT 0,
    `remaining_amount` INT NOT NULL DEFAULT 0,
    `status` VARCHAR(50) NOT NULL DEFAULT 'Đã xác nhận',
    `payment_status` VARCHAR(50) NOT NULL DEFAULT 'Chờ duyệt cọc',
    `payment_method` VARCHAR(50) NOT NULL DEFAULT 'VietQR Chuyển khoản',
    `cancel_policy_applied` VARCHAR(50) NULL DEFAULT NULL,
    `refund_amount` INT NOT NULL DEFAULT 0,
    `refund_status` ENUM('none', 'pending', 'done') NOT NULL DEFAULT 'none',
    `refund_bank_name` VARCHAR(80) NULL DEFAULT NULL,
    `refund_account_no` VARCHAR(30) NULL DEFAULT NULL,
    `refund_account_name` VARCHAR(100) NULL DEFAULT NULL,
    `refund_requested_at` DATETIME NULL DEFAULT NULL,
    `refund_done_at` DATETIME NULL DEFAULT NULL,
    `refund_done_by` INT NULL DEFAULT NULL,
    `refund_transfer_ref` VARCHAR(100) NULL DEFAULT NULL,
    `weeks_count` INT NOT NULL DEFAULT 1,
    `booking_mode` VARCHAR(20) NOT NULL DEFAULT 'single',
    `recurring_schedule_id` INT NULL DEFAULT NULL,
    `points_used` INT NOT NULL DEFAULT 0,
    `redeemed_bottles` INT NOT NULL DEFAULT 0,
    `points_awarded` TINYINT(1) NOT NULL DEFAULT 0,
    `points_awarded_amount` INT NOT NULL DEFAULT 0,
    `gift_deducted` TINYINT(1) NOT NULL DEFAULT 0,
    `maintenance_affected` TINYINT(1) NOT NULL DEFAULT 0,
    `maintenance_reason` VARCHAR(255) NULL DEFAULT NULL,
    `rescheduled_from_booking_id` INT NULL DEFAULT NULL,
    `privacy_consent_at` DATETIME NULL DEFAULT NULL,
    `note` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `expires_at` DATETIME NULL DEFAULT NULL,
    `grace_extended` TINYINT(1) NOT NULL DEFAULT 0,
    `grace_extended_at` DATETIME NULL DEFAULT NULL,
    `active_slot_key` VARCHAR(64) GENERATED ALWAYS AS (CASE WHEN `status` NOT IN ('Đã hủy', 'Khách chưa đến') AND `payment_status` NOT IN ('Đã hủy', 'Tịch thu cọc 30%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc') THEN CONCAT(`pitch_id`, '|', DATE_FORMAT(`booking_date`, '%Y-%m-%d'), '|', `slot_id`) ELSE NULL END) VIRTUAL,
    CONSTRAINT `fk_bookings_pitch` FOREIGN KEY (`pitch_id`) REFERENCES `pitches`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_bookings_slot` FOREIGN KEY (`slot_id`) REFERENCES `time_slots`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_bookings_user` FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL,
    INDEX `idx_pitch_date_slot` (`pitch_id`, `booking_date`, `slot_id`),
    INDEX `idx_bookings_user` (`user_id`),
    INDEX `idx_bookings_staff` (`staff_id`),
    INDEX `idx_bookings_date` (`booking_date`),
    INDEX `idx_bookings_phone` (`phone`),
    INDEX `idx_bookings_expires` (`expires_at`),
    INDEX `idx_bookings_recurring` (`recurring_schedule_id`),
    INDEX `idx_bookings_user_points` (`user_id`, `points_awarded`),
    INDEX `idx_bookings_date_status` (`booking_date`, `status`),
    INDEX `idx_bookings_pitch_date` (`pitch_id`, `booking_date`),
    INDEX `idx_bookings_refund_status` (`refund_status`, `refund_requested_at`),
    INDEX `idx_bookings_maintenance_affected` (`maintenance_affected`, `booking_date`),
    UNIQUE INDEX `uniq_booking_idempotency` (`idempotency_key`),
    UNIQUE INDEX `uniq_bookings_active_slot_key` (`active_slot_key`),
    INDEX `idx_bookings_client_ip_pending` (`client_ip`, `status`, `payment_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- So thu noi bo cua doi, tach biet voi thanh toan cho san.
CREATE TABLE IF NOT EXISTS `team_bill_splits` (
    `booking_id` INT NOT NULL PRIMARY KEY,
    `members_json` TEXT NOT NULL,
    `revision` INT UNSIGNED NOT NULL DEFAULT 1,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_team_split_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Bảng Cài đặt hệ thống (Settings)
CREATE TABLE IF NOT EXISTS `settings` (
    `setting_key` VARCHAR(100) PRIMARY KEY,
    `setting_value` TEXT NOT NULL,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Bảng Nhật ký thao tác (Audit Logs - Chỉ thêm, không xóa/sửa)
CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NULL DEFAULT NULL,
    `actor_name` VARCHAR(100) NULL DEFAULT NULL,
    `actor_role` VARCHAR(20) NULL DEFAULT NULL,
    `action` VARCHAR(80) NOT NULL,
    `target_type` VARCHAR(50) NULL DEFAULT NULL,
    `target_id` VARCHAR(50) NULL DEFAULT NULL,
    `booking_id` VARCHAR(40) NULL DEFAULT NULL,
    `old_value` TEXT NULL DEFAULT NULL,
    `new_value` TEXT NULL DEFAULT NULL,
    `ip` VARCHAR(45) NOT NULL DEFAULT '127.0.0.1',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_audit_user` (`user_id`),
    INDEX `idx_audit_action` (`action`),
    INDEX `idx_audit_target` (`target_type`, `target_id`),
    INDEX `idx_audit_booking` (`booking_id`),
    INDEX `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Bảng Chốt ca & Giao ca (Shifts)
CREATE TABLE IF NOT EXISTS `shifts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `staff_id` INT NOT NULL,
    `staff_name` VARCHAR(100) NOT NULL DEFAULT '',
    `start_time` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `end_time` DATETIME NULL DEFAULT NULL,
    `cash_total` INT NOT NULL DEFAULT 0,
    `transfer_total` INT NOT NULL DEFAULT 0,
    `initial_cash` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `actual_cash_received` INT NULL DEFAULT NULL,
    `actual_cash` DECIMAL(12,2) NULL DEFAULT NULL,
    `discrepancy_amount` INT NULL DEFAULT NULL,
    `cash_discrepancy` DECIMAL(12,2) NOT NULL DEFAULT 0,
    `discrepancy_reason` TEXT NULL DEFAULT NULL,
    `note` TEXT NULL DEFAULT NULL,
    `admin_note` TEXT NULL DEFAULT NULL,
    `status` ENUM('open', 'closed', 'confirmed') NOT NULL DEFAULT 'open',
    `confirmed_by` INT NULL DEFAULT NULL,
    `confirmed_at` DATETIME NULL DEFAULT NULL,
    INDEX `idx_shifts_staff` (`staff_id`),
    INDEX `idx_shifts_status` (`status`),
    INDEX `idx_shifts_start` (`start_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 11. Bảng Lịch sử bán lẻ nước & dịch vụ tại quầy (Service Sales)
CREATE TABLE IF NOT EXISTS `service_sales` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `service_id` VARCHAR(30) NOT NULL,
    `service_name` VARCHAR(150) NOT NULL,
    `quantity` INT NOT NULL DEFAULT 1,
    `unit_price` INT NOT NULL DEFAULT 0,
    `total_amount` INT NOT NULL DEFAULT 0,
    `payment_method` VARCHAR(50) NOT NULL DEFAULT 'Tiền mặt tại quầy',
    `booking_code` VARCHAR(40) NULL DEFAULT NULL,
    `staff_id` INT NULL DEFAULT NULL,
    `note` VARCHAR(255) NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_srv_sales_created` (`created_at`),
    INDEX `idx_srv_sales_staff` (`staff_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 12. Bảng Đối soát giao dịch ngân hàng (Bank Transactions - SePay VietQR Webhook)
CREATE TABLE IF NOT EXISTS `bank_transactions` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sepay_tx_id` VARCHAR(80) NULL DEFAULT NULL,
    `tx_fingerprint` VARCHAR(64) NOT NULL,
    `gateway` VARCHAR(50) NOT NULL DEFAULT 'SePay',
    `raw_gateway_env` VARCHAR(20) NULL DEFAULT NULL,
    `account_number` VARCHAR(50) NULL DEFAULT NULL,
    `reference_code` VARCHAR(100) NULL DEFAULT NULL,
    `transaction_content` TEXT NOT NULL,
    `detected_booking_code` VARCHAR(40) NULL DEFAULT NULL,
    `matched_booking_code` VARCHAR(40) NULL DEFAULT NULL,
    `original_booking_code` VARCHAR(32) NULL DEFAULT NULL,
    `transfer_amount` INT NOT NULL DEFAULT 0,
    `expected_amount` INT NOT NULL DEFAULT 0,
    `discrepancy_amount` INT NOT NULL DEFAULT 0,
    `match_status` ENUM('matched', 'underpaid', 'overpaid', 'unmatched', 'resolved', 'ignored') NOT NULL DEFAULT 'unmatched',
    `mismatch_reason` VARCHAR(255) NULL DEFAULT NULL,
    `raw_payload` LONGTEXT NULL DEFAULT NULL,
    `resolved_by` INT NULL DEFAULT NULL,
    `resolved_note` VARCHAR(255) NULL DEFAULT NULL,
    `transaction_date` DATETIME NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `resolved_at` DATETIME NULL DEFAULT NULL,
    UNIQUE KEY `uniq_sepay_tx_id` (`sepay_tx_id`),
    UNIQUE KEY `uniq_tx_fingerprint` (`tx_fingerprint`),
    INDEX `idx_bank_tx_env_status` (`raw_gateway_env`, `match_status`, `created_at`),
    INDEX `idx_bank_tx_original_code` (`original_booking_code`),
    INDEX `idx_bank_tx_status` (`match_status`),
    INDEX `idx_bank_tx_code` (`detected_booking_code`),
    INDEX `idx_bank_tx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Bảng Rate Limiting (Chống Brute Force, DoS nhẹ)
CREATE TABLE IF NOT EXISTS `rate_limits` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `ip_address` VARCHAR(45) NOT NULL,
    `action` VARCHAR(50) NOT NULL,
    `attempts` INT NOT NULL DEFAULT 1,
    `last_attempt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_ip_action` (`ip_address`, `action`),
    INDEX `idx_rate_limits_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===============================================================
-- DỮ LIỆU MẪU BAN ĐẦU (SEED DATA)
-- ===============================================================

-- 1. Tài khoản mặc định: Admin và User (Mật khẩu hash bằng Argon2id)
INSERT INTO `users` (`id`, `username`, `email`, `phone`, `full_name`, `password_hash`, `role`, `status`)
VALUES 
(1, 'admin', 'admin@sanbongpro.vn', '0987654321', 'Ban Quản Trị Sân', '$argon2id$v=19$m=65536,t=4,p=1$VTVUaVRrNThhNldzcENpZg$kNqghJJEnQqDG/6phhZwri5Q6skH+e/dy+/fZhkxqb8', 'admin', 'active'),
(2, 'user', 'khachhang@sanbongpro.vn', '0000000002', 'Trần Minh Hoàng', '$argon2id$v=19$m=65536,t=4,p=1$aVNqalJJSE5FMVN4b2YvaQ$7HiLuSfwNyejQCN9iT24mOGZiIpajMBrxFpY01kbgq4', 'user', 'active'),
(3, 'vxyen0801', 'vxyen0801@sanbongpro.vn', '0352313548', 'Quản Trị Viên (vxyen0801)', '$argon2id$v=19$m=65536,t=4,p=1$MHgzSUtGQnA1dE54YUpkWA$iy5TrvTKjwRBOtNvuU/aF0JQ1Cn0eCDr4N1Z2q/ot5A', 'admin', 'active')
ON DUPLICATE KEY UPDATE `password_hash`=VALUES(`password_hash`), `role`=VALUES(`role`), `status`=VALUES(`status`);

INSERT IGNORE INTO `users` (`id`, `username`, `email`, `phone`, `full_name`, `password_hash`, `role`, `status`)
VALUES
(4, 'nhanvien', 'nhanvien@sanbongpro.vn', '0352000111', 'Nhân Viên Trực Sân Ca 1', '$argon2id$v=19$m=65536,t=4,p=1$QlFIYnZIRlNaV3Nic1JwUw$dpni2Ou0GPfpjEfeFv47syHwOMDHcpxU0LmksbbT4HI', 'staff', 'active'),
(5, 'quanly', 'quanly@sanbongpro.vn', '0352000222', 'Nguyễn Hoàng Minh (Quản Lý Sân)', '$argon2id$v=19$m=65536,t=4,p=1$QlFIYnZIRlNaV3Nic1JwUw$dpni2Ou0GPfpjEfeFv47syHwOMDHcpxU0LmksbbT4HI', 'manager', 'active');

-- Tài khoản hội viên mẫu chỉ phục vụ hiển thị và kiểm thử; mật khẩu ngẫu nhiên không được lưu lại.
INSERT IGNORE INTO `users` (`username`, `email`, `phone`, `full_name`, `password_hash`, `role`, `status`)
VALUES
('demo_khach01', 'khachmau01@example.test', '0000000003', 'Nguyễn An Bình', '$argon2id$v=19$m=65536,t=4,p=1$bG90TS96TnNZUlN3cmFBdA$1J//G2LAELJoLf7NP+HDYxtuStR3XTC8DM3WgUgeK98', 'user', 'active'),
('demo_khach02', 'khachmau02@example.test', '0000000004', 'Trần Minh Khang', '$argon2id$v=19$m=65536,t=4,p=1$YUE0OXRjelRRN2doZVcuUg$aAzvgGYIdxMrWG3muygBC/mZ7eLST7y9G1acEszJ9o0', 'user', 'active'),
('demo_khach03', 'khachmau03@example.test', '0000000005', 'Lê Gia Huy', '$argon2id$v=19$m=65536,t=4,p=1$aXM2RlFYdk5ZYUlpOVYxQQ$16uTJ4e1Lh/arvK2F2S2H2wfQu6WDBpRCg4NEu9CALw', 'user', 'active');

-- 2. Dữ liệu Sân bóng
INSERT INTO `pitches` (`id`, `name`, `type`, `type_name`, `size`, `grass`, `base_price`, `peak_price`, `status`, `amenities_json`, `variant`, `description`)
VALUES
('P5-A', 'Sân 5 - Sân A', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo kim cương FIFA Quality Pro, đệm hạt cao su EPDM êm ái', 250000, 350000, 'Hoạt động', '["Đèn LED 400W chống chói", "Bãi đỗ ô tô & xe máy", "Nước suối miễn phí", "Phòng thay đồ & tắm nóng lạnh", "Wifi tốc độ cao", "Trọng tài theo yêu cầu"]', 'standard', 'Sân 5 chuẩn thi đấu mini, vị trí gần khán đài và khu dịch vụ tiện lợi.'),
('P5-B', 'Sân 5 - Sân B', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo monofilament cao cấp 50mm, thoát nước nhanh sau mưa', 250000, 350000, 'Hoạt động', '["Đèn LED 400W chống chói", "Bãi đỗ xe máy", "Nước suối", "Phòng thay đồ", "Wifi"]', 'bright', 'Sân 5 thoáng mát, trang bị lưới chắn bóng cao cấp quanh sân an toàn.'),
('P7-A', 'Sân 7 - Sân A (Trung tâm)', 7, 'Sân 7 người', '30m x 50m', 'Cỏ sợi đan mật độ cao, giảm thiểu trầy xước khi va chạm tối đa', 450000, 650000, 'Hoạt động', '["Hệ thống chiếu sáng 8 trụ LED", "Bãi xe ô tô rộng", "Phòng tắm nóng lạnh riêng", "Khu kỹ thuật khán đài", "Wifi", "Hỗ trợ quay phát Highlight"]', 'deep', 'Sân 7 trung tâm chuyên tổ chức giải đấu phong trào và giao hữu câu lạc bộ.'),
('P7-B', 'Sân 7 - Sân B', 7, 'Sân 7 người', '30m x 50m', 'Cỏ nhân tạo 5cm tiêu chuẩn quốc tế, hạt cao su đàn hồi cao', 400000, 600000, 'Hoạt động', '["Đèn LED công suất lớn", "Bãi đỗ xe ô tô", "Phòng thay đồ & tắm", "Nước suối miễn phí", "Wifi"]', 'twin', 'Sân 7 liền kề khu căng tin phục vụ nước giải khát và đồ ăn nhẹ.'),
('P7-C', 'Sân 7 - Sân C (Bảo trì cỏ)', 7, 'Sân 7 người', '30m x 50m', 'Đang nâng cấp mặt cỏ nhân tạo thế hệ mới', 400000, 600000, 'Bảo trì', '["Đèn LED", "Bãi xe", "Phòng thay đồ"]', 'muted', 'Sân đang trong giai đoạn nâng cấp bảo dưỡng mặt cỏ định kỳ.'),
('P11-GH', 'Sân 11 - Sân Ghép (A+B)', 11, 'Sân 11 người', '60m x 90m', 'Ghép từ 2 sân 7 chuẩn, cỏ đồng bộ phẳng tuyệt đối', 800000, 1200000, 'Hoạt động', '["Hệ thống đèn 12 cột chuẩn thi đấu", "Phòng họp đội bóng", "Bãi đỗ xe lớn", "Phòng tắm nóng lạnh", "Trọng tài VFF hỗ trợ"]', 'hero', 'Sân 11 ghép kích thước chuẩn giải phong trào lớn, đáp ứng thi đấu đỉnh cao.'),
('P5-C', 'Sân 5 - Sân C (Mới)', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo thế hệ 4 EvoFiber 60mm, chống nóng, hạt EPDM chính hãng', 280000, 380000, 'Hoạt động', '["Đèn LED 500W siêu sáng", "Bãi đỗ xe ô tô & xe máy", "Nước suối miễn phí", "Phòng thay đồ có máy lạnh", "Wifi 5G", "Camera an ninh 24/7"]', 'bright', 'Sân 5 mới nhất khu phức hợp, trang bị hiện đại nhất với cỏ thế hệ 4 chống nóng.'),
('P7-D', 'Sân 7 - Sân D (VIP)', 7, 'Sân 7 người', '32m x 52m', 'Cỏ lai tổng hợp Hybrid SIS (60% nhân tạo + 40% tự nhiên) chuẩn FIFA Quality Pro', 500000, 750000, 'Hoạt động', '["Hệ thống chiếu sáng 10 cột LED 1000W", "Phòng VIP khán đài có điều hòa", "Màn hình tỷ số điện tử", "Dịch vụ phát Livestream", "Bãi xe ô tô riêng", "Trọng tài VFF cấp 1"]', 'deep', 'Sân 7 VIP cao cấp nhất cụm, dành cho giải phong trào lớn và sự kiện thể thao doanh nghiệp.'),
('P5-D', 'Sân 5 - Sân D (Khán Đài Đông)', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo kim cương FIFA Quality Pro, hạt cao su EPDM êm chân', 250000, 350000, 'Hoạt động', '["Đèn LED 400W chống chói", "Bãi đỗ ô tô & xe máy", "Nước suối miễn phí", "Phòng thay đồ & tắm nóng lạnh", "Wifi tốc độ cao"]', 'standard', 'Sân 5 liền kề khu vực khán đài Đông, trang bị dàn đèn LED hiện đại và lưới chắn an toàn.'),
('P5-E', 'Sân 5 - Sân E (Mini VIP)', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo sợi gân kép đàn hồi giảm sốc tối đa, chống lật sơ mi', 280000, 380000, 'Hoạt động', '["Đèn LED 500W siêu sáng", "Bãi đỗ xe ô tô", "Phòng thay đồ có máy lạnh", "Wifi 5G", "Camera an ninh 24/7"]', 'bright', 'Sân 5 Mini VIP cỏ nhân tạo mềm mại, vị trí trung tâm tiện lợi cho các trận giao lưu thân hữu.'),
('P5-F', 'Sân 5 - Sân F (Trẻ Trung)', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo monofilament cao cấp 50mm, thoát nước nhanh sau mưa', 250000, 350000, 'Hoạt động', '["Đèn LED 400W chống chói", "Bãi xe máy", "Nước suối", "Phòng thay đồ", "Wifi"]', 'standard', 'Sân 5 tiêu chuẩn thi đấu nhanh, không gian thoáng đãng phù hợp giao hữu nhóm và câu lạc bộ trẻ.'),
('P7-E', 'Sân 7 - Sân E (Mặt Cỏ SIS)', 7, 'Sân 7 người', '30m x 50m', 'Cỏ lai tổng hợp Hybrid SIS Grass đàn hồi cao cấp chống trượt va chạm', 450000, 650000, 'Hoạt động', '["Hệ thống 8 trụ đèn LED 600W", "Bãi đỗ xe ô tô rộng", "Phòng tắm nóng lạnh riêng", "Khu kỹ thuật khán đài", "Wifi", "Hỗ trợ quay Highlight"]', 'deep', 'Sân 7 mặt cỏ công nghệ SIS chuẩn quốc tế, kiểm soát bóng tối ưu cho các trận cầu đỉnh cao.'),
('P7-F', 'Sân 7 - Sân F (Khán Đài B)', 7, 'Sân 7 người', '30m x 50m', 'Cỏ nhân tạo 50mm nhập khẩu Hà Lan, đệm êm ái chống ma sát', 420000, 620000, 'Hoạt động', '["Đèn LED công suất cao", "Khán đài B có mái che", "Phòng thay đồ & tắm", "Nước suối miễn phí", "Wifi"]', 'twin', 'Sân 7 cạnh khán đài B có mái che, trang bị cabin huấn luyện viên và khu khởi động riêng.'),
('P7-G', 'Sân 7 - Sân G (Đèn LED Pro)', 7, 'Sân 7 người', '30m x 50m', 'Cỏ sợi kim cương đệm hạt cao su nguyên sinh thân thiện môi trường', 420000, 620000, 'Hoạt động', '["Hệ thống chiếu sáng LED Pro 800W", "Bãi đỗ xe", "Phòng thay đồ", "Wifi tốc độ cao"]', 'bright', 'Sân 7 trang bị dàn đèn LED cao cấp 800W, thi đấu buổi tối cực rõ nét và không bị lóa mắt.'),
('P11-A', 'Sân 11 - Sân Tiêu Chuẩn Quốc Gia', 11, 'Sân 11 người', '68m x 105m', 'Kích thước chuẩn FIFA 68m x 105m, mặt cỏ tiêu chuẩn thi đấu chuyên nghiệp', 900000, 1400000, 'Hoạt động', '["Dàn đèn 12 cột chuẩn thi đấu quốc tế", "Khán đài 500 chỗ ngồi", "Phòng họp chiến thuật", "Bãi xe lớn", "Trọng tài VFF hỗ trợ"]', 'hero', 'Sân 11 chuẩn kích thước FIFA 68m x 105m, đáp ứng tổ chức các giải bóng đá chuyên nghiệp và phong trào quy mô lớn.'),
('P11-B', 'Sân 11 - Sân Ghép (C+D)', 11, 'Sân 11 người', '60m x 90m', 'Ghép linh hoạt từ 2 sân 7 C và D, cỏ đồng bộ phẳng tuyệt đối', 800000, 1200000, 'Hoạt động', '["Đèn LED 1000W", "Phòng thay đồ riêng", "Bãi đỗ xe ô tô", "Nước uống miễn phí", "Phát sóng trực tiếp"]', 'hero', 'Sân 11 ghép từ cụm sân 7 C và D, mặt sân đồng đều êm ái cho các giải đấu cúp.'),
('P11-C', 'Sân 11 - Sân Trung Tâm VFF', 11, 'Sân 11 người', '68m x 105m', 'Mặt cỏ FIFA Quality Pro và bảng tỷ số điện tử LED hiện đại', 950000, 1500000, 'Hoạt động', '["Dàn đèn LED 1200W chuyên dụng truyền hình", "Bảng tỷ số điện tử", "Phòng thay đồ máy lạnh", "Khán đài VIP", "Camera Livestream đa góc"]', 'hero', 'Sân 11 trung tâm hiện đại nhất hệ thống, tích hợp hệ thống bảng tỷ số LED và livestream đa góc máy phục vụ các giải đấu tranh cúp đỉnh cao.')
ON DUPLICATE KEY UPDATE `name`=`name`;

INSERT IGNORE INTO `pitches` (`id`, `name`, `type`, `type_name`, `size`, `grass`, `base_price`, `peak_price`, `weekend_price`, `status`, `amenities_json`, `variant`, `description`)
VALUES
('P5-G', 'Sân 5 - Sân G (Mẫu)', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo tiêu chuẩn, đệm hạt cao su', 260000, 360000, 390000, 'Hoạt động', '["Đèn LED", "Bãi xe máy", "Phòng thay đồ"]', 'standard', 'Sân 5 mẫu bổ sung để kiểm thử danh sách và đặt sân.'),
('P5-H', 'Sân 5 - Sân H', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo Monofilament 50mm, thoát nước nhanh sau mưa', 250000, 350000, 380000, 'Hoạt động', '["Đèn LED 400W chống chói", "Bãi đỗ ô tô & xe máy", "Nước suối miễn phí", "Phòng thay đồ", "Wifi"]', 'standard', 'Sân 5 chất lượng cao, vị trí thoáng mát.'),
('P5-I', 'Sân 5 - Sân I', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo kim cương FIFA Quality Pro, đệm cao su EPDM', 250000, 350000, 380000, 'Hoạt động', '["Đèn LED 400W chống chói", "Bãi đỗ xe", "Phòng thay đồ", "Wifi"]', 'bright', 'Sân 5 mới bổ sung mặt cỏ êm ái.'),
('P7-H', 'Sân 7 - Sân H (Mẫu)', 7, 'Sân 7 người', '30m x 50m', 'Cỏ nhân tạo sợi ngắn, thoát nước nhanh', 430000, 630000, 720000, 'Hoạt động', '["Đèn LED", "Bãi đỗ xe", "Nước uống"]', 'bright', 'Sân 7 mẫu bổ sung, phù hợp các trận giao hữu buổi tối.'),
('P7-I', 'Sân 7 - Sân I', 7, 'Sân 7 người', '30m x 50m', 'Cỏ sợi đan mật độ cao chuẩn thi đấu phong trào', 450000, 650000, 700000, 'Hoạt động', '["Hệ thống chiếu sáng 8 trụ LED", "Bãi xe ô tô", "Phòng tắm nóng lạnh", "Wifi"]', 'deep', 'Sân 7 khu khán đài C, đèn sáng rõ.'),
('P7-K', 'Sân 7 - Sân K', 7, 'Sân 7 người', '30m x 50m', 'Cỏ nhân tạo 5cm tiêu chuẩn quốc tế, đàn hồi êm', 450000, 650000, 700000, 'Hoạt động', '["Đèn LED công suất lớn", "Bãi đỗ xe", "Nước suối miễn phí", "Wifi"]', 'twin', 'Sân 7 tiêu chuẩn mới cho các trận giao hữu.'),
('P11-D', 'Sân 11 - Sân D (Mẫu)', 11, 'Sân 11 người', '68m x 105m', 'Cỏ nhân tạo tiêu chuẩn thi đấu', 920000, 1420000, 1550000, 'Hoạt động', '["Đèn thi đấu", "Khán đài", "Phòng thay đồ"]', 'hero', 'Sân 11 mẫu bổ sung để kiểm thử cấu hình và hiển thị.'),
('P11-E', 'Sân 11 - Sân E (Tiêu Chuẩn FIFA)', 11, 'Sân 11 người', '68m x 105m', 'Kích thước chuẩn FIFA 68m x 105m, cỏ tiêu chuẩn thi đấu quốc tế', 900000, 1200000, 1400000, 'Hoạt động', '["Dàn đèn 12 cột chuẩn thi đấu", "Khán đài có mái che", "Phòng họp chiến thuật", "Bãi xe lớn"]', 'hero', 'Sân 11 tiêu chuẩn quốc tế tổ chức các giải đấu chuyên nghiệp.'),
('P11-F', 'Sân 11 - Sân F (Khu Nam)', 11, 'Sân 11 người', '68m x 105m', 'Mặt cỏ FIFA Quality Pro thoát nước ngầm hiện đại', 900000, 1200000, 1400000, 'Hoạt động', '["Dàn đèn LED 1200W", "Phòng thay đồ máy lạnh", "Khán đài", "Camera Livestream"]', 'hero', 'Sân 11 khu Nam không gian rộng rãi cho các giải đấu cúp.');

-- 3. Dữ liệu Khung giờ
INSERT INTO `time_slots` (`id`, `slot_time`, `start_time`, `end_time`, `is_peak`, `duration`)
VALUES
('S01', '05:30 - 07:30', '05:30', '07:30', 0, 2.0),
('S02', '07:30 - 09:30', '07:30', '09:30', 0, 2.0),
('S03', '09:30 - 11:30', '09:30', '11:30', 0, 2.0),
('S04', '14:30 - 16:30', '14:30', '16:30', 0, 2.0),
('S05', '16:30 - 18:30', '16:30', '18:30', 1, 2.0),
('S06', '18:30 - 20:30', '18:30', '20:30', 1, 2.0),
('S07', '20:30 - 22:30', '20:30', '22:30', 0, 2.0)
ON DUPLICATE KEY UPDATE `slot_time`=`slot_time`;

-- 4. Dịch vụ phụ trợ
INSERT INTO `extra_services` (`id`, `name`, `price`, `unit`, `icon`)
VALUES
('SRV-WATER', 'Nước suối đóng chai (Thùng 24 chai Aquafina)', 120000, 'thùng', 'droplet'),
('SRV-WATER-BOTTLE', 'Nước suối lẻ Aquafina 500ml', 10000, 'chai', 'droplet'),
('SRV-BIB', 'Áo bib chia đội (Bộ 10 áo màu dạ quang)', 30000, 'bộ/trận', 'shirt'),
('SRV-BALL', 'Thuê bóng Động Lực FIFA Quality', 20000, 'quả/trận', 'ball'),
('SRV-REF', 'Trọng tài chuyên nghiệp bắt trận', 150000, 'trận', 'flag')
ON DUPLICATE KEY UPDATE `name`=`name`;

-- 5. Mã giảm giá
INSERT INTO `vouchers` (`code`, `description`, `discount_type`, `discount_value`, `min_order`, `max_usage`, `used_count`, `max_per_user`, `required_tier`, `is_active`)
VALUES
('WELCOME10', 'Giảm 10% tổng đơn cho khách hàng mới', 'percent', 10, 0, 100, 0, 1, NULL, 1),
('GIAM50K', 'Giảm ngay 50.000đ cho đơn đặt sân từ 500.000đ', 'fixed', 50000, 500000, 100, 0, 1, NULL, 1),
('VIPGOLD', 'Giảm 15% cho thành viên Vàng & Kim Cương', 'percent', 15, 300000, 100, 0, 1, 'vip,regular', 1),
('DATTHANG15', 'Giảm 15% ưu đãi hợp đồng đặt sân theo tháng', 'percent', 15, 800000, 100, 0, 1, NULL, 1),
('SINHVIEN30K', 'Giảm 30.000đ trợ giá học sinh - sinh viên', 'fixed', 30000, 200000, 100, 0, 1, NULL, 1),
('CUOITUAN100K', 'Giảm 100.000đ cho đơn đặt sân 11 người / Giải đấu', 'fixed', 100000, 900000, 100, 0, 1, NULL, 1)
ON DUPLICATE KEY UPDATE `description`=`description`;

-- 6. Cài đặt hệ thống mặc định
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
('deposit_rate', '30'),
('bank_name', 'MBBank'),
('bank_code', 'MB'),
('bank_account', '0352313548'),
('bank_holder', 'NGUYEN QUANG VINH'),
('hotline', '0352 313 548'),
('open_hours', '05:30 - 22:30 hàng ngày (kể cả Lễ, Tết)'),
('price_p5_base', '250000'),
('price_p5_peak', '350000'),
('price_p5_weekend', '380000'),
('price_p7_base', '450000'),
('price_p7_peak', '650000'),
('price_p7_weekend', '700000'),
('price_p11_base', '900000'),
('price_p11_peak', '1200000'),
('price_p11_weekend', '1400000'),
('hold_minutes', '10'),
('short_hold_minutes', '5'),
('short_hold_before_hours', '2'),
('grace_minutes', '5'),
('release_buffer_minutes', '2'),
('refund_full_hours', '24'),
('refund_partial_hours', '4'),
('auto_cancel_enabled', '1');

UPDATE `extra_services` SET `track_inventory` = 0 WHERE `id` = 'SRV-REF';
UPDATE `extra_services` SET `track_inventory` = 1, `stock_qty` = 80, `min_stock_warning` = 10 WHERE `id` IN ('SRV-WATER', 'SRV-WATER-BOTTLE', 'SRV-BIB', 'SRV-BALL');
UPDATE `pitches` SET `weekend_price` = 380000 WHERE `type` = 5 AND `weekend_price` = 0;
UPDATE `pitches` SET `weekend_price` = 700000 WHERE `type` = 7 AND `weekend_price` = 0;
UPDATE `pitches` SET `weekend_price` = 1400000 WHERE `type` = 11 AND `weekend_price` = 0;

-- ===============================================================
-- 13. GIAI ĐOẠN 5: CRM, LỊCH LẶP, WAITLIST, GIỜ VÀNG, GHÉP KÈO
-- ===============================================================

CREATE TABLE IF NOT EXISTS `customer_crm` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `phone` VARCHAR(20) NOT NULL UNIQUE,
    `full_name` VARCHAR(100) NULL,
    `customer_tier` ENUM('standard', 'regular', 'vip', 'warning_noshow') NOT NULL DEFAULT 'standard',
    `admin_note` TEXT NULL,
    `is_blacklisted` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX `idx_crm_phone` (`phone`),
    INDEX `idx_crm_tier` (`customer_tier`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `recurring_schedules` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `schedule_code` VARCHAR(40) NOT NULL UNIQUE,
    `customer_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(20) NOT NULL,
    `user_id` INT NULL DEFAULT NULL,
    `pitch_id` VARCHAR(20) NOT NULL,
    `slot_id` VARCHAR(10) NOT NULL,
    `day_of_week` TINYINT NOT NULL COMMENT '1=Thứ 2, 2=Thứ 3, ..., 6=Thứ 7, 7=Chủ Nhật',
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `weeks_count` INT NOT NULL DEFAULT 4,
    `is_open_ended` TINYINT(1) NOT NULL DEFAULT 0,
    `price_per_match` INT NOT NULL DEFAULT 0,
    `deposit_per_match` INT NOT NULL DEFAULT 0,
    `status` ENUM('active', 'paused', 'completed', 'cancelled') NOT NULL DEFAULT 'active',
    `note` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_recurring_pitch` FOREIGN KEY (`pitch_id`) REFERENCES `pitches`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_recurring_slot` FOREIGN KEY (`slot_id`) REFERENCES `time_slots`(`id`) ON DELETE CASCADE,
    INDEX `idx_recurring_day` (`day_of_week`, `slot_id`),
    INDEX `idx_recurring_phone` (`phone`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `waitlist` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `pitch_id` VARCHAR(20) NOT NULL,
    `booking_date` DATE NOT NULL,
    `slot_id` VARCHAR(10) NOT NULL,
    `customer_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(20) NOT NULL,
    `user_id` INT NULL DEFAULT NULL,
    `status` ENUM('waiting', 'notified', 'converted', 'cancelled') NOT NULL DEFAULT 'waiting',
    `notified_at` DATETIME NULL DEFAULT NULL,
    `note` VARCHAR(255) NULL,
    `converted_booking_code` VARCHAR(40) NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT `fk_waitlist_pitch` FOREIGN KEY (`pitch_id`) REFERENCES `pitches`(`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_waitlist_slot` FOREIGN KEY (`slot_id`) REFERENCES `time_slots`(`id`) ON DELETE CASCADE,
    INDEX `idx_waitlist_lookup` (`pitch_id`, `booking_date`, `slot_id`),
    INDEX `idx_waitlist_phone` (`phone`),
    INDEX `idx_waitlist_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `golden_hour_rules` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `rule_name` VARCHAR(100) NOT NULL,
    `pitch_type` INT NULL DEFAULT NULL,
    `day_of_week` TINYINT NULL DEFAULT NULL,
    `slot_id` VARCHAR(10) NULL DEFAULT NULL,
    `price_adjustment_type` ENUM('fixed', 'percent_discount', 'percent_surcharge') NOT NULL DEFAULT 'fixed',
    `adjustment_value` INT NOT NULL DEFAULT 0,
    `description` VARCHAR(255) NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_golden_lookup` (`pitch_type`, `day_of_week`, `slot_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `matchmaking_posts` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `post_code` VARCHAR(40) NOT NULL UNIQUE,
    `user_id` INT NULL DEFAULT NULL,
    `team_name` VARCHAR(100) NOT NULL,
    `captain_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(20) NOT NULL,
    `match_date` DATE NOT NULL,
    `slot_id` VARCHAR(10) NULL DEFAULT NULL,
    `slot_time` VARCHAR(50) NOT NULL,
    `pitch_id` VARCHAR(20) NULL DEFAULT NULL,
    `pitch_type` INT NOT NULL DEFAULT 7,
    `skill_level` ENUM('beginner', 'intermediate', 'advanced', 'all') NOT NULL DEFAULT 'intermediate',
    `fee_mode` ENUM('split_50_50', 'loser_pays', 'negotiable') NOT NULL DEFAULT 'split_50_50',
    `status` ENUM('pending', 'open', 'matched', 'closed', 'rejected') NOT NULL DEFAULT 'open',
    `opponent_team` VARCHAR(100) NULL DEFAULT NULL,
    `opponent_captain` VARCHAR(100) NULL DEFAULT NULL,
    `opponent_phone` VARCHAR(20) NULL DEFAULT NULL,
    `booking_code` VARCHAR(40) NULL DEFAULT NULL,
    `note` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NULL DEFAULT NULL,
    INDEX `idx_match_date` (`match_date`),
    INDEX `idx_match_status` (`status`),
    INDEX `idx_match_type` (`pitch_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `matchmaking_posts` (`post_code`, `team_name`, `captain_name`, `phone`, `match_date`, `slot_time`, `pitch_type`, `skill_level`, `fee_mode`, `status`, `note`) VALUES
('KEO-261112-E46E5', 'FC Bách Khoa Anh Em', 'Nguyễn Tiến Dũng', '0983123567', CURDATE(), '18:00 - 19:30', 7, 'intermediate', 'split_50_50', 'open', 'Đội văn phòng đá vui vẻ, giao lưu nước uống, không va chạm mạnh.'),
('KEO-261112-8CE41', 'FC Giao Lưu Thứ Năm', 'Lê Hoàng Nam', '0912345678', CURDATE(), '17:30 - 19:00', 7, 'beginner', 'split_50_50', 'open', 'Anh em cựu sinh viên thể dục nâng cao sức khỏe, kết thúc trận làm chầu bia.'),
('KEO-261112-56524', 'FC Thanh Xuân United', 'Trần Quang Huy', '0978345321', DATE_ADD(CURDATE(), INTERVAL 1 DAY), '19:30 - 21:00', 5, 'advanced', 'split_50_50', 'open', 'Tìm đội khá cứng giao hữu trước giải đấu quận, trọng tài sân bắt chuẩn.'),
('KEO-261112-0489B', 'FC Phủi Cầu Giấy', 'Vũ Đức Thịnh', '0904123890', DATE_ADD(CURDATE(), INTERVAL 1 DAY), '20:00 - 21:30', 5, 'all', 'loser_pays', 'open', 'Kèo giao hữu nhiệt huyết, thua trả toàn bộ tiền sân, có quay video trận đấu.');

-- ===============================================================
-- 14. GIAI ĐOẠN 6: VẬN HÀNH & THÔNG BÁO (NOTIFICATIONS, MAINTENANCE, EXPENSES)
-- ===============================================================

CREATE TABLE IF NOT EXISTS `notification_logs` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `booking_id` INT NULL DEFAULT NULL,
    `booking_code` VARCHAR(40) NULL DEFAULT NULL,
    `recipient` VARCHAR(100) NOT NULL,
    `channel` ENUM('telegram', 'zalo', 'sms', 'system') NOT NULL DEFAULT 'system',
    `event_type` VARCHAR(50) NOT NULL,
    `title` VARCHAR(255) NOT NULL,
    `content` TEXT NOT NULL,
    `status` ENUM('sent', 'failed', 'pending') NOT NULL DEFAULT 'sent',
    `response_payload` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_notif_booking` (`booking_code`),
    INDEX `idx_notif_channel` (`channel`),
    INDEX `idx_notif_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `pitch_maintenance` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `pitch_id` VARCHAR(20) NOT NULL,
    `start_date` DATE NOT NULL,
    `end_date` DATE NOT NULL,
    `start_time` VARCHAR(10) NOT NULL DEFAULT '05:30',
    `end_time` VARCHAR(10) NOT NULL DEFAULT '23:00',
    `reason` VARCHAR(255) NOT NULL,
    `status` ENUM('scheduled', 'in_progress', 'completed', 'cancelled') NOT NULL DEFAULT 'scheduled',
    `created_by` INT NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_maintenance_pitch` FOREIGN KEY (`pitch_id`) REFERENCES `pitches`(`id`) ON DELETE CASCADE,
    INDEX `idx_maint_dates` (`pitch_id`, `start_date`, `end_date`),
    INDEX `idx_maint_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `expenses` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `expense_code` VARCHAR(40) NOT NULL UNIQUE,
    `category` VARCHAR(50) NOT NULL,
    `category_name` VARCHAR(100) NOT NULL,
    `amount` INT NOT NULL DEFAULT 0,
    `expense_date` DATE NOT NULL,
    `payer_name` VARCHAR(100) NOT NULL DEFAULT 'Ban Quản Trị Sân',
    `staff_id` INT NULL DEFAULT NULL,
    `receipt_note` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_expenses_date` (`expense_date`),
    INDEX `idx_expenses_cat` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===============================================================
-- 15. GIAI ĐOẠN 7: ĐÁNH GIÁ VÀ NHẬN XÉT (REVIEWS)
-- ===============================================================

CREATE TABLE IF NOT EXISTS `reviews` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `booking_code` VARCHAR(40) NOT NULL UNIQUE,
    `pitch_id` VARCHAR(20) NOT NULL,
    `customer_name` VARCHAR(100) NOT NULL,
    `phone` VARCHAR(20) NOT NULL,
    `rating` TINYINT NOT NULL COMMENT '1 đến 5 sao',
    `comment` TEXT NULL,
    `staff_reply` TEXT NULL,
    `reply_by` INT NULL DEFAULT NULL,
    `reply_at` DATETIME NULL DEFAULT NULL,
    `status` ENUM('published', 'hidden') NOT NULL DEFAULT 'published',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT `fk_reviews_pitch` FOREIGN KEY (`pitch_id`) REFERENCES `pitches`(`id`) ON DELETE CASCADE,
    INDEX `idx_reviews_pitch` (`pitch_id`, `status`),
    INDEX `idx_reviews_rating` (`rating`),
    INDEX `idx_reviews_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===============================================================
-- 16. GIAI ĐOẠN 8: ĐIỂM THƯỞNG VÀ LỊCH SỬ TÍCH ĐIỂM (POINTS LOG)
-- ===============================================================

CREATE TABLE IF NOT EXISTS `points_log` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `booking_id` INT NULL DEFAULT NULL,
    `delta` INT NOT NULL,
    `reason` VARCHAR(255) NOT NULL,
    `admin_id` INT NULL DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_points_user` (`user_id`, `created_at`),
    INDEX `idx_points_admin` (`admin_id`),
    CONSTRAINT `fk_points_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES
('waitlist_hold_minutes', '15'),
('matchmaking_enabled', '1'),
('matchmaking_require_approval', '0'),
('reminder_enabled', '1'),
('reminder_hours_before', '2'),
('customer_notify_enabled', '0'),
('customer_notify_webhook', ''),
('booking_confirm_template', 'Sân Bóng Pro xác nhận đơn {code}: Sân {pitch_name}, ngày {date} khung giờ {slot_time}. Tổng: {total_price}đ (Cọc: {deposit_amount}đ).'),
('reminder_template', 'Nhắc lịch đá bóng: Đội bạn có ca lúc {slot_time} hôm nay ({date}) tại {pitch_name}. Mã vé: {code}. Vui lòng đến trước 15 phút!'),
('telegram_notify_enabled', '0'),
('telegram_bot_token', ''),
('telegram_chat_id', ''),
('tg_event_new_booking', '1'),
('tg_event_cancel', '1'),
('tg_event_shift_diff', '1'),
('tg_event_unmatched_tx', '1'),
('tg_event_low_stock', '1'),
('tg_event_waitlist', '1'),
('tg_event_matchmaking', '1'),
('tg_event_review', '1'),
('loyalty_points_per_10k', '1'),
('loyalty_bottle_cost_points', '100'),
('privacy_policy_version', '1.0'),
('manager_refund_limit_vnd', '500000');

-- ===============================================================
-- 17. TÀI KHOẢN HỆ THỐNG KHÁCH LẺ (WALK-IN) & VIEW ADMIN AUDIT LOGS
-- ===============================================================

INSERT IGNORE INTO `users` (`username`, `email`, `phone`, `full_name`, `password_hash`, `role`, `status`)
SELECT 'khachle', 'khachle@sanbongpro.local', '0000000000', 'Khách lẻ', '$argon2id$v=19$m=65536,t=4,p=1$DISABLED_NON_LOGIN$disabled', 'walkin', 'active'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM `users`
    WHERE `role` = 'walkin' OR `username` = 'khachle' OR `email` = 'khachle@sanbongpro.local'
);

CREATE OR REPLACE VIEW `admin_audit_logs` AS SELECT * FROM `audit_logs`;

