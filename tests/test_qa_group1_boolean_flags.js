const assert = require('assert');
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const rootDir = path.resolve(__dirname, '..');
const helpersJs = fs.readFileSync(path.join(rootDir, 'js', 'helpers.js'), 'utf8');
const historyJs = fs.readFileSync(path.join(rootDir, 'js', 'history.js'), 'utf8');
const adminCustomersJs = fs.readFileSync(path.join(rootDir, 'js', 'admin_customers.js'), 'utf8');
const adminOpsJs = fs.readFileSync(path.join(rootDir, 'js', 'admin_ops.js'), 'utf8');
const adminVouchersJs = fs.readFileSync(path.join(rootDir, 'js', 'admin_vouchers.js'), 'utf8');
const adminLogsJs = fs.readFileSync(path.join(rootDir, 'js', 'admin_logs.js'), 'utf8');
const adminSettingsJs = fs.readFileSync(path.join(rootDir, 'js', 'admin_settings.js'), 'utf8');
const fieldsJs = fs.readFileSync(path.join(rootDir, 'js', 'fields.js'), 'utf8');
const indexJs = fs.readFileSync(path.join(rootDir, 'js', 'index.js'), 'utf8');
const matchmakingJs = fs.readFileSync(path.join(rootDir, 'js', 'matchmaking.js'), 'utf8');
const checkoutJs = fs.readFileSync(path.join(rootDir, 'js', 'checkout.js'), 'utf8');

function makeEl(id, extra = {}) {
  const clsSet = new Set(extra.classes || []);
  return Object.assign({
    id,
    value: extra.value || '',
    textContent: '',
    innerHTML: '',
    checked: false,
    disabled: false,
    style: {},
    dataset: {},
    attrs: {},
    className: '',
    classList: {
      add: (...c) => c.forEach((x) => clsSet.add(x)),
      remove: (...c) => c.forEach((x) => clsSet.delete(x)),
      toggle: (c, f) => (f === undefined ? (clsSet.has(c) ? clsSet.delete(c) : clsSet.add(c)) : (f ? clsSet.add(c) : clsSet.delete(c))),
      contains: (c) => clsSet.has(c),
    },
    setAttribute(k, v) { this.attrs[k] = String(v); },
    getAttribute(k) { return this.attrs[k] ?? null; },
    removeAttribute(k) { delete this.attrs[k]; },
    addEventListener() {},
    querySelector() { return null; },
    focus() {},
  }, extra);
}

function pad2(n) { return String(n).padStart(2, '0'); }
const soon = new Date(Date.now() + 90 * 60 * 1000);
const soonDate = `${soon.getFullYear()}-${pad2(soon.getMonth() + 1)}-${pad2(soon.getDate())}`;
const soonSlot = `${pad2(soon.getHours())}:${pad2(soon.getMinutes())} - 23:59`;

// 1. Test isTruthyFlag trên helpers.js
{
  const ctx = {
    window: { location: { pathname: '/history', search: '' } },
    document: { querySelector: () => null, getElementById: () => null, addEventListener: () => {} },
    sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    URLSearchParams,
    console,
  };
  ctx.window.document = ctx.document;
  vm.createContext(ctx);
  vm.runInContext(helpersJs, ctx);
  assert.strictEqual(typeof ctx.window.SanBongHelpers.isTruthyFlag, 'function', 'SanBongHelpers.isTruthyFlag phải tồn tại');
  const fn = ctx.window.SanBongHelpers.isTruthyFlag;
  for (const falsy of ['0', 0, false, 'false', '', null, undefined]) {
    assert.strictEqual(fn(falsy), false, `isTruthyFlag(${JSON.stringify(falsy)}) phải là false`);
  }
  for (const truthy of ['1', 1, true, 'true']) {
    assert.strictEqual(fn(truthy), true, `isTruthyFlag(${JSON.stringify(truthy)}) phải là true`);
  }
}

