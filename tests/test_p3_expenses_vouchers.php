<?php
declare(strict_types=1);

/**
 * TEST NGƯỜI 3 — TAB 9 (CHI PHÍ) + TAB 5 (VOUCHER) + LỌC NGÀY BÁO CÁO
 *
 * Chạy: php tests/test_p3_expenses_vouchers.php
 * Dữ liệu test dùng ghi chú/mã có tiền tố P3T và được dọn sạch sau khi chạy.
 */

require_once __DIR__ . '/p3_test_helpers.php';
require_once __DIR__ . '/../api/services/finance_metrics_helper.php';

$pdo = getDBConnection();
if (!$pdo) {
    echo "FAIL: DB connection failed\n";
    exit(1);
}

$note    = '[TEST]P3T chi phí test';
$vCode   = 'P3TVOUCHER' . substr((string)time(), -5);

function p3t_cleanup(PDO $pdo, string $note, string $vCode): void {
    $pdo->prepare("DELETE FROM expenses WHERE receipt_note LIKE ?")->execute(['[TEST]P3T%']);
    $pdo->prepare("DELETE FROM vouchers WHERE code = ?")->execute([$vCode]);
}

echo "=== TEST NGƯỜI 3 — CHI PHÍ, VOUCHER & LỌC NGÀY ===\n";

p3t_cleanup($pdo, $note, $vCode);

