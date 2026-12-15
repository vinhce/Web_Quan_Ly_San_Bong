# PROGRESS — TIẾN ĐỘ, TASK & LỊCH SỬ PHÁT HÀNH (SÂN BÓNG PRO)

> Tài liệu hợp nhất từ `PROGRESS.md`, `TASKS.md` và `docs/TIEN_DO.md`.
> Tài liệu liên quan: [README.md](README.md) · [PRD.md](PRD.md) · [ARCHITECTURE.md](ARCHITECTURE.md) · [DESIGN.md](DESIGN.md) · [docs/test_data_registry.md](docs/test_data_registry.md)

---

## 1. Trạng thái hiện tại (2026-12-15 · Nhánh `feat/vinh-luong-sepay` · `v20261214_v163`)

- **Phiên bản đang chạy live (`https://fxzioyr.id.vn`):** Commit `a01d50a` trên nhánh `feat/vinh-luong-sepay` (`?v=20261214_v163`), CSDL có **29 file migration (`001`..`028`, gồm 2 file `018`)**.
- **Trọng tâm đợt đang triển khai (SePay/VietQR + Chờ hoàn cọc + Bảo trì sân + QA V1–V3):**
  - [x] **Migration `027` & Quy trình Chờ hoàn cọc:** Thêm cột `refund_*`, nhập STK / hoàn tiền mặt khi hủy có hoàn tiền ở `/history`, che STK theo RBAC (Staff che STK; Manager xác nhận dưới hạn mức Tab 10; Admin toàn quyền), VietQR hoàn tiền ở Tab 7, loại đơn chờ/đã hoàn khỏi doanh thu Tab 9, log + Telegram + cron nhắc quá 24h.
  - [x] **Migration `028` & Bảo vệ đơn khi Sân bảo trì / SePay Hardening:** Hàm dùng chung `is_pitch_in_maintenance()` (khóa chéo Sân 7-A/7-B ↔ Sân 11-GH), webhook khớp đơn trên sân bảo trì chuyển `Chờ hoàn cọc 100%` (không cấp QR), tự hủy giữ chỗ chưa cọc khi bật bảo trì, xử lý đơn đã cọc tại Tab 4 (Đổi sân / Dời lịch / Hoàn 100%), cảnh báo ở `/history`, chặn check-in `409 ERR_PITCH_MAINTENANCE`, hoàn 100% không phạt khi khách hủy đơn thuộc sân bảo trì, tích điểm cộng dồn không vượt `total_price`, bắt buộc nhập mật khẩu Admin khi đổi STK VietQR.
  - [ ] **Đang làm dở / Cần vá nốt trước khi chốt 3 vòng QA sạch (`a01d50a`):**
    - Vòng 1 (Tự động): **12/12 bộ test PASS**, `0` lỗi lint PHP/JS (`qa_evidence/a01d50a/round1/`).
    - Vòng 2 (API & Sandbox live): **27/27 ca PASS** (`qa_evidence/a01d50a/round2/`).
    - Vòng 3 (Trình duyệt thật 1440×900 / 768×1024 / 390×844): **15/16 ca PASS**, **còn 1 lỗi ở mục `3.9` (Tab 7)** chưa sửa và chưa chạy lại 3 vòng sau sửa:
      1. `portal-admin/partials/tab7_deposits.php` đang trùng 3 thẻ `id="bank-tx-pagination"` (ở dòng 32, dòng 88 và dòng 183) khiến `document.getElementById('bank-tx-pagination')` trỏ sai khối.
      2. `renderBankTransactions()` trong `js/admin_payments.js` đang thiếu đoạn render nút phân trang vào `#bank-tx-pagination`; đồng thời dòng phụ ngày đá (`item.bookingDate`) ở bảng Chờ hoàn cọc chưa qua `formatBankDateTimeVN(...)` (vẫn hiện `YYYY-MM-DD`).
      3. Cần chép ảnh Vòng 3 sau khi chạy lại sạch vào `qa_evidence/<commit>/round3/` và ghi bổ sung mã `[TEST]` mới phát sinh vào [docs/test_data_registry.md](docs/test_data_registry.md).

---

## 2. Rà soát toàn repo: Những gì còn cần sửa / hoàn thiện (2026-12-15)

Kết quả kiểm tra trực tiếp mã nguồn, test và cấu hình hiện tại (khi rà soát: `php -l` / `node --check` 0 lỗi, **12/12 bộ test tự động PASS** lúc 20:51 GMT+7, riêng `test_pending_refund_workflow.php` còn `1 SKIP` do MySQL local tắt):

