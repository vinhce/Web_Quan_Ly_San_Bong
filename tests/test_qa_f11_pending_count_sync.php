<?php
declare(strict_types=1);

require_once __DIR__ . '/p3_test_helpers.php';

$pdo = getDBConnection();
if (!$pdo) {
    echo "FAIL: DB connection failed\n";
    exit(1);
}

$prefix = '[TEST]QAF11_';

function f11_cleanup(PDO $pdo, string $prefix): void {
    $pdo->prepare("DELETE FROM bookings WHERE code LIKE ?")->execute([$prefix . '%']);
}

function f11_call_endpoint(array $session, string $relScript, array $get = []): array {
    $runner = <<<'PHP'
$cfg = json_decode(base64_decode($argv[1]), true);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_GET = $cfg['get'] ?? [];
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
require __DIR__ . '/' . ltrim($cfg['script'], '/');
PHP;
    $tmp = tempnam(sys_get_temp_dir(), 'f11_');
    file_put_contents($tmp, "<?php\n" . str_replace('__DIR__', var_export(realpath(__DIR__ . '/..'), true), $runner));
    $cfg = base64_encode(json_encode(['session' => $session, 'script' => $relScript, 'get' => $get], JSON_UNESCAPED_UNICODE));
    $raw = (string)shell_exec(escapeshellarg(PHP_BINARY ?: 'php') . ' -d display_errors=0 ' . escapeshellarg($tmp) . ' ' . escapeshellarg($cfg));
    @unlink($tmp);
    $start = strpos($raw, '{');
    $json = $start !== false ? json_decode(substr($raw, $start), true) : null;
    return is_array($json) ? $json : ['success' => false, 'raw' => $raw];
}

echo "=== TEST F11: ĐỒNG BỘ SỐ ĐƠN CHỜ DUYỆT CỌC GIỮA TAB 1 VÀ TAB 7 ===\n";
f11_cleanup($pdo, $prefix);

try {
    $manager = p3_session($pdo, 'manager');
    $pitchId = (string)($pdo->query("SELECT id FROM pitches WHERE status = 'Hoạt động' ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 'P5-A');
    $slotId = 'S01';
    $slotTime = '05:30 - 07:30';
    $d1 = date('Y-m-d', strtotime('+25 days'));

    $ts = time();
    $ins = $pdo->prepare("
        INSERT INTO bookings (code, customer_name, phone, pitch_id, booking_date, slot_id, slot_time, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, payment_method, weeks_count, booking_mode, expires_at, created_at)
        VALUES (?, ?, '0900000222', ?, ?, ?, ?, 350000, 105000, 0, 350000, ?, ?, ?, ?, ?, ?, ?)
    ");
    $now = date('Y-m-d H:i:s');
    $plus15 = date('Y-m-d H:i:s', time() + 900);
    $minus10 = date('Y-m-d H:i:s', time() - 600);

    // 1. Hợp lệ chờ duyệt cọc 30% (dùng các slot khác nhau để tuân thủ UNIQUE active_slot_key)
    $ins->execute([$prefix . 'OK30_' . $ts, 'Khách 1', $pitchId, $d1, 'S01', '05:30 - 07:30', 'Giữ chỗ', 'Chờ duyệt cọc', 'VietQR SePay', 1, 'single', $plus15, $now]);
    // 2. Hợp lệ chờ cọc 60% (gói tuần)
    $ins->execute([$prefix . 'OK60_' . $ts, 'Khách 2', $pitchId, $d1, 'S02', '07:30 - 09:30', 'Giữ chỗ', 'Chờ cọc 60%', 'VietQR SePay', 4, 'monthly', $plus15, $now]);
    // 3. Hết hạn giữ chỗ chưa cọc -> KHÔNG được đếm
    $ins->execute([$prefix . 'EXP_' . $ts, 'Khách 3', $pitchId, $d1, 'S03', '09:30 - 11:30', 'Giữ chỗ', 'Chờ duyệt cọc', 'VietQR SePay', 1, 'single', $minus10, $minus10]);
    // 4. Hoàn thành nhưng payment_status còn Chờ duyệt cọc -> KHÔNG được đếm
    $ins->execute([$prefix . 'DONE_' . $ts, 'Khách 4', $pitchId, $d1, 'S04', '14:30 - 16:30', 'Hoàn thành', 'Chờ duyệt cọc', 'VietQR SePay', 1, 'single', $plus15, $now]);
    // 5. Khách quen (Chưa cọc) -> KHÔNG được đếm vào hàng duyệt VietQR
    $ins->execute([$prefix . 'REG_' . $ts, 'Khách 5', $pitchId, $d1, 'S05', '16:30 - 18:30', 'Đã xác nhận', 'Chờ duyệt cọc', 'Khách quen (Chưa cọc)', 1, 'walkin', null, $now]);

    $dashRes = f11_call_endpoint($manager, 'api/dashboard_summary.php');
    $ovRes   = f11_call_endpoint($manager, 'api/admin.php', ['action' => 'overview']);
    $pendRes = f11_call_endpoint($manager, 'api/admin.php', ['action' => 'pending_deposits']);
    $txRes   = f11_call_endpoint($manager, 'api/admin.php', ['action' => 'bank_transactions', 'filter' => 'pending']);

    $cDash = (int)($dashRes['data']['kpi']['pendingVietqrCount'] ?? -1);
    $cOv   = (int)($ovRes['data']['pendingVietqrCount'] ?? -2);
    $cPend = count($pendRes['data'] ?? []);
    $cTx   = (int)($txRes['data']['summary']['pendingBookingCount'] ?? -3);

    p3_assert(
        $cDash >= 2 && $cDash === $cOv && $cDash === $cPend && $cDash === $cTx,
        "4 nguồn đếm đơn chờ duyệt cọc khớp nhau hoàn toàn (dash={$cDash}, ov={$cOv}, pend={$cPend}, txSummary={$cTx})"
    );
} catch (Throwable $e) {
    echo "FAIL: Exception " . $e->getMessage() . "\n";
    $GLOBALS['p3_total']++;
} finally {
    f11_cleanup($pdo, $prefix);
}

p3_summary_and_exit();
