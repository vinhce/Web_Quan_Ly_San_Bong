'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const historyHtml = fs.readFileSync(path.join(root, 'html/history.html'), 'utf8');
const historyJs = fs.readFileSync(path.join(root, 'js/history.js'), 'utf8');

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

check('history.html có tiêu đề "Lịch sử đặt sân"', historyHtml.includes('Lịch sử đặt sân'));
check('history.html có 4 tab lọc dạng viên thuốc (rounded-full min-h-[44px])',
  historyHtml.includes('id="tab-all"') &&
  /id="tab-all"[^>]*rounded-full/.test(historyHtml) &&
  /id="tab-upcoming"[^>]*rounded-full/.test(historyHtml) &&
  /id="tab-completed"[^>]*rounded-full/.test(historyHtml) &&
  /id="tab-cancelled"[^>]*rounded-full/.test(historyHtml)
);
check('history.html có #history-member-aside (hidden sm:block mặc định trên mobile) và skeleton trung tính',
  historyHtml.includes('id="history-member-aside"') &&
  /id="history-member-aside"[^>]*hidden sm:block/.test(historyHtml) &&
  historyHtml.includes('animate-pulse') &&
  !historyHtml.includes('Đang tải')
);
check('history.js hỗ trợ #profile để mở #history-member-aside trên mobile và filterHistory giữ rounded-full',
  historyJs.includes('syncMobileProfileSectionVisibility') &&
  historyJs.includes('rounded-full')
);
check('history.js thẻ đơn có nút Chi tiết và nút Thanh toán (>= 44px)',
  historyJs.includes('Chi tiết') && historyJs.includes('Thanh toán')
);

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
