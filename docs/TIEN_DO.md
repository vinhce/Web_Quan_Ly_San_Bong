# TIẾN ĐỘ KỸ THUẬT PORTAL ADMIN & PHÁT HÀNH (`v20261124_v142`)

> Tổng quan xem tại [README.md](../README.md) · Phát hành xem tại [PROGRESS.md](../PROGRESS.md) · Task xem tại [TASKS.md](../TASKS.md).

## 1. Tổng hợp các đợt phát hành & nâng cấp
| Đợt / Mốc | Nội dung trọng tâm | Kết quả kiểm chứng |
| :--- | :--- | :--- |
| **`V1` -> `V10`** | Xây dựng Tab 8 Chốt ca, Tab 7 duyệt cọc VietQR, Tab 3 POS bán nước, dữ liệu `[TEST]`, Tab 9 Báo cáo SVG/CSV, modular hóa <= 666 dòng/file | Đạt chuẩn phân quyền RBAC & 0 lỗi cú pháp |
| **`V11` (`v20261118_v95`)** | Hợp nhất Nhật ký Admin sang Tab 11, nâng cấp Tab 6 CRM 8 cột & `points_log` (`FOR UPDATE`), 25 hạng mục hardening, `001..017` migrations | Go-live `https://fxzioyr.id.vn` (`0` lỗi console/HTTP) |
| **`v135` (2026-11-22)** | Giữ phiên đăng nhập 24h (`86400s`), `currentCustomer()`, `Cache-Control: no-store`, chuẩn hóa khung giờ 2 tiếng & responsive UI | Đồng bộ toàn site & kiểm thử bảo mật PASS |
| **`v136` (2026-11-24)** | Migration `022`, voucher 1 chạm ở `/booking`, gỡ nút CTA thừa `/checkout`, Tab 1 popup `Giữ chỗ`, Tab 6 còn 2 lọc (`Tất cả`/`VIP`), Tab 7 căn giữa, Tab 8 xác minh lệch ca, Tab 9 4 sub-tab sticky | 19/19 bộ test PHP/JS & 41/41 Playwright E2E PASS |
| **`v137` -> `v139`** | Nâng cấp Tab 11 thành **CSS Grid 5 cột** (`TD/XHC/CN/CB/TQ/AUTO`, 110 mã / 8 nhóm), bỏ nhãn `Chỉ ghi thêm`/`Append-only`, thêm hậu kiểm inline & **Inverted Index thuần SQL (`023`)** | 24/24 test Inverted Index, 58/58 B1 & E2E Chrome PASS |
| **`v140` -> `v142` (2026-11-24)** | Việt hóa `statusPill()` (`/history`), gói cố định 4/8/12 tuần có cấu trúc, gộp chip phụ thu, căn cột nút `/history`, giữ ghi chú sạch khi đặt lại, build Tailwind cục bộ (0 CDN) | `test_history_ui_and_recurring.js`, `test_admin_log_ui.js`, `security_hardening_test.php` (30/30) PASS |

## 2. Bảng ánh xạ 11 Tab (`/portal-admin/` — `portal-admin/partials/sidebar.php`)
| Tab | Tên hiển thị | Mã tab (`?tab=`) | File Partial |
| :---: | :--- | :--- | :--- |
| **1** | Tổng quan & Đang chơi | `overview` | `portal-admin/partials/tab1_kpi.php` |
| **2** | Lịch đặt sân Timeline | `timeline` | `portal-admin/partials/tab2_timeline.php` |
| **3** | Đặt sân tại quầy | `quick-booking` | `portal-admin/partials/tab3_quick_booking.php` |
| **4** | Quản lý sân bóng | `pitches` | `portal-admin/partials/tab4_pitches.php` |
| **5** | Bảng giá & Voucher | `pricing` *(Admin)* | `portal-admin/partials/tab5_pricing.php` |
| **6** | Khách & Hội viên | `customers` | `portal-admin/partials/tab6_customers.php` |
| **7** | Duyệt cọc VietQR | `payments` *(Manager/Admin)* | `portal-admin/partials/tab7_deposits.php` |
| **8** | Chốt ca / Giao ca | `shifts` | `portal-admin/partials/tab8_shifts.php` |
| **9** | Báo cáo doanh thu | `reports` *(Manager/Admin)* | `portal-admin/partials/tab8_reports.php` |
| **10** | Cài đặt hệ thống | `settings` *(Admin)* | `portal-admin/partials/tab9_settings.php` |
| **11** | Nhật ký Admin | `logs` *(Admin)* | `portal-admin/partials/tab11_admin_logs.php` |

## 3. Tóm tắt 24 file Database Migrations (`001`..`023`)
Hệ thống tự kiểm chuẩn cấu trúc DB qua `ensureSchemaInitialized()` trong `config/database.php` (chuỗi marker tới `logs/.schema_v23_audit_inverted_index_ready`):
- **`001`–`014`:** Nâng cấp cốt lõi đặt sân, thanh toán, phản hồi, ca trực (`010`), phân quyền, `points_log` (`013`) và danh mục 26 sân (`014`).
- **`015`–`017`:** Mở rộng `audit_logs` & `admin_note` (`015`), xóa bỏ hoàn toàn cột công nợ đọng (`016`–`017`) và chuẩn hóa tài khoản `walkin`.
- **`018` (2 file):** `018_create_password_resets.sql` (quên mật khẩu) và `018_update_2hour_time_slots.sql` (7 khung giờ liên tiếp 2 tiếng `05:30–22:30`, nghỉ trưa `11:30–14:30`).
- **`019`–`021`:** Index dashboard (`019`), bảng `monthly_packages` & cột `max_discount_amount` (`020`), idempotency & tỷ lệ điểm (`021`).
- **`022`–`023`:** Bảng hậu kiểm `audit_reviews` & cột xác minh lệch ca `shifts` (`022`), bảng Inverted Index thuần SQL `audit_search_tokens` (`023`).

