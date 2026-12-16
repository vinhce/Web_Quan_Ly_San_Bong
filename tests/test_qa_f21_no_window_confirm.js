'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const bookingJs = fs.readFileSync(path.join(root, 'js', 'booking.js'), 'utf8');
const checkoutJs = fs.readFileSync(path.join(root, 'js', 'checkout.js'), 'utf8');

// 1. Quét tĩnh: js/booking.js và js/checkout.js không còn dùng window.confirm / confirm()
assert.ok(!/\b(?:window\.)?confirm\s*\(/.test(bookingJs), 'js/booking.js không được gọi window.confirm()');
assert.ok(!/\b(?:window\.)?confirm\s*\(/.test(checkoutJs), 'js/checkout.js không được gọi window.confirm()');

// 2. Mô phỏng proceedToCheckout() khi có sb_active_hold_code và window.confirm bị vô hiệu trong WebView
async function testProceedWithModal(acceptModal) {
  let modalCfg = null;
  let releasedCode = null;
  let postCalled = false;
  const checkoutBtn = { disabled: false, textContent: 'Đặt sân ngay', classList: { toggle: () => {}, add: () => {}, remove: () => {} } };
  const elements = {
    'proceed-checkout-btn': checkoutBtn,
    'policy-agree': { checked: true, parentElement: { classList: { remove: () => {}, add: () => {} } } },
    'booking-quote-error-box': { textContent: '', classList: { add: () => {}, remove: () => {} } },
    'slots-container': { classList: { remove: () => {}, add: () => {} } }
  };
  let storedHold = 'ASFS999888';
  const sandbox = {
    window: {},
    addEventListener: () => {},
    document: {
      getElementById: (id) => elements[id] || null,
      addEventListener: () => {}
    },
    sessionStorage: {
      getItem: (k) => (k === 'sb_active_hold_code' ? storedHold : null),
      setItem: (k, v) => { if (k === 'sb_active_hold_code') storedHold = v; },
      removeItem: (k) => { if (k === 'sb_active_hold_code') storedHold = null; }
    },
    localStorage: { getItem: () => '[]', setItem: () => {} },
    confirm: () => { throw new Error('WebView disabled window.confirm'); },
    setInterval: () => 1,
    clearInterval: () => {},
    setTimeout: () => 1,
    clearTimeout: () => {},
    crypto: { randomUUID: () => 'uuid-test-f21' },
    console,
    Date,
    Math,
    Number,
    String,
    Array,
    Object,
    JSON,
    Promise
  };
  sandbox.window = sandbox;
  sandbox.selectedPitchId = 'P7-A';
  sandbox.selectedDate = '2026-12-20';
  sandbox.selectedSlotId = 'S05';
  sandbox.bookingMode = 'single';
  sandbox.SanBongDB = {
    getUser: () => ({ id: 141, full_name: 'Khách QA', phone: '0961742853', email: 'qa@test.vn', role: 'user' }),
    getTimeSlots: () => [{ id: 'S05', time: '16:30 - 18:30' }],
    getPackagePromotion: () => null
  };
  sandbox.SanBongApp = {
    SanBongDB: sandbox.SanBongDB,
    isTruthyFlag: (v) => v === true || Number(v) === 1 || String(v).toLowerCase() === 'true',
    getRelativePath: (p) => '/' + String(p || '').replace(/^\/+/, ''),
    showToast: () => {},
    showModal: (cfg) => {
      modalCfg = cfg;
      if (acceptModal) {
        if (typeof cfg.onConfirm === 'function') cfg.onConfirm();
      } else {
        if (typeof cfg.onCancel === 'function') cfg.onCancel();
      }
    },
    SanBongAPI: {
      requestJSON: async (_url, body) => {
        if (body && body.action === 'release_draft_hold') releasedCode = body.code;
        return { success: true };
      },
      postBooking: async () => {
        postCalled = true;
        return { success: true, data: { code: 'ASFS111222' } };
      }
    }
  };
  sandbox.location = { href: '' };

  vm.runInNewContext(bookingJs, sandbox);
  await sandbox.proceedToCheckout();
  return { modalCfg, releasedCode, postCalled, btnText: checkoutBtn.textContent, storedHold };
}

(async () => {
  const cancelRes = await testProceedWithModal(false);
  assert.ok(cancelRes.modalCfg && cancelRes.modalCfg.confirmText && cancelRes.modalCfg.cancelText, 'Phải mở modal của site khi có đơn giữ chỗ cũ');
  assert.strictEqual(cancelRes.postCalled, false, 'Khi bấm hủy modal thì không được tạo đơn mới');
  assert.strictEqual(cancelRes.btnText, 'Đặt sân ngay', 'Khi bấm hủy modal nút phải trở về "Đặt sân ngay"');
  assert.strictEqual(cancelRes.storedHold, 'ASFS999888', 'Khi bấm hủy modal vẫn giữ sb_active_hold_code');

  const okRes = await testProceedWithModal(true);
  assert.strictEqual(okRes.releasedCode, 'ASFS999888', 'Khi xác nhận modal phải nhả đơn giữ chỗ cũ');
  assert.strictEqual(okRes.postCalled, true, 'Khi xác nhận modal phải tiếp tục gọi postBooking');

  console.log('PASS: test_qa_f21_no_window_confirm (all cases passed)');
})().catch((err) => {
  console.error(err);
  process.exit(1);
});
