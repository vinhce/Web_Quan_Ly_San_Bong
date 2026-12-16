'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const bookingJs = fs.readFileSync(path.join(root, 'js/booking.js'), 'utf8');
const apiJs = fs.readFileSync(path.join(root, 'js/api.js'), 'utf8');

let passed = 0;
let failed = 0;

function check(name, ok, detail = '') {
  if (ok) {
    passed++;
    console.log(`  [PASS] ${name}${detail ? ` (${detail})` : ''}`);
  } else {
    failed++;
    console.log(`  [FAIL] ${name}${detail ? ` - ${detail}` : ''}`);
  }
}

let intervalMs = 0;
let intervalCb = null;
let fetchCount = 0;
let renderWrites = 0;
let currentPayload = { success: true, data: [{ slot_id: 'S01', status: 'Đã đặt' }], maintenanceWindows: [] };

const slotsEl = {
  _html: '',
  get innerHTML() { return this._html; },
  set innerHTML(v) { renderWrites++; this._html = v; }
};

const doc = {
  visibilityState: 'visible',
  getElementById: (id) => (id === 'slots-container' ? slotsEl : null),
  querySelectorAll: () => [],
  addEventListener: () => {}
};

const sandbox = {
  console, Date, Math, JSON, Set, Map, Promise, Object, Array,
  selectedPitchId: 'P5-A',
  selectedDate: '2026-12-20',
  selectedSlotId: '',
  preselectedSlotId: '',
  bookingMode: 'single',
  appliedServices: [],
  appliedVoucherCode: '',
  updateBillSummary: () => {},
  document: doc,
  sessionStorage: { getItem: () => null },
  localStorage: { getItem: () => '[]' },
  fetch: async () => {
    fetchCount++;
    return { ok: true, json: async () => currentPayload };
  },
  setInterval: (fn, ms) => { intervalCb = fn; intervalMs = ms; return 1; },
  clearInterval: () => {},
  setTimeout,
  clearTimeout,
  window: {
    selectedPitchId: 'P5-A',
    selectedDate: '2026-12-20',
    addEventListener: () => {},
    SanBongApp: {
      isTruthyFlag: (v) => v === true || Number(v) === 1,
      isSlotPast: () => false,
      formatVND: (n) => `${n}đ`,
      escapeHTML: (s) => String(s ?? ''),
      getRelativePath: (p) => '/' + p,
      SanBongDB: {
        getPitchById: () => ({ id: 'P5-A', name: 'Sân 5 - Sân A', basePrice: 350000, status: 'Hoạt động' }),
        getSystemConfig: () => ({ depositRate: 30 }),
        getTimeSlots: () => [],
        getServices: () => [],
        calculatePrice: () => ({ totalPrice: 350000, depositAmount: 105000, remainingAmount: 245000, discountAmount: 0, slotPrice: 350000 }),
        getSlotsWithStatus: () => [
          { id: 'S01', time: '05:30 - 07:30', start: '05:30', end: '07:30', status: 'Trống', price: 350000 },
          { id: 'S02', time: '07:30 - 09:30', start: '07:30', end: '09:30', status: 'Trống', price: 350000 }
        ]
      }
    }
  }
};
sandbox.window.window = sandbox.window;
sandbox.window.document = doc;
vm.createContext(sandbox);
vm.runInContext(bookingJs, sandbox);

(async () => {
  check('F24: Chu kỳ polling >= 15000ms (20000ms)', intervalMs >= 15000, `intervalMs=${intervalMs}`);
  check('F24: js/api.js fetchBookedSlots tăng TTL cache >= 15000ms', /<\s*15000/.test(apiJs));

  // Lần render đầu
  sandbox.renderSlots(false);
  await new Promise(r => setTimeout(r, 20));
  const writesAfterInit = renderWrites;

  // Khi tab ẩn: polling không gọi fetch
  doc.visibilityState = 'hidden';
  const fetchBeforeHidden = fetchCount;
  if (intervalCb) intervalCb();
  await new Promise(r => setTimeout(r, 20));
  check('F24: Tab ẩn không gọi API booked_slots', fetchCount === fetchBeforeHidden, `before=${fetchBeforeHidden}, after=${fetchCount}`);

  // Khi tab hiện lại và payload KHÔNG đổi -> không ghi lại #slots-container.innerHTML
  doc.visibilityState = 'visible';
  const writesBeforeSame = renderWrites;
  if (intervalCb) intervalCb();
  await new Promise(r => setTimeout(r, 20));
  check('F24: Payload không đổi -> không vẽ lại #slots-container', renderWrites === writesBeforeSame, `before=${writesBeforeSame}, after=${renderWrites}, init=${writesAfterInit}`);

  // Khi payload CÓ thay đổi -> vẽ lại ngay
  currentPayload = { success: true, data: [{ slot_id: 'S01', status: 'Đã đặt' }, { slot_id: 'S02', status: 'Đã đặt' }], maintenanceWindows: [] };
  if (intervalCb) intervalCb();
  await new Promise(r => setTimeout(r, 20));
  check('F24: Payload thay đổi -> cập nhật #slots-container ngay', renderWrites > writesBeforeSame, `before=${writesBeforeSame}, after=${renderWrites}`);

  console.log(`SUMMARY: passed=${passed} failed=${failed}`);
  process.exit(failed > 0 ? 1 : 0);
})();
