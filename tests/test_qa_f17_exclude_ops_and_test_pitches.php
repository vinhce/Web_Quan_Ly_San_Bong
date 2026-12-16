<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/config/database.php';
require_once $root . '/api/security_helper.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  [PASS] {$name}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " - {$detail})" : '') . PHP_EOL;
    }
}

$pdo = getDBConnection(false);
check('Kết nối MySQL local cho F17', $pdo instanceof PDO);

if ($pdo instanceof PDO) {
    $admin = $pdo->query("SELECT id, phone FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $opsBookingPhone = '0987001717';
    $opsBookingCode = 'QAF17OPS';
    $testPitchId = 'P5-QAT17';

    $callEndpoint = static function (string $relPath, array $getParams = []) use ($root, $admin): array {
        $tmp = tempnam(sys_get_temp_dir(), 'f17_');
        $code = '<?php
        require ' . var_export($root . '/api/security_helper.php', true) . ';
        $_SERVER["REQUEST_METHOD"] = "GET";
        $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
        $_GET = ' . var_export($getParams, true) . ';
        secure_session_start();
        $_SESSION["user_id"] = ' . (int)$admin['id'] . ';
        $_SESSION["role"] = "admin";
        register_shutdown_function(static function () { echo "\n__HTTP__:" . (int)http_response_code(); });
        require ' . var_export($root . '/' . $relPath, true) . ';
        ';
        file_put_contents($tmp, $code);
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out);
        @unlink($tmp);
        $raw = implode("\n", $out);
        $http = 0;
        if (preg_match('/__HTTP__:(\d+)/', $raw, $m)) {
            $http = (int)$m[1];
        }
        $json = json_decode((string)preg_replace('/\n__HTTP__:\d+.*/s', '', $raw), true);
        return ['http' => $http, 'json' => $json, 'raw' => $raw];
    };

    try {
        // Kịch bản 1: Tài khoản vận hành đặt đơn với SĐT phụ không nằm trong bảng users
        $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$opsBookingCode]);
        $pdo->prepare("DELETE FROM customer_crm WHERE phone = ?")->execute([$opsBookingPhone]);
        $pdo->prepare("INSERT INTO customer_crm (phone, full_name, customer_tier) VALUES (?, 'Admin Secondary Phone', 'standard')")->execute([$opsBookingPhone]);
        $pdo->prepare("
            INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status)
            VALUES (?, ?, 'P5-A', DATE_ADD(CURDATE(), INTERVAL 3 DAY), 'S03', '09:30 - 11:30', 'Admin Test Order', ?, 350000, 105000, 0, 350000, 'Đã xác nhận', 'Chưa thanh toán')
        ")->execute([$opsBookingCode, (int)$admin['id'], $opsBookingPhone]);

        $crmRes = $callEndpoint('api/admin_crm.php', ['action' => 'crm_customers', 'search' => $opsBookingPhone]);
        $crmList = $crmRes['json']['data'] ?? [];
        $foundOpsPhone = false;
        if (is_array($crmList)) {
            foreach ($crmList as $item) {
                if (($item['phone'] ?? '') === $opsBookingPhone) {
                    $foundOpsPhone = true;
                }
            }
        }
        check('crm_customers loại bỏ SĐT đơn do tài khoản vận hành đặt', $crmRes['http'] === 200 && !$foundOpsPhone, json_encode($crmList));

        // Kịch bản 2: Tạo sân [TEST] P5-QAT17 và kiểm tra dashboard_summary + pricing_snapshot + admin_pitches.js
        $pdo->prepare("DELETE FROM pitches WHERE id = ?")->execute([$testPitchId]);
        $beforeDash = $callEndpoint('api/dashboard_summary.php');
        $beforeTotal = (int)($beforeDash['json']['data']['kpi']['totalPitches'] ?? -1);
        $beforeActive = (int)($beforeDash['json']['data']['kpi']['activePitches'] ?? -1);

        if (!defined('SANBONG_ADMIN_ROUTER')) define('SANBONG_ADMIN_ROUTER', true);
        require_once $root . '/api/services/admin_pricing_packages.php';
        $beforeSnap = pricing_fetch_current_snapshot($pdo);
        $beforeP5Count = (int)($beforeSnap['p5']['pitch_count'] ?? -1);

        $pdo->prepare("INSERT INTO pitches (id, name, type, type_name, size, grass, base_price, peak_price, weekend_price, status) VALUES (?, 'Sân 5 - [TEST] QA F17', 5, 'Sân 5 người', '20m x 40m', 'Cỏ nhân tạo FIFA', 350000, 350000, 350000, 'Hoạt động')")
            ->execute([$testPitchId]);

        $afterDash = $callEndpoint('api/dashboard_summary.php');
        $afterTotal = (int)($afterDash['json']['data']['kpi']['totalPitches'] ?? -2);
        $afterActive = (int)($afterDash['json']['data']['kpi']['activePitches'] ?? -2);
        check('dashboard_summary không đếm sân [TEST] vào total_pitches và active_pitches',
            $beforeTotal > 0 && $afterTotal === $beforeTotal && $afterActive === $beforeActive,
            "before={$beforeTotal}/{$beforeActive}, after={$afterTotal}/{$afterActive}"
        );

        $afterSnap = pricing_fetch_current_snapshot($pdo);
        $afterP5Count = (int)($afterSnap['p5']['pitch_count'] ?? -2);
        check('pricing_fetch_current_snapshot không đếm sân [TEST] vào p5.pitch_count',
            $beforeP5Count > 0 && $afterP5Count === $beforeP5Count,
            "before={$beforeP5Count}, after={$afterP5Count}"
        );

        // Kiểm tra js/admin_pitches.js renderAdminPitches() hiển thị đúng 26 sân chuẩn
        $jsTest = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync('js/admin_pitches.js', 'utf8');
