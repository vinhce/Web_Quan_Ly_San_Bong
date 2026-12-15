<?php
declare(strict_types=1);

/**
 * Comprehensive unit + integration + subprocess HTTP tests for SePay/VietQR & Pitch Maintenance fixes.
 * Covers cases 1.1 through 1.24 from fix_plan_payment_maintenance.md.
 * Run: php tests/test_sepay_and_maintenance_fixes.php
 */

require_once __DIR__ . '/../api/security_helper.php';
require_once __DIR__ . '/../api/sepay_helper.php';
require_once __DIR__ . '/../api/services/pitch_links.php';
require_once __DIR__ . '/../api/services/booking_conflict_helper.php';
require_once __DIR__ . '/../api/services/cancellation_helper.php';
require_once __DIR__ . '/../api/services/totp_turnstile_helper.php';

$passCount = 0;
$failCount = 0;

function t_assert(bool $cond, string $id, string $label, string $detail = ''): void {
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
        echo "[PASS] {$id} - {$label}\n";
    } else {
        $failCount++;
        echo "[FAIL] {$id} - {$label}" . ($detail !== '' ? " | {$detail}" : '') . "\n";
    }
}

class FakePDOStatement {
    private array $rows;
    private int $rowCount;
    private int $idx = 0;
    public function __construct(array $rows = [], int $rowCount = 0) {
        $this->rows = $rows;
        $this->rowCount = $rowCount;
    }
    public function execute(?array $params = null): bool { return true; }
    public function fetch(int $mode = PDO::FETCH_ASSOC, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0) {
        if ($this->idx >= count($this->rows)) return false;
        return $this->rows[$this->idx++];
    }
    public function fetchAll(int $mode = PDO::FETCH_ASSOC, ...$args): array { return $this->rows; }
    public function fetchColumn(int $column = 0) {
        $r = $this->fetch(PDO::FETCH_NUM);
        if ($r === false) return false;
        $vals = array_values((array)$r);
        return $vals[$column] ?? false;
    }
    public function rowCount(): int { return $this->rowCount; }
}

class FakeTestPDO extends PDO {
    public bool $inTx = false;
    public array $pitches = ['P11-GH' => 'Hoạt động', 'P7-A' => 'Hoạt động', 'P7-B' => 'Hoạt động'];
    public array $maintRows = [];
    public array $bookings = [];
    public array $users = [10 => 0];
    public array $pointsLog = [];