### 2.1 Lỗi chức năng & giao diện cần sửa trước khi chốt phát hành (Ưu tiên Cao)
1. **Tab 7 — Trùng ID phân trang & định dạng ngày phụ (`3.9`):**
   - `portal-admin/partials/tab7_deposits.php`: gỡ 2 thẻ trùng `id="bank-tx-pagination"` (dòng 32, 183), chỉ giữ 1 thẻ duy nhất ở Khối 2 (dòng 88).
   - `js/admin_payments.js`: khôi phục đoạn render thanh phân trang `#bank-tx-pagination` trong `renderBankTransactions()` và định dạng `item.bookingDate` (dòng 763) qua `formatBankDateTimeVN(...)`.
2. **Tab 10 (`tab9_settings.php` ↔ `js/admin_settings.js` ↔ `api/services/admin_settings.php`) — Nguy cơ ghi đè mất 18 cấu hình khi Lưu:**
   - `js/admin_settings.js` (dòng 184–212) đọc **18 trường `cfg-*` hiện không có trong DOM của `portal-admin/partials/tab9_settings.php`** (`cfg-hotline`, `cfg-open-hours`, `cfg-waitlist-hold-minutes`, `cfg-matchmaking-enabled`, `cfg-matchmaking-require-approval`, `cfg-refund-full-hours`, `cfg-refund-partial-hours`, `cfg-auto-cancel-enabled`, `cfg-reminder-enabled`, `cfg-reminder-hours-before`, `cfg-customer-notify-enabled`, `cfg-customer-notify-webhook`, `cfg-booking-confirm-template`, `cfg-reminder-template`, `cfg-tg-notify-enabled`, `cfg-tg-chat-id`, `cfg-tg-bot-token`, `cfg-tg-clear-token`).
   - Khi Admin bấm **"Lưu cấu hình hệ thống & VietQR"**, `saveAdminSettings()` gửi giá trị fallback mặc định/rỗng của các trường thiếu lên server, làm `api/services/admin_settings.php` **ghi đè mất cấu hình cũ** (như tắt Telegram/Nhắc lịch, xóa webhook thông báo khách). Cần sửa để chỉ gửi trường đang hiển thị trên form (hoặc giữ nguyên giá trị từ `loadedSettings` / bổ sung lại các ô cấu hình bị thiếu vào `tab9_settings.php`).

### 2.2 Vấn đề kỹ thuật, đồng bộ & bảo trì (Ưu tiên Trung bình)
3. **`index.html` lệch phiên bản cache-busting:** `html/*.html` và `portal-admin/index.php` đã ở `?v=20261214_v163`, nhưng `index.html` (dòng 181, 182, 521, 522) vẫn trỏ `?v=20261213_v159` (`site.min.css`, `core.bundle.js`) và `?v=20261130_v150` (`js/index.js`). Cần chạy `node scripts/bump_version.js <version>` cho cả `index.html` ở lần build/deploy kế tiếp.
4. **`tests/test_admin_log_ui.js` phụ thuộc múi giờ UTC (dòng 222):** Mock timestamp dùng `new Date().toISOString().slice(0, 10)` (UTC), trong khi UI nhóm ngày theo `Asia/Ho_Chi_Minh` (GMT+7), nên test sẽ FAIL nếu chạy từ `00:00` đến `06:59` sáng giờ Việt Nam.
5. **Hoàn tất chu kỳ 3 vòng QA sạch & dọn dữ liệu `[TEST]`:** Sau khi sửa mục (1) và (2) ở trên, cần deploy lên `https://fxzioyr.id.vn`, chạy lại trọn vẹn **Vòng 1 → Vòng 2 → Vòng 3** trên cùng 1 commit, lưu ảnh Vòng 3 vào `qa_evidence/<commit>/round3/`, cập nhật bổ sung các mã `[TEST]` của đợt `a01d50a` (`ASFF502469`, `ASFF406221`...) vào [docs/test_data_registry.md](docs/test_data_registry.md), rồi xin xác nhận chủ sân để dọn sạch dữ liệu `[TEST]`.
6. **Đồng bộ nhánh Git & dọn tài liệu lịch sử:**
   - Nhánh `feat/vinh-luong-sepay` đang chứa toàn bộ thay đổi mới nhất so với `main`; sau khi chốt 3 vòng QA sạch cần tạo PR/merge vào `main`.
   - Kiểm thử DB local trong `tests/test_pending_refund_workflow.php` đang bị `SKIP` khi MySQL local tắt; cần bật MySQL local nếu muốn chạy kiểm chứng cục bộ trước khi đẩy live.
   - `docs/BAO_CAO_SCAN_CONG_NO.md` (dòng 68) vẫn còn ghi chú lịch sử trỏ tên `TASKS.md` (cũ).