try {
    $admin   = p3_session($pdo, 'admin');
    $manager = p3_session($pdo, 'manager');
    $staff   = p3_session($pdo, 'staff');
    $today   = date('Y-m-d');

    // ===== 0. Hàm kiểm tra ngày dùng chung =====
    p3_assert(finance_is_valid_ymd('2024-02-29') && finance_is_valid_ymd($today), '0a. Ngày hợp lệ (gồm 29/02 năm nhuận) được chấp nhận');
    p3_assert(!finance_is_valid_ymd('2026-02-31') && !finance_is_valid_ymd('2026-13-01') && !finance_is_valid_ymd('30/11/2026'), '0b. Ngày không tồn tại / sai định dạng bị từ chối');

    // ===== 1. Chi phí (Tab 9) =====
    $res = p3_call($staff, 'add_expense', 'POST', ['amount' => 50000, 'category' => 'khac', 'expense_date' => $today, 'receipt_note' => $note]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_FORBIDDEN', '1a. Staff bị chặn thêm khoản chi', p3_ref($res));

    $res = p3_call($manager, 'add_expense', 'POST', ['amount' => 500, 'category' => 'khac', 'expense_date' => $today, 'receipt_note' => $note]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_AMOUNT', '1b. Chặn khoản chi dưới 1.000đ', p3_ref($res));

    $res = p3_call($manager, 'add_expense', 'POST', ['amount' => 50000, 'category' => 'khac', 'expense_date' => '2026-02-31', 'receipt_note' => $note]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_DATE', '1c. Chặn ngày chi không tồn tại (31/02)', p3_ref($res));

    $res = p3_call($manager, 'add_expense', 'POST', ['amount' => 50000, 'category' => 'khong_co', 'expense_date' => $today, 'receipt_note' => $note]);
    $expCode = (string)($res['expense_code'] ?? '');
    $expRow = $pdo->prepare("SELECT * FROM expenses WHERE expense_code = ? LIMIT 1");
    $expRow->execute([$expCode]);
    $exp = $expRow->fetch(PDO::FETCH_ASSOC) ?: [];
    p3_assert(!empty($res['success']) && !empty($exp), '1d. Quản lý thêm khoản chi thành công', (string)($res['message'] ?? $res['raw'] ?? ''));
    p3_assert(($exp['category'] ?? '') === 'khac', '1e. Hạng mục không hợp lệ tự chuyển về "khac"', (string)($exp['category'] ?? ''));
    $expId = (int)($exp['id'] ?? 0);

    $res = p3_call($manager, 'update_expense', 'POST', ['id' => $expId, 'amount' => 75000, 'category' => 'dien_nuoc', 'expense_date' => $today, 'receipt_note' => $note]);
    $expRow->execute([$expCode]);
    $exp = $expRow->fetch(PDO::FETCH_ASSOC) ?: [];
    p3_assert(!empty($res['success']) && (int)$exp['amount'] === 75000 && $exp['category'] === 'dien_nuoc', '1f. Sửa khoản chi cập nhật đúng số tiền và hạng mục');

    $res = p3_call($manager, 'update_expense', 'POST', ['id' => 99999999, 'amount' => 75000, 'category' => 'khac', 'expense_date' => $today]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_EXPENSE_NOT_FOUND', '1g. Sửa khoản chi không tồn tại báo 404', p3_ref($res));

    $res = p3_call($manager, 'get_expenses', 'GET', [], ['from' => $today, 'to' => $today]);
    $found = false;
    foreach (($res['data']['expenses'] ?? []) as $e) {
        $found = $found || ((int)$e['id'] === $expId);
    }
    p3_assert($found, '1h. Danh sách chi phí lọc theo ngày có khoản chi vừa thêm');

    $res = p3_call($manager, 'delete_expense', 'POST', ['id' => $expId]);
    p3_assert(!empty($res['success']), '1i. Xóa khoản chi thành công');

    $res = p3_call($manager, 'delete_expense', 'POST', ['id' => $expId]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_EXPENSE_NOT_FOUND', '1j. Xóa lại khoản chi đã xóa báo 404', p3_ref($res));

    // ===== 2. Voucher (Tab 5) =====
    $base = [
        'code' => $vCode, 'description' => '[TEST]P3T voucher', 'discount_type' => 'percent', 'discount_value' => 10,
        'max_discount_amount' => 50000, 'min_order' => 0, 'max_usage' => 10,
        'valid_from' => $today, 'valid_to' => date('Y-m-d', strtotime('+30 days')),
    ];

    $res = p3_call($manager, 'save_voucher', 'POST', $base);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_FORBIDDEN', '2a. Quản lý (manager) không được tạo voucher, chỉ Admin', p3_ref($res));

    $res = p3_call($admin, 'save_voucher', 'POST', array_merge($base, ['discount_value' => 96]));
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_DISCOUNT_PERCENT', '2b. Chặn giảm giá trên 95%', p3_ref($res));

    $res = p3_call($admin, 'save_voucher', 'POST', array_merge($base, ['discount_type' => 'fixed', 'discount_value' => 100000, 'min_order' => 50000]));
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_VOUCHER_MIN_ORDER_TOO_LOW', '2c. Voucher giảm tiền cố định phải có đơn tối thiểu lớn hơn mức giảm', p3_ref($res));

    $res = p3_call($admin, 'save_voucher', 'POST', array_merge($base, ['valid_to' => '2026-02-31']));
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_DATE_RANGE', '2d. Chặn ngày hết hạn không tồn tại (31/02)', p3_ref($res));

    $res = p3_call($admin, 'save_voucher', 'POST', array_merge($base, ['valid_from' => $base['valid_to'], 'valid_to' => $today]));
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_INVALID_DATE_RANGE', '2e. Chặn ngày kết thúc trước ngày bắt đầu', p3_ref($res));

    $res = p3_call($admin, 'save_voucher', 'POST', $base);
    p3_assert(!empty($res['success']), '2f. Admin tạo voucher thành công', (string)($res['message'] ?? $res['raw'] ?? ''));

    $res = p3_call($admin, 'save_voucher', 'POST', $base);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_VOUCHER_DUPLICATE', '2g. Tạo trùng mã voucher bị từ chối', p3_ref($res));

    $res = p3_call($admin, 'toggle_voucher', 'POST', ['code' => $vCode]);
    $active = (int)$pdo->query("SELECT is_active FROM vouchers WHERE code = " . $pdo->quote($vCode))->fetchColumn();
    p3_assert(!empty($res['success']) && $active === 0, '2h. Tạm ngừng voucher thành công');

    $res = p3_call($admin, 'delete_voucher', 'POST', ['code' => $vCode]);
    p3_assert(!empty($res['success']), '2i. Xóa voucher thành công');

    $res = p3_call($admin, 'delete_voucher', 'POST', ['code' => $vCode]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_VOUCHER_NOT_FOUND', '2j. Xóa voucher không tồn tại báo 404', p3_ref($res));

    // ===== 3. Báo cáo (Tab 9): lọc ngày =====
    $res = p3_call($manager, 'reports', 'GET', [], ['from' => '2026-02-31', 'to' => $today]);
    p3_assert(!empty($res['success']) && ($res['data']['period']['from'] ?? null) === '' && ($res['data']['period']['to'] ?? null) === $today, '3a. Báo cáo bỏ qua ngày "Từ" không tồn tại');

    $res = p3_call($manager, 'reports', 'GET', [], ['from' => $today, 'to' => date('Y-m-d', strtotime('-1 day'))]);
    p3_assert(empty($res['success']), '3b. Báo cáo từ chối khi ngày "Từ" lớn hơn ngày "Đến"');

    $res = p3_call($staff, 'reports', 'GET', [], ['from' => $today, 'to' => $today]);
    p3_assert(empty($res['success']) && p3_ref($res) === 'ERR_FORBIDDEN', '3c. Staff bị chặn xem báo cáo doanh thu', p3_ref($res));
} catch (Throwable $e) {
    echo "FAIL: Exception " . $e->getMessage() . "\n";
    $GLOBALS['p3_total']++;
} finally {
    p3t_cleanup($pdo, $note, $vCode);
}

p3_summary_and_exit();
