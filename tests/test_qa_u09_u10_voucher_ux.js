'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const siteMinCss = fs.readFileSync(path.join(root, 'css', 'site.min.css'), 'utf8');
const bookingHtml = fs.readFileSync(path.join(root, 'html', 'booking.html'), 'utf8');
const bookingUiJs = fs.readFileSync(path.join(root, 'js', 'booking_ui.js'), 'utf8');

// 1. Kiểm tra .btn-base.hidden trong css/site.min.css phải có display:none!important
assert.ok(
  /\.btn-base\.hidden[^{]*\{[^}]*display:\s*none\s*!important/i.test(siteMinCss),
  'css/site.min.css phải đảm bảo .btn-base.hidden có display:none!important để không đè .hidden'
);

// 2. Kiểm tra html/booking.html đã bỏ nút #remove-voucher-btn và vẫn có chú thích tổng đơn
assert.ok(!bookingHtml.includes('id="remove-voucher-btn"'), 'html/booking.html KHÔNG được còn nút #remove-voucher-btn');
assert.ok(bookingHtml.includes('tổng đơn') && bookingHtml.includes('tiền sân + dịch vụ'), 'booking.html phải nêu rõ điều kiện voucher tính theo tổng đơn (tiền sân + dịch vụ)');

// 3. Mô phỏng renderVoucherQuickList() khi chưa đủ minOrder vs khi đủ minOrder
const makeClassList = (initial = []) => {
  const set = new Set(initial);
  return {
    add: (...cls) => cls.forEach(c => set.add(c)),
    remove: (...cls) => cls.forEach(c => set.delete(c)),
    contains: (c) => set.has(c),
    toString: () => [...set].join(' ')
  };
};

function runVoucherUiCase({ subtotalMock, appliedCodeMock, inputValMock }) {
  const quickListEl = { innerHTML: '' };
  const removeBtnEl = { hidden: false, classList: makeClassList(['btn-base']) };
  const voucherInputEl = { value: inputValMock };
  const elements = {
    'voucher-quick-list': quickListEl,
    'remove-voucher-btn': removeBtnEl,
    'voucher-input': voucherInputEl
  };
  const sandbox = {
    window: {},
    document: {
      getElementById: (id) => elements[id] || null,
      addEventListener: () => {}
    },
    sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    localStorage: { getItem: () => null, setItem: () => {} },
    console,
    Date,
    Math,
    Number,
    String,
    Array,
    Object,
    JSON
  };
  sandbox.window = sandbox;
  sandbox.selectedPitchId = 'P5-A';
  sandbox.selectedDate = '2026-12-20';
  sandbox.selectedSlotId = 'S01';
  sandbox.bookingMode = 'single';
  sandbox.monthlyWeeks = 12;
  sandbox.appliedServices = [];
  sandbox.appliedVoucherCode = appliedCodeMock;

  const sampleVouchers = [
    { code: 'WELCOME10', description: 'Giảm 10%', type: 'percent', value: 10, minOrder: 0, isActive: true },
    { code: 'BIG500', description: 'Giảm 50k cho đơn lớn', type: 'fixed', value: 50000, minOrder: 500000, isActive: true },
    { code: 'ONLY11', description: 'Chỉ sân 11', type: 'fixed', value: 100000, minOrder: 0, pitchTypeLimit: 11, isActive: true }
  ];

  sandbox.SanBongDB = {
    getUser: () => ({ id: 141, customer_tier: 'standard', role: 'user' }),
    getPitchById: () => ({ id: 'P5-A', type: 5, basePrice: subtotalMock, peakPrice: subtotalMock }),
    getVouchers: () => sampleVouchers,
    calculatePrice: () => ({
      pitchPrice: subtotalMock,
      serviceTotal: 0,
      goldenHourDelta: 0,
      totalPrice: subtotalMock
    })
  };
  sandbox.SanBongApp = {
    SanBongDB: sandbox.SanBongDB,
    escapeHTML: (s) => String(s ?? ''),
    formatVND: (n) => `${Number(n || 0).toLocaleString('vi-VN')}đ`,
    getLocalTodayISO: () => '2026-12-16'
  };

  vm.runInNewContext(bookingUiJs, sandbox);
  vm.runInNewContext(`
    _cachedEligibleVouchers = ${JSON.stringify(sampleVouchers)};
    _eligibleVouchersFailed = false;
    renderVoucherQuickList();
  `, sandbox);

  return { html: quickListEl.innerHTML, removeHiddenAttr: removeBtnEl.hidden, removeHasHiddenCls: removeBtnEl.classList.contains('hidden') };
}

const caseLow = runVoucherUiCase({ subtotalMock: 350000, appliedCodeMock: '', inputValMock: '' });
assert.ok(/data-code="WELCOME10"[^>]*data-eligible="1"[^>]*data-applied="0"/.test(caseLow.html), 'WELCOME10 minOrder 0 phải đủ điều kiện (data-eligible="1", data-applied="0")');
assert.ok(/data-code="BIG500"[^>]*data-eligible="0"/.test(caseLow.html) && caseLow.html.includes('opacity-50'), 'BIG500 minOrder 500k khi đơn 350k phải bị làm mờ (data-eligible="0", opacity-50)');
assert.ok(/data-code="ONLY11"[^>]*data-eligible="0"/.test(caseLow.html), 'ONLY11 cho sân 11 khi đang chọn sân 5 phải bị làm mờ');

const caseHigh = runVoucherUiCase({ subtotalMock: 600000, appliedCodeMock: 'BIG500', inputValMock: 'BIG500' });
assert.ok(/data-code="BIG500"[^>]*data-eligible="1"[^>]*data-applied="1"/.test(caseHigh.html), 'BIG500 khi đã áp dụng phải sáng và có data-applied="1"');

// 4. Kiểm tra quickApplyVoucher() bấm lần 1 áp mã, bấm lần 2 cùng mã tự động bỏ mã
const bookingJs = fs.readFileSync(path.join(root, 'js', 'booking.js'), 'utf8');
const toggleVoucherInput = { value: '' };
const toggleVoucherMsg = { textContent: '', className: '' };
const toggleQuickList = { innerHTML: '' };
let billSummaryUpdates = 0;
const toggleSandbox = {
  window: {},
  document: {
    readyState: 'loading',
    getElementById: (id) => ({
      'voucher-input': toggleVoucherInput,
      'voucher-msg': toggleVoucherMsg,
      'voucher-quick-list': toggleQuickList
    }[id] || null),
    addEventListener: () => {}
  },
  sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
  localStorage: { getItem: () => null, setItem: () => {} },
  setInterval: () => 0,
  clearInterval: () => {},
  setTimeout: () => 0,
  clearTimeout: () => {},
  addEventListener: () => {},
  console, Date, Math, Number, String, Array, Object, JSON, Promise, Set, Map, RegExp
};
toggleSandbox.window = toggleSandbox;
const toggleVouchers = [
  { code: 'WELCOME10', description: 'Giảm 10%', type: 'percent', value: 10, minOrder: 0, isActive: true }
];
toggleSandbox.SanBongDB = {
  getUser: () => ({ id: 2, customer_tier: 'standard', role: 'user' }),
  getPitchById: () => ({ id: 'P5-A', type: 5, basePrice: 350000, peakPrice: 350000 }),
  getVouchers: () => toggleVouchers,
  getTimeSlots: () => [{ id: 'S01', time: '05:30 - 07:30' }],
  getServices: () => [],
  getSystemConfig: () => ({ depositRate: 30 }),
  getPackagePromotion: () => null,
  calculatePrice: (_p, _d, _s, _srv, code) => ({
    pitchPrice: 350000,
    serviceTotal: 0,
    goldenHourDelta: 0,
    totalPrice: code ? 315000 : 350000,
    depositAmount: code ? 94500 : 105000,
    remainingAmount: code ? 220500 : 245000,
    appliedVoucher: code ? String(code).toUpperCase() : '',
    voucherDiscountAmount: code ? 35000 : 0,
    discountAmount: code ? 35000 : 0
  })
};
toggleSandbox.SanBongApp = {
  SanBongDB: toggleSandbox.SanBongDB,
  escapeHTML: (s) => String(s ?? ''),
  formatVND: (n) => `${Number(n || 0).toLocaleString('vi-VN')}đ`,
  getLocalTodayISO: () => '2026-12-16'
};
toggleSandbox.fetchEligibleVouchers = async () => toggleVouchers;
vm.runInNewContext(bookingUiJs, toggleSandbox);
vm.runInNewContext(bookingJs, toggleSandbox);
vm.runInNewContext(`
  _cachedEligibleVouchers = ${JSON.stringify(toggleVouchers)};
  _eligibleVouchersFailed = false;
  selectedPitchId = 'P5-A';
  selectedDate = '2026-12-20';
  selectedSlotId = 'S01';
  appliedVoucherCode = '';
  var __billCount = 0;
  updateBillSummary = () => { __billCount += 1; };
`, toggleSandbox);

(async () => {
  // Lần 1: bấm WELCOME10 -> áp dụng mã
  toggleSandbox.quickApplyVoucher('WELCOME10');
  await new Promise(r => setImmediate(r));
  assert.strictEqual(toggleVoucherInput.value, 'WELCOME10', 'Bấm lần 1 phải điền WELCOME10 vào #voucher-input');
  assert.strictEqual(toggleSandbox.appliedVoucherCode, 'WELCOME10', 'Bấm lần 1 phải đặt appliedVoucherCode = WELCOME10');
  assert.ok(/data-code="WELCOME10"[^>]*data-applied="1"/.test(toggleQuickList.innerHTML), 'Bấm lần 1 chip WELCOME10 phải có data-applied="1"');

  // Lần 2: bấm lại WELCOME10 -> tự động bỏ mã
  toggleSandbox.quickApplyVoucher('WELCOME10');
  assert.strictEqual(toggleVoucherInput.value, '', 'Bấm lần 2 vào WELCOME10 phải xóa trắng #voucher-input');
  assert.strictEqual(toggleSandbox.appliedVoucherCode, '', 'Bấm lần 2 vào WELCOME10 phải đặt appliedVoucherCode = ""');
  assert.strictEqual(toggleVoucherMsg.textContent, '', 'Bấm lần 2 vào WELCOME10 phải xóa #voucher-msg');
  assert.ok(/data-code="WELCOME10"[^>]*data-applied="0"/.test(toggleQuickList.innerHTML), 'Bấm lần 2 chip WELCOME10 phải trở về data-applied="0"');

  console.log('PASS: test_qa_u09_u10_voucher_ux (all cases passed)');
})().catch(err => {
  console.error(err);
  process.exit(1);
});
