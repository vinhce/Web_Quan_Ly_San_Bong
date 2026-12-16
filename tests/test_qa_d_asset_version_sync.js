'use strict';

const fs = require('fs');
const path = require('path');

const root = path.resolve(__dirname, '..');
const targets = [
  'index.html',
  ...fs.readdirSync(path.join(root, 'html'))
    .filter(f => f.endsWith('.html'))
    .map(f => `html/${f}`),
  'portal-admin/index.php',
  ...(fs.existsSync(path.join(root, 'portal-admin/index.html')) ? ['portal-admin/index.html'] : [])
];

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

const versions = new Set();
const perFile = {};

for (const rel of targets) {
  const full = path.join(root, rel);
  if (!fs.existsSync(full)) continue;
  const content = fs.readFileSync(full, 'utf8');
  const matches = [...content.matchAll(/(?:css|js)\/[a-zA-Z0-9_./-]+\?v=([A-Za-z0-9_.-]+)/g)];
  if (matches.length > 0) {
    perFile[rel] = matches.map(m => m[1]);
    matches.forEach(m => versions.add(m[1]));
  }
}

check('index.html có >= 3 tham chiếu ?v=', (perFile['index.html'] || []).length >= 3, JSON.stringify(perFile['index.html'] || []));
check('html/forgot-password.html có >= 3 tham chiếu ?v=', (perFile['html/forgot-password.html'] || []).length >= 3, JSON.stringify(perFile['html/forgot-password.html'] || []));
check('Toàn bộ các trang HTML/PHP dùng DUY NHẤT 1 phiên bản ?v=', versions.size === 1, `versions=${JSON.stringify([...versions])}`);

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
