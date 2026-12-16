'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const indexHtml = fs.readFileSync(path.join(root, 'index.html'), 'utf8');
const indexJs = fs.readFileSync(path.join(root, 'js/index.js'), 'utf8');
const uiJs = fs.readFileSync(path.join(root, 'js/ui.js'), 'utf8');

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

// 1. Header mobile: ẩn chuông trên mobile, có avatar >= 44px dẫn /history hoặc /login
function makeUiSandbox(user) {
  const sandbox = {
    console, Date, Math, JSON, Set, Map,
    localStorage: { getItem: () => null, removeItem: () => {}, setItem: () => {} },
    sessionStorage: { getItem: (k) => (k === 'sb_current_user' && user ? JSON.stringify(user) : null), removeItem: () => {}, setItem: () => {} },
    document: { addEventListener: () => {}, getElementById: () => null, querySelectorAll: () => [], body: { classList: { add: () => {}, remove: () => {} } } },
    window: {
      location: { pathname: '/', hash: '' },
      addEventListener: () => {},
      SanBongHelpers: { escapeHTML: s => String(s ?? ''), getRelativePath: p => '/' + String(p || '').replace(/^\/+/, ''), Icons: { bell: '', ball: '' } },
      SanBongDB: { getSystemConfig: () => ({ openHours: '05:30 - 22:30' }) }
    }
  };
  sandbox.window.window = sandbox.window;
  sandbox.window.document = sandbox.document;
  vm.createContext(sandbox);
  vm.runInContext(uiJs, sandbox);
  return sandbox;
}

const navLogged = makeUiSandbox({ id: 10, full_name: 'Trần Minh', role: 'user', points: 100 }).window.SanBongUI.renderNavbar('Trang chủ');
check('Header mobile ẩn chuông thông báo (#notif-bell-wrap có hidden sm:block)', /id="notif-bell-wrap"[^>]*hidden sm:block|hidden sm:block[^>]*id="notif-bell-wrap"/.test(navLogged));
check('Header mobile có avatar chữ viết tắt #mobile-header-avatar >= 44px trỏ /history', /id="mobile-header-avatar"[^>]*href="\/history"[^>]*w-11 h-11|href="\/history"[^>]*id="mobile-header-avatar"/.test(navLogged) && navLogged.includes('TM'));

const navGuest = makeUiSandbox(null).window.SanBongUI.renderNavbar('Trang chủ');
check('Header mobile khách vãng lai có nút #mobile-header-avatar trỏ /login', /id="mobile-header-avatar"[^>]*href="\/login"/.test(navGuest));
const mainNavLogged = (navLogged.match(/<nav aria-label="Điều hướng chính"[\s\S]*?<\/nav>/) || [''])[0];
const mainNavGuest = (navGuest.match(/<nav aria-label="Điều hướng chính"[\s\S]*?<\/nav>/) || [''])[0];
const ssrMainNav = (indexHtml.match(/<nav aria-label="Điều hướng chính"[\s\S]*?<\/nav>/) || [''])[0];
const navOrderRe = /Trang chủ[\s\S]*?Danh sách sân[\s\S]*?Đặt sân nhanh[\s\S]*?Tìm đối \/ Ghép kèo/;
check('Top navbar hiển thị đúng thứ tự "Trang chủ | Danh sách sân | Đặt sân nhanh | Tìm đối / Ghép kèo" và ẩn "Lịch sử & Hội viên"',
  navOrderRe.test(mainNavLogged) &&
  navOrderRe.test(mainNavGuest) &&
  !mainNavLogged.includes('Lịch sử & Hội viên') &&
  !mainNavGuest.includes('Lịch sử & Hội viên')
);
check('SSR navbar trong index.html khớp đúng 4 mục điều hướng chính',
  navOrderRe.test(ssrMainNav) && !ssrMainNav.includes('Lịch sử & Hội viên')
);

// 2. index.html: thẻ tối "Đặt sân nhanh trong 30 giây" trên mobile & section LỊCH SẮP TỚI & giữ nguyên desktop 3 bước
check('index.html có tiêu đề mobile "Đặt sân nhanh trong 30 giây" và thẻ tối bg-[#0F172A] sm:bg-white',
  indexHtml.includes('Đặt sân nhanh trong 30 giây') &&
  indexHtml.includes('bg-[#0F172A] sm:bg-white')
);
check('index.html có section #home-upcoming-booking-section (sm:hidden)',
  indexHtml.includes('id="home-upcoming-booking-section"') &&
  indexHtml.includes('LỊCH SẮP TỚI')
);
check('index.html vẫn giữ nguyên nội dung desktop "Đặt sân chỉ 3 bước" và "15%"',
  indexHtml.includes('Đặt sân chỉ 3 bước') && indexHtml.includes('15%')
);