## 4. Dữ liệu mẫu `[TEST]` & Trạng thái hiện tại
- **Bộ dữ liệu mẫu:** Gồm ca Sân 5 (`P5-C`, `P5-D`, `P5-E`), ca Sân 11 (`P11-A`, `P11-B`, `P11-C` có bán nước và lệch tiền), 4 khoản chi mẫu và ca trực phát sinh.
- **Lệnh dọn sạch an toàn:** `php tests/test_v5_sample_data.php --clean` (hoặc API `manage_sample_data?sub_action=clean`).
- **Lỗi mở hiện tại:** `0` (`https://fxzioyr.id.vn` hoạt động ổn định).

## 5. Khảo sát SEO Google Search Central (`S0` — 2026-11-30)
- **Môi trường:** Apache/MySQL local (`127.0.0.1`) đang tắt; khảo sát trực tiếp mã nguồn local + kiểm tra header/redirect trên `https://fxzioyr.id.vn` (trang chủ `200`, `0.171s`, `22,893 B`).
- **URL công khai (5):** `/` (`200`, `lang=vi`, 1 `h1`), `/fields` (`200`, 1 `h1`), `/field-detail?id=...` (`200`, `h1="Đang tải thông tin sân..."`), `/booking` (`200`, **0 `h1`**), `/matchmaking` (`200`, 1 `h1`). Tất cả đều **thiếu** `meta description`, `canonical`, Open Graph/Twitter, JSON-LD.
- **Trang riêng tư thiếu `noindex`:** `/checkout`, `/success`, `/history` (`200`, không có `meta robots`/`X-Robots-Tag`), `/api/*` thiếu header `X-Robots-Tag: noindex`. Đã có `noindex`: `/login`, `/forgot-password`, `403/404/500`, `/portal-admin/`.
- **HTML gốc (CSR vs SSR):** `#app-navbar`, `#app-footer`, danh sách sân, link sân, chi tiết sân và ghép kèo đều **rỗng trong HTML gốc** (chỉ hiện sau khi JS gọi API).
- **Điều hướng & liên kết:** Navbar/footer sinh bằng JS (`js/ui.js`); các thẻ sân dùng `<button onclick="openPitchDetail(...)">` thay vì `<a href>` tới trang chi tiết sân.
- **Trùng lặp URL:** `http://` -> `301 https://`, `/index.html` -> `301 /`, `/html/fields.html` -> `301 /fields`; nhưng `/fields` và `/fields/` đều trả `200` (chưa chuẩn hóa dấu `/`), chi tiết sân còn dùng query `?id=...`, thiếu `canonical` tuyệt đối.
- **Robots / Sitemap / 404:** Có `robots.txt` (`200`, 23 B, chưa trỏ `Sitemap:`); **chưa có** `sitemap.xml` (`404`). URL lạ trả `404` thật, nhưng `/field-detail?id=KHONG_TON_TAI` trả **`200` (soft 404)**.
- **Ảnh / CDN / Số liệu gán cứng:** 0 `<img>` thiếu `alt` (chưa có ảnh sân thật, chỉ SVG); 0 CDN CSS/Font (Tailwind & font cục bộ sẵn, chỉ có API động ngoài `open-meteo`/`vietqr`/`turnstile`); còn số liệu gán cứng giá `350k/450k/900k` trong `index.html` và `★ 5.0` trong `html/field-detail.html`.
- **Tổng lỗi mở SEO cần xử lý ở S1–S6:** 9 nhóm (thiếu `sitemap.xml`/`robots.txt`, thiếu `noindex` trang giao dịch & API, trùng URL dấu `/` + thiếu `canonical`, soft 404 & URL `?id=`, link sân bằng `onclick`, thiếu `description`/OG/Twitter & `h1` ở `/booking`, số liệu gán cứng, thiếu ảnh sân & JSON-LD, nội dung công khai phụ thuộc CSR).

## 6. Thu thập & Lập chỉ mục (`S1` — 2026-11-30)
- **Quyết định:** Dùng `api/seo_helper.php` làm cổng phục vụ Clean URLs (`/`, `/fields`, `/booking`, `/matchmaking`, `/field-detail`, trang riêng tư) để giữ nguyên các template HTML hiện có; giữ cơ chế redirect `http -> https` ở OneShield edge (tránh lỗi 403 trên LiteSpeed) kết hợp `301` bỏ `www.` và bỏ `/` cuối trong `.htaccess`.
- **Thay đổi:** Thêm `sitemap.php` (30 URL công khai, `lastmod` từ DB/file), `api/seo_helper.php` (canonical từ `APP_URL`, thẻ xác minh Google/Bing/Yandex từ `.env`, `404`/`410` thật cho sân không tồn tại/ẩn), `robots.txt`, `X-Robots-Tag: noindex, nofollow` cho API/Admin/riêng tư và `noindex` cho `checkout`/`success`/`history`.
- **Kiểm thử:** `17/17` kiểm tra S1 + hồi quy đạt (`php -l` 106/106, `node --check` 51/51, `security_hardening_test` 26/26). Còn mở `6` nhóm cho S2–S6.
