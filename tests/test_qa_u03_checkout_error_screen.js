'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const checkoutHtml = fs.readFileSync(path.join(root, 'html', 'checkout.html'), 'utf8');
const checkoutJs = fs.readFileSync(path.join(root, 'js', 'checkout.js'), 'utf8');

// 1. Kiểm tra html/checkout.html có khối #checkout-active-content và #checkout-error-screen
assert.ok(checkoutHtml.includes('id="checkout-active-content"'), 'html/checkout.html phải có #checkout-active-content');
assert.ok(checkoutHtml.includes('id="checkout-error-screen"'), 'html/checkout.html phải có #checkout-error-screen');
assert.ok(checkoutHtml.includes('id="checkout-error-history-btn"'), 'html/checkout.html phải có nút #checkout-error-history-btn về /history');

// 2. Mô phỏng mở /checkout?code=ASFS000999 mà API trả lỗi 404/403
const makeClassList = (initial = []) => {
  const set = new Set(initial);
  return {
    add: (...cls) => cls.forEach(c => set.add(c)),
    remove: (...cls) => cls.forEach(c => set.delete(c)),
    contains: (c) => set.has(c)
  };
};

(async () => {
  const activeContent = { hidden: false, classList: makeClassList(['grid']) };
  const errorScreen = { hidden: true, classList: makeClassList(['hidden']) };
  const errorTitle = { textContent: '' };
  const errorMsg = { textContent: '' };
  const errorHistoryBtn = { href: '' };
  const errorBookingBtn = { href: '' };
  const confirmBtn = { hidden: false, classList: makeClassList(['hidden']), addEventListener: () => {} };
  const countdownEl = { textContent: '--:--' };

  const genericEl = () => ({
    hidden: false,
    textContent: '',
    innerHTML: '',
    className: '',
    classList: makeClassList([]),
    addEventListener: () => {},
    removeAttribute: () => {},
    getAttribute: () => null
  });

  const elements = {
    'checkout-active-content': activeContent,
    'checkout-error-screen': errorScreen,
    'checkout-error-title': errorTitle,
    'checkout-error-message': errorMsg,
    'checkout-error-history-btn': errorHistoryBtn,
    'checkout-error-booking-btn': errorBookingBtn,
    'confirm-payment-btn': confirmBtn,
    'countdown-timer': countdownEl
  };

  let domReadyHandler = null;
  const sandbox = {
    window: {},
    addEventListener: () => {},
    document: {
      getElementById: (id) => {
        if (!elements[id]) elements[id] = genericEl();
        return elements[id];
      },
      addEventListener: (ev, fn) => {
        if (ev === 'DOMContentLoaded') domReadyHandler = fn;
      }
    },
    location: { search: '?code=ASFS000999', href: '', replace: () => {} },
    URLSearchParams,
    sessionStorage: {
      _map: {},
      getItem(k) { return this._map[k] || null; },
      setItem(k, v) { this._map[k] = String(v); },
      removeItem(k) { delete this._map[k]; }
    },
    localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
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
    JSON
  };
  sandbox.window = sandbox;

  sandbox.SanBongDB = {
    getUser: () => ({ id: 141, full_name: 'Khách QA', phone: '0961742853', role: 'user', points: 100 }),
    getTimeSlots: () => [],
    getSystemConfig: () => ({ holdMinutes: 15, loyaltyBottleCostPoints: 100 })
  };
  sandbox.SanBongApp = {
    SanBongDB: sandbox.SanBongDB,
    authReady: Promise.resolve(),
    isTruthyFlag: (v) => v === true || Number(v) === 1 || String(v).toLowerCase() === 'true',
    getRelativePath: (p) => '/' + String(p || '').replace(/^\/+/, ''),
    escapeHTML: (s) => String(s ?? ''),
    formatVND: (n) => `${n}đ`,
    showToast: () => {},
    showModal: () => {},
    SanBongAPI: {
      getBooking: async () => ({ success: false, status: 403, message: 'Bạn không có quyền truy cập đơn đặt sân này.' })
    }
  };

  vm.runInNewContext(checkoutJs, sandbox);
  assert.ok(typeof domReadyHandler === 'function', 'checkout.js phải đăng ký DOMContentLoaded');
  await domReadyHandler();

  assert.strictEqual(activeContent.hidden, true, 'Khi mã đơn sai/không thuộc tài khoản, #checkout-active-content phải bị ẩn (hidden=true)');
  assert.strictEqual(activeContent.classList.contains('hidden'), true, '#checkout-active-content phải có class hidden');
  assert.strictEqual(confirmBtn.classList.contains('hidden'), true, 'Nút Tôi đã chuyển khoản phải bị ẩn');
  assert.strictEqual(errorScreen.hidden, false, '#checkout-error-screen phải hiển thị');
  assert.strictEqual(errorScreen.classList.contains('hidden'), false, '#checkout-error-screen phải bỏ class hidden');
  assert.ok(errorMsg.textContent.includes('không có quyền') || errorMsg.textContent.length > 0, 'Màn hình lỗi phải hiển thị lý do cụ thể');
  assert.strictEqual(errorHistoryBtn.href, '/history', 'Nút về lịch sử phải trỏ tới /history');

  console.log('PASS: test_qa_u03_checkout_error_screen (all cases passed)');
})().catch((err) => {
  console.error(err);
  process.exit(1);
});
