'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const bookingHtml = fs.readFileSync(path.join(root, 'html', 'booking.html'), 'utf8');
const bookingJs = fs.readFileSync(path.join(root, 'js', 'booking.js'), 'utf8');

// 1. Kiểm tra chú giải trong html/booking.html có trạng thái vàng "Giữ chỗ chờ cọc" và "Bảo trì"
assert.ok(bookingHtml.includes('Giữ chỗ chờ cọc'), 'Chú giải trong html/booking.html phải có "Giữ chỗ chờ cọc"');
assert.ok(bookingHtml.includes('Bảo trì'), 'Chú giải trong html/booking.html phải có "Bảo trì"');

// 2. Kiểm tra renderSlots(true) cho slot giữ chỗ của chính mình vs của người khác
const slotsContainer = { innerHTML: '', classList: { remove: () => {}, add: () => {} } };
const slotBadge = { textContent: '', className: '' };
const sandbox = {
  window: {},
  addEventListener: () => {},
  document: {
    getElementById: (id) => {
      if (id === 'slots-container') return slotsContainer;
      if (id === 'selected-slot-badge') return slotBadge;
      return null;
    },
    addEventListener: () => {}
  },
  sessionStorage: {
    getItem: (k) => (k === 'sb_active_hold_code' ? 'ASFS123456' : null),
    setItem: () => {},
    removeItem: () => {}
  },
  localStorage: { getItem: () => '[]', setItem: () => {} },
  setInterval: () => 1,
  clearInterval: () => {},
  setTimeout: () => 1,
  clearTimeout: () => {},
  console,
  Date,
  Math,
  Number,
  String,
  Array,
  Object,
  JSON,
  Intl
};
sandbox.window = sandbox;
sandbox.selectedPitchId = 'P7-A';
sandbox.selectedDate = '2026-12-20';
sandbox.selectedSlotId = '';
sandbox.preselectedSlotId = '';
sandbox.bookingMode = 'single';

sandbox.SanBongDB = {
  getUser: () => ({ id: 141, phone: '0961742853', role: 'user' }),
  getTimeSlots: () => [
    { id: 'S05', time: '16:30 - 18:30', start: '16:30', end: '18:30' },
    { id: 'S06', time: '18:30 - 20:30', start: '18:30', end: '20:30' }
  ],
  getSlotsWithStatus: () => [
    { id: 'S05', time: '16:30 - 18:30', start: '16:30', end: '18:30', status: 'Trống' },
    { id: 'S06', time: '18:30 - 20:30', start: '18:30', end: '20:30', status: 'Trống' }
  ]
};
sandbox.SanBongApp = {
  SanBongDB: sandbox.SanBongDB,
  escapeHTML: (s) => String(s ?? ''),
  isTruthyFlag: (v) => v === true || Number(v) === 1 || String(v).toLowerCase() === 'true',
  isSlotPast: () => false,
  getLocalTodayISO: () => '2026-12-16',
  getRelativePath: (p) => '/' + String(p || '').replace(/^\/+/, '')
};

vm.runInNewContext(bookingJs, sandbox);

// Nạp cache slot giữ chỗ: S05 của chính mình (isOwner: true), S06 của người khác (isOwner: false)
vm.runInNewContext(`
  serverBookedSlotsCache['P7-A__2026-12-20'] = {
    bookedList: [
      { slotId: 'S05', slotTime: '16:30 - 18:30', status: 'Chờ duyệt cọc', paymentStatus: 'Chờ cọc 30%', isDeposited: false, isOwner: true, code: 'ASFS123456' },
      { slotId: 'S06', slotTime: '18:30 - 20:30', status: 'Chờ duyệt cọc', paymentStatus: 'Chờ cọc 30%', isDeposited: false, isOwner: false }
    ],
    maintenanceWindows: []
  };
  renderSlots(true);
`, sandbox);

const html = slotsContainer.innerHTML;
const s05Match = html.match(/<button[^>]*data-slot-id="S05"[\s\S]*?<\/button>/);
const s06Match = html.match(/<button[^>]*data-slot-id="S06"[\s\S]*?<\/button>/);
assert.ok(s05Match && s06Match, 'Phải render đủ cả S05 và S06');

assert.ok(s05Match[0].includes('Giữ chỗ của bạn'), 'Slot S05 giữ chỗ của chính mình phải hiện "Giữ chỗ của bạn"');
assert.ok(s05Match[0].includes('Thanh toán cọc'), 'Slot S05 giữ chỗ của chính mình phải có nút "Thanh toán cọc"');
assert.ok(!s05Match[0].includes('Đăng ký chờ'), 'Slot S05 của chính mình KHÔNG được hiện "Đăng ký chờ"');
assert.ok(!s05Match[0].includes('openWaitlistPrompt'), 'Slot S05 của chính mình KHÔNG được mở hộp thoại waitlist');

assert.ok(s06Match[0].includes('Đăng ký chờ'), 'Slot S06 giữ chỗ của người khác vẫn hiện "Đăng ký chờ"');
assert.ok(s06Match[0].includes('openWaitlistPrompt'), 'Slot S06 giữ chỗ của người khác vẫn gọi openWaitlistPrompt');

console.log('PASS: test_qa_f20_u01_own_hold_and_legend (all cases passed)');
