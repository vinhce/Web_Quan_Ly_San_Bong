# Người 3 — Giá/Voucher, Tài chính, Báo cáo & Bảo mật

> Phạm vi phụ trách: **Tab 5, 7, 8, 9, 10, 11**, đối soát 3 nguồn, RBAC & nhật ký Admin (Audit).
> Tài liệu mô tả đúng theo mã nguồn hiện tại; khi sửa logic hãy cập nhật lại file này.

## 1. Bản đồ mã nguồn

| Tab | Chức năng | Backend | Frontend |
|---|---|---|---|
| 5 | Bảng giá, gói tháng, giờ vàng, voucher | `api/services/admin_pricing_packages.php`, `api/services/admin_maintenance_vouchers.php` | `js/admin_pricing.js`, `js/admin_vouchers.js` |
| 7 | Duyệt cọc VietQR, đối soát giao dịch ngân hàng | `api/admin_finance.php` (`pending_deposits`, `bank_transactions`) | `js/admin_payments.js` |
| 8 | Mở ca / chốt ca / đối soát tiền mặt | `api/services/admin_shifts.php`, `api/services/finance_metrics_helper.php` | `js/admin_shifts.js` |
| 9 | Báo cáo doanh thu, chi phí, xuất CSV/Excel | `api/services/admin_finance_reports.php`, `api/admin_finance.php` (`*_expense`) | `js/admin_reports.js`, `js/admin_expenses.js` |
| 10 | Cài đặt hệ thống, nhân sự, sao lưu | `api/services/admin_settings.php`, `api/services/admin_staff_vouchers.php`, `api/services/admin_system_ops.php` | `js/admin_settings.js`, `js/admin_staff.js` |
| 11 | Nhật ký Admin (chỉ đọc) | `api/services/AdminLog*.php` | `js/admin_logs.js` |

Mọi request admin đi qua `api/admin.php`: bắt buộc đăng nhập vai trò `staff`/`manager`/`admin`, kiểm tra CSRF cho mọi request ghi dữ liệu, sau đó từng action tự kiểm tra quyền chi tiết (mục 3).

## 2. Cách tính tiền (nguồn sự thật duy nhất)

Toàn bộ Tab 1, 8, 9 dùng chung `finance_evaluate_booking_row()` trong `finance_metrics_helper.php`:

- **Đơn hủy / hoàn cọc 100%**: loại khỏi doanh thu.
- **Tịch thu cọc / Phạt 50% / Khách không đến**: chỉ ghi nhận số tiền khách đã thật sự trả (Phạt 50% = một nửa tiền cọc đã trả).
- **Đơn hợp lệ**: doanh thu ghi nhận = `total_price`; đã thu = `paid_amount` (không vượt `total_price`); chưa thu = phần còn lại.
- **Tách tiền mặt / chuyển khoản**: ưu tiên cột `cash_paid_amount` / `transfer_paid_amount`; nếu không có thì theo `payment_method` (`finance_split_paid_by_method()`).
- **Lợi nhuận** = Đã thu (tiền mặt + chuyển khoản) − Chi phí vận hành trong kỳ.
- **Tỷ lệ lấp đầy** = Giờ đã đặt ÷ (số ngày × số sân đang hoạt động × 14 giờ mở cửa/ngày).

## 3. Đối soát độc lập 3 nguồn (Tab 9)

API `action=reports` trả về khối `reconciliation` gồm 3 phép đối chiếu. Mỗi phép có `sourceTotal`, `reportTotal`, `diff`, `isMatched`:

| # | Khóa | Nguồn độc lập | So với | Ý nghĩa khi lệch |
|---|---|---|---|---|
| a | `bankCheck` | Tổng `transfer_amount` của `bank_transactions` trạng thái `matched`/`resolved` trong kỳ | Tiền chuyển khoản trong báo cáo | Có tiền vào tài khoản chưa gán đơn, hoặc đơn ghi "chuyển khoản" nhưng ngân hàng không có |
| b | `shiftCashCheck` | Tiền mặt các ca `closed`/`confirmed` (tiền đếm thực tế − tiền đầu ca) | Tiền mặt trong báo cáo | Thất thoát hoặc thu tiền mặt không ghi vào đơn |
| c | `pitchCollectedCheck` | Cọc đã thu + Tiền sân còn lại đã thu | Tiền sân đã thu | Sai lệch nội bộ dữ liệu đơn; kèm danh sách `deviantOrders` có cọc lệch chuẩn 30% (60% với gói tháng) |

`reconciliation.isMatched = true` chỉ khi cả 3 phép đều khớp. Ngày lọc `from`/`to` phải là ngày có thật (`finance_is_valid_ymd()`, ví dụ `2026-02-31` sẽ bị bỏ qua).

### Quy trình đối soát giao dịch VietQR (Tab 7)

