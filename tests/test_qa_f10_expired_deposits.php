<?php
declare(strict_types=1);

require_once __DIR__ . '/p3_test_helpers.php';

$pdo = getDBConnection();
if (!$pdo) {
    echo "FAIL: DB connection failed\n";
    exit(1);
}

$prefix = '[TEST]QAF10_';

function f10_cleanup(PDO $pdo, string $prefix): void {
    $pdo->prepare("DELETE FROM bank_transactions WHERE transaction_content LIKE ? OR detected_booking_code LIKE ? OR matched_booking_code LIKE ?")
        ->execute([$prefix . '%', $prefix . '%', $prefix . '%']);
    $pdo->prepare("DELETE FROM audit_logs WHERE booking_id LIKE ? OR target_id LIKE ?")
        ->execute([$prefix . '%', $prefix . '%']);
    $pdo->prepare("DELETE FROM bookings WHERE code LIKE ?")->execute([$prefix . '%']);
}

function f10_call_admin(array $session, string $action, string $method = 'GET', array $payload = [], array $get = []): array {
    $runner = <<<'PHP'
$cfg = json_decode(base64_decode($argv[1]), true);
$_SERVER['REQUEST_METHOD'] = strtoupper($cfg['method'] ?? 'GET');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_GET = array_merge($cfg['get'] ?? [], ['action' => $cfg['action']]);
$_POST = $_SERVER['REQUEST_METHOD'] === 'POST' ? ($cfg['payload'] ?? []) : [];
require_once __DIR__ . '/api/security_helper.php';
secure_session_start();
$_SESSION['user_id'] = (int)$cfg['session']['user_id'];
$_SESSION['role'] = $cfg['session']['role'];
$_SESSION['username'] = $cfg['session']['username'];
$_SESSION['full_name'] = $cfg['session']['full_name'];
$_SESSION['user'] = [
    'id' => (int)$cfg['session']['user_id'],
    'role' => $cfg['session']['role'],
    'username' => $cfg['session']['username'],
    'full_name' => $cfg['session']['full_name'],
];
$csrf = generate_csrf_token();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;
    $_POST['csrf_token'] = $csrf;
}
register_shutdown_function(function () {
    echo "\n__HTTP_STATUS__=" . http_response_code() . "\n";
});
require __DIR__ . '/api/admin.php';
PHP;
    $tmp = tempnam(sys_get_temp_dir(), 'f10_');
    $code = str_replace("__DIR__", var_export(realpath(__DIR__ . '/..'), true), $runner);
    file_put_contents($tmp, "<?php\n" . $code);
    $cfg = base64_encode(json_encode([
        'session' => $session,
        'action'  => $action,
        'method'  => $method,
        'payload' => $payload,
        'get'     => $get,
    ], JSON_UNESCAPED_UNICODE));
    $cmd = escapeshellarg(PHP_BINARY ?: 'php') . ' -d display_errors=0 ' . escapeshellarg($tmp) . ' ' . escapeshellarg($cfg);
    $raw = (string)shell_exec($cmd);
    @unlink($tmp);

    $httpStatus = 200;
    if (preg_match('/__HTTP_STATUS__=(\d+)/', $raw, $m)) {
        $httpStatus = (int)$m[1];
    }
    $jsonPart = preg_replace('/__HTTP_STATUS__=\d+\s*$/', '', $raw);
    $start = strpos((string)$jsonPart, '{');
    $json = $start !== false ? json_decode(substr((string)$jsonPart, $start), true) : null;
    if (!is_array($json)) {
        return ['_httpStatus' => $httpStatus, 'success' => false, 'raw' => $raw];
    }
    $json['_httpStatus'] = $httpStatus;
    return $json;
}

echo "=== TEST F10: CHẶN DUYỆT ĐƠN HẾT HẠN / TRÙNG SLOT & CHUYỂN CHỜ HOÀN ===\n";
f10_cleanup($pdo, $prefix);

