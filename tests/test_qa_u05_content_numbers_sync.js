'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execFileSync } = require('child_process');

const root = path.resolve(__dirname, '..');
const indexHtml = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const bookingHtml = fs.readFileSync(path.join(root, 'html/booking.html'), 'utf8');
const checkoutHtml = fs.readFileSync(path.join(root, 'html/checkout.html'), 'utf8');
const helpersCode = fs.readFileSync(path.join(root, 'js/helpers.js'), 'utf8');
const indexJsCode = fs.readFileSync(path.join(root, 'js/index.js'), 'utf8');
const fieldsJsCode = fs.readFileSync(path.join(root, 'js/fields.js'), 'utf8');
const phpBin = 'C:\\laragon\\bin\\php\\php-8.1.10-Win32-vs16-x64\\php.exe';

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

// 1. Thống nhất 3 bước và giảm tới 15% trên index.html khớp booking.html / checkout.html
check('index.html thống nhất "Đặt sân chỉ 3 bước"', indexHtml.includes('Đặt sân chỉ 3 bước') && !indexHtml.includes('Đặt sân chỉ 4 bước'));
check('index.html không còn ghi "giảm ngay tới 10%"', !indexHtml.includes('giảm ngay tới 10%') && indexHtml.includes('15%'));
check('booking.html và checkout.html dùng stepper 3 bước', bookingHtml.includes('>3<') && checkoutHtml.includes('>3<'));

// 2. isTestPitch trên helpers.js & loại sân [TEST] khỏi bộ đếm trang chủ + fields
const sandbox = {
  console, Date, Math, JSON,
  window: { addEventListener: () => {} },
  document: { readyState: 'loading', addEventListener: () => {}, getElementById: () => null, querySelector: () => null, querySelectorAll: () => [] }
};
sandbox.window.window = sandbox.window;
vm.createContext(sandbox);
vm.runInContext(helpersCode, sandbox);

check('SanBongHelpers.isTestPitch tồn tại', typeof sandbox.window.SanBongHelpers?.isTestPitch === 'function');
if (typeof sandbox.window.SanBongHelpers?.isTestPitch === 'function') {
  check('isTestPitch nhận diện P5-QAV3 [TEST]', sandbox.window.SanBongHelpers.isTestPitch({ id: 'P5-QAV3', name: 'Sân 5 - [TEST] QA V3' }) === true);
  check('isTestPitch không nhận nhầm P5-A', sandbox.window.SanBongHelpers.isTestPitch({ id: 'P5-A', name: 'Sân 5 - Sân A' }) === false);
}

// Giả lập 26 sân thật + 1 sân [TEST] cho index.js renderFeaturedGrid
const fakeEls = {};
['hero-stat-pitches', 'home-all-pitches-label', 'hero-desc-pitch-count', 'featured-pitches-grid'].forEach(id => {
  fakeEls[id] = { id, textContent: '', innerHTML: '', childElementCount: 0, scrollWidth: 0, clientWidth: 0, scrollLeft: 0, addEventListener: () => {}, querySelectorAll: () => [] };
});
const fakePitches = Array.from({ length: 26 }, (_, i) => ({
  id: `P5-${i + 1}`, name: `Sân 5 - ${i + 1}`, type: 5, typeName: 'Sân 5 người', status: 'Hoạt động', basePrice: 350000, rating: 5, reviewCount: 1
}));
fakePitches.push({ id: 'P5-QAV3', name: 'Sân 5 - [TEST] QA V3', type: 5, typeName: 'Sân 5 người', status: 'Hoạt động', basePrice: 350000, rating: 0, reviewCount: 0 });

const dbMock = {
  getPitches: () => fakePitches,
  getVouchers: () => [],
  getTimeSlots: () => []
};
const homeSandbox = {
  console, Date, Math, JSON,
  document: {
    readyState: 'complete',
    addEventListener: () => {},
    getElementById: (id) => fakeEls[id] || null,
    querySelector: () => null,
    querySelectorAll: () => []
  },
  window: {
    addEventListener: () => {},
    SanBongDB: dbMock,
    SanBongApp: {
      SanBongDB: dbMock,
      isTestPitch: sandbox.window.SanBongHelpers?.isTestPitch,
      isTruthyFlag: sandbox.window.SanBongHelpers?.isTruthyFlag,
      escapeHTML: (s) => String(s ?? ''),
      formatVND: (n) => `${n}đ`,
      renderPitchSVG: () => '<svg></svg>',
      areAllSlotsPastToday: () => false
    }
  }
};
homeSandbox.window.window = homeSandbox.window;
homeSandbox.window.document = homeSandbox.document;
vm.createContext(homeSandbox);
vm.runInContext(indexJsCode, homeSandbox);

check('Trang chủ #hero-stat-pitches đếm 26 sân (loại P5-QAV3)', fakeEls['hero-stat-pitches'].textContent === '26 sân', fakeEls['hero-stat-pitches'].textContent);
check('Trang chủ #home-all-pitches-label đếm "Xem tất cả 26 sân"', fakeEls['home-all-pitches-label'].textContent === 'Xem tất cả 26 sân', fakeEls['home-all-pitches-label'].textContent);
check('Trang chủ #featured-pitches-grid không render sân [TEST]', !fakeEls['featured-pitches-grid'].innerHTML.includes('P5-QAV3'));

// Kiểm tra fields.js lọc [TEST]
check('js/fields.js lọc !isTestPitch khỏi visibleBase', fieldsJsCode.includes('isTestPitch'));

// Kiểm tra api/services/pitch_links.php & api/pitches.php có is_test_pitch_record
const phpOut = execFileSync(phpBin, ['-r', `
require 'api/services/pitch_links.php';
echo function_exists('is_test_pitch_record') ? (is_test_pitch_record(['id'=>'P5-QAV3','name'=>'Sân 5 - [TEST] QA V3']) ? 'YES' : 'BAD') : 'NO';
`], { cwd: root, encoding: 'utf8' }).trim();
check('PHP is_test_pitch_record() nhận diện sân [TEST]', phpOut === 'YES', phpOut);

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
