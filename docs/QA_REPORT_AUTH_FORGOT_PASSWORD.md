# Báo Cáo Kiểm Thử Luồng Quên Mật Khẩu & Đối Chiếu Lỗi Thực Tế

**Người thực hiện:** Nguyễn Quang Năng Tú (`PH62417`)  
**Ngày chạy kiểm thử:** 01/12/2026  
**Script kiểm thử:** `tests/test_forgot_password.php`

---

## 1. Tóm tắt kết quả chạy thực tế

- **Tổng kết:** **9 PASS | 5 FAIL | 0 SKIP** (`EXIT=1`)

---

## 2. Chi tiết các hạng mục đạt (`PASS`)

- **Routing & Bảo mật giao diện:**
  - `html/login.html` liên kết `#forgot-password-link` trỏ đúng `../forgot-password` (không dùng `href="#"`).
  - `.htaccess` định tuyến đầy đủ `/forgot-password`, `/forgot-password/`, `/html/forgot-password.html`.
- **Cơ sở dữ liệu & Migration:**
  - `database/migrations/018_create_password_resets.sql`, `database/schema.sql` và `config/database.php` đồng bộ bảng `password_resets` (`code_hash CHAR(64)`, `fk_pw_resets_user`), không chứa `DROP`/`TRUNCATE`.
  - Kiểm tra thực tế trên MySQL local: bảng `password_resets` tồn tại (`[PASS]`).
- **Kiểm soát request:**
  - Từ chối phương thức `GET` (`HTTP 405 ERR_METHOD_NOT_ALLOWED`).
  - Chặn thiếu/sai `csrf_token` (`HTTP 403 ERR_CSRF_INVALID`).
  - Bẫy Honeypot `website="spam"` trả `HTTP 200` nhưng không ghi bản ghi vào `password_resets`.

---

## 3. Các điểm không khớp cần lưu ý (`FAIL`)

1. **Test 1.3:** Kiểm tra giới hạn/selector giữa `forgot-password.html` (`159` dòng) và `forgot_password.js` (`259` dòng) báo chưa khớp điều kiện trong script test.
2. **Test 3.3, 3.5a, 3.5b, 3.6:** Các ca kiểm thử CLI subprocess với `FakePDO` trả về `HTTP 422` thay vì mã kỳ vọng (`404`/`200`/`429`) của test cũ — cần cập nhật lại mock/assertion trong `tests/test_forgot_password.php` cho khớp bản `api/auth.php` hiện tại.