try {
    $manager = p3_session($pdo, 'manager');
    $pitchId = (string)($pdo->query("SELECT id FROM pitches WHERE status = 'Hoạt động' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 'P5-A');
    $slotRow = $pdo->query("SELECT id, slot_time FROM time_slots ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: ['id' => 'S01', 'slot_time' => '05:30 - 07:30'];
    $slotId = (string)$slotRow['id'];
    $slotTime = (string)$slotRow['slot_time'];
    $futureDate1 = date('Y-m-d', strtotime('+20 days'));
    $futureDate2 = date('Y-m-d', strtotime('+21 days'));
    $futureDate3 = date('Y-m-d', strtotime('+22 days'));

    $ts = time();
    $codeA = $prefix . 'EXPA_' . $ts;
    $codeB = $prefix . 'EXPB_' . $ts;
    $codeC = $prefix . 'CONFC_' . $ts;
    $codeD = $prefix . 'CONFD_' . $ts;

    // Đơn A: hết hạn giữ chỗ đúng giây, chưa có tiền
    $pdo->prepare("
        INSERT INTO bookings (code, customer_name, phone, pitch_id, booking_date, slot_id, slot_time, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, payment_method, expires_at, created_at)
        VALUES (?, 'Khách F10 A', '0900000111', ?, ?, ?, ?, 350000, 105000, 0, 350000, 'Giữ chỗ', 'Chờ duyệt cọc', 'VietQR SePay', NOW(), DATE_SUB(NOW(), INTERVAL 20 MINUTE))
    ")->execute([$codeA, $pitchId, $futureDate1, $slotId, $slotTime]);

    // Đơn B: hết hạn giữ chỗ, đã nhận tiền qua bank_transactions (match_status = unmatched)
    $pdo->prepare("
        INSERT INTO bookings (code, customer_name, phone, pitch_id, booking_date, slot_id, slot_time, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, payment_method, expires_at, created_at)
        VALUES (?, 'Khách F10 B', '0900000112', ?, ?, ?, ?, 350000, 105000, 0, 350000, 'Giữ chỗ', 'Chờ duyệt cọc', 'VietQR SePay', DATE_SUB(NOW(), INTERVAL 5 MINUTE), DATE_SUB(NOW(), INTERVAL 25 MINUTE))
    ")->execute([$codeB, $pitchId, $futureDate2, $slotId, $slotTime]);
    $pdo->prepare("
        INSERT INTO bank_transactions (tx_fingerprint, gateway, transaction_content, detected_booking_code, transfer_amount, expected_amount, discrepancy_amount, match_status, transaction_date)
        VALUES (?, 'MBBank', ?, ?, 105000, 105000, 0, 'unmatched', NOW())
    ")->execute([md5($codeB . microtime()), $prefix . 'CK ' . $codeB, $codeB]);

    // Đơn D (đã xác nhận cọc chiếm P7-A) và Đơn C (chờ duyệt cọc trên sân ghép P11-GH xung đột chéo)
    $pdo->prepare("
        INSERT INTO bookings (code, customer_name, phone, pitch_id, booking_date, slot_id, slot_time, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, payment_method, expires_at, created_at)
        VALUES (?, 'Khách F10 D', '0900000113', 'P7-A', ?, ?, ?, 350000, 105000, 105000, 245000, 'Đã xác nhận', 'Đã cọc 30%', 'VietQR SePay', DATE_ADD(NOW(), INTERVAL 15 MINUTE), NOW())
    ")->execute([$codeD, $futureDate3, $slotId, $slotTime]);
    $pdo->prepare("
        INSERT INTO bookings (code, customer_name, phone, pitch_id, booking_date, slot_id, slot_time, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, payment_method, expires_at, created_at)
        VALUES (?, 'Khách F10 C', '0900000114', 'P11-GH', ?, ?, ?, 350000, 105000, 0, 350000, 'Giữ chỗ', 'Chờ duyệt cọc', 'VietQR SePay', DATE_ADD(NOW(), INTERVAL 15 MINUTE), NOW())
    ")->execute([$codeC, $futureDate3, $slotId, $slotTime]);

    // 1. pending_deposits không được trả về đơn A (hết hạn) hoặc đơn B (hết hạn có tiền -> chuyển chờ hoàn)
    $pendRes = f10_call_admin($manager, 'pending_deposits', 'GET');
    $pendCodes = array_map(fn($r) => (string)($r['code'] ?? ''), $pendRes['data'] ?? []);
    p3_assert(!in_array($codeA, $pendCodes, true), '1a. pending_deposits loại đơn hết hạn chưa cọc (' . $codeA . ')', implode(',', $pendCodes));
    p3_assert(!in_array($codeB, $pendCodes, true), '1b. pending_deposits loại đơn hết hạn đã nhận tiền (' . $codeB . ')', implode(',', $pendCodes));

    // 2. Đơn B phải chuyển sang hàng xử lý hoàn tiền
    $bRow = $pdo->query("SELECT status, payment_status, refund_status, refund_amount FROM bookings WHERE code = '{$codeB}'")->fetch(PDO::FETCH_ASSOC);
    p3_assert(
        $bRow && $bRow['status'] === 'Đã hủy' && $bRow['payment_status'] === 'Chờ hoàn cọc 100%' && $bRow['refund_status'] === 'pending' && (int)$bRow['refund_amount'] === 105000,
        '2. Đơn hết hạn đã nhận tiền tự chuyển sang Chờ hoàn cọc 100% (105000đ)',
        json_encode($bRow, JSON_UNESCAPED_UNICODE)
    );

    // 3. API duyệt cọc phải chặn 409 khi đơn A đã hết hạn
    $approveA = f10_call_admin($manager, 'update_payment', 'POST', [
        'code' => $codeA,
        'status' => 'Đã cọc 30%',
        'reference_code' => 'QA_REF_A'
    ]);
    p3_assert(
        empty($approveA['success']) && (int)($approveA['_httpStatus'] ?? 0) === 409,
        '3. API duyệt cọc chặn HTTP 409 khi đơn đã hết hạn giữ chỗ',
        'status=' . ($approveA['_httpStatus'] ?? 'none') . ' ref=' . ($approveA['ref_code'] ?? '')
    );

    // 4. API duyệt cọc phải chặn 409 khi slot đã có đơn khác (Đơn D chiếm slot của Đơn C)
    $approveC = f10_call_admin($manager, 'update_payment', 'POST', [
        'code' => $codeC,
        'status' => 'Đã cọc 30%',
        'reference_code' => 'QA_REF_C'
    ]);
    p3_assert(
        empty($approveC['success']) && (int)($approveC['_httpStatus'] ?? 0) === 409,
        '4. API duyệt cọc chặn HTTP 409 khi slot đã có đơn khác',
        'status=' . ($approveC['_httpStatus'] ?? 'none') . ' ref=' . ($approveC['ref_code'] ?? '')
    );
} catch (Throwable $e) {
    echo "FAIL: Exception " . $e->getMessage() . "\n";
    $GLOBALS['p3_total']++;
} finally {
    f10_cleanup($pdo, $prefix);
}

p3_summary_and_exit();
