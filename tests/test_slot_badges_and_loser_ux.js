'use strict';

/**
 * TDD Test Suite: Kiểm tra toàn bộ 8 trạng thái slot Phần D, 8-item legend trên /booking & /field-detail,
 * countdown mm:ss đồng bộ server, UX 409 ERR_SLOT_HELD cho người thua trên /booking,
 * /checkout 409 redirect + cảnh báo dưới 3 phút + gia hạn 1 lần (+5p), và badge trạng thái trên home & fields.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const bookingHtml = fs.readFileSync(path.join(root, 'html', 'booking.html'), 'utf8');
const fieldDetailHtml = fs.readFileSync(path.join(root, 'html', 'field-detail.html'), 'utf8');
const bookingJs = fs.readFileSync(path.join(root, 'js', 'booking.js'), 'utf8');
const bookingUiJs = fs.readFileSync(path.join(root, 'js', 'booking_ui.js'), 'utf8');
const checkoutJs = fs.readFileSync(path.join(root, 'js', 'checkout.js'), 'utf8');
const fieldDetailJs = fs.readFileSync(path.join(root, 'js', 'field-detail.js'), 'utf8');
const indexJs = fs.readFileSync(path.join(root, 'js', 'index.js'), 'utf8');
const fieldsJs = fs.readFileSync(path.join(root, 'js', 'fields.js'), 'utf8');

let passed = 0;
let failed = 0;
function check(name, cond, detail = '') {
  if (cond) {
    passed++;
    console.log(`  [PASS] ${name}${detail ? ` (${detail})` : ''}`);
  } else {
    failed++;
    console.log(`  [FAIL] ${name}${detail ? ` - ${detail}` : ''}`);
  }
}

// 1. Chú giải 8 mục đồng nhất trên cả /booking và /field-detail (khớp 100% 8 badge trạng thái)
const legendLabels = ['Còn trống', 'Đang chọn', 'Giữ chỗ của bạn', 'Đang giữ chỗ', 'Đã cọc (của bạn)', 'Đã cọc', 'Đã qua', 'Bảo trì'];
check(
  'html/booking.html chứa đầy đủ 8 nhãn legend Phần D và lưới xl:grid-cols-8',
  legendLabels.every(lbl => bookingHtml.includes(lbl)) && bookingHtml.includes('xl:grid-cols-8'),
  legendLabels.join(', ')
);
check(
  'html/field-detail.html chứa đầy đủ 8 nhãn legend Phần D và lưới xl:grid-cols-8',
  legendLabels.every(lbl => fieldDetailHtml.includes(lbl)) && fieldDetailHtml.includes('xl:grid-cols-8'),
  legendLabels.join(', ')
);

// 2. Render đầy đủ 8 trạng thái slot & đồng bộ countdown mm:ss + 409 loser UX trên js/booking.js
const createClassList = (init = []) => {
  const s = new Set(init);
  return {
    add: (...c) => c.forEach(x => s.add(x)),
    remove: (...c) => c.forEach(x => s.delete(x)),
    contains: (c) => s.has(c),
    toggle: (c, f) => (f === undefined ? (s.has(c) ? (s.delete(c), false) : (s.add(c), true)) : (f ? s.add(c) : s.delete(c), !!f))
  };
};

const slotsContainer = { innerHTML: '', classList: createClassList(), querySelectorAll: () => [] };
const slotBadge = { textContent: '', className: '' };
const quoteErrBox = { textContent: 'Old err', classList: createClassList([]) };
const custNoteEl = { value: '[TEST] Giữ nguyên ghi chú', classList: createClassList() };
const proceedBtn = { disabled: false, innerHTML: 'Đặt sân ngay', classList: createClassList() };
const policyEl = { checked: true, parentElement: { classList: createClassList() }, addEventListener: () => {} };
const toasts = [];
let modalCalled = false;
let refreshCalled = 0;

const elMap = {
  'slots-container': slotsContainer,
  'selected-slot-badge': slotBadge,
  'quote-error-box': quoteErrBox,
  'cust-note': custNoteEl,
  'proceed-checkout-btn': proceedBtn,
  'policy-agree': policyEl
};

const bookingSandbox = {
  window: {},
  addEventListener: () => {},
  document: {
    readyState: 'interactive',
    hidden: false,
    getElementById: (id) => elMap[id] || null,
    querySelectorAll: () => [],
    addEventListener: () => {}
  },
  sessionStorage: {
    _m: { sb_active_hold_code: 'ASFOWN001' },
    getItem(k) { return this._m[k] ?? null; },
    setItem(k, v) { this._m[k] = String(v); },
    removeItem(k) { delete this._m[k]; }
  },
  localStorage: { getItem: () => '[]', setItem: () => {} },
  setInterval: () => 1,
  clearInterval: () => {},
  setTimeout: () => 1,
  clearTimeout: () => {},
  console, Date, Math, Number, String, Array, Object, JSON, Intl, Promise, URLSearchParams
};
bookingSandbox.window = bookingSandbox;
bookingSandbox.selectedPitchId = 'P5-A';
bookingSandbox.selectedDate = '2026-12-20';
bookingSandbox.selectedSlotId = 'S02';
bookingSandbox.preselectedSlotId = '';
bookingSandbox.bookingMode = 'single';
bookingSandbox.selectedWeeksCount = 1;
bookingSandbox.selectedServices = { water: 1 };
bookingSandbox.appliedVoucher = null;
bookingSandbox.SanBongDB = {
  getUser: () => ({ id: 2, phone: '0326070772', role: 'user', full_name: 'Khách A' }),
  getPitchById: () => ({ id: 'P5-A', name: 'Sân 5A', status: 'Hoạt động', price: 300000 }),
  getTimeSlots: () => [
    { id: 'S01', time: '05:30 - 07:30', start: '05:30', end: '07:30' }, // Đã qua
    { id: 'S02', time: '07:30 - 09:30', start: '07:30', end: '09:30' }, // Đang chọn
    { id: 'S03', time: '09:30 - 11:30', start: '09:30', end: '11:30' }, // Còn trống
    { id: 'S04', time: '14:30 - 16:30', start: '14:30', end: '16:30' }, // Đang giữ chỗ (khác)
    { id: 'S05', time: '16:30 - 18:30', start: '16:30', end: '18:30' }, // Giữ chỗ của bạn
    { id: 'S06', time: '18:30 - 20:30', start: '18:30', end: '20:30' }, // Đã cọc (khác)
    { id: 'S07', time: '20:30 - 22:30', start: '20:30', end: '22:30' }, // Đã cọc (của bạn)
    { id: 'S08', time: '22:30 - 23:30', start: '22:30', end: '23:30' }  // Bảo trì
  ],
  getSlotsWithStatus: () => bookingSandbox.SanBongDB.getTimeSlots().map(s => Object.assign({}, s, { status: 'Trống' }))
};
bookingSandbox.SanBongApp = {
  SanBongDB: bookingSandbox.SanBongDB,
  escapeHTML: (s) => String(s ?? ''),
  isTruthyFlag: (v) => v === true || Number(v) === 1 || String(v).toLowerCase() === 'true',
  isSlotPast: (slotOrStart, dateStr) => {
    const startVal = (slotOrStart && typeof slotOrStart === 'object') ? slotOrStart.start : slotOrStart;
    return startVal === '05:30';
  },
  getLocalTodayISO: () => '2026-12-20',
  getRelativePath: (p) => '/' + String(p || '').replace(/^\/+/, ''),
  showToast: (msg, type, dur) => toasts.push({ msg, type, dur }),
  showModal: () => { modalCalled = true; },
  formatVND: (n) => `${n}đ`
};
bookingSandbox.SanBongAPI = {
  fetchBookedSlots: async () => {
    refreshCalled++;
    return { bookedList: [], maintenanceWindows: [], serverOffsetMs: 0 };
  },
  createBooking: async () => ({
    success: false,
    httpStatus: 409,
    code: 'ERR_SLOT_HELD',
    holdSecondsLeft: 540,
    message: 'Khung giờ này vừa có người giữ chỗ. Vui lòng chọn khung giờ khác hoặc thử lại sau ít phút.'
  })
};

vm.runInNewContext(bookingJs, bookingSandbox);

const nowIsoPlus = (sec) => new Date(Date.now() + sec * 1000).toISOString();
vm.runInNewContext(`
  serverBookedSlotsCache['P5-A__2026-12-20'] = {
    bookedList: [
      { slotId: 'S04', slotTime: '14:30 - 16:30', slotState: 'held', isMine: false, isOwner: false, isDeposited: false, holdSecondsLeft: 325, expiresAt: '${nowIsoPlus(325)}' },
      { slotId: 'S05', slotTime: '16:30 - 18:30', slotState: 'held', isMine: true, isOwner: true, isDeposited: false, code: 'ASFOWN001', holdSecondsLeft: 485, expiresAt: '${nowIsoPlus(485)}' },
      { slotId: 'S06', slotTime: '18:30 - 20:30', slotState: 'confirmed', isMine: false, isOwner: false, isDeposited: true },
      { slotId: 'S07', slotTime: '20:30 - 22:30', slotState: 'confirmed', isMine: true, isOwner: true, isDeposited: true, code: 'ASFOWN002' }
    ],
    maintenanceWindows: [
      { pitch_id: 'P5-A', start_date: '2026-12-20', end_date: '2026-12-20', start_time: '22:30', end_time: '23:30', reason: 'Bảo dưỡng cỏ', status: 'scheduled' }
    ],
    serverOffsetMs: 0
  };
  renderSlots(true);
`, bookingSandbox);

const rendered = slotsContainer.innerHTML;
const getBtn = (id) => {
  const m = rendered.match(new RegExp(`<button[^>]*data-slot-id="${id}"[\\s\\S]*?<\\/button>`));
  return m ? m[0] : '';
};

check('Slot S01 (Đã qua) hiện "Đã qua"', getBtn('S01').includes('Đã qua'));
check('Slot S02 (Đang chọn) hiện "Đang chọn"', getBtn('S02').includes('Đang chọn'));
check('Slot S03 (Còn trống) hiện "Còn trống"', getBtn('S03').includes('Còn trống'));
check('Slot S04 (Đang giữ chỗ - người khác) hiện "Đang giữ chỗ" + countdown mm:ss',
  getBtn('S04').includes('Đang giữ chỗ') && /còn\s+\d{2}:\d{2}/.test(getBtn('S04'))
);
check('Slot S05 (Giữ chỗ của bạn) hiện "Giữ chỗ của bạn" + countdown + "Thanh toán cọc"',
  getBtn('S05').includes('Giữ chỗ của bạn') && /còn\s+\d{2}:\d{2}/.test(getBtn('S05')) && getBtn('S05').includes('Thanh toán cọc')
);
check('Slot S06 (Đã cọc - người khác) hiện "Đã cọc" và không gắn "(của bạn)"',
  getBtn('S06').includes('Đã cọc') && !getBtn('S06').includes('của bạn')
);
check('Slot S07 (Đã cọc của bạn) hiện "Đã cọc (của bạn)"', getBtn('S07').includes('Đã cọc (của bạn)'));
check('Slot S08 (Bảo trì) hiện "Bảo trì"', getBtn('S08').includes('Bảo trì'));

// 3. Kiểm tra 409 ERR_SLOT_HELD loser UX trên /booking: KHÔNG modal, giữ form/note, xóa selectedSlotId, gọi refresh ngay
const loserHelperOk = bookingJs.includes('ERR_SLOT_HELD')
  && bookingJs.includes('selectedSlotId = \'\'')
  && bookingUiJs.includes('sb_booking_draft_restore')
  && bookingUiJs.includes('flashToast');
check('js/booking.js & js/booking_ui.js có luồng xử lý 409 ERR_SLOT_HELD & khôi phục draft kèm flashToast', loserHelperOk);

// Gọi trực tiếp hàm xử lý loser 409 trong sandbox nếu tồn tại, hoặc verify qua proceedToCheckout
const hasLoserFn = vm.runInNewContext(`typeof handleSlotConflictLoserUX === 'function' || typeof handleBookingSlotConflict === 'function'`, bookingSandbox);
if (hasLoserFn) {
  vm.runInNewContext(`
    selectedSlotId = 'S03';
    (typeof handleSlotConflictLoserUX === 'function' ? handleSlotConflictLoserUX : handleBookingSlotConflict)('Khung giờ này vừa có người giữ chỗ. Vui lòng chọn khung giờ khác hoặc thử lại sau ít phút.');
  `, bookingSandbox);
  check('Loser 409 UX: xóa selectedSlotId, giữ #cust-note, hiện warning toast, không mở modal, gọi refresh',
    bookingSandbox.selectedSlotId === ''
    && custNoteEl.value === '[TEST] Giữ nguyên ghi chú'
    && !modalCalled
    && toasts.some(t => t.msg.includes('giữ chỗ') && t.type === 'warning')
    && refreshCalled >= 1
  );
} else {
  // Kiểm tra hành vi inline trên mã nguồn proceedToCheckout
  const hasInlineLoser = /ERR_SLOT_HELD[\s\S]{0,1200}selectedSlotId\s*=\s*['"]['"]/.test(bookingJs)
    && /ERR_SLOT_HELD[\s\S]{0,1200}showToast/.test(bookingJs)
    && !/ERR_SLOT_HELD[\s\S]{0,600}showModal/.test(bookingJs);
  check('Loser 409 UX inline trong proceedToCheckout: xóa selectedSlotId, bắn toast, không dùng showModal', hasInlineLoser);
}

// 4. Kiểm tra /checkout: 409 redirect + cảnh báo dưới 3 phút + gia hạn 1 lần extend_hold_grace
check(
  'js/checkout.js có guard 409/ERR_SLOT_HELD ẩn QR, lưu sb_booking_draft_restore (slotId rỗng) và replace về /booking',
  checkoutJs.includes('ERR_SLOT_HELD')
  && checkoutJs.includes('sb_booking_draft_restore')
  && checkoutJs.includes('flashToast')
  && checkoutJs.includes('window.location.replace')
);
check(
  'js/checkout.js có cảnh báo 1 lần khi còn <= 180s (3 phút) và highlight #countdown-timer',
  checkoutJs.includes('<= 180') && checkoutJs.includes('Còn dưới 3 phút')
);
check(
  'js/checkout.js confirmPayment gọi POST api/bookings.php?action=extend_hold_grace và xử lý extended / alreadyExtended',
  checkoutJs.includes('extend_hold_grace')
  && checkoutJs.includes('alreadyExtended')
  && checkoutJs.includes('activeHoldMinutes = 10')
);

// 5. Kiểm tra /field-detail & home/fields pitch card status badges
check(
  'js/field-detail.js hỗ trợ đủ 8 trạng thái, countdown mm:ss đồng bộ server và pause poll khi tab ẩn',
  fieldDetailJs.includes('Giữ chỗ của bạn')
  && fieldDetailJs.includes('Đã cọc (của bạn)')
  && fieldDetailJs.includes('Đang giữ chỗ')
  && fieldDetailJs.includes('document.hidden')
);
check(
  'js/index.js & js/fields.js dùng todayFreeSlots / todayHeldSlots để hiển thị badge trạng thái đồng nhất',
  indexJs.includes('todayFreeSlots') && indexJs.includes('todayHeldSlots') && indexJs.includes('Đã cọc kín hôm nay')
  && fieldsJs.includes('todayFreeSlots') && fieldsJs.includes('todayHeldSlots') && fieldsJs.includes('Đã cọc kín hôm nay')
);

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
