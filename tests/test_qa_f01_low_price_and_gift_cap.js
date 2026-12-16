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

// 1. Server API manage_pitch & save_pricing chặn giá < 100.000đ khi chưa có confirm_low_price
const phpScript = `
require 'config/database.php';
require 'api/security_helper.php';
$pdo = getDBConnection(false);
if (!($pdo instanceof PDO)) { echo json_encode(['db' => false]); exit; }
$admin = $pdo->query("SELECT id, username, full_name, role FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);

function runAdminPost($action, $payload, $adminRow) {
    $tmp = tempnam(sys_get_temp_dir(), 'f01_');
    $code = '<?php
    require ' . var_export(getcwd() . '/api/security_helper.php', true) . ';
    $_SERVER["REQUEST_METHOD"] = "POST";
    $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
    $_GET["action"] = ' . var_export($action, true) . ';
    $_POST = ' . var_export($payload, true) . ';
    secure_session_start();
    $_SESSION["user_id"] = ' . (int)$adminRow["id"] . ';
    $_SESSION["role"] = "admin";
    $_SESSION["user"] = ' . var_export($adminRow, true) . ';
    $_SESSION["csrf_token"] = "t";
    $_POST["csrf_token"] = "t";
    register_shutdown_function(function () { echo "\\n__HTTP__:" . (int)http_response_code(); });
    require ' . var_export(getcwd() . '/api/admin.php', true) . ';
    ';
    file_put_contents($tmp, $code);
    $out = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out);
    @unlink($tmp);
    $raw = implode("\\n", $out);
    $http = 0;
    if (preg_match('/__HTTP__:(\\d+)/', $raw, $m)) $http = (int)$m[1];
    $json = json_decode(preg_replace('/\\n__HTTP__:\\d+.*/s', '', $raw), true);
    return ['http' => $http, 'json' => $json, 'raw' => $raw];
}

$rPitchNoConfirm = runAdminPost('manage_pitch', [
    'sub_action' => 'save', 'id' => 'P5-A', 'name' => 'Sân 5 - Sân A',
    'type' => 5, 'basePrice' => 50000, 'peakPrice' => 50000, 'weekendPrice' => 50000, 'status' => 'Hoạt động'
], $admin);

$rPriceNoConfirm = runAdminPost('save_pricing', [
    'p5_base' => 50000, 'p7_base' => 450000, 'p11_base' => 900000
], $admin);

echo json_encode(['db' => true, 'pitchNoConfirm' => $rPitchNoConfirm, 'priceNoConfirm' => $rPriceNoConfirm], JSON_UNESCAPED_UNICODE);
`;
const tmpMain = path.join(require('os').tmpdir(), `f01_main_${Date.now()}.php`);
fs.writeFileSync(tmpMain, `<?php\n${phpScript}`, 'utf8');
let srvRes = { db: false };
try {
  const out = execFileSync(phpBin, [tmpMain], { cwd: root, encoding: 'utf8' });
  srvRes = JSON.parse(out);
} finally {
  if (fs.existsSync(tmpMain)) fs.unlinkSync(tmpMain);
}

check('Kết nối MySQL local cho F01', srvRes.db === true);
check('manage_pitch chặn giá 50.000đ khi chưa confirm_low_price (HTTP 422)',
  srvRes.pitchNoConfirm?.http === 422 && srvRes.pitchNoConfirm?.json?.ref_code === 'ERR_LOW_PRICE_CONFIRM_REQUIRED',
  JSON.stringify(srvRes.pitchNoConfirm)
);
check('save_pricing chặn giá 50.000đ khi chưa confirm_low_price (HTTP 422)',
  srvRes.priceNoConfirm?.http === 422 && srvRes.priceNoConfirm?.json?.ref_code === 'ERR_LOW_PRICE_CONFIRM_REQUIRED',
  JSON.stringify(srvRes.priceNoConfirm)
);

