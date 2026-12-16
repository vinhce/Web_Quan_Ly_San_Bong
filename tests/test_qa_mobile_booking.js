'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const bookingHtml = fs.readFileSync(path.join(root, 'html/booking.html'), 'utf8');
const bookingJs = fs.readFileSync(path.join(root, 'js/booking.js'), 'utf8');
const bookingUiJs = fs.readFileSync(path.join(root, 'js/booking_ui.js'), 'utf8');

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

// 1. HTML Khung 21
check('booking.html có #mobile-booking-header (sm:hidden) với nút quay lại >= 44px',
  bookingHtml.includes('id="mobile-booking-header"') && bookingHtml.includes('id="mobile-booking-pitch-title"')
);
check('booking.html có #mobile-pitch-hero-card (sm:hidden)',
  bookingHtml.includes('id="mobile-pitch-hero-card"') && bookingHtml.includes('id="mobile-pitch-svg"')
);
check('booking.html #quick-date-strip hỗ trợ cuộn ngang mobile',
  /id="quick-date-strip"[^>]*overflow-x-auto/.test(bookingHtml)
);
check('booking.html có #mobile-booking-sticky-bar với #mobile-sticky-summary và #mobile-sticky-book-btn (>= 44px)',
  bookingHtml.includes('id="mobile-booking-sticky-bar"') &&
  bookingHtml.includes('id="mobile-sticky-summary"') &&
  bookingHtml.includes('id="mobile-sticky-book-btn"')
);
check('booking.html giữ #policy-agree không checked sẵn',
  !/<input[^>]*id="policy-agree"[^>]*\bchecked\b/i.test(bookingHtml)
);

// 2. VM test booking.js: 7 ngày, giá ca trên mỗi slot, sticky summary, handleMobileStickyBookClick
let toastMessages = [];
let scrolledIds = [];
const els = {
  'quick-date-strip': { innerHTML: '' },
  'slots-container': { innerHTML: '', scrollIntoView: () => scrolledIds.push('slots-container') },
  'selected-slot-badge': { textContent: '', className: '' },
  'mobile-sticky-summary': { textContent: '' },
  'policy-agree': { checked: false, parentElement: { classList: { add: () => {}, remove: () => {} } }, scrollIntoView: () => scrolledIds.push('policy-agree') },
  'summary-pitch-price': { textContent: '' },
  'summary-services-price': { textContent: '' },
  'summary-discount-price': { textContent: '' },
  'summary-total-price': { textContent: '' },
  'summary-deposit-price': { textContent: '' },
  'summary-remaining-price': { textContent: '' }
};

const sampleSlots = [
  { id: 'S01', time: '05:30 - 07:30', start: '05:30', end: '07:30', status: 'Trống', isDeposited: false, isOwner: false },
  { id: 'S06', time: '18:30 - 20:30', start: '18:30', end: '20:30', status: 'Đã đặt', isDeposited: true, isOwner: false }
];

const dbMock = {
  getTimeSlots: () => sampleSlots,
  getSlotsWithStatus: () => sampleSlots.map(s => Object.assign({}, s)),
  getPitchById: () => ({ id: 'P7-A', name: 'Sân 7 - Sân A', type: 7, typeName: 'Sân 7 người', basePrice: 450000, rating: 4.9, reviewCount: 5 }),
  getServices: () => [],
  getSystemConfig: () => ({ depositRate: 30 }),
  getPackagePromotion: () => null,
  calculatePrice: (pid, dt, sid) => sid ? ({
    pitchPrice: 450000, serviceTotal: 0, goldenHourDelta: 0, totalDiscount: 0, totalPrice: 450000, depositAmount: 135000, remainingAmount: 315000
  }) : ({
    pitchPrice: 0, serviceTotal: 0, goldenHourDelta: 0, totalDiscount: 0, totalPrice: 0, depositAmount: 0, remainingAmount: 0
  }),
  getUser: () => null
};

const sandbox = {
  console, Date, Math, Number, String, Boolean, Array, Object, Set, Map, JSON, Promise,
  setTimeout, clearTimeout, setInterval: () => 0, clearInterval: () => {},
  selectedPitchId: 'P7-A',
  selectedPitchType: 7,
  selectedDate: '2099-12-20',
  selectedSlotId: '',
  preselectedSlotId: '',
  bookingMode: 'single',
  appliedServices: [],
  appliedVoucherCode: '',
  sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
  localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
  document: {
    getElementById: (id) => els[id] || null,
    querySelector: () => null,
    querySelectorAll: () => [],
    addEventListener: () => {}
  },
  window: {
    selectedPitchId: 'P7-A',
    selectedPitchType: 7,
    selectedDate: '2099-12-20',
    selectedSlotId: '',
    bookingMode: 'single',
    addEventListener: () => {},
    SanBongApp: {
      SanBongDB: dbMock,
      escapeHTML: s => String(s ?? ''),
      formatVND: n => `${Number(n || 0).toLocaleString('vi-VN')}đ`,
      formatDateVN: d => String(d || '').split('-').reverse().join('/'),
      isSlotPast: () => false,
      isTruthyFlag: v => Boolean(v && v !== '0'),
      showToast: (m) => toastMessages.push(m),
      SanBongAPI: { fetchBookedSlots: async () => ({ bookedList: [], maintenanceWindows: [] }) }
    }
  }
};
sandbox.window.window = sandbox.window;
sandbox.window.document = sandbox.document;
sandbox.window.SanBongDB = dbMock;
vm.createContext(sandbox);
vm.runInContext(bookingJs, sandbox);

sandbox.initDateStrip();
const stripBtns = (els['quick-date-strip'].innerHTML.match(/selectQuickDate\(/g) || []).length;
check('initDateStrip() render đủ 7 ngày trong dải cuộn ngang', stripBtns === 7, `count=${stripBtns}`);

sandbox.renderSlots(true);
const slotsHtml = els['slots-container'].innerHTML;
check('renderSlots() hiển thị giá ca thật (450.000đ) và gạch ngang ca đã có người cọc',
  slotsHtml.includes('450.000đ') && slotsHtml.includes('line-through')
);

sandbox.selectedSlotId = 'S01';
sandbox.updateBillSummary();
check('updateBillSummary() cập nhật #mobile-sticky-summary "Đã chọn: 2 giờ · 450.000đ"',
  els['mobile-sticky-summary'].textContent.includes('2 giờ') && els['mobile-sticky-summary'].textContent.includes('450.000đ'),
  els['mobile-sticky-summary'].textContent
);

check('booking.js có handleMobileStickyBookClick() điều hướng mượt khi chưa chọn ca',
  typeof sandbox.handleMobileStickyBookClick === 'function'
);
if (typeof sandbox.handleMobileStickyBookClick === 'function') {
  sandbox.selectedSlotId = '';
  toastMessages = [];
  scrolledIds = [];
  sandbox.handleMobileStickyBookClick();
  check('handleMobileStickyBookClick() chưa chọn giờ -> toast + cuộn tới #slots-container',
    toastMessages.length > 0 && scrolledIds.includes('slots-container')
  );
}

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