### 2.3 Vận hành Live, SEO & Tính năng mở rộng (Backlog)
7. **Cấu hình SePay Live trên `my.sepay.vn` (`Task 6.7`):** Chủ sân tự thêm tiền tố `ASFF`/`ASFS`/`ASFE` vào cấu trúc mã thanh toán chế độ Live trên `my.sepay.vn` (để webhook thật tự bắn khi khách chuyển khoản thật).
8. **SEO Google Search Central (`S2`–`S6`):** Sau mốc `S1` (`sitemap.php`, `seo_helper.php`, `noindex`), còn các nhóm tối ưu dài hạn: thay `<button onclick>` thẻ sân sang `<a href>` thật, bổ sung `<h1>` chuẩn ở `/booking`, tăng nội dung SSR + JSON-LD (`BreadcrumbList`, `SportsActivityLocation`), ảnh sân thật thay SVG placeholder và bỏ số liệu tĩnh.
9. **Tính năng mở rộng (`Task 6.8`–`6.10`):** Zalo ZNS / SMS Brandname, PWA offline quét QR tại quầy, biểu đồ SVG dự báo doanh thu & tỷ lệ lấp đầy.

---

## 3. Danh sách Task theo Giai đoạn

### Giai đoạn 1: Hạ tầng & Cơ sở dữ liệu
- [x] **Task 1.1:** Thiết kế CSDL 26 sân bóng (9 sân 5, 10 sân 7, 7 sân 11) trong `database/schema.sql`.
- [x] **Task 1.2:** Thiết lập kết nối PDO MySQL qua `.env` (`config/database.php`).
- [x] **Task 1.3:** Hoàn thiện **29 file migration (`001`..`028`, gồm 2 file `018`)** và tự kiểm chuẩn cấu trúc DB tự động trong `config/database.php`.
- [x] **Task 1.4:** Cấu hình Clean URLs, chặn thư mục nhạy cảm và `Cache-Control: no-store` qua `.htaccess`.

### Giai đoạn 2: Trải nghiệm Khách hàng & VietQR SePay
- [x] **Task 2.1:** Danh mục 26 sân kèm bảng giá theo khung giờ và dự báo thời tiết Open-Meteo.
- [x] **Task 2.2:** Ma trận **7 khung giờ 2 tiếng/ca (`05:30–22:30`)** chống trùng khoảng thời gian bằng giao dịch DB.
- [x] **Task 2.3:** Gói cố định 4/8/12 tuần (giảm 5%–15% kèm quà tài trợ) và chọn voucher 1 chạm.
- [x] **Task 2.4:** Tạo QR cọc 30% VietQR SePay (`ASFF`/`ASFS`/`ASFE`) tại `/checkout`.
- [x] **Task 2.5:** Webhook SePay tự động kích hoạt đơn (dual-mode Sandbox + Live), kiểm tra bảo trì & đối soát giao dịch ngân hàng.
- [x] **Task 2.6:** Phát hành vé điện tử QR Check-in và đánh giá 1–5 sao sau trận.
- [x] **Task 2.7:** Tích điểm hội viên (`points_log`), quên mật khẩu, yêu cầu hoàn cọc và chuẩn hóa `/history` tiếng Việt đầy đủ.
- [x] **Task 2.8:** Trang ghép kèo / tìm đối giao hữu (`/matchmaking`, che PII SĐT công khai) và đăng nhập sạch.

