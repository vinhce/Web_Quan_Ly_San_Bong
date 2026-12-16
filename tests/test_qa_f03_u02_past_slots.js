'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const helpersSrc = fs.readFileSync(path.join(root, 'js', 'helpers.js'), 'utf8');
const fieldDetailSrc = fs.readFileSync(path.join(root, 'js', 'field-detail.js'), 'utf8');
const indexSrc = fs.readFileSync(path.join(root, 'js', 'index.js'), 'utf8');
const bookingSrc = fs.readFileSync(path.join(root, 'js', 'booking.js'), 'utf8');
const bookingUiSrc = fs.readFileSync(path.join(root, 'js', 'booking_ui.js'), 'utf8');

// 1. Kiểm tra helper dùng chung trong js/helpers.js
const hSandbox = {
  window: {},
  document: { querySelector: () => null },
  sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
  console,
  Intl,
  Date
};
hSandbox.window = hSandbox;
vm.runInNewContext(helpersSrc, hSandbox);

const H = hSandbox.SanBongHelpers || {};
assert.strictEqual(typeof H.isSlotPast, 'function', 'SanBongHelpers.isSlotPast phải tồn tại');
assert.strictEqual(typeof H.areAllSlotsPastToday, 'function', 'SanBongHelpers.areAllSlotsPastToday phải tồn tại');
assert.strictEqual(typeof H.getDefaultBookingDateISO, 'function', 'SanBongHelpers.getDefaultBookingDateISO phải tồn tại');

const sampleSlots = [
  { id: 'S01', time: '05:30 - 07:30', start: '05:30' },
  { id: 'S04', time: '14:30 - 16:30', start: '14:30' },
  { id: 'S05', time: '16:30 - 18:30', start: '16:30' },
  { id: 'S07', time: '20:30 - 22:30', start: '20:30' }
];

// Mock 15:00 +07:00 ngày 2026-12-16
const now1500 = new Date('2026-12-16T15:00:00+07:00');
assert.strictEqual(H.isSlotPast(sampleSlots[0], '2026-12-15', now1500), true, 'Ngày quá khứ phải là đã qua');
assert.strictEqual(H.isSlotPast(sampleSlots[0], '2026-12-17', now1500), false, 'Ngày tương lai không thể là đã qua');
assert.strictEqual(H.isSlotPast(sampleSlots[0], '2026-12-16', now1500), true, 'Ca 05:30 lúc 15:00 phải là đã qua');
assert.strictEqual(H.isSlotPast(sampleSlots[1], '2026-12-16', now1500), true, 'Ca 14:30 lúc 15:00 phải là đã qua');
assert.strictEqual(H.isSlotPast(sampleSlots[2], '2026-12-16', now1500), false, 'Ca 16:30 lúc 15:00 chưa qua');
assert.strictEqual(H.isSlotPast(sampleSlots[3], '2026-12-16', new Date('2026-12-16T20:30:00+07:00')), true, 'Đúng 20:30 ca 20:30-22:30 phải tính là đã qua');
assert.strictEqual(H.areAllSlotsPastToday(sampleSlots, new Date('2026-12-16T19:30:00+07:00')), false, '19:30 vẫn còn ca 20:30');
assert.strictEqual(H.getDefaultBookingDateISO(sampleSlots, new Date('2026-12-16T19:30:00+07:00')), '2026-12-16', '19:30 mặc định hôm nay');

const now2031 = new Date('2026-12-16T20:31:00+07:00');
assert.strictEqual(H.areAllSlotsPastToday(sampleSlots, now2031), true, '20:31 phải báo đã qua hết ca hôm nay');
assert.strictEqual(H.getDefaultBookingDateISO(sampleSlots, now2031), '2026-12-17', 'Sau ca cuối mặc định ngày mai');

// 2. Kiểm tra field-detail.js & index.js dùng chung isSlotPast / areAllSlotsPastToday
assert.ok(fieldDetailSrc.includes('isSlotPast('), 'js/field-detail.js phải dùng hàm isSlotPast dùng chung');
assert.ok(fieldDetailSrc.includes("'Đã qua'"), 'js/field-detail.js phải hiển thị trạng thái Đã qua cho ca quá giờ');
assert.ok(indexSrc.includes('areAllSlotsPastToday'), 'js/index.js phải kiểm tra areAllSlotsPastToday cho thẻ sân trang chủ');
assert.ok(indexSrc.includes('getDefaultBookingDateISO'), 'js/index.js phải dùng getDefaultBookingDateISO cho ô tìm kiếm ngày');

// 3. Kiểm tra /booking không tự chọn sẵn ca đầu tiên và reset ca khi đổi ngày
assert.ok(!/selectedSlotId\s*=\s*firstFree\s*\?\s*firstFree\.id\s*:\s*''/.test(bookingSrc), 'js/booking.js không được tự động chọn firstFree.id');
assert.ok(/function selectQuickDate[\s\S]*?selectedSlotId\s*=\s*''/.test(bookingSrc), 'selectQuickDate() phải reset selectedSlotId về rỗng khi đổi ngày');
assert.ok(/booking-date-input[\s\S]*?selectedSlotId\s*=\s*''/.test(bookingUiSrc), 'Đổi #booking-date-input phải reset selectedSlotId về rỗng');

console.log('PASS: test_qa_f03_u02_past_slots (all cases passed)');
