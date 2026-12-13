# Nhật ký dữ liệu [TEST] & Backup – Sân Bóng Pro

> File này ghi lại toàn bộ mã đơn `[TEST]`, SĐT test, giao dịch giả (`QA...`), và bản sao lưu DB. Không lưu mật khẩu hoặc API key/secret.
> **Không xóa dữ liệu `[TEST]` khi chưa có xác nhận từ chủ sân.**

## 1. Backup DB trước Migration 028
- (Chưa chạy backup — sẽ cập nhật ngay trước khi deploy bước 9)

## 2. Đợt trước (chưa dọn)
- **Đơn kiểm thử SePay Audit (15 mã):** `ASFF749395`, `ASFS334735`, `ASFE575754`, `ASFF791792`, `ASFF407314`, `ASFF275386`, `ASFF680148`, `ASFF949306`, `ASFF480593`, `ASFF482698`, `ASFF738150`, `ASFF867442`, `ASFF166771`, `ASFF629800`, `ASFF985659`
- **Đơn tái hiện bảo trì B/C/D (3 mã):** `ASFF802704`, `ASFF932078`, `ASFF627004`
- **Đơn kiểm thử Chờ hoàn cọc (3 mã + tài khoản test):** `ASFF100268`, `ASFF765420`, `ASFF501472`; nhân sự test: `tqa_staff_804116`, `tqa_mgr_804116`, `tqa_staff_759262`, `tqa_mgr_759262`
- **Giao dịch Sandbox (`bank_transactions`):** `id` 33..48 (`QA_SB_574946_*`)

## 3. Đợt kiểm thử Vòng 1–3 (sau sửa lỗi)
- (Sẽ cập nhật ngay khi tạo dữ liệu mới ở Vòng 2 & Vòng 3)