// 2. Client admin JS kiểm tra < 100000 & confirm_low_price
const adminPitchesJs = fs.readFileSync(path.join(root, 'js/admin_pitches.js'), 'utf8');
const adminPricingJs = fs.readFileSync(path.join(root, 'js/admin_pricing.js'), 'utf8');
check('js/admin_pitches.js bỏ Math.max(50000, ...) âm thầm và kiểm tra < 100000 + confirm_low_price',
  !adminPitchesJs.includes('Math.max(50000') && adminPitchesJs.includes('100000') && adminPitchesJs.includes('confirm_low_price')
);
check('js/admin_pricing.js cảnh báo giá < 100000 và gửi confirm_low_price',
  adminPricingJs.includes('100000') && adminPricingJs.includes('confirm_low_price')
);

// 3. Trần quà tặng gói tuần không vượt giá trị đơn (F01)
const dataJs = fs.readFileSync(path.join(root, 'js/data.js'), 'utf8');
const dbCoreJs = fs.readFileSync(path.join(root, 'js/db_core.js'), 'utf8');
const dbPricingJs = fs.readFileSync(path.join(root, 'js/db_pricing.js'), 'utf8');
const bookingUiJs = fs.readFileSync(path.join(root, 'js/booking_ui.js'), 'utf8');
const quotePhp = fs.readFileSync(path.join(root, 'api/services/booking_quote_service.php'), 'utf8');

const dbSandbox = {
  console, Date, Math, JSON, Number, String, Array, Object,
  localStorage: { getItem: () => null, setItem: () => {} },
  sessionStorage: { getItem: () => null, setItem: () => {} },
  window: { addEventListener: () => {} }
};
dbSandbox.window.window = dbSandbox.window;
vm.createContext(dbSandbox);
vm.runInContext(dataJs, dbSandbox);
vm.runInContext(dbCoreJs, dbSandbox);
vm.runInContext(dbPricingJs, dbSandbox);

const db = dbSandbox.window.SanBongDB;
// Giả lập sân P5-LOW giá 50.000đ/ca -> gói 12 tuần giảm 15% còn 510.000đ
db.getPitchById = (id) => (id === 'P5-LOW'
  ? { id: 'P5-LOW', name: 'Sân Test 50k', type: 5, basePrice: 50000, peakPrice: 50000, weekendPrice: 50000, status: 'Hoạt động' }
  : { id: 'P11-A', name: 'Sân 11', type: 11, basePrice: 900000, peakPrice: 900000, weekendPrice: 900000, status: 'Hoạt động' }
);
const calcLow = db.calculatePrice('P5-LOW', '2026-12-20', 'S01', [], '', 12);
check('Sân 50.000đ gói 12 tuần có totalPrice = 510.000đ', calcLow && calcLow.totalPrice === 510000, String(calcLow?.totalPrice));
check('Quà tặng gói 12 tuần cho đơn 510.000đ bị giới hạn <= 510.000đ (không hiện 4.680.000đ)',
  calcLow?.packagePromotion && calcLow.packagePromotion.totalGiftValue <= calcLow.totalPrice,
  JSON.stringify(calcLow?.packagePromotion)
);

const calcHigh = db.calculatePrice('P11-A', '2026-12-20', 'S01', [], '', 12);
check('Sân 11 900.000đ gói 12 tuần (9.180.000đ) vẫn giữ nguyên quà 4.680.000đ',
  calcHigh?.packagePromotion && calcHigh.packagePromotion.totalGiftValue === 4680000,
  String(calcHigh?.packagePromotion?.totalGiftValue)
);
check('PACKAGE_PROMOTIONS[12] gốc không bị mutate sau khi tính đơn 50.000đ',
  dbSandbox.window.SanBongData.PACKAGE_PROMOTIONS[12].totalGiftValue === 4680000
);
check('booking_ui.js updateMonthlyPackage áp trần quà theo giá trị đơn ước tính',
  bookingUiJs.includes('getPackagePromotion(monthlyWeeks,')
);
check('booking_quote_service.php trả maxGiftValue khớp totalPrice',
  quotePhp.includes("'maxGiftValue'")
);

console.log(`SUMMARY: passed=${passed} failed=${failed}`);
process.exit(failed > 0 ? 1 : 0);
