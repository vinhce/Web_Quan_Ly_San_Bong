# Báo Cáo Kiểm Thử Giao Diện & Nghiệp Vụ Chốt Ca (Tab 8)

**Người thực hiện:** Nguyễn Quang Năng Tú (`PH62417`)  
**Ngày chạy kiểm thử:** 01/12/2026  
**Môi trường:** PHP `8.1.10` CLI (Laragon)

---

## 1. Kết quả `tests/test_v1_shifts_tab.php` (Giao diện Tab 8)

- **Kết quả tổng:** **16 / 16 PASS** (`EXIT=0`)
- **Nội dung đã xác minh:**
  - Đủ 10 mục điều hướng sidebar từ `nav-overview` đến `nav-settings` (trong đó có `nav-shifts` — *8. Chốt ca / Giao ca*).
  - Tab 8 hiển thị chấm trạng thái ca `#shift-nav-status-dot` và vùng nội dung `#tab-content-shifts`, `#shift-handover-card`.
  - `portal-admin/index.php` nạp đúng partial `tab8_shifts.php` và `js/admin.js` hỗ trợ điều hướng tab `shifts` (bí danh số `8`).

---

## 2. Kết quả `tests/test_v2_shifts_logic.php` (Nghiệp vụ & Phân quyền Chốt ca)

- **Kết quả tổng:** **18 / 18 PASS** (`EXIT=0`)
- **Các kịch bản nghiệp vụ đã kiểm chứng:**
  - Từ chối mở ca với tiền đầu ca âm (`< 0`).
  - Mở ca thành công và chặn mở ca thứ 2 khi đang có ca ở trạng thái `open` (kể cả khác nhân viên).
  - Bán dịch vụ tiền mặt cộng dồn chính xác vào tổng tiền mặt ca trực.
  - Chặn đối soát khi ca vẫn đang `open`; bắt buộc nhập lý do hợp lệ (chặn chuỗi ngắn/lặp rác) khi đếm lệch tiền mặt (`pending_explanation`).
  - Chống chốt ca 2 lần (`0 rows affected`).
  - Phân quyền: nhân viên (`staff`) bị chặn gọi chức năng đối soát; quản lý (`manager`) đối soát thành công chuyển ca sang `confirmed` và khóa sổ vĩnh viễn.
  - Cảnh báo mở ca quá lâu (`>= 12h` warning, `>= 16h` danger) và xuất báo cáo CSV có BOM UTF-8.