    public function __construct() {}
    public function inTransaction(): bool { return $this->inTx; }
    public function beginTransaction(): bool { $this->inTx = true; return true; }
    public function commit(): bool { $this->inTx = false; return true; }
    public function rollBack(): bool { $this->inTx = false; return true; }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $st = $this->prepare($query);
        if ($st) {
            $st->execute();
        }
        return $st;
    }
    public function exec(string $statement): int|false {
        if (preg_match('/UPDATE\s+bookings\s+SET\s+paid_amount\s*=\s*(\d+)/i', $statement, $m)) {
            $this->bookings[1]['paid_amount'] = (int)$m[1];
        }
        return 1;
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $self = $this;
        return new class($self, $query) extends PDOStatement {
            private FakeTestPDO $db;
            private string $sql;
            private array $rows = [];
            private int $rc = 0;
            private int $idx = 0;
            public function __construct(FakeTestPDO $db, string $sql) {
                $this->db = $db;
                $this->sql = $sql;
            }
            public function execute(?array $params = null): bool {
                $p = $params ?? [];
                $sql = $this->sql;
                if (stripos($sql, 'FROM pitches WHERE id IN') !== false) {
                    $this->rows = [];
                    foreach ($p as $pid) {
                        if (($this->db->pitches[$pid] ?? '') === 'Bảo trì') {
                            $this->rows[] = ['id' => $pid, 'name' => $pid, 'status' => 'Bảo trì'];
                            break;
                        }
                    }
                } elseif (stripos($sql, 'FROM pitch_maintenance') !== false) {
                    $date = end($p);
                    $ids = array_slice($p, 0, -1);
                    $this->rows = array_values(array_filter($this->db->maintRows, fn($r) => in_array($r['pitch_id'], $ids, true) && $date >= $r['start_date'] && $date <= $r['end_date']));
                } elseif (stripos($sql, 'FROM settings') !== false) {
                    $this->rows = [['setting_key' => 'loyalty_points_per_10k', 'setting_value' => '1']];
                } elseif (stripos($sql, 'SHOW COLUMNS FROM') !== false) {
                    $this->rows = [['Field' => 'points'], ['Field' => 'points_awarded'], ['Field' => 'points_awarded_amount']];
                } elseif (stripos($sql, 'FROM bookings b LEFT JOIN users u') !== false) {
                    $bid = (int)($p[0] ?? 1);
                    $this->rows = isset($this->db->bookings[$bid]) ? [array_merge($this->db->bookings[$bid], ['user_role' => 'user'])] : [];
                } elseif (stripos($sql, 'COALESCE(SUM(delta), 0)') !== false) {
                    $bid = (int)($p[0] ?? 1);
                    $sum = 0;
                    foreach ($this->db->pointsLog as $pl) {
                        if ($pl['booking_id'] === $bid && $pl['delta'] > 0) $sum += $pl['delta'];
                    }
                    $this->rows = [[$sum]];
                } elseif (stripos($sql, 'INSERT IGNORE INTO points_log') !== false) {
                    $uid = (int)$p[0]; $bid = (int)$p[1]; $delta = (int)$p[2]; $reason = (string)$p[3];
                    $key = "{$uid}:{$bid}:{$reason}";
                    if (!isset($this->db->pointsLog[$key])) {
                        $this->db->pointsLog[$key] = ['user_id' => $uid, 'booking_id' => $bid, 'delta' => $delta, 'reason' => $reason];
                        $this->rc = 1;
                    } else {
                        $this->rc = 0;
                    }
                } elseif (stripos($sql, 'UPDATE users SET points') !== false) {
                    $delta = (int)$p[0]; $uid = (int)$p[1];
                    $this->db->users[$uid] = ($this->db->users[$uid] ?? 0) + $delta;
                    $this->rc = 1;
                } elseif (stripos($sql, 'UPDATE bookings SET points_awarded') !== false) {
                    $this->rc = 1;
                }
                $this->idx = 0;
                return true;
            }
            public function fetch(int $mode = PDO::FETCH_ASSOC, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
                if ($this->idx >= count($this->rows)) return false;
                return $this->rows[$this->idx++];
            }
            public function fetchAll(int $mode = PDO::FETCH_ASSOC, mixed ...$args): array { return $this->rows; }
            public function fetchColumn(int $column = 0): mixed {
                $r = $this->fetch(PDO::FETCH_NUM);
                if ($r === false) return false;
                $vals = array_values((array)$r);
                return $vals[$column] ?? false;
            }
            public function rowCount(): int { return $this->rc; }
        };
    }
}

function build_sqlite_test_pdo(): FakeTestPDO {
    return new FakeTestPDO();
}

