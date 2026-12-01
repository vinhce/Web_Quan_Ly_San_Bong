# Báo Cáo Kiểm Thử Luồng Đặt Sân & Chống Trùng Giờ (V9 & V10)

**Người thực hiện:** Nguyễn Quang Năng Tú (`PH62417`)  
**Ngày chạy kiểm thử:** 01/12/2026  
**Môi trường:** PHP `8.1.10` CLI (Laragon)

---

## 1. Kết quả `tests/test_v9_booking_streamline.php`

- **Kết quả tổng:** **27 / 27 PASS** (`EXIT=0`)
- **Các nhóm kịch bản đã kiểm chứng:**
  1. Khách chưa đăng nhập trên `/booking`: mục thông tin ẩn mặc định, có khung `#summary-login-reminder` và nút tiếp tục checkout (`3/3 PASS`).
  2. Khách chưa đăng nhập gọi API `create_booking`: bị chặn `HTTP 401 ERR_UNAUTHORIZED` (`PASS`).
  3. Khách A đăng nhập đặt sân: lấy đúng `user_id`, tên và SĐT từ hồ sơ server, bỏ qua dữ liệu mạo danh từ client; điểm thưởng `points_log` gắn đúng `user_id` (`6/6 PASS`).
  4. Cách ly phiên giữa Khách A và Khách B (`2/2 PASS`).
  5. Tài khoản Admin portal không thể tự biến thành khách hàng trên trang đặt sân công khai (`403 ERR_FORBIDDEN`, `2/2 PASS`).
  6. Giữ nguyên trạng thái lựa chọn (draft `sessionStorage`) trước và sau khi chuyển sang `/login` (`3/3 PASS`).

---

## 2. Kết quả `tests/test_v10_overlap_and_toast.php`

- **Kết quả tổng:** **14 / 15 PASS** (`EXIT=1`, còn **1 FAIL** ở mục 2.1)
- **Chi tiết các mục đạt:**
  - Chuyển hướng đăng nhập khi chưa đăng nhập (`3/3 PASS`).
  - Gộp toast trùng nội dung, giới hạn 3 toast và chặn spam click nút checkout (`3/3 PASS`).
  - Chống trùng khoảng thời gian: ca `17:00 - 18:00` đặt thành công, ca chồng giờ `17:30 - 19:00` bị từ chối `409 ERR_DOUBLE_BOOKING`, ca liền kề `18:00 - 19:00` được chấp nhận (`3/3 PASS`).
  - 2 request đặt ca chồng giờ gửi đồng thời: chỉ đúng 1 request thành công (`PASS`).
  - 2 ca liền kề `14:00 - 15:00` và `15:00 - 16:00` đều đặt thành công (`PASS`).
- **Điểm ghi nhận cần theo dõi (FAIL):**
  - `2.1`: Kiểm tra gộp tất cả trường thiếu thành đúng 1 thông báo toast rõ ràng chưa khớp kỳ vọng assertion trong script `test_v10_overlap_and_toast.php`.
