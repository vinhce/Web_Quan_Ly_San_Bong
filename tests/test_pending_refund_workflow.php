<?php
declare(strict_types=1);

/**
 * Automated verification for Pending Refund ("Chờ hoàn cọc") workflow & RBAC.
 * - Part A: Unit & static/security checks (always runs without local MySQL).
 * - Part B: DB integration checks (runs automatically when local MySQL is reachable).
 */

require_once __DIR__ . '/../api/security_helper.php';
require_once __DIR__ . '/../api/services/cancellation_helper.php';
require_once __DIR__ . '/../api/services/finance_metrics_helper.php';

$passCount = 0;
$failCount = 0;
$skipCount = 0;

function pr_assert(bool $cond, string $label): void {
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
        echo "[PASS] {$label}\n";
    } else {
        $failCount++;
        echo "[FAIL] {$label}\n";
    }
}

echo "=== TEST: PENDING REFUND WORKFLOW & RBAC ===\n";

// 1. evaluate_cancellation_policy() 4 branches
$future30h = date('Y-m-d', strtotime('+2 days'));
$eval100 = evaluate_cancellation_policy([
    'booking_date'   => $future30h,
    'slot_time'      => '18:30 - 20:30',
    'paid_amount'    => 150000,
    'deposit_amount' => 150000,
    'total_price'    => 500000,
    'payment_status' => 'Đã cọc 30%',
], ['refund_full_hours' => 24, 'refund_partial_hours' => 4]);
pr_assert($eval100['policy'] === 'refund_100' && $eval100['payment_status'] === 'Chờ hoàn cọc 100%' && $eval100['refund_status'] === 'pending' && $eval100['refund_amount'] === 150000, '1a. Hủy >=24h ra Chờ hoàn cọc 100% (pending, 150000đ)');

$target10hTs = time() + (10 * 3600);
$eval50 = evaluate_cancellation_policy([
    'booking_date'   => date('Y-m-d', $target10hTs),
    'slot_time'      => date('H:i', $target10hTs) . ' - ' . date('H:i', $target10hTs + 7200),
    'paid_amount'    => 200000,
    'deposit_amount' => 200000,
    'total_price'    => 600000,
    'payment_status' => 'Đã cọc 30%',
], ['refund_full_hours' => 24, 'refund_partial_hours' => 4]);
pr_assert($eval50['policy'] === 'forfeit_50' && $eval50['payment_status'] === 'Chờ hoàn cọc 50%' && $eval50['refund_status'] === 'pending' && $eval50['refund_amount'] === 100000, '1b. Hủy 4-24h ra Chờ hoàn cọc 50% (pending, 100000đ)');

$target2hTs = time() + (2 * 3600);
$eval0 = evaluate_cancellation_policy([
    'booking_date'   => date('Y-m-d', $target2hTs),
    'slot_time'      => date('H:i', $target2hTs) . ' - ' . date('H:i', $target2hTs + 7200),
    'paid_amount'    => 150000,
    'deposit_amount' => 150000,
    'total_price'    => 500000,
    'payment_status' => 'Đã cọc 30%',
], ['refund_full_hours' => 24, 'refund_partial_hours' => 4]);
pr_assert($eval0['policy'] === 'forfeit_100' && $eval0['payment_status'] === 'Tịch thu cọc 30%' && $eval0['refund_status'] === 'none' && $eval0['refund_amount'] === 0, '1c. Hủy <4h ra Tịch thu cọc 30% (none, 0đ)');

$evalUnpaid = evaluate_cancellation_policy([
    'booking_date'   => $future30h,
    'slot_time'      => '18:30 - 20:30',
    'paid_amount'    => 0,
    'deposit_amount' => 150000,
    'total_price'    => 500000,
    'payment_status' => 'Chờ duyệt cọc',
], ['refund_full_hours' => 24, 'refund_partial_hours' => 4]);
pr_assert($evalUnpaid['policy'] === 'unpaid_free_cancel' && $evalUnpaid['payment_status'] === 'Đã hủy' && $evalUnpaid['refund_status'] === 'none' && $evalUnpaid['refund_amount'] === 0, '1d. Hủy đơn chưa cọc ra Đã hủy (none, 0đ)');

// 2. Validate payout & masking & VietQR URL
$badAccLetters = normalize_and_validate_refund_payout(['refund_bank_name' => 'MBBank', 'refund_account_no' => 'ABC12345', 'refund_account_name' => 'TEST QA']);
$badAccShort = normalize_and_validate_refund_payout(['refund_bank_name' => 'MBBank', 'refund_account_no' => '12345', 'refund_account_name' => 'TEST QA']);
$badAccLong = normalize_and_validate_refund_payout(['refund_bank_name' => 'MBBank', 'refund_account_no' => str_repeat('1', 21), 'refund_account_name' => 'TEST QA']);
pr_assert(!$badAccLetters['ok'] && !$badAccShort['ok'] && !$badAccLong['ok'], '2a. Từ chối STK chứa chữ, <6 số hoặc >20 số');