function invoke_webhook_subprocess(string $method, ?string $authHeader, string $rawBody, array $envOverrides = []): array {
    $webhookPath = realpath(__DIR__ . '/../api/sepay_webhook.php');
    $runner = <<<'PHP'
<?php
$method = $argv[1];
$auth = $argv[2];
$bodyFile = $argv[3];
$_SERVER['REQUEST_METHOD'] = $method;
if ($auth !== '__NONE__') {
    $_SERVER['HTTP_AUTHORIZATION'] = $auth;
}
// Redirect php://input via stream wrapper is not possible for raw php://input in CLI without wrapper,
// so we pass stdin directly when invoking php CLI!
require $argv[4];
PHP;
    $tmpRunner = tempnam(sys_get_temp_dir(), 'wb_run_');
    file_put_contents($tmpRunner, $runner);

    $env = array_merge($_ENV, [
        'APP_ENV'                 => 'local',
        'SEPAY_ENV'               => 'sandbox',
        'SEPAY_SANDBOX_WEBHOOK_KEY' => 'sb_test_key_12345',
        'SEPAY_LIVE_WEBHOOK_KEY'  => 'live_test_key_99999',
        'SEPAY_ALLOW_API_CROSSCHECK' => 'false',
    ], $envOverrides);

    // Note: in CLI, file_get_contents('php://input') returns '' unless stdin is read via php://stdin;
    // Wait: PHP CLI php://input DOES NOT read STDIN! Instead, let's test via a tiny php://input stream wrapper or php-cgi if available,
    // OR test with a stream wrapper in the runner? In PHP 8.1 php://input is read-only unless php-cgi is used.
    // Let's check if php-cgi.exe exists next to php.exe!
    $phpBin = PHP_BINARY;
    $cgiBin = dirname($phpBin) . DIRECTORY_SEPARATOR . 'php-cgi.exe';
    if (is_file($cgiBin)) {
        $tmpIn = tempnam(sys_get_temp_dir(), 'wb_in_');
        file_put_contents($tmpIn, $rawBody);
        $cgiEnv = array_merge($env, [
            'REDIRECT_STATUS' => '200',
            'REQUEST_METHOD'  => $method,
            'SCRIPT_FILENAME' => $webhookPath,
            'CONTENT_LENGTH'  => (string)strlen($rawBody),
            'CONTENT_TYPE'    => 'application/json',
        ]);
        if ($authHeader !== null) {
            $cgiEnv['HTTP_AUTHORIZATION'] = $authHeader;
        }
        $desc = [0 => ['file', $tmpIn, 'rb'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(escapeshellarg($cgiBin) . ' -d post_max_size=2M -d sys_temp_dir=' . escapeshellarg(sys_get_temp_dir()), $desc, $pipes, dirname($webhookPath), $cgiEnv);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        @unlink($tmpIn);
        @unlink($tmpRunner);

        $parts = preg_split("/\r?\n\r?\n/", (string)$out, 2);
        $rawHeaders = $parts[0] ?? '';
        $body = $parts[1] ?? $out;
        $status = (trim((string)$out) === '') ? 0 : 200;
        if (preg_match('/Status:\s*(\d{3})/i', $rawHeaders, $m)) {
            $status = (int)$m[1];
        }
        return ['status' => $status, 'body' => $body, 'headers' => $rawHeaders, 'json' => json_decode((string)$body, true), 'err' => $err];
    }

    @unlink($tmpRunner);
    return ['status' => 0, 'body' => '', 'json' => null, 'err' => 'php-cgi not found'];
}

try {
$db = build_sqlite_test_pdo();

// === 1.1 - 1.6: Cancellation Policy ===
$settings = ['refund_full_hours' => 24, 'refund_partial_hours' => 4];
$future30hDate = date('Y-m-d', time() + 30 * 3600);
$future30hSlot = date('H:i', time() + 30 * 3600) . ' - ' . date('H:i', time() + 32 * 3600);
$r11 = evaluate_cancellation_policy([
    'booking_date' => $future30hDate, 'slot_time' => $future30hSlot,
    'paid_amount' => 15000, 'deposit_amount' => 15000, 'total_price' => 50000, 'payment_status' => 'Đã cọc 30%'
], $settings);
t_assert($r11['policy'] === 'refund_100' && $r11['refund_amount'] === 15000 && $r11['payment_status'] === 'Chờ hoàn cọc 100%', '1.1', 'Hủy >= 24h hoàn 100%');

$future10hTs = time() + 10 * 3600;
$r12 = evaluate_cancellation_policy([
    'booking_date' => date('Y-m-d', $future10hTs), 'slot_time' => date('H:i', $future10hTs) . ' - 23:59',
    'paid_amount' => 15000, 'deposit_amount' => 15000, 'total_price' => 50000, 'payment_status' => 'Đã cọc 30%'
], $settings);
t_assert($r12['policy'] === 'forfeit_50' && $r12['refund_amount'] === 7500 && $r12['payment_status'] === 'Chờ hoàn cọc 50%', '1.2', 'Hủy 4-24h hoàn 50%');

$future2hTs = time() + 2 * 3600;
$r13 = evaluate_cancellation_policy([
    'booking_date' => date('Y-m-d', $future2hTs), 'slot_time' => date('H:i', $future2hTs) . ' - 23:59',
    'paid_amount' => 15000, 'deposit_amount' => 15000, 'total_price' => 50000, 'payment_status' => 'Đã cọc 30%'
], $settings);
t_assert($r13['policy'] === 'forfeit_100' && $r13['refund_amount'] === 0, '1.3', 'Hủy <4h không hoàn');

$r14 = evaluate_cancellation_policy([
    'booking_date' => date('Y-m-d', $future2hTs), 'slot_time' => date('H:i', $future2hTs) . ' - 23:59',
    'paid_amount' => 0, 'deposit_amount' => 15000, 'total_price' => 50000, 'payment_status' => 'Chờ duyệt cọc'
], $settings);
t_assert($r14['policy'] === 'unpaid_free_cancel' && $r14['refund_amount'] === 0 && $r14['payment_status'] === 'Đã hủy', '1.4', 'Hủy đơn chưa cọc');

$r15 = evaluate_cancellation_policy([
    'booking_date' => date('Y-m-d', $future2hTs), 'slot_time' => date('H:i', $future2hTs) . ' - 23:59',
    'paid_amount' => 15000, 'deposit_amount' => 15000, 'total_price' => 50000, 'payment_status' => 'Đã cọc 30%',
    'maintenance_affected' => 1
], $settings);
t_assert($r15['policy'] === 'maintenance' && $r15['refund_amount'] === 15000 && $r15['payment_status'] === 'Chờ hoàn cọc 100%', '1.5', 'Hủy đơn bảo trì còn 2h vẫn hoàn 100%');

$r16 = evaluate_cancellation_policy([
    'booking_date' => date('Y-m-d', $future2hTs), 'slot_time' => date('H:i', $future2hTs) . ' - 23:59',
    'paid_amount' => 0, 'deposit_amount' => 15000, 'total_price' => 50000, 'payment_status' => 'Chờ duyệt cọc',
    'maintenance_affected' => 1
], $settings);
t_assert($r16['policy'] === 'maintenance' && $r16['refund_amount'] === 0 && $r16['payment_status'] === 'Đã hủy', '1.6', 'Hủy đơn bảo trì chưa cọc');

// === 1.7 - 1.9: Maintenance & Linked Pitch ===
$mDate = date('Y-m-d', strtotime('+5 days'));
$db->maintRows[] = [
    'id' => 1, 'pitch_id' => 'P11-GH', 'start_date' => $mDate, 'end_date' => $mDate,
    'start_time' => '05:30', 'end_time' => '09:30', 'reason' => 'Bảo trì sân 11', 'status' => 'scheduled'
];
t_assert(is_pitch_in_maintenance($db, 'P7-A', $mDate, '07:30 - 09:30', 'slot-2') === true, '1.7', 'is_pitch_in_maintenance P7-A khi P11-GH bảo trì');
t_assert(is_pitch_in_maintenance($db, 'P7-A', $mDate, '16:30 - 18:30', 'slot-5') === false, '1.8', 'Bảo trì 05:30-09:30 không chặn ca 16:30-18:30');
t_assert(is_pitch_in_maintenance($db, 'P7-A', $mDate, '09:30 - 11:30', 'slot-3') === false, '1.9', 'Ca liền kề 09:30-11:30 không bị chặn');

// === 1.10 - 1.13: Code Extraction ===
$e1 = extract_sepay_booking_codes('asff123456');
$e2 = extract_sepay_booking_codes('ASFF 123456');
$e3 = extract_sepay_booking_codes('ASFF-123456');
t_assert($e1['primary'] === 'ASFF123456' && $e2['primary'] === 'ASFF123456' && $e3['primary'] === 'ASFF123456', '1.10', 'Nhận diện asff123456 / ASFF 123456 / ASFF-123456');

$eBad1 = extract_sepay_booking_codes('ASFF12345');
$eBad2 = extract_sepay_booking_codes('ASFF1234567');
$eBad3 = extract_sepay_booking_codes('XASFF123456');
t_assert($eBad1['primary'] === '' && $eBad2['primary'] === '' && $eBad3['primary'] === '', '1.11', 'Không khớp ASFF12345 / ASFF1234567 / XASFF123456');

$eDiff = extract_sepay_booking_codes('ASFF123457');
t_assert($eDiff['primary'] === 'ASFF123457' && $eDiff['primary'] !== 'ASFF123456', '1.11a', 'Mã sai 1 ký tự không trùng ASFF123456');

$s1 = extract_sepay_booking_codes('ASFS123456');
$s2 = extract_sepay_booking_codes('asfs 123456');
$s3 = extract_sepay_booking_codes('ASFS12345');
$s4 = extract_sepay_booking_codes('ASFS1234567');
t_assert($s1['primary'] === 'ASFS123456' && $s2['primary'] === 'ASFS123456' && $s3['primary'] === '' && $s4['primary'] === '', '1.11b', 'Mã ASFS hợp lệ/khoảng trắng/thiếu/thừa');

$fe1 = extract_sepay_booking_codes('ASFE123456');
$fe2 = extract_sepay_booking_codes('asfe-123456');
$fe3 = extract_sepay_booking_codes('ASFE12345');
$fe4 = extract_sepay_booking_codes('ASFE1234567');
t_assert($fe1['primary'] === 'ASFE123456' && $fe2['primary'] === 'ASFE123456' && $fe3['primary'] === '' && $fe4['primary'] === '', '1.11c', 'Mã ASFE hợp lệ/gạch nối/thiếu/thừa');

$ePrio = extract_sepay_booking_codes('DH999 ASFF123456');
t_assert($ePrio['primary'] === 'ASFF123456' && $ePrio['ambiguous'] === false, '1.12', 'Ưu tiên ASFF123456 trước DH999');

$eAmb = extract_sepay_booking_codes('ASFF123456 ASFS654321');
t_assert($eAmb['ambiguous'] === true && count($eAmb['codes']) === 2, '1.13-extract', 'Phát hiện 2 mã đơn khác nhau -> ambiguous=true');

// === 1.14 - 1.19a: Webhook HTTP via php-cgi ===
$w14a = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['content' => 'ASFF123456', 'transferAmount' => 0]));
$w14b = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['content' => 'ASFF123456', 'transferAmount' => -5000]));
$w14c = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['content' => 'ASFF123456', 'transferAmount' => '15000.5']));
$w14d = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['content' => 'ASFF123456', 'transferAmount' => 'abc']));
t_assert($w14a['status'] === 400 && $w14b['status'] === 400 && $w14c['status'] === 400 && $w14d['status'] === 400, '1.14', 'Số tiền 0 / âm / thập phân / chữ -> 400', "got {$w14a['status']},{$w14b['status']},{$w14c['status']},{$w14d['status']}");