// 2. Test F18 trên js/history.js
{
  const els = {
    'history-container': makeEl('history-container'),
    'no-history-state': makeEl('no-history-state', { classes: ['hidden'] }),
    'guest-state': makeEl('guest-state', { classes: ['hidden'] }),
    'history-search-input': makeEl('history-search-input'),
    'total-badge': makeEl('total-badge'),
    'modal-code': makeEl('modal-code'),
    'modal-pitch': makeEl('modal-pitch'),
    'modal-time': makeEl('modal-time'),
    'modal-qr-mount': makeEl('modal-qr-mount'),
    'modal-ticket-notice': makeEl('modal-ticket-notice'),
    'modal-download-qr-btn': makeEl('modal-download-qr-btn'),
    'modal-ticket-pay-link': makeEl('modal-ticket-pay-link', { classes: ['hidden'] }),
    'ticket-modal': makeEl('ticket-modal', { classes: ['hidden'] }),
    'cancel-refund-modal': makeEl('cancel-refund-modal', { classes: ['hidden'] }),
    'cancel-refund-code-label': makeEl('cancel-refund-code-label'),
    'cancel-refund-booking-code': makeEl('cancel-refund-booking-code'),
    'cancel-refund-time-desc': makeEl('cancel-refund-time-desc'),
    'cancel-refund-policy-desc': makeEl('cancel-refund-policy-desc'),
    'cancel-refund-amount-label': makeEl('cancel-refund-amount-label'),
    'cancel-refund-payout-wrap': makeEl('cancel-refund-payout-wrap'),
    'cancel-refund-no-payout-note': makeEl('cancel-refund-no-payout-note'),
  };

  const sampleBookings = [
    {
      code: 'ASFF000001', userId: 141, customerName: 'Khách QA', phone: '0961742853',
      pitchId: 'P5-A', pitchName: 'Sân 5 - Sân A', date: soonDate, slotTime: soonSlot,
      totalPrice: 350000, depositAmount: 105000, paidAmount: 105000, remainingAmount: 245000,
      status: 'Đã xác nhận', paymentStatus: 'Đã cọc 30%',
      maintenance_affected: '0', maintenance_reason: '',
    },
    {
      code: 'ASFF000002', userId: 141, customerName: 'Khách QA', phone: '0961742853',
      pitchId: 'P5-A', pitchName: 'Sân 5 - Sân A', date: soonDate, slotTime: soonSlot,
      totalPrice: 350000, depositAmount: 105000, paidAmount: 105000, remainingAmount: 245000,
      status: 'Đã xác nhận', paymentStatus: 'Đã cọc 30%',
      maintenanceAffected: false, maintenance_affected: '0',
    },
    {
      code: 'ASFF000003', userId: 141, customerName: 'Khách QA', phone: '0961742853',
      pitchId: 'P5-A', pitchName: 'Sân 5 - Sân A', date: soonDate, slotTime: soonSlot,
      totalPrice: 350000, depositAmount: 105000, paidAmount: 105000, remainingAmount: 245000,
      status: 'Đã xác nhận', paymentStatus: 'Đã cọc 30%',
      maintenance_affected: 0,
    },
    {
      code: 'ASFF000004', userId: 141, customerName: 'Khách QA', phone: '0961742853',
      pitchId: 'P5-A', pitchName: 'Sân 5 - Sân A', date: soonDate, slotTime: soonSlot,
      totalPrice: 350000, depositAmount: 105000, paidAmount: 105000, remainingAmount: 245000,
      status: 'Đã xác nhận', paymentStatus: 'Đã cọc 30%',
      maintenanceAffected: false,
    },
    {
      code: 'ASFF000005', userId: 141, customerName: 'Khách QA', phone: '0961742853',
      pitchId: 'P5-B', pitchName: 'Sân 5 - Sân B', date: soonDate, slotTime: soonSlot,
      totalPrice: 350000, depositAmount: 105000, paidAmount: 105000, remainingAmount: 245000,
      status: 'Đã xác nhận', paymentStatus: 'Đã cọc 30%',
      maintenance_affected: '1', maintenance_reason: 'Thay bóng đèn',
    },
  ];

  const ctx = {
    window: {
      location: { pathname: '/history', search: '' },
      addEventListener() {},
      SanBongApp: {
        escapeHTML: (s) => String(s ?? ''),
        formatVND: (n) => Number(n || 0).toLocaleString('vi-VN') + 'đ',
        formatDateVN: (d) => String(d || '').split('-').reverse().join('/'),
        getRelativePath: (p) => '/' + String(p || '').replace(/^\/+/, ''),
        statusPill: (s) => `<span>${s}</span>`,
        renderQRCodeSVG: (c) => `<svg data-qr="${c}"></svg>`,
        isTruthyFlag: (v) => v === true || Number(v) === 1 || (typeof v === 'string' && v.trim().toLowerCase() === 'true'),
        SanBongDB: {
          getUser: () => ({ id: 141, full_name: 'Khách QA', phone: '0961742853', role: 'user', is_guest: '0' }),
          getAllBookings: () => sampleBookings,
          getSystemConfig: () => ({ refundFullHours: 24, refundPartialHours: 4 }),
        },
      },
    },
    document: {
      getElementById: (id) => els[id] || null,
      querySelector: () => null,
      querySelectorAll: () => [],
      addEventListener() {},
    },
    sessionStorage: { getItem: () => null, setItem() {}, removeItem() {} },
    localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
    URLSearchParams,
    Intl,
    setTimeout,
    clearTimeout,
    console,
  };
  ctx.window.document = ctx.document;
  vm.createContext(ctx);
  vm.runInContext(historyJs, ctx);

  ctx.renderHistory();
  const html = els['history-container'].innerHTML;

  for (const code of ['ASFF000001', 'ASFF000002', 'ASFF000003', 'ASFF000004']) {
    const startIdx = html.indexOf(`id="booking-card-${code}"`);
    const nextIdx = html.indexOf('id="booking-card-', startIdx + 10);
    const cardHtml = nextIdx > 0 ? html.slice(startIdx, nextIdx) : html.slice(startIdx);
    assert.ok(!cardHtml.includes('Sân đang có lịch bảo trì'), `${code}: không được báo sai bảo trì`);
    assert.ok(cardHtml.includes('data-action="view-qr"'), `${code}: phải hiện nút Xem vé QR`);
    ctx.cancelBooking(code);
    assert.strictEqual(els['cancel-refund-policy-desc'].textContent.includes('Không hoàn cọc'), true, `${code}: hủy <4h phải áp dụng phạt không hoàn, nhận được: ${els['cancel-refund-policy-desc'].textContent}`);
  }

  const start5 = html.indexOf('id="booking-card-ASFF000005"');
  const card5 = html.slice(start5);
  assert.ok(card5.includes('Sân đang có lịch bảo trì'), 'ASFF000005: phải hiện cảnh báo bảo trì');
  assert.ok(!card5.includes('data-action="view-qr"'), 'ASFF000005: phải ẩn nút Xem vé QR');
  ctx.viewQRCode('ASFF000005');
  assert.ok(els['modal-qr-mount'].classList.contains('hidden'), 'ASFF000005: modal vé phải ẩn QR khi bảo trì');
  ctx.cancelBooking('ASFF000005');
  assert.ok(els['cancel-refund-policy-desc'].textContent.includes('Hoàn 100%'), 'ASFF000005: hủy đơn bảo trì phải hoàn 100%');
}

