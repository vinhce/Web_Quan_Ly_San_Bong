# Checklist Kiểm Tra Tương Tác UI/UX & Trình Duyệt

**Người thực hiện:** Nguyễn Quang Năng Tú (`PH62417`)  
**Ngày kiểm tra:** 01/12/2026  
**Phạm vi:** Trải nghiệm người dùng (UX), phản hồi thông báo (Toast), điều hướng Clean URLs và trạng thái form trên các trang khách hàng.

---

## 1. Checklist điều hướng & Clean URLs

| STT | Đường dẫn | Kỳ vọng điều hướng | Trạng thái |
| :--- | :--- | :--- | :--- |
| 1 | `/` | Mở trang chủ `index.html`, không có `/index.html` trên thanh địa chỉ | [x] Đạt |
| 2 | `/fields` | Hiển thị danh sách 26 sân bóng, bộ lọc loại sân hoạt động mượt | [x] Đạt |
| 3 | `/field-detail` | Hiển thị thông tin chi tiết sân, bảng giá và tiện ích | [x] Đạt |
| 4 | `/booking` | Chưa đăng nhập: lưu draft và chuyển hướng `/login` với nhắc nhở 1 dòng | [x] Đạt |
| 5 | `/checkout` | Hiển thị mã VietQR, số tiền cọc 30% và bộ đếm thời gian giữ chỗ 15 phút | [x] Đạt |
| 6 | `/success` | Hiển thị mã vé QR Check-in sau khi hoàn tất đặt sân | [x] Đạt |
| 7 | `/history` | Hiển thị lịch sử đặt sân, trạng thái tiếng Việt và chi tiết gói tuần | [x] Đạt |
| 8 | `/matchmaking` | Hiển thị danh sách tin tìm đối ghép kèo | [x] Đạt |
| 9 | `/login` & `/forgot-password` | Chuyển đổi tab Đăng nhập / Đăng ký và liên kết Quên mật khẩu hoạt động | [x] Đạt |

---

## 2. Checklist phản hồi UI & chống thao tác nhầm (UX)

- **Chống spam click / double-submit:** Nút xác nhận tại `/checkout` có cờ chặn bấm liên tiếp trong 1 giây (`[PASS]` theo `test_v10_overlap_and_toast.php`).
- **Thông báo Toast:** Tự động gộp các thông báo trùng nội dung và giới hạn tối đa 3 toast cùng lúc (`[PASS]`).
- **Highlight ô nhập thiếu:** Tự động cuộn và focus vào ô lỗi đầu tiên kèm viền đỏ `border-rose-500` (`[PASS]`).
- **Giữ trạng thái đặt sân:** Sau khi đăng nhập từ `/booking`, hệ thống khôi phục lại sân, ngày, khung giờ và dịch vụ đã chọn từ `sessionStorage` (`[PASS]` theo `test_v9_booking_streamline.php`).
