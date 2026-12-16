'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execFileSync } = require('child_process');

const root = path.resolve(__dirname, '..');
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

// 1. U06: Mobile FAB không che chữ trên 390px và có hỗ trợ trong mobile drawer
const uiJs = fs.readFileSync(path.join(root, 'js/ui.js'), 'utf8');
const compCss = fs.readFileSync(path.join(root, 'css/components.css'), 'utf8');

const uiSandbox = {
  console, Date, Math, JSON, Set, Map,
  localStorage: { getItem: () => null, removeItem: () => {} },
  sessionStorage: { getItem: () => null, removeItem: () => {} },
  document: { addEventListener: () => {}, getElementById: () => null },
  window: {
    location: { pathname: '/' },
    SanBongHelpers: { escapeHTML: s => String(s ?? ''), getRelativePath: p => '/' + p, Icons: { bell: '', ball: '' } },
    SanBongDB: { getSystemConfig: () => ({ openHours: '05:30 - 22:30' }) }
  }
};
uiSandbox.window.window = uiSandbox.window;
vm.createContext(uiSandbox);
vm.runInContext(uiJs, uiSandbox);

const navHtml = uiSandbox.window.SanBongUI.renderNavbar('Trang chủ');
const footerHtml = uiSandbox.window.SanBongUI.renderFooter();

