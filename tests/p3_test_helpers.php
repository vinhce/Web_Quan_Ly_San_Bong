<?php
declare(strict_types=1);

/**
 * Helper dùng chung cho bộ test phân hệ Người 3
 * (Giá/Voucher + Tài chính + Báo cáo + Bảo mật: Tab 5, 7, 8, 9, 10, 11).
 *
 * Mỗi lời gọi API chạy trong 1 tiến trình PHP riêng qua tests/run_admin_action.php
 * để mô phỏng đúng 1 request HTTP (session, CSRF, json_response() + exit).
 */

require_once __DIR__ . '/../config/database.php';

$GLOBALS['p3_passed'] = 0;
$GLOBALS['p3_total']  = 0;

function p3_assert(bool $condition, string $name, string $detail = ''): void {
    $GLOBALS['p3_total']++;
    if ($condition) {
        $GLOBALS['p3_passed']++;
        echo "PASS: {$name}\n";
        return;
    }
    echo "FAIL: {$name}" . ($detail !== '' ? " | {$detail}" : '') . "\n";
}

function p3_summary_and_exit(): void {
    $passed = $GLOBALS['p3_passed'];
    $total  = $GLOBALS['p3_total'];
    echo "\n=== KẾT QUẢ: {$passed}/{$total} PASS ===\n";
    exit($passed === $total ? 0 : 1);
}

/**
 * Lấy phiên đăng nhập test theo vai trò từ dữ liệu thật trong DB.
 */
function p3_session(PDO $pdo, string $role): array {
    $stmt = $pdo->prepare("SELECT id, username, full_name, role FROM users WHERE role = ? AND COALESCE(status, 'active') = 'active' ORDER BY id ASC LIMIT 1");
    $stmt->execute([$role]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$u) {
        echo "FAIL: Không tìm thấy tài khoản test có vai trò {$role}\n";
        exit(1);
    }
    $pdo->prepare("UPDATE users SET must_change_password = 0 WHERE id = ?")->execute([(int)$u['id']]);
    return [
        'user_id'   => (int)$u['id'],
        'role'      => $u['role'],
        'username'  => $u['username'],
        'full_name' => $u['full_name'],
    ];
}

/**
 * Gọi api/admin.php trong tiến trình riêng. Trả về JSON đã decode
 * (luôn có khóa 'success'; nếu không parse được thì 'raw' chứa output gốc).
 */
function p3_call(array $session, string $action, string $method = 'GET', array $payload = [], array $get = []): array {
    $cfg = [
        'session' => $session,
        'action'  => $action,
        'method'  => $method,
        'payload' => $payload,
        'get'     => $get,
    ];
    $b64    = base64_encode(json_encode($cfg, JSON_UNESCAPED_UNICODE));
    $phpBin = PHP_BINARY ?: 'php';
    $cmd    = escapeshellarg($phpBin) . ' -d display_errors=0 ' . escapeshellarg(__DIR__ . '/run_admin_action.php') . ' ' . escapeshellarg($b64);
    $raw    = (string)shell_exec($cmd);

    $start = strpos($raw, '{');
    $json  = $start !== false ? json_decode(substr($raw, $start), true) : null;
    if (!is_array($json)) {
        return ['success' => false, 'raw' => $raw];
    }
    return $json;
}

function p3_ref(array $res): string {
    return (string)($res['ref_code'] ?? '');
}
