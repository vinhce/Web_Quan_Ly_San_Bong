'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const root = path.resolve(__dirname, '..');
const bookingUiSrc = fs.readFileSync(path.join(root, 'js', 'booking_ui.js'), 'utf8');

function runMonthlyPreviewTest({ selectedDateInit, selectedSlotIdInit, isSlotPastImpl, areAllSlotsPastTodayImpl }) {
  const previewEl = { innerHTML: '' };
  const dateInputEl = { value: selectedDateInit };
  const elements = {
    'monthly-weeks-select': { value: '4' },
    'monthly-dates-preview': previewEl,
    'monthly-gift-card': { innerHTML: '', classList: { remove: () => {}, add: () => {} } },
    'monthly-dates-count': { textContent: '' },
    'booking-date-input': dateInputEl
  };

  const sandbox = {
    window: {},
    document: {
      getElementById: (id) => elements[id] || null,
      addEventListener: () => {}
    },
    sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    localStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} },
    updatePackageServicesUI: () => {},
    renderServices: () => {},
    updateBillSummary: () => {},
    initDateStrip: () => {},
    serverBookedSlotsCache: {},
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
  sandbox.SanBongData = {
    PACKAGE_PROMOTIONS: {
      4: { weeks: 4, months: 1, title: 'Gói 1 tháng', discountRate: 0.05, badge: 'GÓI 1 THÁNG', totalGiftValue: 0, perMatchGifts: [] }
    }
  };
  sandbox.SanBongDB = {
    getPackagePromotion: (w) => sandbox.SanBongData.PACKAGE_PROMOTIONS[w] || null,
    getTimeSlots: () => [{ id: 'S01', time: '05:30 - 07:30', start: '05:30' }],
    getSlotsWithStatus: () => [{ id: 'S01', time: '05:30 - 07:30', start: '05:30', status: 'Trống' }]
  };
  sandbox.SanBongApp = {
    SanBongDB: sandbox.SanBongDB,
    formatVND: (n) => `${n}đ`,
    getLocalTodayISO: () => '2026-12-16',
    getDefaultBookingDateISO: () => (areAllSlotsPastTodayImpl() ? '2026-12-17' : '2026-12-16'),
    areAllSlotsPastToday: areAllSlotsPastTodayImpl,
    isSlotPast: isSlotPastImpl
  };
  sandbox.selectedPitchId = 'P7-A';
  sandbox.selectedDate = selectedDateInit;
  sandbox.selectedSlotId = selectedSlotIdInit;
  sandbox.bookingMode = 'monthly';

  // Trích xuất updateMonthlyPackage từ js/booking_ui.js
  vm.runInNewContext(bookingUiSrc, sandbox);
  sandbox.updateMonthlyPackage();
  return previewEl.innerHTML;
}

// Case 1: Chưa chọn giờ (selectedSlotId === '') -> KHÔNG được hiện '✓ Trống'
const htmlUnselected = runMonthlyPreviewTest({
  selectedDateInit: '2026-12-16',
  selectedSlotIdInit: '',
  isSlotPastImpl: () => true,
  areAllSlotsPastTodayImpl: () => true
});
assert.ok(!htmlUnselected.includes('✓ Trống'), 'Khi chưa chọn giờ không được hiện "✓ Trống"');

// Case 2: Đã chọn giờ nhưng ca hôm nay đã qua -> Buổi hôm nay KHÔNG được hiện '✓ Trống'
const htmlPastSlot = runMonthlyPreviewTest({
  selectedDateInit: '2026-12-16',
  selectedSlotIdInit: 'S01',
  isSlotPastImpl: (_s, iso) => iso === '2026-12-16',
  areAllSlotsPastTodayImpl: () => false
});
assert.ok(!/Buổi 1: 16\/12\/2026<\/span>\s*<span>[^<]*✓ Trống/.test(htmlPastSlot), 'Buổi 1 hôm nay đã qua giờ không được hiện "✓ Trống"');

// Case 3: Đã chọn giờ ở ngày tương lai còn trống -> vẫn hiện '✓ Trống'
const htmlFutureFree = runMonthlyPreviewTest({
  selectedDateInit: '2026-12-17',
  selectedSlotIdInit: 'S01',
  isSlotPastImpl: () => false,
  areAllSlotsPastTodayImpl: () => false
});
assert.ok(htmlFutureFree.includes('Buổi 1: 17/12/2026') && htmlFutureFree.includes('✓ Trống'), 'Ngày tương lai còn trống phải hiện "✓ Trống"');

console.log('PASS: test_qa_u12_monthly_preview (all cases passed)');