1. Webhook SePay ghi giao dịch vào `bank_transactions` với `match_status`: `matched`, `underpaid`, `overpaid` hoặc `unmatched`.
2. Các giao dịch `unmatched`/`underpaid`/`overpaid` hiện ở bộ lọc **Chờ xử lý**.
3. Quản lý xử lý bằng một trong hai cách:
   - **Gán vào đơn** (`sub_action=assign_booking`): cộng tiền vào đơn, giao dịch chuyển `resolved`. Nếu giao dịch đang gắn với đơn khác thì đơn cũ được trừ đúng số tiền đó **một lần**.
   - **Đánh dấu xử lý** (`sub_action=resolve`, `resolved` hoặc `ignored`): bắt buộc ghi chú (ví dụ "CK nhầm, đã hoàn tiền").
4. Giao dịch đã `matched`/`resolved`/`ignored` **không thể** gán lại hay đổi trạng thái.
5. Giao dịch `ignored` không được tính là đã nhận cọc ở danh sách chờ cọc.

## 4. Phân quyền (RBAC)

| Thao tác | staff | manager | admin |
|---|:-:|:-:|:-:|
| Xem bảng giá, gói tháng, voucher (Tab 5) | ✓ | ✓ | ✓ |
| Sửa bảng giá, gói tháng, giờ vàng, voucher | ✗ | ✗ | ✓ |
| Lịch bảo trì sân | ✗ | ✓ | ✓ |
| Danh sách chờ cọc, đối soát VietQR (Tab 7) | ✗ | ✓ | ✓ |
| Mở ca / chốt ca (Tab 8) | ✓ (chỉ ca của mình) | ✓ | ✓ |
| Xác nhận đối soát ca | ✗ | ✓ | ✓ |
| Báo cáo doanh thu, xuất CSV/Excel, chi phí (Tab 9) | ✗ | ✓ | ✓ |
| Xem cài đặt (Tab 10) | ✓ (token Telegram bị che `********`) | ✓ | ✓ |
| Sửa cài đặt, quản lý nhân sự, sao lưu DB | ✗ | ✗ | ✓ |
| Nhật ký Admin, hậu kiểm, xuất CSV nhật ký (Tab 11) | ✗ | ✗ | ✓ |
| Chạy thủ công nhả đơn quá hạn | ✗ | ✗ | ✓ |

Ngoài ra:
- Tài khoản có `must_change_password = 1` bị chặn mọi thao tác cho tới khi đổi mật khẩu.
- Tài khoản bị khóa (`status = locked`) bị hủy phiên ngay ở request kế tiếp.
- Vượt quyền trả `403 ERR_FORBIDDEN` và ghi `error_log` cảnh báo kèm IP.

## 5. Nhật ký Admin (Tab 11)

- Nhật ký **chỉ đọc**: các action sửa/xóa (`audit_update`, `audit_delete`, ...) luôn trả `405 ERR_AUDIT_IMMUTABLE`.
- Mỗi mã hành động được khai báo trong `AdminLogRegistry.php`, chia 6 nhóm màu:

| Nhóm | Mã hiển thị | Ý nghĩa |
|---|---|---|
| `TD` | TD | Tạo / Duyệt |
| `XH` | XHC | Xóa / Hủy / Chi tiền |
| `CN` | CN | Cập nhật |
| `CB` | CB | Cảnh báo (ví dụ chốt ca lệch quỹ) |
| `TQ` | TQ | Tiền quầy |
| `TT` | AUTO | Tự động (cron, webhook) |

- Những thao tác bắt buộc ghi lý do (lệch quỹ khi chốt ca, sửa số tiền nhân viên đếm, đối soát ca lệch) dùng `validate_mandatory_audit_reason()`: tối thiểu `audit_reason_min_len` ký tự (mặc định 10), phải có chữ, không chỉ gồm số hoặc khoảng trắng.

## 6. Kiểm thử

Bộ test của Người 3 chạy trên CSDL local (cấu hình `.env`), tự tạo dữ liệu có tiền tố `[TEST]P3` và tự dọn sau khi chạy:

```bash
php tests/test_p3_vietqr_reconcile.php
php tests/test_p3_expenses_vouchers.php
php tests/test_p3_shift_close.php
```

| File | Nội dung |
|---|---|
| `tests/test_p3_vietqr_reconcile.php` | Tab 7: phân quyền, gán/gán lại giao dịch, resolve/ignore, bộ lọc, danh sách chờ cọc |
| `tests/test_p3_expenses_vouchers.php` | Tab 9 chi phí, Tab 5 voucher, kiểm tra ngày, lọc ngày báo cáo |
| `tests/test_p3_shift_close.php` | Tab 8: mở ca, chốt ca, lệch quỹ, đối soát ca (tự bỏ qua nếu có ca thật đang mở) |

Mỗi file in `PASS`/`FAIL` từng mục và trả exit code `0` khi toàn bộ đều đạt.