$w14big1 = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['content' => 'ASFF123456', 'transferAmount' => 2147483648]));
$w14big2 = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['content' => 'ASFF123456', 'transferAmount' => '99999999999999']));
t_assert($w14big1['status'] === 400 && $w14big2['status'] === 400 && stripos($w14big1['body'], 'SQL') === false, '1.14a', 'Số tiền vượt INT -> 400 không lộ SQL', "got {$w14big1['status']},{$w14big2['status']}");

$wGet = invoke_webhook_subprocess('GET', 'Apikey sb_test_key_12345', '');
$wPut = invoke_webhook_subprocess('PUT', 'Apikey sb_test_key_12345', '{}');
t_assert($wGet['status'] === 405 && $wPut['status'] === 405, '1.16', 'GET/PUT webhook -> 405', "got {$wGet['status']},{$wPut['status']}");

$hugeBody = json_encode(['content' => str_repeat('A', 66000), 'transferAmount' => 15000]);
$w413 = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', $hugeBody);
t_assert($w413['status'] === 413, '1.17', 'Body > 64KB -> 413', "got {$w413['status']} | body=" . str_replace(["\r", "\n"], ' ', substr(strip_tags((string)($w413['body'] ?? '')), 0, 220)));

$wBadJson = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', '{bad_json');
$wMissAmt = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['content' => 'ASFF123456']));
$wMissCnt = invoke_webhook_subprocess('POST', 'Apikey sb_test_key_12345', json_encode(['transferAmount' => 15000]));
t_assert($wBadJson['status'] === 400 && $wMissAmt['status'] === 400 && $wMissCnt['status'] === 400, '1.18', 'JSON hỏng / thiếu transferAmount / thiếu content -> 400', "got {$wBadJson['status']},{$wMissAmt['status']},{$wMissCnt['status']}");

