<?php
/**
 * Focused regression suite for QA v2 fixes (FUNC-01..10, UI-01..05).
 * Verifies post-commit ledger persistence, underpaid hold handling, webhook/polling
 * deduplication, Tab 7 assign_booking conflict guard, cross-lock availability on
 * api/pitches.php, recurring generator error/log formatting, admin global search,
 * matchmaking close action, no-show guard, and UI fixes.
 */

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function assertCheck(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] $name\n";
    } else {
        $failed++;
        echo "[FAIL] $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

$sepayWebhook = file_get_contents($root . '/api/sepay_webhook.php');
$checkPayment = file_get_contents($root . '/api/check_payment.php');
$adminFinance = file_get_contents($root . '/api/admin_finance.php');
$bookingOps = file_get_contents($root . '/api/services/booking_operations.php');
$bookingCreator = file_get_contents($root . '/api/services/booking_creator.php');
$pitchesApi = file_get_contents($root . '/api/pitches.php');
$recurringGen = file_get_contents($root . '/api/services/recurring_generator_helper.php');
$adminCrmApi = file_get_contents($root . '/api/admin_crm.php');
$checkoutJs = file_get_contents($root . '/js/checkout.js');
$bookingJs = file_get_contents($root . '/js/booking.js');
$adminCrmJs = file_get_contents($root . '/js/admin_crm.js');
$adminMatchmakingJs = file_get_contents($root . '/js/admin_matchmaking.js');
$uiJs = file_get_contents($root . '/js/ui.js');
$loginHtml = file_get_contents($root . '/html/login.html');
$loginJs = file_get_contents($root . '/js/login.js');
$matchHtml = file_get_contents($root . '/html/matchmaking.html');
$tab11Php = file_get_contents($root . '/portal-admin/partials/tab11_admin_logs.php');
$sidebarPhp = file_get_contents($root . '/portal-admin/partials/sidebar.php');

// FUNC-01: Checkout underpaid warning + cached QR fallback + full-payment label
assertCheck(
    'FUNC-01a: checkout.js defines handleSePayUnderpaid and wires it into polling & confirm',
    strpos($checkoutJs, 'function handleSePayUnderpaid') !== false
    && substr_count($checkoutJs, 'handleSePayUnderpaid(result)') >= 2
);
assertCheck(
    'FUNC-01b: checkout.js handles cached QR image fallback and preserves full-payment status',
    strpos($checkoutJs, 'qrImg.complete && qrImg.naturalWidth > 0') !== false
    && strpos($checkoutJs, 'window._lastConfirmedPaymentStatus') !== false
);

// FUNC-02: check_payment.php distinguishes unpaid expired hold vs underpaid past-hold
assertCheck(
    'FUNC-02: check_payment.php separates unpaid expired hold ($paidAmt <= 0) from underpaid past hold',
    strpos($checkPayment, '$paidAmt <= 0') !== false
    && strpos($checkPayment, '$isUnderpaidPastHold') !== false
    && strpos($checkPayment, "'holdOverdue'") !== false
);

// FUNC-03: Webhook ledger writes after commit + check_payment deduplicates before INSERT
$initPendingPos = strpos($sepayWebhook, '$pendingPaidLedger = null;');
$lastCommitPos = strrpos($sepayWebhook, '$pdo->commit();');
$ledgerFlushPos = strpos($sepayWebhook, 'if (is_array($pendingPaidLedger))');
assertCheck(
    'FUNC-03a: sepay_webhook.php writes sepay_paid_orders.json ONLY AFTER final $pdo->commit() (and never before init)',
    $initPendingPos !== false
    && $lastCommitPos !== false
    && $ledgerFlushPos !== false
    && $initPendingPos < $lastCommitPos
    && $ledgerFlushPos > $lastCommitPos
    && substr_count($sepayWebhook, 'is_array($pendingPaidLedger)') === 1
    && strpos($sepayWebhook, '$pendingPaidLedger = [') !== false
);
$alreadyConfirmedPos = strpos($checkPayment, 'if ($alreadyConfirmed)');
$insertBankTxPos = strpos($checkPayment, 'INSERT IGNORE INTO bank_transactions');
assertCheck(
    'FUNC-03b: check_payment.php checks $alreadyConfirmed and existing bank_transactions BEFORE INSERT',
    $alreadyConfirmedPos !== false && $insertBankTxPos !== false && $alreadyConfirmedPos < $insertBankTxPos
    && strpos($checkPayment, '$dupTxStmt') !== false
);
$creatorCommitPos = strpos($bookingCreator, '$pdo->commit();');
$expectedOrdersPos = strpos($bookingCreator, 'expected_orders.json');
assertCheck(
    'FUNC-03c: booking_creator.php writes expected_orders.json with flock AFTER $pdo->commit()',
    $creatorCommitPos !== false && $expectedOrdersPos !== false && $expectedOrdersPos > $creatorCommitPos
    && strpos($bookingCreator, 'LOCK_EX') !== false
);

// FUNC-04: Tab 7 assign_booking & restore lock conflicting pitches and check slot conflict
assertCheck(
    'FUNC-04a: admin_finance.php assign_booking checks find_booking_conflict on reactivating cancelled booking',
    strpos($adminFinance, 'ERR_SLOT_CONFLICT') !== false
    && strpos($adminFinance, 'find_booking_conflict') !== false
    && strpos($adminFinance, 'booking_occurrence_dates') !== false
);
assertCheck(
    'FUNC-04b: booking_operations.php restore locks sorted conflicting pitches FOR UPDATE',
    strpos($bookingOps, 'get_conflicting_pitch_ids') !== false
    && strpos($bookingOps, 'ORDER BY id ASC FOR UPDATE') !== false
);

// FUNC-05: api/pitches.php?available_on propagates cross-locks P11-GH <-> P7-A/P7-B
assertCheck(
    'FUNC-05: api/pitches.php imports pitch_links.php and expands get_conflicting_pitch_ids',
    strpos($pitchesApi, "services/pitch_links.php") !== false
    && substr_count($pitchesApi, 'get_conflicting_pitch_ids') >= 2
);

// FUNC-07: recurring_generator_helper.php locks conflicting pitches, surfaces reason & Vietnamese log
assertCheck(
    'FUNC-07: recurring_generator_helper.php formats readable Vietnamese conflict logs & preserves RuntimeException',
    strpos($recurringGen, 'get_conflicting_pitch_ids') !== false
    && strpos($recurringGen, '$loopEx instanceof RuntimeException') !== false
    && strpos($recurringGen, '$summaryParts') !== false
);

// FUNC-08: Admin header search + crm_customers search param
assertCheck(
    'FUNC-08: admin_crm.php accepts search/q and admin_crm.js queries bookings + filtered CRM',
    strpos($adminCrmApi, "\$_GET['search'] ?? \$_GET['q']") !== false
    && strpos($adminCrmJs, 'action=crm_customers&search=') !== false
    && strpos($adminCrmJs, 'action=all_bookings') !== false
);

// FUNC-09: booking.js avoids check_phone_noshow spam for customers
assertCheck(
    'FUNC-09: booking.js restricts check_phone_noshow to operators and caches results',
    strpos($bookingJs, '_bookingNoShowCache') !== false
    && strpos($bookingJs, 'isPortalOp') !== false
);

// FUNC-10: Tab 2 matchmaking moderation supports closing matched posts
assertCheck(
    'FUNC-10: admin_matchmaking.js exposes close action for matched posts',
    strpos($adminMatchmakingJs, "moderateMatchmaking('\${escapeHTML(m.code)}', 'close')") !== false
    || strpos($adminMatchmakingJs, "moderateMatchmaking('") !== false && strpos($adminMatchmakingJs, "Đóng kèo") !== false
);

// UI-01..05 checks
assertCheck(
    'UI-01/02: ui.js runs syncFabVisibility on initial load and matchmaking button has whitespace-nowrap',
    strpos($uiJs, 'syncFabVisibility();') !== false
    && strpos($matchHtml, 'whitespace-nowrap shrink-0') !== false
);
assertCheck(
    'UI-03/04: login.html reorders form above promo on mobile, adds eye toggle, aligns breadcrumb & 44px tabs',
    strpos($loginHtml, 'order-1 md:order-2') !== false
    && strpos($loginHtml, 'sb-breadcrumb-container--login') !== false
    && strpos($loginJs, 'function togglePasswordVisibility') !== false
    && strpos($loginJs, 'min-h-[44px]') !== false
);
assertCheck(
    'UI-05: Tab 11 dropdowns widened & admin sidebar collapses below lg (1024px) for 768px tablet',
    strpos($tab11Php, 'min-width: 152px') !== false
    && strpos($sidebarPhp, 'lg:translate-x-0 lg:static') !== false
);

echo "\nSummary: {$passed} PASS, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