// 3. Quét tĩnh mọi chỗ dùng Boolean(...) hoặc !! trên biến API
const staticChecks = [
  ['js/history.js', historyJs, /Boolean\(\s*b\.maintenanceAffected|Boolean\(\s*booking\.maintenanceAffected|(?<!isApiTruthy\()user\.is_guest\b/],
  ['js/admin_customers.js', adminCustomersJs, /Boolean\(\s*c\.is_member/],
  ['js/admin_ops.js', adminOpsJs, /Boolean\(\s*r\.data\.isBlacklisted/],
  ['js/admin_vouchers.js', adminVouchersJs, /Boolean\(\s*v\.isActive\s*\)/],
  ['js/admin_logs.js', adminLogsJs, /Boolean\(\s*row\.action_registered\s*\)/],
  ['js/admin_settings.js', adminSettingsJs, /Boolean\(\s*cfg\.matchmakingRequireApproval|Boolean\(\s*evMap\[ev\]/],
  ['js/fields.js', fieldsJs, /Boolean\(\s*p\.inMaintenance|Boolean\(\s*pitch\.inMaintenance|!\s*p\.inMaintenance\b/],
  ['js/index.js', indexJs, /Boolean\(\s*p\.inMaintenance|Boolean\(\s*pitch\.inMaintenance|!\s*p\.inMaintenance\b/],
  ['js/matchmaking.js', matchmakingJs, /Boolean\(\s*p\.is_mine\s*\)/],
  ['js/checkout.js', checkoutJs, /result\?\.holdOverdue\s*\?/],
];
for (const [name, src, badRe] of staticChecks) {
  assert.ok(!badRe.test(src), `${name} vẫn còn kiểm tra truthy thô (${badRe}) với giá trị từ API`);
}

console.log('PASS: test_qa_group1_boolean_flags (all cases passed)');