check('U06: #sb-floating-contact dùng hidden sm:flex trên trang chủ (không đè chữ mobile)', /id="sb-floating-contact"[^>]*hidden sm:flex/.test(footerHtml));
check('U06: mobile-nav-drawer-tpl có liên kết Zalo & Hotline >= 44px', navHtml.includes('zalo.me/0352313548') && navHtml.includes('tel:0352313548') && navHtml.includes('min-h-[44px]'));
check('U06: components.css @media (max-width: 640px) ẩn #sb-floating-contact', /#sb-floating-contact\s*\{\s*display:\s*none\s*!important;/s.test(compCss));

// 2. U07: Breadcrumb /booking chỉ có Trang chủ > Đặt sân (2 cấp)
const bookingCrumbsJson = execFileSync(phpBin, ['-r', `
require 'api/seo_helper.php';
echo json_encode(seo_build_breadcrumbs('booking', ['pitch' => ['id' => 'P5-A', 'name' => 'Sân 5 - Sân A', 'type' => 5]]), JSON_UNESCAPED_UNICODE);
`], { cwd: root, encoding: 'utf8' });
const phpCrumbs = JSON.parse(bookingCrumbsJson);
check('U07: PHP seo_build_breadcrumbs("booking") trả đúng 2 cấp Trang chủ > Đặt sân',
  Array.isArray(phpCrumbs) && phpCrumbs.length === 2 && phpCrumbs[0].label === 'Trang chủ' && phpCrumbs[1].label === 'Đặt sân',
  bookingCrumbsJson
);

const bookingUiJs = fs.readFileSync(path.join(root, 'js/booking_ui.js'), 'utf8');
let clientRenderedCrumbs = null;
const bUiSandbox = {
  console, Date, Math, JSON, Set, Map, URLSearchParams,
  document: { readyState: 'loading', addEventListener: () => {}, getElementById: () => null },
  window: {
    location: { search: '' },
    SanBongUI: { renderBreadcrumb: (c) => { clientRenderedCrumbs = c; } },
    SanBongApp: { SanBongDB: { getPitchById: () => ({ id: 'P5-A', name: 'Sân 5 - Sân A', type: 5 }) } }
  },
  selectedPitchId: 'P5-A',
  selectedPitchType: 5
};
vm.createContext(bUiSandbox);
vm.runInContext(bookingUiJs, bUiSandbox);
bUiSandbox.syncBookingBreadcrumb();
check('U07: JS syncBookingBreadcrumb() trả đúng 2 cấp Trang chủ > Đặt sân',
  Array.isArray(clientRenderedCrumbs) && clientRenderedCrumbs.length === 2 && clientRenderedCrumbs[0].label === 'Trang chủ' && clientRenderedCrumbs[1].label === 'Đặt sân',
  JSON.stringify(clientRenderedCrumbs)
);

// 3. U08: Ngày YYYY-MM-DD -> DD/MM/YYYY ở Tab 2 Waitlist/Matchmaking, Tab 7 và modal waitlist khách
const adminWlJs = fs.readFileSync(path.join(root, 'js/admin_waitlist_match.js'), 'utf8');
let wlBodyHtml = '';
let mmBodyHtml = '';
const wlSandbox = {
  console, Date, Math, JSON,
  escapeSearchHTML: (s) => String(s ?? ''),
  escapeJsAttr: (s) => String(s ?? ''),
  adminFetchJson: async (url) => {
    if (url.includes('get_waitlist')) {
      return { ok: true, data: [{ id: 1, booking_date: '2026-12-20', pitch_name: 'Sân 5A', slot_time: '18:30', customer_name: 'A', phone: '0901', status: 'waiting' }] };
    }
    return { ok: true, data: [{ post_code: 'KEO-1', team_name: 'FC A', contact_name: 'A', contact_phone: '0901', match_date: '2026-12-20', slot_time: '18:30', pitch_type: 7, skill_level: 'all', status: 'open' }] };
  },
  document: {
    getElementById: (id) => {
      if (id === 'admin-waitlist-tbody') return { set innerHTML(v) { wlBodyHtml = v; } };
      if (id === 'admin-matchmaking-tbody') return { set innerHTML(v) { mmBodyHtml = v; } };
      return null;
    }
  },
  window: {}
};
vm.createContext(wlSandbox);
vm.runInContext(adminWlJs, wlSandbox);

const adminPayJs = fs.readFileSync(path.join(root, 'js/admin_payments.js'), 'utf8');
const bookingJs = fs.readFileSync(path.join(root, 'js/booking.js'), 'utf8');

// 4. U11: aria-label cho 11 nút sidebar portal & không lặp (vxyen0801) (vxyen0801) ở Tab 11
const sidebarPhp = fs.readFileSync(path.join(root, 'portal-admin/partials/sidebar.php'), 'utf8');
const navIds = ['nav-overview', 'nav-timeline', 'nav-quick-booking', 'nav-pitches', 'nav-pricing', 'nav-customers', 'nav-payments', 'nav-shifts', 'nav-reports', 'nav-settings', 'nav-logs'];
const allHaveAria = navIds.every(id => new RegExp(`id=["']${id}["'][^>]*aria-label=["'][^"']+["']|aria-label=["'][^"']+["'][^>]*id=["']${id}["']`).test(sidebarPhp));
check('U11: 11 nút sidebar portal đều có aria-label', allHaveAria);

const adminLogsJs = fs.readFileSync(path.join(root, 'js/admin_logs.js'), 'utf8');
let staffSelectHtml = '';
const staffElMock = { set innerHTML(v) { staffSelectHtml = v; }, value: '' };
const logsSandbox = {
  console, Date, Math, JSON, Set, Map,
  adminLogState: { staffId: '', actionType: '', categories: [], quickFilter: '' },
  ADMIN_LOG_CATALOG: { actions: {} },
  ADMIN_LOG_ACTION_ALIASES: {},
  resolveActionMeta: () => ({ category: 'TD', label: '' }),
  window: { addEventListener: () => {} },
  document: {
    readyState: 'loading',
    addEventListener: () => {},
    getElementById: (id) => (id === 'admin-log-filter-staff' ? staffElMock : null)
  }
};
vm.createContext(logsSandbox);
vm.runInContext(adminLogsJs, logsSandbox);
logsSandbox.populateAuditFilterOptions([{ id: 3, full_name: 'Quản Trị Viên (vxyen0801)', username: 'vxyen0801' }], []);
check('U11: Bộ lọc nhân sự Tab 11 không lặp (vxyen0801) (vxyen0801)',
  staffSelectHtml.includes('Quản Trị Viên (vxyen0801)') && !staffSelectHtml.includes('(vxyen0801) (vxyen0801)'),
  staffSelectHtml
);

(async () => {
  await wlSandbox.loadWaitlistAdmin();
  await wlSandbox.loadMatchmakingAdmin();
  check('U08: Tab 2 Waitlist định dạng ngày DD/MM/YYYY', wlBodyHtml.includes('20/12/2026') && !wlBodyHtml.includes('2026-12-20'), wlBodyHtml);
  check('U08: Tab 2 Matchmaking định dạng ngày DD/MM/YYYY', mmBodyHtml.includes('20/12/2026') && !mmBodyHtml.includes('2026-12-20'), mmBodyHtml);
  check('U08: Tab 7 admin_payments.js dùng formatBankDateTimeVN cho item.time', /formatBankDateTimeVN\(item\.time/.test(adminPayJs));
  check('U08: booking.js openWaitlistPrompt định dạng selectedDate sang DD/MM/YYYY', /openWaitlistPrompt[\s\S]*formatDateVN|split\(['"]-['"]\)\.reverse\(\)\.join\(['"]\/['"]\)/.test(bookingJs.slice(bookingJs.indexOf('window.openWaitlistPrompt'))));

  console.log(`SUMMARY: passed=${passed} failed=${failed}`);
  process.exit(failed > 0 ? 1 : 0);
})();