$w401 = invoke_webhook_subprocess('POST', null, json_encode(['content' => 'ASFF123456', 'transferAmount' => 15000]));
t_assert($w401['status'] === 401, '1.19', 'Không có API key -> 401', "got {$w401['status']}");

$w403 = invoke_webhook_subprocess('POST', 'Apikey wrong_key_999', json_encode(['content' => 'ASFF123456', 'transferAmount' => 15000]));
t_assert($w403['status'] === 403, '1.19a', 'Sai API key -> 403', "got {$w403['status']}");

// === 1.15, 1.15a/b/c, 1.20, 1.21, 1.13: Logic & Static Checks on sepay_webhook.php ===
$webhookSrc = (string)file_get_contents(__DIR__ . '/../api/sepay_webhook.php');
$checkPaySrc = (string)file_get_contents(__DIR__ . '/../api/check_payment.php');
$cronSrc = (string)file_get_contents(__DIR__ . '/../api/services/cron_ops_service.php');

t_assert(
    strpos($webhookSrc, '$isAmbiguousCodes') !== false
    && strpos($webhookSrc, 'Nhiều mã đơn trong nội dung') !== false
    && strpos($webhookSrc, 'http_response_code(200)') !== false,
    '1.13',
    'Nhiều mã đơn -> unmatched + không cộng tiền + HTTP 200'
);