### Giai đoạn 3: Cổng Quản trị 11 Tab (`/portal-admin`)
- [x] **Task 3.1:** Cổng đăng nhập RBAC 3 cấp (`staff`, `manager`, `admin`) với phiên tối đa 24 giờ.
- [x] **Task 3.2:** **Tab 1 — Tổng quan & Đang chơi:** KPI doanh thu (`admin`), quét QR Check-in và quản lý ca `Giữ chỗ`.
- [x] **Task 3.3:** **Tab 2 — Lịch đặt sân Timeline:** Biểu đồ Gantt trong ngày, điều hành ca, Waitlist, lịch lặp & duyệt kèo.
- [x] **Task 3.4:** **Tab 3 — Đặt sân tại quầy:** Tạo đơn POS chống trùng và bán nước/dịch vụ trừ tồn kho.
- [x] **Task 3.5:** **Tab 4 — Quản lý sân bóng:** Quản lý 26 sân, lịch bảo trì, xử lý đơn bị ảnh hưởng (Đổi sân / Dời lịch / Hoàn 100%) và phản hồi đánh giá.
- [x] **Task 3.6:** **Tab 5 — Bảng giá & Voucher:** Giá theo khung giờ/cuối tuần, giờ vàng, gói tuần/tháng & voucher.
- [x] **Task 3.7:** **Tab 6 — Khách & Hội viên:** Bảng CRM 8 cột, 2 nút lọc (`Tất cả khách`, `Hội viên VIP`), bỏ cột công nợ & bỏ nhãn bùng, chỉnh điểm minh bạch.
- [x] **Task 3.8:** **Tab 7 — Duyệt cọc & Hoàn cọc VietQR:** Duyệt cọc, đối soát giao dịch SePay (tìm kiếm/lọc ngày/xuất CSV/`assign_booking`), hàng đợi Chờ hoàn cọc theo phân quyền & hạn mức. *(Còn sửa nốt hiển thị phân trang & ngày phụ ở mục `3.9`.)*
- [x] **Task 3.9:** **Tab 8 — Chốt ca / Giao ca:** Mở/đóng ca, kiểm đếm tiền mặt thực tế và xác minh chênh lệch (loại đơn hủy/chờ hoàn/đã hoàn).
- [x] **Task 3.10:** **Tab 9 — Báo cáo doanh thu:** 4 sub-tab sticky, biểu đồ SVG thuần, Sổ chi chung, đối chiếu 3 nguồn & chỉ số tiền đang chờ hoàn.
- [x] **Task 3.11:** **Tab 10 — Cài đặt hệ thống:** Chính sách cọc, cấu hình ngân hàng VietQR (bắt buộc nhập lại mật khẩu Admin khi đổi STK), nhân sự, hạn mức Manager hoàn cọc, thông báo & backup `.sql.gz`.
- [x] **Task 3.12:** **Tab 11 — Nhật ký Admin:** Grid 5 cột (nhóm màu `TD/XHC/CN/CB/TQ/AUTO`), hậu kiểm inline & Inverted Index không dấu (`audit_search_tokens`).

### Giai đoạn 4 & 5: Bảo mật, SEO, Kiểm thử & Triển khai
- [x] **Task 4.1:** Hoàn thiện 25+ hạng mục bảo mật (Argon2id, session 24h, CSRF, 2FA TOTP, khóa IDOR/Lost Update, chống lộ PII).
- [x] **Task 4.2:** Build Tailwind CSS & bundle JS (`core.bundle.js`, `admin.bundle.js`, `app.js`, `site.min.css`) cục bộ (**0 CDN ngoài**), đồng bộ cache-busting `?v=20261214_v163`.
- [x] **Task 4.3:** Thu thập & lập chỉ mục SEO (`S1` — 2026-11-30): thêm `sitemap.php`, `api/seo_helper.php`, `robots.txt`, `X-Robots-Tag: noindex, nofollow`, xử lý soft 404 sân không tồn tại (`S2–S6` còn mở).
- [x] **Task 5.1–5.3:** Triển khai HTTPS Clean URLs lên `https://fxzioyr.id.vn` trên nhánh `feat/vinh-luong-sepay` tới `a01d50a` (đang chạy dở chu kỳ 3 vòng QA để chốt sạch 100%).

### Giai đoạn 6: Đã vá bổ sung & Backlog mở
- [x] **Task 6.1–6.6 (`SRC-01` → `SRC-06`):** Vá xong IDOR, Lost Update, fail-closed session/DB, chuẩn hóa SĐT.
- [x] **Task 6.6b (`027`–`028`):** Hoàn thành quy trình Chờ hoàn cọc 3 cấp quyền, khóa chéo & bảo vệ đơn khi sân bảo trì, SePay dual-mode Sandbox/Live + tích điểm cộng dồn.
- [ ] **Task 6.6c (Ưu tiên ngay):** Sửa lỗi `3.9` Tab 7 (gỡ trùng `#bank-tx-pagination`, render phân trang & `formatBankDateTimeVN` cho ngày đá) + sửa lỗi Tab 10 ghi đè 18 trường cấu hình thiếu trên DOM + đồng bộ `?v=` cho `index.html` → commit/deploy → chạy lại đủ **3 vòng kiểm thử sạch liên tiếp** trên 1 commit → cập nhật & dọn dữ liệu `[TEST]` khi chủ sân đồng ý → merge về `main`.
- [ ] **Task 6.7:** Hoàn tất cấu hình tiền tố `ASFF`/`ASFS`/`ASFE` ở chế độ Live trên `my.sepay.vn` và chuyển `SEPAY_ENV=production` khi kích hoạt vận hành thật 100%.
- [ ] **Task 6.8:** Tích hợp gửi tin nhắn Zalo ZNS / SMS Brandname tự động khi cọc thành công.
- [ ] **Task 6.9:** Bổ sung Service Worker PWA hỗ trợ quét vé QR offline tại quầy.
- [ ] **Task 6.10:** Mở rộng biểu đồ SVG phân tích giờ lấp đầy và dự báo doanh thu tuần/tháng (kèm các hạng mục SEO `S2–S6`).

