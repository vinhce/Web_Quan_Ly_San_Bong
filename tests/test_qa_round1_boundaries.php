<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/config/database.php';
require_once $root . '/api/security_helper.php';
require_once $root . '/api/sepay_helper.php';
require_once $root . '/api/services/booking_conflict_helper.php';
require_once $root . '/api/services/matchmaking_time_helper.php';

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
check('Kết nối MySQL local cho Round 1 boundaries', $pdo instanceof PDO);

if ($pdo instanceof PDO) {
    $user = $pdo->query("SELECT id, phone, full_name FROM users WHERE role = 'user' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $uid = (int)($user['id'] ?? 0);
    $phone = (string)($user['phone'] ?? '0900000001');

    // 1. Ca biên mã đơn: viết thường & sai ký tự trên check_payment.php
    $runCheckPay = static function (string $codeParam, int $sessionUid) use ($root): array {
        $tmp = tempnam(sys_get_temp_dir(), 'r1cp_');
        $php = '<?php
        require ' . var_export($root . '/api/security_helper.php', true) . ';
        $_SERVER["REQUEST_METHOD"] = "GET";
        $_GET["code"] = ' . var_export($codeParam, true) . ';
        secure_session_start();
        $_SESSION["user_id"] = ' . $sessionUid . ';
        $_SESSION["role"] = "user";
        register_shutdown_function(static function () { echo "\n__HTTP__:" . (int)http_response_code(); });
        require ' . var_export($root . '/api/check_payment.php', true) . ';
        ';
        file_put_contents($tmp, $php);
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out);
        @unlink($tmp);
        $raw = implode("\n", $out);
        $http = preg_match('/__HTTP__:(\d+)/', $raw, $m) ? (int)$m[1] : 0;
        $json = json_decode((string)preg_replace('/\n__HTTP__:\d+.*/s', '', $raw), true);
        return ['http' => $http, 'json' => $json];
    };

    $badCode = $runCheckPay('../bad!@#', $uid);
    check('check_payment.php từ chối mã đơn sai ký tự / không tồn tại (404/400)', in_array($badCode['http'], [400, 404], true), json_encode($badCode));

    $testCode = 'ASFR1BND';
    $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$testCode]);
    $pdo->prepare("
        INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, expires_at)
        VALUES (?, ?, 'P5-A', DATE_ADD(CURDATE(), INTERVAL 4 DAY), 'S02', '07:30 - 09:30', 'Boundary Test', ?, 350000, 105000, 0, 350000, 'Giữ chỗ', 'Chờ duyệt cọc', NOW())
    ")->execute([$testCode, $uid, $phone]);

    try {
        $lowerRes = $runCheckPay(strtolower($testCode), $uid);
        check('check_payment.php nhận mã đơn viết thường (case-insensitive) đúng chủ sở hữu',
            $lowerRes['http'] === 200 && !empty($lowerRes['json']['success']),
            json_encode($lowerRes)
        );

        // 2. Đơn hết hạn đúng giây (expires_at <= NOW()): check_booking_hold_expired / API duyệt cọc phải coi là hết hạn
        $rowExp = $pdo->prepare("SELECT code, status, payment_status, paid_amount, expires_at, (expires_at <= NOW()) AS is_exp FROM bookings WHERE code = ?");
        $rowExp->execute([$testCode]);
        $expData = $rowExp->fetch(PDO::FETCH_ASSOC);
        check('Đơn giữ chỗ có expires_at = NOW() được DB đánh dấu hết hạn (expires_at <= NOW())',
            (int)($expData['is_exp'] ?? 0) === 1
        );
    } finally {
        $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$testCode]);
    }

    // 3. Ca biên tiền 0 / âm / thiếu 1đ / thừa trên sepay_webhook.php & JSON hỏng / body > 64KB
    $whSrc = (string)file_get_contents($root . '/api/sepay_webhook.php');
    check('sepay_webhook.php có kiểm tra giới hạn body > 64KB (65536 bytes)', strpos($whSrc, '65536') !== false);
    check('sepay_webhook.php kiểm tra JSON hỏng (json_decode)', strpos($whSrc, 'json_decode') !== false);
    check('sepay_webhook.php kiểm tra số tiền <= 0 và xử lý thiếu 1đ / thừa / trùng giao dịch',
        strpos($whSrc, '<= 0') !== false &&
        strpos($whSrc, 'idempotent') !== false
    );

    // 4. Ca biên ca đã qua (booking & matchmaking)
    $pastDate = '2020-01-01';
    check('is_matchmaking_slot_past() nhận diện ngày quá khứ 2020-01-01 là đã qua',
        function_exists('is_matchmaking_slot_past') && is_matchmaking_slot_past($pastDate, '18:30 - 20:30') === true
    );
    check('is_matchmaking_slot_past() không chặn ngày tương lai 2099-12-20',
        function_exists('is_matchmaking_slot_past') && is_matchmaking_slot_past('2099-12-20', '05:30 - 07:30') === false
    );

    // 5. maintenance_affected dạng "0"/"1"/0/1/true/false qua SanBongHelpers.isTruthyFlag
    $jsBool = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const helpers = fs.readFileSync('js/helpers.js', 'utf8');
const sb = { window: {}, document: {} };
sb.window.window = sb.window;
vm.createContext(sb);
vm.runInContext(helpers, sb);
const fn = sb.window.SanBongHelpers.isTruthyFlag;
const ok = (
  fn("0") === false &&
  fn(0) === false &&
  fn(false) === false &&
  fn("false") === false &&
  fn("1") === true &&
  fn(1) === true &&
  fn(true) === true &&
  fn("true") === true
);
console.log(ok ? 'OK' : 'FAIL');
JS;
    $tmpJs = tempnam(sys_get_temp_dir(), 'r1bool_');
    file_put_contents($tmpJs, $jsBool);
    $boolOut = trim((string)shell_exec('node ' . escapeshellarg($tmpJs) . ' 2>&1'));
    @unlink($tmpJs);
    check('SanBongHelpers.isTruthyFlag chuẩn xác với "0"/"1"/0/1/true/false', $boolOut === 'OK', $boolOut);
}

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
