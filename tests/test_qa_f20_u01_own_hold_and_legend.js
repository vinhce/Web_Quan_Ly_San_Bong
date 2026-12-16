'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const bookingHtml = fs.readFileSync(path.join(root, 'html', 'booking.html'), 'utf8');
const bookingJs = fs.readFileSync(path.join(root, 'js', 'booking.js'), 'utf8');

// 1. Kiểm tra chú giải 8 mục Phần D trong html/booking.html dùng nhãn thống nhất
assert.ok(bookingHtml.includes('Giữ chỗ của bạn'), 'Chú giải trong html/booking.html phải có "Giữ chỗ của bạn"');
assert.ok(bookingHtml.includes('Đang giữ chỗ'), 'Chú giải trong html/booking.html phải có "Đang giữ chỗ"');
assert.ok(bookingHtml.includes('Đã cọc'), 'Chú giải trong html/booking.html phải có "Đã cọc"');
assert.ok(bookingHtml.includes('Bảo trì'), 'Chú giải trong html/booking.html phải có "Bảo trì"');
assert.ok(bookingHtml.includes('xl:grid-cols-8'), 'Chú giải 8 mục trong html/booking.html phải dùng lưới xl:grid-cols-8');

// 2. Kiểm tra renderSlots(true) cho slot giữ chỗ của chính mình vs của người khác
const createMockClassList = (initial = []) => {
  const set = new Set(initial);
  return {
    add: (...cls) => cls.forEach(c => set.add(c)),
    remove: (...cls) => cls.forEach(c => set.delete(c)),
    contains: (c) => set.has(c),
    toggle: (c, force) => {
      if (force === undefined) {
        if (set.has(c)) { set.delete(c); return false; }
        set.add(c); return true;
      }
      if (force) set.add(c); else set.delete(c);
      return Boolean(force);
    },
    toArray: () => Array.from(set)
  };
};
const slotsContainer = { innerHTML: '', classList: createMockClassList() };
const slotBadge = { textContent: '', className: '' };
const policyParent = { classList: createMockClassList(['text-rose-600', 'font-bold']) };
const policyListeners = {};
const policyCheckbox = {
  checked: false,
  parentElement: policyParent,
  addEventListener: (evt, fn) => { (policyListeners[evt] = policyListeners[evt] || []).push(fn); }
};
const createMockInput = () => {
  const listeners = {};
  return {
    value: '',
    classList: createMockClassList(['border-rose-500', 'ring-2', 'ring-rose-100']),
    addEventListener: (evt, fn) => { (listeners[evt] = listeners[evt] || []).push(fn); },
    _emit: (evt) => (listeners[evt] || []).forEach(fn => fn())
  };
};
const createMockError = () => ({ textContent: 'Lỗi nhập liệu', classList: createMockClassList() });
const mockElements = {
  'slots-container': slotsContainer,
  'selected-slot-badge': slotBadge,
  'policy-agree': policyCheckbox,
  'user-missing-phone': createMockInput(),
  'user-missing-phone-error': createMockError(),
  'cust-note': createMockInput(),
  'cust-note-error': createMockError(),
  'friend-name': createMockInput(),
  'friend-name-error': createMockError(),
  'friend-phone': createMockInput(),
  'friend-phone-error': createMockError()
};
const sandbox = {
  window: {},
  addEventListener: () => {},
  document: {
    readyState: 'interactive',
    getElementById: (id) => mockElements[id] || null,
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
  getPitchById: () => null,
  getTimeSlots: () => [
    { id: 'S05', time: '16:30 - 18:30', start: '16:30', end: '18:30' },
    { id: 'S06', time: '18:30 - 20:30', start: '18:30', end: '20:30' },
    { id: 'S07', time: '20:30 - 22:30', start: '20:30', end: '22:30' }
  ],
  getSlotsWithStatus: () => [
    { id: 'S05', time: '16:30 - 18:30', start: '16:30', end: '18:30', status: 'Trống' },
    { id: 'S06', time: '18:30 - 20:30', start: '18:30', end: '20:30', status: 'Trống' },
    { id: 'S07', time: '20:30 - 22:30', start: '20:30', end: '22:30', status: 'Trống' }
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

const legacyQueueLabel = 'Đăng ' + 'ký chờ';
const legacyQueueFn = 'open' + 'Wait' + 'listPrompt';

assert.ok(s05Match[0].includes('Giữ chỗ của bạn'), 'Slot S05 giữ chỗ của chính mình phải hiện "Giữ chỗ của bạn"');
assert.ok(s05Match[0].includes('Thanh toán cọc'), 'Slot S05 giữ chỗ của chính mình phải có nút "Thanh toán cọc"');
assert.ok(!s05Match[0].includes(legacyQueueLabel), 'Slot S05 của chính mình KHÔNG được hiện nhãn hàng đợi cũ');
assert.ok(!s05Match[0].includes(legacyQueueFn), 'Slot S05 của chính mình KHÔNG được gọi hộp thoại hàng đợi cũ');

assert.ok(s06Match[0].includes('Đang giữ chỗ'), 'Slot S06 giữ chỗ của người khác phải hiện "Đang giữ chỗ"');
assert.ok(!s06Match[0].includes(legacyQueueLabel), 'Slot S06 giữ chỗ của người khác KHÔNG được hiện nhãn hàng đợi cũ');
assert.ok(!s06Match[0].includes(legacyQueueFn), 'Slot S06 giữ chỗ của người khác KHÔNG được gọi hộp thoại hàng đợi cũ');

// 3. Kiểm tra chọn slot xóa ngay viền đỏ validate trên #slots-container
slotsContainer.classList.add('ring-2', 'ring-rose-500', 'ring-offset-2');
assert.ok(slotsContainer.classList.contains('ring-rose-500'), 'Trước khi chọn slot phải có ring-rose-500');
vm.runInNewContext(`selectSlot('S07');`, sandbox);
assert.strictEqual(slotsContainer.classList.contains('ring-rose-500'), false, 'Sau khi gọi selectSlot phải xóa ring-rose-500');
assert.strictEqual(slotsContainer.classList.contains('ring-2'), false, 'Sau khi gọi selectSlot phải xóa ring-2');
assert.strictEqual(slotsContainer.classList.contains('ring-offset-2'), false, 'Sau khi gọi selectSlot phải xóa ring-offset-2');

// Kiểm tra renderSlots(true) khi selectedSlotId khác rỗng cũng xóa viền đỏ/vàng
slotsContainer.classList.add('ring-2', 'ring-rose-500', 'ring-offset-2', 'ring-amber-400');
vm.runInNewContext(`renderSlots(true);`, sandbox);
assert.strictEqual(slotsContainer.classList.contains('ring-rose-500'), false, 'renderSlots khi đã có selectedSlotId phải xóa ring-rose-500');
assert.strictEqual(slotsContainer.classList.contains('ring-amber-400'), false, 'renderSlots khi đã có selectedSlotId phải xóa ring-amber-400');

// 4. Kiểm tra listener xóa trạng thái lỗi idempotent cho #policy-agree và các ô nhập liệu
vm.runInNewContext(`initBookingValidationCleanup();`, sandbox);
assert.strictEqual((policyListeners.change || []).length, 1, 'Không được gán trùng listener change cho #policy-agree');
policyCheckbox.checked = true;
policyListeners.change.forEach(fn => fn());
assert.strictEqual(policyParent.classList.contains('text-rose-600'), false, 'Tick #policy-agree phải xóa text-rose-600');
assert.strictEqual(policyParent.classList.contains('font-bold'), false, 'Tick #policy-agree phải xóa font-bold');

[
  ['user-missing-phone', 'user-missing-phone-error'],
  ['cust-note', 'cust-note-error']
].forEach(([inputId, errId]) => {
  mockElements[inputId]._emit('input');
  assert.strictEqual(mockElements[inputId].classList.contains('border-rose-500'), false, `${inputId} phải xóa border-rose-500 khi nhập`);
  assert.strictEqual(mockElements[inputId].classList.contains('ring-2'), false, `${inputId} phải xóa ring-2 khi nhập`);
  assert.strictEqual(mockElements[inputId].classList.contains('ring-rose-100'), false, `${inputId} phải xóa ring-rose-100 khi nhập`);
  assert.strictEqual(mockElements[errId].classList.contains('hidden'), true, `${errId} phải được ẩn khi nhập vào ${inputId}`);
  assert.strictEqual(mockElements[errId].textContent, '', `${errId} phải được xóa text khi nhập vào ${inputId}`);
});

assert.ok(!bookingHtml.includes('booking-for-friend-checkbox') && !bookingHtml.includes('Đặt sân hộ bạn bè'), 'html/booking.html KHÔNG được còn phần Đặt sân hộ bạn bè');

console.log('PASS: test_qa_f20_u01_own_hold_and_legend (all cases passed)');