---

## 4. Lịch sử phát hành & nâng cấp kỹ thuật

| Đợt / Mốc | Nội dung trọng tâm | Kết quả kiểm chứng |
| :--- | :--- | :--- |
| **`V1` -> `V10`** | Xây dựng Tab 8 Chốt ca, Tab 7 duyệt cọc VietQR, Tab 3 POS bán nước, dữ liệu `[TEST]`, Tab 9 Báo cáo SVG/CSV, modular hóa <= 666 dòng/file | Đạt chuẩn phân quyền RBAC & 0 lỗi cú pháp |
| **`V11` (`v20261118_v95`)** | Hợp nhất Nhật ký Admin sang Tab 11, nâng cấp Tab 6 CRM 8 cột & `points_log` (`FOR UPDATE`), 25 hạng mục hardening, `001..017` migrations | Go-live `https://fxzioyr.id.vn` (`0` lỗi console/HTTP) |
| **`v135` (2026-11-22)** | Giữ phiên đăng nhập 24h (`86400s`), `currentCustomer()`, `Cache-Control: no-store`, chuẩn hóa khung giờ 2 tiếng & responsive UI | Đồng bộ toàn site & kiểm thử bảo mật PASS |
| **`v136` (2026-11-24)** | Migration `022`, voucher 1 chạm ở `/booking`, gỡ nút CTA thừa `/checkout`, Tab 1 popup `Giữ chỗ`, Tab 6 còn 2 lọc (`Tất cả`/`VIP`), Tab 7 căn giữa, Tab 8 xác minh lệch ca, Tab 9 4 sub-tab sticky | 19/19 bộ test PHP/JS & 41/41 Playwright E2E PASS |
| **`v137` -> `v139`** | Nâng cấp Tab 11 thành **CSS Grid 5 cột** (`TD/XHC/CN/CB/TQ/AUTO`), bỏ nhãn `Chỉ ghi thêm`/`Append-only`, thêm hậu kiểm inline & **Inverted Index thuần SQL (`023`)** | 24/24 test Inverted Index, 58/58 B1 & E2E Chrome PASS |
| **`v140` -> `v142` (2026-11-24)** | Việt hóa `statusPill()` (`/history`), gói cố định 4/8/12 tuần có cấu trúc, gộp chip phụ thu, căn cột nút `/history`, giữ ghi chú sạch khi đặt lại, build Tailwind cục bộ (0 CDN) | `test_history_ui_and_recurring.js`, `test_admin_log_ui.js`, `security_hardening_test.php` (30/30) PASS |
| **SEO `S0` & `S1` (2026-11-30)** | Khảo sát SEO 9 nhóm lỗi; triển khai `sitemap.php` (30 URL), `api/seo_helper.php`, `robots.txt`, `X-Robots-Tag: noindex, nofollow`, trả `404`/`410` thật cho sân không tồn tại | `17/17` kiểm tra S1 + hồi quy đạt (`php -l` 106/106, `node --check` 51/51, `security_hardening_test` 26/26) |
| **QA & Hardening (`024`–`028`, `v163`)** | Sửa toàn bộ lỗi QA (PII matchmaking, khóa chéo 7/11, CSRF sau đăng ký, session locking, gỡ chia tiền đội thừa), thêm Chờ hoàn cọc (`027`), Bảo trì sân + SePay hardening (`028`), đồng bộ `?v=20261214_v163` | Đang kiểm thử trên `a01d50a`: Vòng 1 `12/12` PASS, Vòng 2 `27/27` PASS, Vòng 3 `15/16` PASS (còn 1 lỗi `3.9` Tab 7) |