const helpers = fs.readFileSync('js/helpers.js', 'utf8');
const fakePitches = Array.from({ length: 26 }, (_, i) => ({ id: `P5-${i+1}`, name: `Sân 5 - ${i+1}`, type: 5, typeName: 'Sân 5 người', status: 'Hoạt động', basePrice: 350000 }));
fakePitches.push({ id: 'P5-QAT17', name: 'Sân 5 - [TEST] QA F17', type: 5, typeName: 'Sân 5 người', status: 'Hoạt động', basePrice: 350000 });
const headerEl = { textContent: '' };
const listEl = { innerHTML: '' };
const sandbox = {
  console, Number, String, Boolean, Array, Object, Math, JSON,
  currentPitchFilter: 'all',
  isManagerOrAdmin: () => true,
  escapeSearchHTML: s => String(s ?? ''),
  document: {
    getElementById: (id) => id === 'admin-pitches-header-title' ? headerEl : (id === 'admin-pitches-list' ? listEl : null),
    querySelector: () => null,
    readyState: 'loading',
    addEventListener: () => {}
  },
  window: { addEventListener: () => {} }
};
sandbox.window.window = sandbox.window;
sandbox.window.document = sandbox.document;
vm.createContext(sandbox);
vm.runInContext(helpers, sandbox);
sandbox.window.SanBongApp = {
  isTestPitch: sandbox.window.SanBongHelpers.isTestPitch,
  formatVND: n => n + 'đ',
  statusPill: s => s,
  renderPitchSVG: () => '<svg></svg>',
  SanBongDB: { getPitches: () => fakePitches }
};
vm.runInContext(code, sandbox);
sandbox.renderAdminPitches();
console.log(JSON.stringify({ header: headerEl.textContent, hasTestCard: listEl.innerHTML.includes('P5-QAT17') }));
JS;
        $tmpJs = tempnam(sys_get_temp_dir(), 'f17js_');
        file_put_contents($tmpJs, $jsTest);
        $jsOut = trim((string)shell_exec('node ' . escapeshellarg($tmpJs) . ' 2>&1'));
        @unlink($tmpJs);
        $jsJson = json_decode($jsOut, true);
        check('admin_pitches.js tiêu đề đếm 26 sân chuẩn nhưng vẫn liệt kê thẻ [TEST] để quản lý',
            is_array($jsJson) && strpos((string)($jsJson['header'] ?? ''), 'Danh sách 26 sân bóng') !== false && !empty($jsJson['hasTestCard']),
            $jsOut
        );
    } catch (\Throwable $e) {
        check('Không có exception trong F17 test', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    } finally {
        $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$opsBookingCode]);
        $pdo->prepare("DELETE FROM customer_crm WHERE phone = ?")->execute([$opsBookingPhone]);
        $pdo->prepare("DELETE FROM pitches WHERE id = ?")->execute([$testPitchId]);
    }
}

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
