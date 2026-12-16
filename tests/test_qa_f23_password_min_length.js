'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const loginHtml = fs.readFileSync(path.join(root, 'html/login.html'), 'utf8');
const historyHtml = fs.readFileSync(path.join(root, 'html/history.html'), 'utf8');
const loginJs = fs.readFileSync(path.join(root, 'js/login.js'), 'utf8');
const authPhp = fs.readFileSync(path.join(root, 'api/auth.php'), 'utf8');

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

const regLineMatch = loginHtml.match(/<input[^>]*id="reg-password"[^>]*>/i);
const regLine = regLineMatch ? regLineMatch[0] : '';

check('Tìm thấy input #reg-password trong html/login.html', Boolean(regLine));
check('html/login.html không còn nhắc "6 ký tự"', !/6\s*ký tự/i.test(loginHtml));
check('#reg-password có minlength="8"', /minlength=["']8["']/i.test(regLine), regLine);
check('#reg-password placeholder nhắc "8 ký tự"', /8\s*ký tự/i.test(regLine), regLine);
check('js/login.js kiểm tra độ dài tối thiểu 8 ký tự', /\.length\s*<\s*8/.test(loginJs));
check('api/auth.php kiểm tra strlen($password) < 8', /strlen\([^)]*\)\s*<\s*8/.test(authPhp));
check('html/history.html thống nhất nhắc 8 ký tự', /8\s*ký tự/i.test(historyHtml));

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