---

## 5. Bảng ánh xạ 11 Tab (`/portal-admin/` — `portal-admin/partials/sidebar.php`)

| Tab | Tên hiển thị | Mã tab (`?tab=`) | File Partial |
| :---: | :--- | :--- | :--- |
| **1** | Tổng quan & Đang chơi | `overview` | `portal-admin/partials/tab1_kpi.php` |
| **2** | Lịch đặt sân Timeline | `timeline` | `portal-admin/partials/tab2_timeline.php` |
| **3** | Đặt sân tại quầy | `quick-booking` | `portal-admin/partials/tab3_quick_booking.php` |
| **4** | Quản lý sân bóng | `pitches` | `portal-admin/partials/tab4_pitches.php` |
| **5** | Bảng giá & Voucher | `pricing` *(Admin)* | `portal-admin/partials/tab5_pricing.php` |
| **6** | Khách & Hội viên | `customers` | `portal-admin/partials/tab6_customers.php` |
| **7** | Duyệt cọc & Hoàn cọc VietQR | `payments` *(Manager/Admin duyệt, Staff xem che STK)* | `portal-admin/partials/tab7_deposits.php` |
| **8** | Chốt ca / Giao ca | `shifts` | `portal-admin/partials/tab8_shifts.php` |
| **9** | Báo cáo doanh thu | `reports` *(Manager/Admin)* | `portal-admin/partials/tab8_reports.php` |
| **10** | Cài đặt hệ thống | `settings` *(Admin)* | `portal-admin/partials/tab9_settings.php` |
| **11** | Nhật ký Admin | `logs` *(Admin)* | `portal-admin/partials/tab11_admin_logs.php` |

---

## 6. Tóm tắt 29 file Database Migrations (`001`..`028`, gồm 2 file `018`)

Hệ thống tự kiểm chuẩn cấu trúc DB qua `config/database.php` (`ensureSchemaInitialized()` tới `logs/.schema_v28_payment_maint_ready`):
- **`001`–`014`:** Nâng cấp cốt lõi đặt sân, thanh toán, phản hồi, ca trực (`010`), phân quyền, `points_log` (`013`) và danh mục 26 sân (`014`).
- **`015`–`017`:** Mở rộng `audit_logs` & `admin_note` (`015`), xóa bỏ hoàn toàn cột công nợ đọng (`016`–`017`) và chuẩn hóa tài khoản `walkin`.
- **`018` (2 file):** `018_create_password_resets.sql` (quên mật khẩu) và `018_update_2hour_time_slots.sql` (7 khung giờ liên tiếp 2 tiếng `05:30–22:30`, nghỉ trưa `11:30–14:30`).
- **`019`–`021`:** Index dashboard (`019`), bảng `monthly_packages` & cột `max_discount_amount` (`020`), idempotency & tỷ lệ điểm (`021`).
- **`022`–`023`:** Bảng hậu kiểm `audit_reviews` & cột xác minh lệch ca `shifts` (`022`), bảng Inverted Index thuần SQL `audit_search_tokens` (`023`).
- **`024`–`026`:** `024_fixed_pricing_p5_350k_and_payment_split.sql`, `025_fix_default_vouchers_and_review_rating.sql`, `026_cleanup_qa_test_data.sql`.
- **`027`:** `027_pending_refund_workflow.sql` — cột `refund_status`, thông tin STK hoàn cọc và hạn mức Manager.
- **`028`:** `028_payment_and_maintenance_hardening.sql` — chuẩn hóa thanh toán SePay (`original_booking_code`, `deposit_rate`, unique key giao dịch) và cờ bảo vệ đơn khi sân bảo trì (`maintenance_affected`).

---

## 7. Dữ liệu mẫu / `[TEST]` & Ghi chú dọn dẹp

- **Dữ liệu mẫu cũ:** Gồm ca Sân 5 (`P5-C`, `P5-D`, `P5-E`), ca Sân 11 (`P11-A`, `P11-B`, `P11-C` có bán nước và lệch tiền), 4 khoản chi mẫu và ca trực phát sinh. Lệnh dọn an toàn: `php tests/test_v5_sample_data.php --clean` (hoặc API `manage_sample_data?sub_action=clean`).
- **Dữ liệu `[TEST]` đợt kiểm thử SePay & Bảo trì sân:** Được ghi riêng tại [docs/test_data_registry.md](docs/test_data_registry.md) — **không tự xóa khi chưa có xác nhận từ chủ sân**.
