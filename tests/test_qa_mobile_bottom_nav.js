'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const uiJs = fs.readFileSync(path.join(root, 'js/ui.js'), 'utf8');
const compCss = fs.readFileSync(path.join(root, 'css/components.css'), 'utf8');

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

function makeSandbox(pathname, hash = '') {
  const sandbox = {
    console, Date, Math, JSON, Set, Map,
    localStorage: { getItem: () => null, removeItem: () => {}, setItem: () => {} },
    sessionStorage: { getItem: () => null, removeItem: () => {}, setItem: () => {} },
    document: { addEventListener: () => {}, getElementById: () => null, querySelectorAll: () => [], body: { classList: { add: () => {}, remove: () => {} } } },
    window: {
      location: { pathname, hash },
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

const sbHome = makeSandbox('/');
check('SanBongUI.renderBottomNav tồn tại', typeof sbHome.window.SanBongUI?.renderBottomNav === 'function');

const footerHome = sbHome.window.SanBongUI.renderFooter();
check('renderFooter() nhúng #sb-mobile-bottom-nav trên trang chủ', footerHome.includes('id="sb-mobile-bottom-nav"') && footerHome.includes('sm:hidden'));
check('Bottom nav có đúng 4 mục thật (Trang chủ, Sân bóng, Lịch sử, Cá nhân) và ẩn Thông báo',
  footerHome.includes('Trang chủ') &&
  footerHome.includes('Sân bóng') &&
  footerHome.includes('Lịch sử') &&
  footerHome.includes('Cá nhân') &&
  !/id="sb-mobile-bottom-nav"[\s\S]*Thông báo/.test(footerHome)
);
check('Mỗi mục bottom nav có vùng bấm >= 44px (min-h-[48px]) và tab active có chấm xanh',
  footerHome.includes('min-h-[48px]') && footerHome.includes('sb-bottom-nav-dot')
);

// Ẩn ở /booking, /checkout, /success
for (const hiddenPath of ['/booking', '/checkout', '/success', '/login', '/forgot-password']) {
  const sb = makeSandbox(hiddenPath);
  const f = sb.window.SanBongUI.renderFooter();
  check(`Bottom nav ẩn trên ${hiddenPath} để không che nút CTA`, !f.includes('id="sb-mobile-bottom-nav"'));
}

// Active tab cho /history#profile là Cá nhân
const sbProfile = makeSandbox('/history', '#profile');
const fProfile = sbProfile.window.SanBongUI.renderFooter();
check('Bottom nav ở /history#profile tô xanh mục Cá nhân', /data-bottom-tab="profile"[^>]*text-\[#15803D\]|text-\[#15803D\][^>]*data-bottom-tab="profile"/.test(fProfile));

// Kiểm tra CSS safe-area và giữ nguyên rule U06
check('components.css có .sb-mobile-bottom-nav dùng env(safe-area-inset-bottom)', compCss.includes('.sb-mobile-bottom-nav') && compCss.includes('safe-area-inset-bottom'));
check('components.css vẫn giữ #sb-floating-contact hidden trên mobile', /#sb-floating-contact\s*\{\s*display:\s*none\s*!important;/s.test(compCss));

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