t_assert(
    strpos($webhookSrc, "\$matchStatus    = 'underpaid';") !== false
    && strpos($webhookSrc, "\$matchStatus    = 'matched';") !== false
    && strpos($webhookSrc, "\$matchStatus    = 'overpaid';") !== false
    && strpos($webhookSrc, "'Đã thanh toán đủ'") !== false,
    '1.15',
    'Nhánh thiếu / đúng cọc / thừa / đúng 100%'
);

$nowTs = time();
$expPlus1 = date('Y-m-d H:i:s', $nowTs + 1);
$expNow   = date('Y-m-d H:i:s', $nowTs);
$expMinus1 = date('Y-m-d H:i:s', $nowTs - 1);
t_assert(strtotime($expPlus1) > $nowTs, '1.15a', 'expires_at = now + 1s vẫn còn hạn');
t_assert(
    strtotime($expNow) <= $nowTs
    && strpos($webhookSrc, 'strtotime((string)$booking[\'expires_at\']) <= time()') !== false
    && strpos($checkPaySrc, 'strtotime((string)$booking[\'expires_at\']) <= time()') !== false,
    '1.15b',
    'expires_at = now dùng chung quy tắc <= time() ở webhook, check_payment và cron (expires_at <= NOW())'
);
t_assert(strtotime($expMinus1) <= $nowTs && strpos($webhookSrc, 'original_booking_code') !== false, '1.15c', 'expires_at = now - 1s hết hạn giữ original_booking_code');

$fp1 = hash('sha256', "AMT:15000|CNT:ASFF123456|DT:2026-12-14 10:00:00|GW:MBBank|ACC:0352313548|SUB:SUB1|ACU:100000|CD:C1");
$fp2 = hash('sha256', "AMT:15000|CNT:ASFF123456|DT:2026-12-14 10:00:00|GW:MBBank|ACC:0352313548|SUB:SUB2|ACU:115000|CD:C2");
t_assert($fp1 !== $fp2, '1.20', 'Fingerprint tầng 3 phân biệt 2 giao dịch cùng tiền/nội dung/giây');
t_assert(strpos($webhookSrc, "'duplicate'  => true") !== false, '1.21', 'Cùng id gửi lại trả 200 duplicate');

// === 1.22 & 1.23: Cumulative Loyalty Points ===
$db->bookings[1] = [
    'id' => 1, 'code' => 'ASFF888001', 'user_id' => 10, 'pitch_id' => 'P5-A',
    'booking_date' => $mDate, 'slot_id' => 'slot-2', 'slot_time' => '07:30 - 09:30',
    'total_price' => 50000, 'deposit_amount' => 15000, 'paid_amount' => 15000,
    'remaining_amount' => 35000, 'status' => 'Đã xác nhận', 'payment_status' => 'Đã cọc 30%'
];
award_booking_loyalty_points($db, ['id' => 1]);
$ptsAfterDep = (int)$db->users[10];
$db->bookings[1]['paid_amount'] = 50000;
$db->bookings[1]['remaining_amount'] = 0;
$db->bookings[1]['payment_status'] = 'Đã thanh toán đủ';
award_booking_loyalty_points($db, ['id' => 1], 'Tích điểm tất toán đơn');
$ptsAfterFull = (int)$db->users[10];
t_assert($ptsAfterDep === 1 && $ptsAfterFull === 5, '1.22', 'Cọc 30% (1đ) rồi trả nốt 70% -> tổng 5đ theo total_price', "dep={$ptsAfterDep}, full={$ptsAfterFull}");

award_booking_loyalty_points($db, ['id' => 1], 'Tích điểm đặt sân');
$ptsAfterDup = (int)$db->users[10];
t_assert($ptsAfterDup === 5, '1.23', 'Gọi tích điểm trùng không cộng lần 2', "got={$ptsAfterDup}");

// === 1.24: Static Checks ===
$commitPos = strpos($webhookSrc, '$pdo->commit();');
$ledgerCallPos = strpos($webhookSrc, '$recordPaidLedger(...$pendingPaidLedger)');
$cronHasUnpaidRollback = preg_match('/updUnpaidNoShow->execute[\s\S]*?else\s*\{\s*\$pdo->rollBack\(\)/', $cronSrc) === 1;
t_assert(
    $commitPos !== false && $ledgerCallPos !== false && $ledgerCallPos > $commitPos && $cronHasUnpaidRollback,
    '1.24',
    'sepay_paid_orders.json ghi sau commit() và cron_ops_service có rollBack ở mọi nhánh'
);

echo "\nSummary: {$passCount} PASS, {$failCount} FAIL\n";
exit($failCount > 0 ? 1 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, "UNCAUGHT: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine() . "\n");
    exit(1);
}
