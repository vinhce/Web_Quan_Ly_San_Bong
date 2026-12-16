const fs = require('fs');

const files = [
  'index.html',
  'html/booking.html',
  'html/checkout.html',
  'html/field-detail.html',
  'html/fields.html',
  'html/forgot-password.html',
  'html/history.html',
  'html/login.html',
  'html/matchmaking.html',
  'html/success.html',
  'html/403.html',
  'html/404.html',
  'html/500.html',
  'portal-admin/index.php',
  'portal-admin/index.html'
];

const targetVersion = process.argv[2] || '20261110_v29';

for (const file of files) {
  if (!fs.existsSync(file)) continue;
  let c = fs.readFileSync(file, 'utf8');
  c = c.replace(/\?v=[0-9A-Za-z_.-]+/g, '?v=' + targetVersion);
  fs.writeFileSync(file, c, 'utf8');
  console.log('Bumped version in:', file);
}
console.log('Done bumping to ' + targetVersion + '!');