// 3. index.js: 2 thẻ nổi bật gọn trên mobile, lọc ca đã qua trong #search-time, và render LỊCH SẮP TỚI từ API thật
const fakePitches = [
  { id: 'P5-A', name: 'Sân 5 - Sân A', type: 5, typeName: 'Sân 5 người', status: 'Hoạt động', basePrice: 350000, rating: 4.8, reviewCount: 12, grass: 'Cỏ nhân tạo', amenities: ['Đèn LED'] },
  { id: 'P7-A', name: 'Sân 7 - Sân A', type: 7, typeName: 'Sân 7 người', status: 'Hoạt động', basePrice: 450000, rating: 0, reviewCount: 0, grass: 'Cỏ nhân tạo', amenities: ['Đèn LED'] }
];
const fakeSlots = [
  { id: 'S01', time: '05:30 - 07:30', start: '05:30', end: '07:30' },
  { id: 'S06', time: '18:30 - 20:30', start: '18:30', end: '20:30' }
];
const els = {};
['hero-stat-pitches', 'home-all-pitches-label', 'hero-desc-pitch-count', 'featured-pitches-grid', 'search-date', 'search-type', 'search-time', 'hero-search-form', 'home-upcoming-booking-section', 'home-upcoming-booking-card'].forEach(id => {
  const cls = new Set(id === 'home-upcoming-booking-section' ? ['hidden', 'sm:hidden'] : []);
  els[id] = {
    id, value: '', innerHTML: '', textContent: '', childElementCount: 0,
    scrollWidth: 0, clientWidth: 0, scrollLeft: 0,
    classList: { add: c => cls.add(c), remove: c => cls.delete(c), contains: c => cls.has(c) },
    addEventListener: () => {},
    querySelectorAll: () => [],
    querySelector: () => null
  };
});

const homeSandbox = {
  console, Date, Math, JSON, URLSearchParams, encodeURIComponent,
  fetch: async (url) => {
    if (String(url).includes('api/bookings.php')) {
      return {
        ok: true,
        status: 200,
        json: async () => ({
          success: true,
          data: [{
            code: 'ASFMOB20',
            pitchName: 'Sân 7 - Sân A',
            date: '2099-12-20',
            slotTime: '18:30 - 20:30',
            status: 'Đã xác nhận',
            paymentStatus: 'Đã cọc 30%'
          }]
        })
      };
    }
    return { ok: true, status: 200, json: async () => ({ success: true, data: {} }) };
  },
  document: {
    readyState: 'complete',
    addEventListener: () => {},
    getElementById: (id) => els[id] || null,
    querySelector: () => null,
    querySelectorAll: () => []
  },
  window: {
    addEventListener: () => {},
    location: { href: '/' },
    SanBongDB: {
      getPitches: () => fakePitches,
      getVouchers: () => [],
      getTimeSlots: () => fakeSlots,
      getUser: () => ({ id: 10, full_name: 'Trần Minh', role: 'user' })
    },
    SanBongApp: {
      SanBongDB: null,
      escapeHTML: s => String(s ?? ''),
      formatVND: n => `${Number(n || 0).toLocaleString('vi-VN')}đ`,
      formatDateVN: d => String(d || '').split('-').reverse().join('/'),
      getRelativePath: p => '/' + String(p || '').replace(/^\/+/, ''),
      getLocalTodayISO: () => '2026-12-16',
      getDefaultBookingDateISO: () => '2026-12-16',
      isSlotPast: (s) => s.id === 'S01',
      areAllSlotsPastToday: () => false,
      isTestPitch: () => false,
      isTruthyFlag: v => Boolean(v && v !== '0'),
      renderPitchSVG: () => '<svg></svg>',
      authReady: Promise.resolve({ id: 10, role: 'user' })
    }
  }
};
homeSandbox.window.SanBongApp.SanBongDB = homeSandbox.window.SanBongDB;
homeSandbox.window.window = homeSandbox.window;
homeSandbox.window.document = homeSandbox.document;
vm.createContext(homeSandbox);
vm.runInContext(indexJs, homeSandbox);

(async () => {
  await new Promise(r => setTimeout(r, 30));
  const featHtml = els['featured-pitches-grid'].innerHTML;
  check('Thẻ sân nổi bật hỗ trợ hiển thị 2 thẻ gọn trên mobile (w-[calc(50%-6px)] min-w-[168px])', featHtml.includes('min-w-[168px]'));
  check('Thẻ sân nổi bật chỉ hiện đánh giá sao khi reviewCount > 0 (P5-A có 4.8, P7-A không hiện sao ảo)',
    featHtml.includes('4.8 (12)') && !featHtml.includes('0.0 (0)')
  );
  check('#search-time render các ca 2h thật và disable ca đã qua S01',
    els['search-time'].innerHTML.includes('value="S06"') && /value="S01"[^>]*disabled/.test(els['search-time'].innerHTML)
  );
  const upHtml = els['home-upcoming-booking-card'].innerHTML;
  check('LỊCH SẮP TỚI hiển thị đơn thật từ API (Sân 7 - Sân A, 20/12/2099, nút Xem mã QR)',
    upHtml.includes('Sân 7 - Sân A') && upHtml.includes('20/12/2099') && upHtml.includes('Xem mã QR') && !els['home-upcoming-booking-section'].classList.contains('hidden')
  );

  console.log(`SUMMARY: passed=${passed} failed=${failed}`);
  process.exit(failed > 0 ? 1 : 0);
})();
