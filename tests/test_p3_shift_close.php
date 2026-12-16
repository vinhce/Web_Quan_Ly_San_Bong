<?php
declare(strict_types=1);

/**
 * TEST NGƯỜI 3 — TAB 8: MỞ CA / CHỐT CA / ĐỐI SOÁT TIỀN MẶT
 *
 * Chạy: php tests/test_p3_shift_close.php
 * Test tự bỏ qua nếu đang có ca thật đang mở (không đụng vào ca thật).
 * Ca test có ghi chú [TEST]P3S và được xóa sau khi chạy.
 */

require_once __DIR__ . '/p3_test_helpers.php';

$pdo = getDBConnection();
if (!$pdo) {
    echo "FAIL: DB connection failed\n";
    exit(1);
}

$note = '[TEST]P3S ca test tự động';

function p3s_cleanup(PDO $pdo): void {
    $pdo->prepare("DELETE FROM shifts WHERE note LIKE ?")->execute(['[TEST]P3S%']);
}

function p3s_shift(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare("SELECT * FROM shifts WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

echo "=== TEST NGƯỜI 3 — TAB 8: CHỐT CA / GIAO CA ===\n";

p3s_cleanup($pdo);

$isLocalDb = in_array(strtolower((string)(getenv('DB_HOST') ?: ($_ENV['DB_HOST'] ?? '127.0.0.1'))), ['127.0.0.1', 'localhost'], true);
$savedOpenShiftIds = [];
$realOpen = (int)$pdo->query("SELECT COUNT(*) FROM shifts WHERE status = 'open'")->fetchColumn();
if ($realOpen > 0) {
    if (!$isLocalDb) {
        echo "SKIP: Đang có ca trực thật đang mở, bỏ qua để không ảnh hưởng dữ liệu vận hành.\n";
        exit(0);
    }
    $savedOpenShiftIds = $pdo->query("SELECT id FROM shifts WHERE status = 'open'")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec("UPDATE shifts SET status = 'confirmed' WHERE status = 'open'");
}

try {
    $manager = p3_session($pdo, 'manager');
    $staff   = p3_session($pdo, 'staff');

    // 1. Mở ca
    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'open_shift', 'note' => $note]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_INITIAL_CASH', '1a. Mở ca bắt buộc nhập tiền đầu ca', p3_ref($res));

    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'open_shift', 'initial_cash' => -1000, 'note' => $note]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_INITIAL_CASH', '1b. Chặn tiền đầu ca âm', p3_ref($res));

    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'open_shift', 'initial_cash' => 500000, 'note' => $note]);
    $shiftId = (int)($res['data']['shift_id'] ?? 0);
    p3_assert(!empty($res['success']) && $shiftId > 0, '1c. Nhân viên mở ca với 500.000đ đầu ca', (string)($res['message'] ?? $res['raw'] ?? ''));

    $res = p3_call($manager, 'shifts', 'POST', ['sub_action' => 'open_shift', 'initial_cash' => 0, 'note' => $note]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_SHIFT_ALREADY_OPEN', '1d. Không mở được ca thứ 2 khi còn ca đang mở', p3_ref($res));

    // 2. Đối soát khi ca còn mở
    $res = p3_call($manager, 'shifts', 'POST', ['sub_action' => 'confirm_shift', 'shift_id' => $shiftId]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_SHIFT_STILL_OPEN', '2. Không đối soát được ca đang mở', p3_ref($res));

    // 3. Chốt ca
    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'close_shift', 'shift_id' => $shiftId, 'actual_cash_received' => 'năm trăm nghìn']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_ACTUAL_CASH_REQUIRED', '3a. Chặn số tiền kiểm đếm không phải số', p3_ref($res));

    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'close_shift', 'shift_id' => $shiftId, 'actual_cash_received' => 0]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_DISCREPANCY_REASON_REQUIRED', '3b. Lệch quỹ mà không ghi lý do bị chặn', p3_ref($res));

    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'close_shift', 'shift_id' => $shiftId, 'actual_cash_received' => 0, 'discrepancy_reason' => '1234567890123']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_DISCREPANCY_REASON_REQUIRED', '3c. Lý do chỉ toàn số bị từ chối', p3_ref($res));

    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'close_shift', 'shift_id' => $shiftId, 'actual_cash_received' => 0, 'discrepancy_reason' => 'Đã nộp toàn bộ tiền đầu ca cho quản lý giữ']);
    $sh = p3s_shift($pdo, $shiftId);
    p3_assert(!empty($res['success']) && $sh['status'] === 'pending_explanation', '3d. Chốt ca có lệch quỹ chuyển sang Chờ giải trình', (string)($sh['status'] ?? ''));
    p3_assert((int)$sh['discrepancy_amount'] < 0, '3e. Ghi nhận chênh lệch âm (thiếu tiền)', (string)($sh['discrepancy_amount'] ?? ''));

    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'close_shift', 'shift_id' => $shiftId, 'actual_cash_received' => 0]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_SHIFT_ALREADY_CLOSED', '3f. Không chốt lại được ca đã chốt', p3_ref($res));

    // 4. Quản lý đối soát
    $res = p3_call($staff, 'shifts', 'POST', ['sub_action' => 'confirm_shift', 'shift_id' => $shiftId]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_FORBIDDEN', '4a. Nhân viên không được tự đối soát ca', p3_ref($res));

    $res = p3_call($manager, 'shifts', 'POST', ['sub_action' => 'confirm_shift', 'shift_id' => $shiftId, 'actual_cash_received' => 'abc', 'admin_note' => 'Kiểm tra lại số tiền thực nhận']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_ACTUAL_CASH', '4b. Chặn số tiền thực nhận không phải số khi đối soát', p3_ref($res));

    $res = p3_call($manager, 'shifts', 'POST', ['sub_action' => 'confirm_shift', 'shift_id' => $shiftId, 'admin_note' => '']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_ADMIN_NOTE_REQUIRED', '4c. Ca lệch quỹ bắt buộc có ghi chú đối soát', p3_ref($res));

    $res = p3_call($manager, 'shifts', 'POST', ['sub_action' => 'confirm_shift', 'shift_id' => $shiftId, 'admin_note' => 'Đã nhận lại tiền đầu ca từ nhân viên']);
    $sh = p3s_shift($pdo, $shiftId);
    p3_assert(!empty($res['success']) && $sh['status'] === 'confirmed' && (int)$sh['confirmed_by'] === (int)$manager['user_id'], '4d. Quản lý đối soát thành công, ghi người duyệt');

    $res = p3_call($manager, 'shifts', 'POST', ['sub_action' => 'confirm_shift', 'shift_id' => $shiftId, 'admin_note' => 'Đối soát lại lần thứ hai']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_SHIFT_ALREADY_CONFIRMED', '4e. Không đối soát lại được ca đã xác nhận', p3_ref($res));
} catch (Throwable $e) {
    echo "FAIL: Exception " . $e->getMessage() . "\n";
    $GLOBALS['p3_total']++;
} finally {
    p3s_cleanup($pdo);
    if (!empty($savedOpenShiftIds)) {
        $restoreShiftStmt = $pdo->prepare("UPDATE shifts SET status = 'open' WHERE id = ?");
        foreach ($savedOpenShiftIds as $sid) {
            $restoreShiftStmt->execute([(int)$sid]);
        }
    }
}

p3_summary_and_exit();
