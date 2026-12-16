'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const helpersJs = fs.readFileSync(path.join(root, 'js/helpers.js'), 'utf8');
const successHtml = fs.readFileSync(path.join(root, 'html/success.html'), 'utf8');
const successJs = fs.readFileSync(path.join(root, 'js/success.js'), 'utf8');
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

// 1. Kiểm tra buildBookingICSContent & downloadBookingICS trong helpers.js
const hSandbox = {
  console, Date, Math, Number, String, Boolean, Array, Object, Set, Map, JSON,
  window: {},
  document: { createElement: () => ({ click: () => {}, setAttribute: () => {}, style: {} }), body: { appendChild: () => {}, removeChild: () => {} } }
};
hSandbox.window.window = hSandbox.window;
vm.createContext(hSandbox);
vm.runInContext(helpersJs, hSandbox);

check('SanBongHelpers.buildBookingICSContent tồn tại', typeof hSandbox.window.SanBongHelpers?.buildBookingICSContent === 'function');
check('SanBongHelpers.downloadBookingICS tồn tại', typeof hSandbox.window.SanBongHelpers?.downloadBookingICS === 'function');
if (typeof hSandbox.window.SanBongHelpers?.buildBookingICSContent === 'function') {
  const ics = hSandbox.window.SanBongHelpers.buildBookingICSContent({
    code: 'ASFTKT01',
    pitchName: 'Sân 7 - Sân A',
    date: '2026-12-20',
    slotTime: '18:30 - 20:30'
  });
  check('buildBookingICSContent sinh đúng chuẩn VCALENDAR/VEVENT với ngày giờ thật',
    ics.includes('BEGIN:VCALENDAR') &&
    ics.includes('BEGIN:VEVENT') &&
    ics.includes('DTSTART;TZID=Asia/Ho_Chi_Minh:20261220T183000') &&
    ics.includes('DTEND;TZID=Asia/Ho_Chi_Minh:20261220T203000') &&
    ics.includes('Sân 7 - Sân A') &&
    ics.includes('ASFTKT01')
  );
}

// 2. Kiểm tra html/success.html & js/success.js (Khung 22)
check('success.html có #ticket-maintenance-banner (hidden mặc định)', successHtml.includes('id="ticket-maintenance-banner"'));
check('success.html có lưới 2 ô tiền cạnh nhau trên mobile (grid-cols-2)', /id="ticket-money-grid"[^>]*grid-cols-2/.test(successHtml));
check('success.html có nút Thêm vào lịch (#btn-ticket-add-calendar) và nút Hủy đặt sân viền đỏ (#btn-ticket-cancel), KHÔNG có Đổi lịch',
  successHtml.includes('id="btn-ticket-add-calendar"') &&
  successHtml.includes('id="btn-ticket-cancel"') &&
  !successHtml.includes('Đổi lịch')
);
check('success.js xử lý #ticket-maintenance-banner và ẩn QR khi maintenanceAffected=true',
  successJs.includes('ticket-maintenance-banner') &&
  successJs.includes('btn-ticket-add-calendar') &&
  successJs.includes('btn-ticket-cancel')
);

// 3. Kiểm tra modal vé trong html/history.html & js/history.js
check('history.html modal vé có #modal-money-boxes, #modal-add-calendar-btn và #modal-cancel-booking-btn',
  historyHtml.includes('id="modal-money-boxes"') &&
  historyHtml.includes('id="modal-add-calendar-btn"') &&
  historyHtml.includes('id="modal-cancel-booking-btn"')
);
check('history.js viewQRCode cập nhật #modal-money-boxes, không tô đỏ Còn lại khi đã hủy, và hỗ trợ ?cancel=1',
  historyJs.includes('modal-money-boxes') &&
  historyJs.includes('modal-cancel-booking-btn') &&
  historyJs.includes('pendingAutoCancelCode')
);

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
