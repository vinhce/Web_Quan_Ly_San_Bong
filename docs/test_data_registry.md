# Nhật ký dữ liệu [TEST] & Backup – Sân Bóng Pro

> File này ghi lại toàn bộ mã đơn `[TEST]`, SĐT test, giao dịch giả (`QA...`), và bản sao lưu DB. Không lưu mật khẩu hoặc API key/secret.
> **Không xóa dữ liệu `[TEST]` khi chưa có xác nhận từ chủ sân.**

## 1. Backup DB trước Migration 028
- Live backup trước migration 028: `backup_sanbong_manual_20261214_034406.sql.gz` -> lưu tại `qa_evidence/9d5ef8f/backup_before_028.sql` (2505779 bytes, lúc 2026-12-13T20:44:36.339Z)

## 2. Đợt trước (chưa dọn)
- **Đơn kiểm thử SePay Audit (15 mã):** `ASFF749395`, `ASFS334735`, `ASFE575754`, `ASFF791792`, `ASFF407314`, `ASFF275386`, `ASFF680148`, `ASFF949306`, `ASFF480593`, `ASFF482698`, `ASFF738150`, `ASFF867442`, `ASFF166771`, `ASFF629800`, `ASFF985659`
- **Đơn tái hiện bảo trì B/C/D (3 mã):** `ASFF802704`, `ASFF932078`, `ASFF627004`
- **Đơn kiểm thử Chờ hoàn cọc (3 mã + tài khoản test):** `ASFF100268`, `ASFF765420`, `ASFF501472`; nhân sự test: `tqa_staff_804116`, `tqa_mgr_804116`, `tqa_staff_759262`, `tqa_mgr_759262`
- **Giao dịch Sandbox (`bank_transactions`):** `id` 33..48 (`QA_SB_574946_*`)

## 3. Đợt kiểm thử Vòng 1–3 (sau sửa lỗi)
- Round 2 (9d5ef8f, 2026-12-13T20:45:35.464Z): 

- Round 2 (9c02205, 2026-12-13T20:48:32.939Z): ASFE141180, ASFF367180, ASFF701531, ASFF769533, ASFF635211, ASFF375851, ASFF902048, ASFF738472, ASFF133044
- Round 2 (1bbf668, 2026-12-13T20:59:05.649Z): ASFF442175, ASFF632413, ASFF100680, ASFF250821, ASFF993486, ASFF521882, ASFF634187, ASFE612391, ASFS266930, ASFF856583, ASFF320846, ASFF644670, ASFF125975, ASFF429061, ASFF219905, ASFF808091, ASFF241790, ASFF407486
- Round 2 (1bbf668, 2026-12-13T21:06:27.369Z): ASFF461552, ASFF631740, ASFF421626, ASFF689431, ASFF516840, ASFF461063, ASFF861252, ASFE486692, ASFS704782, ASFF227162, ASFF206211, ASFF199173, ASFF206453, ASFF797986, ASFF386048, ASFF724222, ASFF365564, ASFF418831, ASFF806607, ASFF324987
- Round 2 (1bbf668, 2026-12-13T21:17:05.661Z): ASFF824249, ASFF432921, ASFF743438, ASFF373939, ASFF964944, ASFF700633, ASFF167836, ASFE428161, ASFS411839, ASFF803322, ASFF157607, ASFF132746, ASFS611260, ASFS720282, ASFS248445, ASFS779352, ASFS715969, ASFS280634, ASFF282436, ASFF500418, ASFF529470, ASFF122589, ASFF144922, ASFF246133, ASFF458292, ASFF204335, ASFF899672, ASFF157645

## 4. Đợt QA 15/12 & Kiểm thử Chu kỳ 1 (Local, 2026-12-16)
- **Đợt QA 15/12 trên live (giữ nguyên, không xóa khi chưa có lệnh chủ sân):**
  - Tài khoản khách test: SĐT `0961742853` (`user_id: 141`)
  - Mã đơn đặt sân: `ASFF701279`
  - Tin tìm đối (matchmaking): `KEO-261215-14903`
  - Yêu cầu quên mật khẩu: `2` yêu cầu phát sinh trong đợt QA 15/12
  - Giữ nguyên các mã bảo trì trước đó: `ASFF802704`, `ASFF932078`, `ASFF627004`
- **Chu kỳ 1 (2026-12-16, chỉ chạy trên MySQL + Apache local, tự dọn sạch sau mỗi lượt test):**
  - Dải tài khoản tạm Vòng 2 & Vòng 3: SĐT `0987002001`..`0987002009`, `0987003001`..`0987003002`
  - Mã đơn tạm Vòng 2/3: `ASFR2EXP`, `ASFR2MNT`, `ASFR2C24`, `ASFR2CMI`, `ASFR2CNR`, `ASFR3OK1`, `ASFR3HLD`, `ASFR3MNT`, `ASFR3CMP`, `ASFR3CAN`
  - Giao dịch SePay Webhook giả lập (local): `QA_R2_UND_*`, `QA_R2_PAR_*`, `QA_R2_OVR_*`, `QA_R2_MNT_*`

## 5. Đợt QA Hold Race, Grace/Buffer & Slot States (Local, 2026-12-16, v189)
- **Vòng 2 (`tests/test_hold_race_and_slot_states.php`, local, tự dọn sạch sau khi chạy):**
  - Tài khoản tạm (đã dọn, bảng `users` giữ nguyên 5 tài khoản demo): `0986003001`..`0986003005`, `0986003011`..`0986003013`
  - Dải mã đơn & giao dịch giả lập: `ASFUQ*`, `ASFBUF*`, `ASFPH*`, `ASFPC*`, `ASFE91*`, `QA_HR_LATEA_*`, `QA_HR_LATEB_*`, `QA_HR_LATEC_*`, `QA_HR_PAR5_*`
- **Vòng 3 (Playwright 2-Session Browser Race, local):**
  - Tài khoản tạm khách B (đã tách khỏi đơn và xóa khỏi `users`): `tmp_race_b_0199` / SĐT `0968000199`
  - Mã đơn `[TEST] Race Browser Check` (đã hủy giải phóng `P5-A` ngày `2026-12-17`): `ASFF949989`, `ASFF366697`
  - Giao dịch SePay Webhook giả lập (local): `QA_V3_BRW_1797418913` (`sepay_tx_id: 998913`), `QA_V3_BRW_1797418997` (`sepay_tx_id: 998997`)
