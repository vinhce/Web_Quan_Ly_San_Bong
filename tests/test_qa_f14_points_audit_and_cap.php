<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/config/database.php';
require_once $root . '/api/security_helper.php';
require_once $root . '/api/services/AdminLogRegistry.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  [PASS] {$name}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    }
}

$pdo = getDBConnection(false);
check('Kết nối MySQL local cho F14', $pdo instanceof PDO);

if ($pdo instanceof PDO) {
    $admin = $pdo->query("SELECT id, username, full_name, role FROM users WHERE role = 'admin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $testPhone = '0987000141';
    $uid = 0;

    $callCrm = static function (string $action, array $payload) use ($root, $admin): array {
        $tmp = tempnam(sys_get_temp_dir(), 'f14_');
        $code = '<?php
        require ' . var_export($root . '/api/security_helper.php', true) . ';
        $_SERVER["REQUEST_METHOD"] = "POST";
        $_SERVER["REMOTE_ADDR"] = "127.0.0.1";
        $_GET["action"] = ' . var_export($action, true) . ';
        $_POST = ' . var_export($payload, true) . ';
        secure_session_start();
        $_SESSION["user_id"] = ' . (int)$admin['id'] . ';
        $_SESSION["role"] = "admin";
        $_SESSION["csrf_token"] = "t";
        $_POST["csrf_token"] = "t";
        register_shutdown_function(static function () { echo "\n__HTTP__:" . (int)http_response_code(); });
        require ' . var_export($root . '/api/admin_crm.php', true) . ';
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
        $pdo->prepare("DELETE FROM users WHERE phone = ?")->execute([$testPhone]);
        $pdo->prepare("INSERT INTO users (username, full_name, phone, email, password_hash, role, status, points) VALUES (?, ?, ?, ?, ?, 'user', 'active', 100)")
            ->execute(['kh_f14_test', 'Test F14 User', $testPhone, 'f14@example.test', 'disabled']);
        $uid = (int)$pdo->lastInsertId();

        // 1. Chặn adjust_points = 10.000.000 và delta = 60.000
        $rTooHigh = $callCrm('adjust_points', [
            'user_id' => $uid,
            'phone'   => $testPhone,
            'points'  => 10000000,
            'reason'  => 'Kiểm tra chặn điểm quá ngưỡng vô lý'
        ]);
        check('adjust_points chặn 10.000.000 điểm (HTTP 400 ERR_POINTS_TOO_HIGH)',
            $rTooHigh['http'] === 400 && ($rTooHigh['json']['ref_code'] ?? '') === 'ERR_POINTS_TOO_HIGH',
            json_encode($rTooHigh)
        );

        $rDeltaTooHigh = $callCrm('adjust_points', [
            'user_id' => $uid,
            'phone'   => $testPhone,
            'delta'   => 60000,
            'reason'  => 'Kiểm tra chặn delta quá ngưỡng cho phép'
        ]);
        check('adjust_points chặn delta +60.000 điểm (HTTP 400 ERR_POINTS_TOO_HIGH)',
            $rDeltaTooHigh['http'] === 400 && ($rDeltaTooHigh['json']['ref_code'] ?? '') === 'ERR_POINTS_TOO_HIGH',
            json_encode($rDeltaTooHigh)
        );

        // 2. update_customer_crm chặn 10.000.000 điểm và ghi ADJUST_POINTS khi đổi điểm hợp lệ
        $rCrmHigh = $callCrm('update_customer_crm', [
            'user_id'       => $uid,
            'phone'         => $testPhone,
            'full_name'     => 'Test F14 User',
            'points'        => 10000000,
            'points_reason' => 'Kiểm tra chặn điểm quá ngưỡng qua CRM'
        ]);
        check('update_customer_crm chặn 10.000.000 điểm (HTTP 400 ERR_POINTS_TOO_HIGH)',
            $rCrmHigh['http'] === 400 && ($rCrmHigh['json']['ref_code'] ?? '') === 'ERR_POINTS_TOO_HIGH',
            json_encode($rCrmHigh)
        );

        $pdo->prepare("DELETE FROM audit_logs WHERE target_id = ?")->execute([$testPhone]);
        $rCrmOk = $callCrm('update_customer_crm', [
            'user_id'       => $uid,
            'phone'         => $testPhone,
            'full_name'     => 'Test F14 User',
            'points'        => 125,
            'points_reason' => 'Thưởng điểm hợp lệ qua form CRM'
        ]);
        check('update_customer_crm cộng 25 điểm hợp lệ thành công',
            $rCrmOk['http'] === 200 && !empty($rCrmOk['json']['success']),
            json_encode($rCrmOk)
        );

        $adjStmt = $pdo->prepare("SELECT COUNT(*) FROM audit_logs WHERE action = 'ADJUST_POINTS' AND target_id = ?");
        $adjStmt->execute([$testPhone]);
        check('update_customer_crm khi đổi điểm bắt buộc ghi audit_logs action=ADJUST_POINTS',
            (int)$adjStmt->fetchColumn() >= 1
        );

        // 3. Các luồng tự động (booking_creator, totp_turnstile_helper, cancellation_helper) đều gọi AdminLogService::record(..., 'ADJUST_POINTS', ...)
        $creatorSrc = (string)file_get_contents($root . '/api/services/booking_creator.php');
        $awardSrc = (string)file_get_contents($root . '/api/services/totp_turnstile_helper.php');
        $cancelSrc = (string)file_get_contents($root . '/api/services/cancellation_helper.php');
        check('booking_creator.php ghi points_log + ADJUST_POINTS khi đổi nước',
            strpos($creatorSrc, 'points_log') !== false && strpos($creatorSrc, "'ADJUST_POINTS'") !== false
        );
        check('totp_turnstile_helper.php ghi ADJUST_POINTS khi tích điểm đơn',
            strpos($awardSrc, "'ADJUST_POINTS'") !== false
        );
        check('cancellation_helper.php ghi ADJUST_POINTS khi hoàn/thu hồi điểm',
            strpos($cancelSrc, "'ADJUST_POINTS'") !== false
        );

        // 4. System actor_role='system' không bị đánh dấu is_anomaly cho ADJUST_POINTS tự động
        $sysAnom = AdminLogRegistry::detectAnomalies([
            'action'     => 'ADJUST_POINTS',
            'actor_role' => 'system',
            'new_value'  => json_encode(['delta' => 100, 'reason' => 'Tích điểm đặt sân'])
        ], []);
        check('Tích điểm hệ thống actor_role=system không bị đánh dấu anomaly', empty($sysAnom['is_anomaly']), json_encode($sysAnom));
    } finally {
        $pdo->prepare("DELETE FROM audit_logs WHERE target_id = ?")->execute([$testPhone]);
        if ($uid > 0) {
            $pdo->prepare("DELETE FROM points_log WHERE user_id = ?")->execute([$uid]);
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
        }
        $pdo->prepare("DELETE FROM customer_crm WHERE phone = ?")->execute([$testPhone]);
    }
}

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
