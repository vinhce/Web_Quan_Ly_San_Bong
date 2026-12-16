<?php
declare(strict_types=1);

/**
 * TEST NGƯỜI 3 — TAB 7: ĐỐI SOÁT GIAO DỊCH VIETQR (bank_transactions)
 *
 * Chạy: php tests/test_p3_vietqr_reconcile.php
 * Dữ liệu test dùng tiền tố [TEST]P3R_ và được dọn sạch trước/sau khi chạy.
 */

require_once __DIR__ . '/p3_test_helpers.php';

$pdo = getDBConnection();
if (!$pdo) {
    echo "FAIL: DB connection failed\n";
    exit(1);
}

$prefix = '[TEST]P3R_';

function p3r_cleanup(PDO $pdo, string $prefix): void {
    $pdo->prepare("DELETE FROM bank_transactions WHERE transaction_content LIKE ?")->execute([$prefix . '%']);
    $pdo->prepare("DELETE FROM bookings WHERE code LIKE ?")->execute([$prefix . '%']);
}

function p3r_booking(PDO $pdo, string $code): array {
    $stmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1");
    $stmt->execute([$code]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

function p3r_tx(PDO $pdo, int $id): array {
    $stmt = $pdo->prepare("SELECT * FROM bank_transactions WHERE id = ? LIMIT 1");
    $stmt->execute([$id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
}

function p3r_insert_tx(PDO $pdo, string $content, int $amount, string $status, string $matchedCode = ''): int {
    $stmt = $pdo->prepare("
        INSERT INTO bank_transactions (tx_fingerprint, gateway, transaction_content, matched_booking_code, transfer_amount, expected_amount, discrepancy_amount, match_status, transaction_date)
        VALUES (?, 'MBBank', ?, ?, ?, 0, 0, ?, NOW())
    ");
    $stmt->execute([md5($content . microtime()), $content, $matchedCode, $amount, $status]);
    return (int)$pdo->lastInsertId();
}

echo "=== TEST NGƯỜI 3 — TAB 7: ĐỐI SOÁT GIAO DỊCH VIETQR ===\n";

p3r_cleanup($pdo, $prefix);

try {
    $manager = p3_session($pdo, 'manager');
    $staff   = p3_session($pdo, 'staff');

    $pitchId = (string)($pdo->query("SELECT id FROM pitches ORDER BY id ASC LIMIT 1")->fetchColumn() ?: 'P5-A');
    $codeA = $prefix . 'A' . time();
    $codeB = $prefix . 'B' . time();
    $insB = $pdo->prepare("
        INSERT INTO bookings (code, customer_name, phone, pitch_id, slot_id, booking_date, slot_time, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, payment_method)
        VALUES (?, ?, '0900000301', ?, ?, DATE_ADD(CURDATE(), INTERVAL 30 DAY), '05:30 - 07:30', 300000, 90000, ?, ?, ?, ?, 'VietQR SePay')
    ");
    $insB->execute([$codeA, 'Khách test P3 A', $pitchId, 'S01', 0, 300000, 'Chờ duyệt cọc', 'Chờ duyệt cọc']);
    $insB->execute([$codeB, 'Khách test P3 B', $pitchId, 'S02', 0, 300000, 'Chờ duyệt cọc', 'Chờ duyệt cọc']);

    // 1. RBAC: nhân viên (staff) không được xem đối soát ngân hàng
    $res = p3_call($staff, 'bank_transactions', 'GET', [], ['filter' => 'pending']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_FORBIDDEN', '1. Staff bị chặn 403 khi xem đối soát VietQR', p3_ref($res));

    // 2. Gán thủ công giao dịch chưa khớp vào đơn A
    $tx1 = p3r_insert_tx($pdo, $prefix . 'CK coc san A', 90000, 'unmatched');
    $res = p3_call($manager, 'bank_transactions', 'POST', ['sub_action' => 'assign_booking', 'tx_id' => $tx1, 'booking_code' => $codeA]);
    $bA = p3r_booking($pdo, $codeA);
    $t1 = p3r_tx($pdo, $tx1);
    p3_assert(!empty($res['success']), '2a. Quản lý gán giao dịch vào đơn thành công', (string)($res['message'] ?? $res['raw'] ?? ''));
    p3_assert((int)$bA['paid_amount'] === 90000 && (int)$bA['remaining_amount'] === 210000, '2b. Đơn A: Đã trả 90.000đ, còn lại 210.000đ', "paid={$bA['paid_amount']} rem={$bA['remaining_amount']}");
    p3_assert($bA['payment_status'] === 'Đã cọc 30%' && $bA['status'] === 'Đã xác nhận', '2c. Đơn A chuyển sang Đã xác nhận / Đã cọc 30%');
    p3_assert($t1['match_status'] === 'resolved' && $t1['matched_booking_code'] === $codeA, '2d. Giao dịch chuyển resolved và ghi mã đơn A');

    // 3. Không gán lại được giao dịch đã xử lý
    $res = p3_call($manager, 'bank_transactions', 'POST', ['sub_action' => 'assign_booking', 'tx_id' => $tx1, 'booking_code' => $codeB]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_TX_ALREADY_RESOLVED', '3. Chặn gán lại giao dịch đã đối soát', p3_ref($res));

    // 4. Gán lại giao dịch thiếu tiền từ đơn A sang đơn B: đơn A phải được hoàn đúng 1 lần
    $pdo->prepare("UPDATE bookings SET paid_amount = 140000, remaining_amount = 160000 WHERE code = ?")->execute([$codeA]);
    $tx2 = p3r_insert_tx($pdo, $prefix . 'CK nham sang A', 50000, 'underpaid', $codeA);
    $res = p3_call($manager, 'bank_transactions', 'POST', ['sub_action' => 'assign_booking', 'tx_id' => $tx2, 'booking_code' => $codeB]);
    $bA = p3r_booking($pdo, $codeA);
    $bB = p3r_booking($pdo, $codeB);
    p3_assert(!empty($res['success']), '4a. Gán lại giao dịch từ đơn A sang đơn B thành công', (string)($res['message'] ?? ''));
    p3_assert((int)$bA['paid_amount'] === 90000, '4b. Đơn A bị trừ đúng 50.000đ (còn 90.000đ)', "paid={$bA['paid_amount']}");
    p3_assert((int)$bA['remaining_amount'] === 210000, '4c. Đơn A còn lại đúng 210.000đ (không trừ 2 lần)', "rem={$bA['remaining_amount']}");
    p3_assert((int)$bB['paid_amount'] === 50000 && (int)$bB['remaining_amount'] === 250000, '4d. Đơn B nhận 50.000đ, còn lại 250.000đ', "paid={$bB['paid_amount']} rem={$bB['remaining_amount']}");

    // 5. Đánh dấu xử lý (resolve/ignore)
    $tx3 = p3r_insert_tx($pdo, $prefix . 'CK khong ro noi dung', 70000, 'unmatched');
    $res = p3_call($manager, 'bank_transactions', 'POST', ['sub_action' => 'resolve', 'tx_id' => $tx3, 'resolution_status' => 'ignored', 'note' => '']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_NOTE_REQUIRED', '5a. Bắt buộc ghi chú khi xử lý giao dịch', p3_ref($res));

    $res = p3_call($manager, 'bank_transactions', 'POST', ['sub_action' => 'resolve', 'tx_id' => $tx3, 'resolution_status' => 'deleted', 'note' => 'Thử trạng thái lạ']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_STATUS', '5b. Chỉ chấp nhận resolved hoặc ignored', p3_ref($res));

    $res = p3_call($manager, 'bank_transactions', 'POST', ['sub_action' => 'resolve', 'tx_id' => $tx3, 'resolution_status' => 'ignored', 'note' => 'Khách CK nhầm, đã hoàn tiền']);
    p3_assert(!empty($res['success']) && p3r_tx($pdo, $tx3)['match_status'] === 'ignored', '5c. Đánh dấu bỏ qua giao dịch CK nhầm thành công');

    $res = p3_call($manager, 'bank_transactions', 'POST', ['sub_action' => 'resolve', 'tx_id' => $tx1, 'resolution_status' => 'ignored', 'note' => 'Thử đổi giao dịch đã gán']);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_TX_ALREADY_RESOLVED', '5d. Không đổi được trạng thái giao dịch đã đối soát', p3_ref($res));
    p3_assert(p3r_tx($pdo, $tx1)['match_status'] === 'resolved', '5e. Giao dịch đã gán vẫn giữ nguyên trạng thái resolved');

    // 6. Bộ lọc danh sách giao dịch (UI gửi tham số filter)
    $tx4 = p3r_insert_tx($pdo, $prefix . 'CK dang cho xu ly', 30000, 'unmatched');
    $statusesOf = static function (array $res) use ($prefix): array {
        $out = [];
        foreach (($res['data']['transactions'] ?? []) as $t) {
            if (strpos((string)$t['transaction_content'], $prefix) === 0) {
                $out[(int)$t['id']] = (string)$t['match_status'];
            }
        }
        return $out;
    };
    $pending  = $statusesOf(p3_call($manager, 'bank_transactions', 'GET', [], ['filter' => 'pending']));
    $resolved = $statusesOf(p3_call($manager, 'bank_transactions', 'GET', [], ['filter' => 'resolved']));
    $all      = $statusesOf(p3_call($manager, 'bank_transactions', 'GET', [], ['filter' => 'all']));
    p3_assert(isset($pending[$tx4]) && !isset($pending[$tx1]) && !isset($pending[$tx3]), '6a. Lọc "Chờ xử lý" chỉ trả giao dịch chưa xử lý');
    p3_assert(isset($resolved[$tx1], $resolved[$tx3]) && !isset($resolved[$tx4]), '6b. Lọc "Đã xử lý" trả giao dịch resolved/ignored');
    p3_assert(isset($all[$tx1], $all[$tx3], $all[$tx4]), '6c. Lọc "Tất cả" trả đủ mọi trạng thái');

    // 7. Danh sách chờ cọc: giao dịch bị bỏ qua không được tính là đã nhận tiền
    $codeC = $prefix . 'C' . time();
    $insB->execute([$codeC, 'Khách test P3 C', $pitchId, 'S03', 0, 300000, 'Chờ duyệt cọc', 'Chờ duyệt cọc']);
    p3r_insert_tx($pdo, $prefix . 'CK coc ' . $codeC, 90000, 'ignored', $codeC);
    $res = p3_call($manager, 'pending_deposits', 'GET');
    $rowC = null;
    foreach (($res['data'] ?? []) as $row) {
        if (($row['code'] ?? '') === $codeC) {
            $rowC = $row;
        }
    }
    p3_assert($rowC !== null && $rowC['bankTxStatus'] === 'missing' && (int)$rowC['txAmt'] === 0, '7. Giao dịch bị bỏ qua hiển thị "Chưa thấy tiền" ở danh sách chờ cọc', json_encode($rowC, JSON_UNESCAPED_UNICODE));
} catch (Throwable $e) {
    echo "FAIL: Exception " . $e->getMessage() . "\n";
    $GLOBALS['p3_total']++;
} finally {
    p3r_cleanup($pdo, $prefix);
}

p3_summary_and_exit();