$okBank = normalize_and_validate_refund_payout(['refund_method' => 'bank', 'refund_bank_name' => 'MBBank', 'refund_account_no' => '0999 888 777', 'refund_account_name' => 'test qa']);
$okCash = normalize_and_validate_refund_payout(['refund_method' => 'cash']);
pr_assert($okBank['ok'] && $okBank['account_no'] === '0999888777' && $okBank['account_name'] === 'TEST QA' && $okCash['ok'] && $okCash['bank_name'] === 'Tiền mặt tại quầy' && $okCash['account_no'] === null, '2b. Chấp nhận STK 6-20 số và Tiền mặt tại quầy');

pr_assert(mask_refund_account_no('0999888777') === '******8777' && mask_refund_account_no('1234') === '****', '2c. Che STK giữ 4 số cuối');

$qrUrl = refund_build_vietqr_url('MBBank', '0999888777', 'TEST QA', 150000, 'ASFF123456');
$qrCash = refund_build_vietqr_url('Tiền mặt tại quầy', null, null, 150000, 'ASFF123456');
pr_assert($qrUrl !== null && strpos($qrUrl, 'MB-0999888777-compact2.png') !== false && strpos($qrUrl, 'amount=150000') !== false && strpos($qrUrl, 'HOAN%20COC%20ASFF123456') !== false && $qrCash === null, '2d. VietQR đúng ngân hàng, số tiền và nội dung HOAN COC <mã đơn>');

// 3. Tab 9 Revenue Exclusion & Pending Refund Metric
foreach ([
    ['status' => 'Đã hủy', 'payment_status' => 'Chờ hoàn cọc 100%', 'refund_status' => 'pending', 'refund_amount' => 150000, 'paid_amount' => 150000, 'total_price' => 500000, 'expectPending' => 150000],
    ['status' => 'Đã hủy', 'payment_status' => 'Chờ hoàn cọc 50%', 'refund_status' => 'pending', 'refund_amount' => 75000, 'paid_amount' => 150000, 'total_price' => 500000, 'expectPending' => 75000],
    ['status' => 'Đã hủy', 'payment_status' => 'Đã hoàn cọc 100%', 'refund_status' => 'done', 'refund_amount' => 150000, 'paid_amount' => 150000, 'total_price' => 500000, 'expectPending' => 0],
    ['status' => 'Đã hủy', 'payment_status' => 'Đã hoàn cọc 50%', 'refund_status' => 'done', 'refund_amount' => 75000, 'paid_amount' => 150000, 'total_price' => 500000, 'expectPending' => 0],
] as $idx => $case) {
    $fin = finance_evaluate_booking_row($case);
    pr_assert($fin['excluded'] === true && $fin['orderRevenue'] === 0 && $fin['orderPaid'] === 0 && $fin['pendingRefundAmount'] === $case['expectPending'], "3. Doanh thu Tab 9 loại bỏ {$case['payment_status']} và tính pendingRefundAmount={$case['expectPending']}");
}
$finForfeit = finance_evaluate_booking_row(['status' => 'Khách chưa đến', 'payment_status' => 'Tịch thu cọc 30%', 'refund_status' => 'none', 'refund_amount' => 0, 'paid_amount' => 150000, 'deposit_amount' => 150000, 'total_price' => 500000]);
pr_assert($finForfeit['excluded'] === false && $finForfeit['orderRevenue'] === 150000, '3e. Doanh thu Tab 9 vẫn giữ Tịch thu cọc 30%');

// 4. Static security & RBAC checks
$bookingsApiSrc = file_get_contents(__DIR__ . '/../api/bookings.php');
$adminApiSrc = file_get_contents(__DIR__ . '/../api/admin.php');
$manageSrc = file_get_contents(__DIR__ . '/../api/services/admin_bookings_manage.php');
pr_assert(strpos($bookingsApiSrc, "unset(\$item['refund_account_no']") !== false && strpos($adminApiSrc, "unset(\$b['refund_account_no']") !== false, '4a. map_booking_row và admin_map_booking xóa refund_account_no khỏi response');
pr_assert(strpos($manageSrc, 'function handle_admin_refund_reveal_account') !== false && strpos($manageSrc, 'require_manager_or_admin($pdo)') !== false && strpos($manageSrc, 'ERR_REFUND_LIMIT_EXCEEDED') !== false && strpos($manageSrc, 'ERR_REFUND_NOT_PENDING') !== false && strpos($manageSrc, 'FOR UPDATE') !== false, '4b. RBAC + FOR UPDATE + 409 + 403 vượt hạn mức Manager hiện diện đầy đủ');

// 5. Part B: Optional live DB integration if local MySQL is available
require_once __DIR__ . '/../config/database.php';
$pdo = getDBConnection(false);
if ($pdo instanceof PDO) {
    require_once __DIR__ . '/../api/notification_helper.php';
    $dry = check_and_remind_overdue_pending_refunds($pdo, true);
    pr_assert(!empty($dry['success']) && !empty($dry['dry_run']), '5a. Cron nhắc quá 24h dry-run chạy sạch trên DB local');
} else {
    $skipCount++;
    echo "[SKIP] 5. DB integration local (MySQL local chưa bật; sẽ kiểm chứng LIVE trên hosting).\n";
}

echo "\nSummary: {$passCount} PASS, {$failCount} FAIL, {$skipCount} SKIP\n";
exit($failCount > 0 ? 1 : 0);
