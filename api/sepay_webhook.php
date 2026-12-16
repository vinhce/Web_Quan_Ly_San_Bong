<?php

require_once __DIR__ . '/security_helper.php';
require_once __DIR__ . '/sepay_helper.php';
require_once __DIR__ . '/notification_helper.php';
require_once __DIR__ . '/services/booking_conflict_helper.php';
require_once __DIR__ . '/services/cancellation_helper.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'POST') !== 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(405);
    echo json_encode([
        'success'  => false,
        'message'  => 'Method not allowed. Webhook only accepts POST.',
        'ref_code' => 'ERR_METHOD_NOT_ALLOWED'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(413);
    echo json_encode([
        'success'  => false,
        'message'  => 'Payload too large (max 64KB).',
        'ref_code' => 'ERR_PAYLOAD_TOO_LARGE'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawPayload = file_get_contents('php://input');
if (is_string($rawPayload) && strlen($rawPayload) > 65536) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(413);
    echo json_encode([
        'success'  => false,
        'message'  => 'Payload too large (max 64KB).',
        'ref_code' => 'ERR_PAYLOAD_TOO_LARGE'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = getDBConnection(false);

$headers = function_exists('getallheaders') ? getallheaders() : [];
$authHeader = $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? $headers['Authorization']
    ?? $headers['authorization']
    ?? '';
$maskedAuthHeader = !empty($authHeader) ? '[MASKED_AUTH_HEADER]' : '';
$sigHeader = $_SERVER['HTTP_X_SEPAY_SIGNATURE']
    ?? $_SERVER['HTTP_X_SIGNATURE']
    ?? $headers['X-Sepay-Signature']
    ?? $headers['x-sepay-signature']
    ?? $headers['X-Signature']
    ?? $headers['x-signature']
    ?? '';

$payload = json_decode((string)$rawPayload, true);
if (!is_array($payload)) {
    $payload = !empty($_POST) ? $_POST : null;
}

$prelimRef = is_array($payload) ? trim((string)($payload['referenceCode'] ?? $payload['reference_number'] ?? '')) : '';
$authResult             = resolve_sepay_webhook_auth((string)$rawPayload, (string)$authHeader, (string)$sigHeader, is_array($payload) ? $payload : [], $prelimRef);
$isAuthorizedWebhook    = (bool)$authResult['authorized'];
$hmacFailed             = (bool)$authResult['hmac_failed'];
$authKeyProvidedInvalid = (bool)$authResult['invalid_key'];
$webhookSource          = (string)$authResult['source'];

if ($hmacFailed || $authKeyProvidedInvalid) {
    @file_put_contents(__DIR__ . '/../logs/webhook_debug.log', json_encode([
        'time'        => date('Y-m-d H:i:s'),
        'status'      => $hmacFailed ? 'HMAC_MISMATCH' : 'FORBIDDEN_INVALID_KEY',
        'remote_ip'   => get_client_ip(),
        'auth_header' => $maskedAuthHeader
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n---\n", FILE_APPEND);
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(403);
    echo json_encode([
        'success'  => false,
        'message'  => 'Forbidden: invalid webhook credentials',
        'ref_code' => 'ERR_WEBHOOK_FORBIDDEN'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if (!is_array($payload) || empty($payload)) {
    if (!$isAuthorizedWebhook) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode([
            'success'  => false,
            'message'  => 'Unauthorized webhook',
            'ref_code' => 'ERR_WEBHOOK_UNAUTHORIZED'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(400);
    echo json_encode([
        'success'  => false,
        'message'  => 'Invalid JSON payload.',
        'ref_code' => 'ERR_INVALID_JSON'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawAmount = $payload['transferAmount'] ?? $payload['amount_in'] ?? null;
$contentRaw = $payload['content'] ?? $payload['transaction_content'] ?? $payload['description'] ?? null;
$explicitCode = trim((string)($payload['code'] ?? ''));

$content        = trim((string)($contentRaw ?? ''));
$referenceCode  = trim((string)($payload['referenceCode'] ?? $payload['reference_number'] ?? ''));
$gateway        = sanitize_string((string)($payload['gateway'] ?? $payload['bank_brand_name'] ?? 'SePay'), 50) ?: 'SePay';
$transferType   = strtolower(trim((string)($payload['transferType'] ?? $payload['transfer_type'] ?? 'in')));
$accountNumber  = preg_replace('/\s+/', '', trim((string)($payload['accountNumber'] ?? $payload['account_number'] ?? '')));
$subAccount     = trim((string)($payload['subAccount'] ?? $payload['sub_account'] ?? ''));
$accumulated    = (string)($payload['accumulated'] ?? '');

$codeExtract = extract_sepay_booking_codes($content, $explicitCode);
$foundCode   = $codeExtract['primary'];
$isAmbiguousCodes = !empty($codeExtract['ambiguous']);

$transferAmount = 0;
$amountValid = false;
if ($rawAmount !== null && $rawAmount !== '') {
    if (is_int($rawAmount)) {
        $amountValid = ($rawAmount > 0 && $rawAmount <= 500000000);
        $transferAmount = $rawAmount;
    } elseif (is_string($rawAmount) && preg_match('/^[0-9]+$/', trim($rawAmount))) {
        $numStr = ltrim(trim($rawAmount), '0');
        if ($numStr !== '' && strlen($numStr) <= 9) {
            $val = (int)$numStr;
            if ($val > 0 && $val <= 500000000) {
                $amountValid = true;
                $transferAmount = $val;
            }
        }
    }
}

$allowCrosscheck = (getenv('SEPAY_ALLOW_API_CROSSCHECK') === 'true' || ($_ENV['SEPAY_ALLOW_API_CROSSCHECK'] ?? '') === 'true');
$matchedRealTx = null;

if (!$isAuthorizedWebhook && !empty($foundCode) && !$isAmbiguousCodes && $amountValid && $allowCrosscheck) {
    if (check_rate_limit($pdo, 'sepay_crosscheck', 20, 60)) {
        $sepayCheck = fetch_sepay_transactions(20);
        if (!empty($sepayCheck['success']) && !empty($sepayCheck['transactions'])) {
            $cleanFound = str_replace(['-', ' '], '', $foundCode);
            foreach ($sepayCheck['transactions'] as $tx) {
                $txType = strtolower((string)($tx['transfer_type'] ?? $tx['transferType'] ?? 'in'));
                $txOut = (int)round((float)($tx['amount_out'] ?? 0));
                $txAmount = (int)round((float)($tx['amount_in'] ?? $tx['transferAmount'] ?? 0));
                if ($txType === 'out' || ($txOut > 0 && $txAmount <= 0) || $txAmount <= 0) {
                    continue;
                }
                $txContent = strtoupper($tx['transaction_content'] ?? $tx['content'] ?? '');
                $txExtracted = extract_sepay_booking_codes($txContent);
                if (!empty($txExtracted['primary']) && $txExtracted['primary'] === $cleanFound && $txAmount === $transferAmount) {
                    $isAuthorizedWebhook = true;
                    $matchedRealTx = $tx;
                    $webhookSource = (string)($tx['_sepay_env'] ?? 'shared');
                    break;
                }
            }
        }
        if (!$isAuthorizedWebhook) {
            increment_rate_limit($pdo, 'sepay_crosscheck', 60);
        }
    }
}

if (!$isAuthorizedWebhook) {
    $unauthLog = [
        'time'        => date('Y-m-d H:i:s'),
        'status'      => 'UNAUTHORIZED',
        'remote_ip'   => get_client_ip(),
        'user_agent'  => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'auth_header' => $maskedAuthHeader
    ];
    @file_put_contents(__DIR__ . '/../logs/webhook_debug.log', json_encode($unauthLog, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n---\n", FILE_APPEND);
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(401);
    echo json_encode([
        'success'  => false,
        'message'  => 'Unauthorized webhook',
        'ref_code' => 'ERR_WEBHOOK_UNAUTHORIZED'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$appDebug = (strtolower(trim($_ENV['APP_DEBUG'] ?? getenv('APP_DEBUG') ?: '')) === 'true');
if ($appDebug) {
    $logEntry = [
        'time'           => date('Y-m-d H:i:s'),
        'remote_ip'      => get_client_ip(),
        'user_agent'     => $_SERVER['HTTP_USER_AGENT'] ?? '',
        'auth_header'    => $maskedAuthHeader,
        'raw_payload'    => $rawPayload,
        'parsed_payload' => $payload
    ];
    @file_put_contents(__DIR__ . '/../logs/webhook_debug.log', json_encode($logEntry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n---\n", FILE_APPEND);
}

if ($transferType === 'out') {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    echo json_encode([
        'success' => true,
        'ignored' => true,
        'env'     => $webhookSource,
        'message' => 'Bỏ qua giao dịch tiền ra'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($contentRaw === null || !$amountValid) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(400);
    echo json_encode([
        'success'  => false,
        'env'      => $webhookSource,
        'ref_code' => 'ERR_INVALID_WEBHOOK_FIELDS',
        'message'  => 'Thiếu nội dung chuyển khoản hoặc số tiền giao dịch không hợp lệ (phải là số nguyên dương <= 500.000.000).'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

$sepayTxId = trim((string)($payload['id'] ?? $payload['transaction_id'] ?? $payload['tx_id'] ?? ''));
if ($matchedRealTx) {
    $realTxId = trim((string)($matchedRealTx['id'] ?? $matchedRealTx['transaction_id'] ?? ''));
    if ($realTxId !== '') {
        $sepayTxId = $realTxId;
    }
    $realRef = trim((string)($matchedRealTx['reference_number'] ?? $matchedRealTx['referenceCode'] ?? ''));
    if ($realRef !== '') {
        $referenceCode = $realRef;
    }
}

$txDateRaw = trim((string)($payload['transactionDate'] ?? $payload['transaction_date'] ?? ''));
$txDateDb  = date('Y-m-d H:i:s');
if ($txDateRaw !== '') {
    try {
        $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
        $dt = new DateTime($txDateRaw, $tz);
        $dt->setTimezone($tz);
        $txDateDb = $dt->format('Y-m-d H:i:s');
    } catch (Throwable $dtEx) {
        $ts = strtotime($txDateRaw);
        if ($ts !== false) {
            $txDateDb = date('Y-m-d H:i:s', $ts);
        }
    }
}

$txFingerprint = hash(
    'sha256',
    $sepayTxId !== ''
        ? "ID:{$sepayTxId}"
        : ($referenceCode !== ''
            ? "REF:{$referenceCode}|AMT:{$transferAmount}"
            : "AMT:{$transferAmount}|CNT:{$content}|DT:{$txDateDb}|GW:{$gateway}|ACC:{$accountNumber}|SUB:{$subAccount}|ACU:{$accumulated}|CD:{$explicitCode}")
);

$recordPaidLedger = function (string $code, int $amount, int $expected, string $ref, string $cnt, string $txId = '') use ($webhookSource): void {
    $logDir = dirname(__DIR__) . '/logs';
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0750, true);
    }
    $ledgerFile = $logDir . '/sepay_paid_orders.json';
    $paidOrders = [];
    if (file_exists($ledgerFile)) {
        $rawLedger = @file_get_contents($ledgerFile);
        $decoded = json_decode($rawLedger, true);
        if (is_array($decoded)) {
            $paidOrders = $decoded;
        }
    }
    $cleanKey = str_replace(['-', ' '], '', strtoupper($code));
    $paidOrders[$cleanKey] = [
        'id'             => $txId,
        'tx_id'          => $txId,
        'code'           => $code,
        'clean_code'     => $cleanKey,
        'amount'         => $amount,
        'expected'       => $expected,
        'reference_code' => $ref,
        'content'        => $cnt,
        'env'            => $webhookSource,
        'paid_at'        => date('Y-m-d H:i:s')
    ];
    @file_put_contents($ledgerFile, json_encode($paidOrders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
};

if (!$pdo) {
    $appEnv = strtolower(trim((string)($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'production')));
    if ($appEnv !== 'local') {
        error_log('[SEPAY WEBHOOK ERROR] Database unavailable in ' . $appEnv . ' mode for code=' . $foundCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Retry-After: 30');
        http_response_code(503);
        echo json_encode([
            'success'    => false,
            'error_code' => 'ERR_WEBHOOK_DB_UNAVAILABLE',
            'message'    => 'Database unavailable, please retry'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $expectedDeposit = !empty($foundCode) ? get_expected_deposit_amount(null, $foundCode) : 0;
    if ($expectedDeposit <= 0) {
        $expectedDeposit = $transferAmount;
    }
    if (!empty($foundCode) && $transferAmount >= $expectedDeposit) {
        $recordPaidLedger($foundCode, $transferAmount, $expectedDeposit, $referenceCode, $content);
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    echo json_encode([
        'success' => true,
        'message' => 'SePay Webhook received successfully (fallback)',
        'code'    => $foundCode
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo->beginTransaction();

    $refFingerprint = ($referenceCode !== '')
        ? hash('sha256', "REF:{$referenceCode}|AMT:{$transferAmount}")
        : '';
    $dupStmt = $pdo->prepare("
        SELECT id, match_status, matched_booking_code
        FROM bank_transactions
        WHERE (? != '' AND sepay_tx_id = ?)
           OR tx_fingerprint = ?
           OR (? != '' AND tx_fingerprint = ?)
           OR (? != '' AND reference_code = ? AND transfer_amount = ? AND matched_booking_code IS NOT NULL)
        LIMIT 1 FOR UPDATE
    ");
    $dupStmt->execute([$sepayTxId, $sepayTxId, $txFingerprint, $refFingerprint, $refFingerprint, $referenceCode, $referenceCode, $transferAmount]);
    $dupTx = $dupStmt->fetch();

    if ($dupTx) {
        $pdo->commit();
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
        echo json_encode([
            'success'    => true,
            'idempotent' => true,
            'duplicate'  => true,
            'tx_id'      => (int)$dupTx['id'],
            'message'    => 'Giao dịch đã được ghi nhận trước đó (idempotent).'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $configuredAcc = '';
    try {
        $sysSettings = get_system_settings_map($pdo);
        $configuredAcc = preg_replace('/\s+/', '', (string)($sysSettings['bank_account'] ?? ''));
    } catch (Throwable $sEx) {
        $configuredAcc = '';
    }
    if ($configuredAcc === '') {
        $cfgSepay = get_sepay_config();
        $configuredAcc = preg_replace('/\s+/', '', (string)($cfgSepay['account_number'] ?? ''));
    }
    $accountMismatch = ($accountNumber !== '' && $configuredAcc !== '' && strcasecmp($accountNumber, $configuredAcc) !== 0);

    $booking = null;
    $linkedPitchIds = [];
    if (!$isAmbiguousCodes && !$accountMismatch && $foundCode !== '') {
        $cleanFoundCode = str_replace(['-', ' '], '', $foundCode);
        $prelimStmt = $pdo->prepare("SELECT id, pitch_id FROM bookings WHERE code = ? OR REPLACE(code, '-', '') = ? LIMIT 1");
        $prelimStmt->execute([$foundCode, $cleanFoundCode]);
        $prelimBooking = $prelimStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($prelimBooking) {
            $linkedPitchIds = get_conflicting_pitch_ids((string)($prelimBooking['pitch_id'] ?? ''));
            sort($linkedPitchIds, SORT_STRING);
            if (!empty($linkedPitchIds)) {
                $pLockPh = sql_in_placeholders($linkedPitchIds);
                $pLockStmt = $pdo->prepare("SELECT id FROM pitches WHERE id IN ({$pLockPh}) ORDER BY id ASC FOR UPDATE");
                $pLockStmt->execute($linkedPitchIds);
                $pLockStmt->fetchAll(PDO::FETCH_COLUMN);
            }
            $bStmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? LIMIT 1 FOR UPDATE");
            $bStmt->execute([(int)$prelimBooking['id']]);
            $booking = $bStmt->fetch() ?: null;
        }
    }

    $matchStatus       = 'unmatched';
    $matchedCode       = null;
    $originalBookCode  = ($foundCode !== '') ? $foundCode : null;
    $expectedAmount    = 0;
    $discrepancy       = $transferAmount;
    $mismatchReason    = null;
    $resolvedAt        = null;
    $auditAction       = 'WEBHOOK_UNMATCHED';
    $oldAuditVal       = null;
    $newAuditVal       = '';
    $pendingPaidLedger = null;

    if ($accountMismatch) {
        $mismatchReason = 'Sai số tài khoản thụ hưởng (nhận vào TK khác cấu hình)';
        $newAuditVal = "Nhận " . number_format($transferAmount, 0, ',', '.') . "đ vào STK không khớp cấu hình";
    } elseif ($isAmbiguousCodes) {
        $mismatchReason = 'Nhiều mã đơn trong nội dung (' . implode(', ', array_slice($codeExtract['codes'], 0, 3)) . ') – cần kiểm tra thủ công';
        $newAuditVal = "Nhận " . number_format($transferAmount, 0, ',', '.') . "đ có nhiều mã đơn – chờ kiểm tra thủ công";
    } elseif (!$booking) {
        $mismatchReason = 'Sai nội dung chuyển khoản hoặc không tìm thấy mã đơn trong hệ thống';
        $newAuditVal = "Nhận " . number_format($transferAmount, 0, ',', '.') . "đ chưa khớp đơn (ND: " . sanitize_string($content, 120) . ")";
    } else {
        $bCode      = (string)$booking['code'];
        $originalBookCode = $bCode;
        $bStatus    = (string)($booking['status'] ?? '');
        $pStatus    = (string)($booking['payment_status'] ?? '');
        $totalPrice = max(0, (int)($booking['total_price'] ?? 0));
        $targetDep  = max(0, (int)($booking['deposit_amount'] ?? 0));
        $alreadyPaid = max(0, (int)($booking['paid_amount'] ?? 0));
        $oldAuditVal = "{$bStatus} ({$pStatus}) | Đã trả: " . number_format($alreadyPaid, 0, ',', '.') . "đ";

        $isCancelledOrClosed = (
            $bStatus === 'Đã hủy' ||
            $bStatus === 'Khách chưa đến' ||
            in_array($pStatus, ['Đã hủy', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Tịch thu cọc 30%', 'Phạt 50% cọc', 'Bảo lưu cọc 30%'], true)
        );

        $isExpiredHold = !empty($booking['expires_at'])
            && strtotime((string)$booking['expires_at']) <= time()
            && in_array($pStatus, ['Chờ duyệt cọc', 'Chờ cọc 30%'], true)
            && in_array($bStatus, ['Chờ duyệt cọc', 'Giữ chỗ', 'Đã xác nhận'], true)
            && $alreadyPaid <= 0;

        $isMaintAutoCancelled = (
            $bStatus === 'Đã hủy'
            && $alreadyPaid <= 0
            && in_array((string)($booking['refund_status'] ?? 'none'), ['', 'none'], true)
            && ((string)($booking['cancel_policy_applied'] ?? '') === 'maintenance_auto_cancel')
        );

        $cancelPolicyCur = trim((string)($booking['cancel_policy_applied'] ?? ''));
        $isAutoCancelledLateCandidate = (
            $bStatus === 'Đã hủy'
            && $alreadyPaid <= 0
            && in_array((string)($booking['refund_status'] ?? 'none'), ['', 'none'], true)
            && in_array($cancelPolicyCur, ['auto_expired', 'draft_released', 'unpaid_noshow_cancel', ''], true)
        );
        $isLatePaymentCandidate = ($isExpiredHold || $isAutoCancelledLateCandidate);

        $maintDetail = ((!$isCancelledOrClosed && !$isExpiredHold) || $isMaintAutoCancelled) && function_exists('get_booking_maintenance_detail')
            ? get_booking_maintenance_detail($pdo, $booking)
            : null;
        if ($isMaintAutoCancelled && $maintDetail === null) {
            $maintDetail = ['reason' => trim((string)($booking['maintenance_reason'] ?? '')) ?: 'Sân đang bảo trì'];
        }

        $lateHandledAsRefund = false;
        if ($maintDetail === null && $isLatePaymentCandidate) {
            $applyLateExpiredRefund = function (string $reasonLabel) use (
                $pdo, $booking, $bCode, $alreadyPaid, $transferAmount, $isAutoCancelledLateCandidate,
                &$matchStatus, &$matchedCode, &$expectedAmount, &$discrepancy, &$mismatchReason, &$auditAction, &$newAuditVal
            ): void {
                $newTotalPaid = $alreadyPaid + $transferAmount;
                $hasCancelCol = db_table_has_column($pdo, 'bookings', 'cancel_policy_applied');
                $hasRefundCols = function_exists('refund_has_columns') && refund_has_columns($pdo);
                $updExpSql = "
                    UPDATE bookings
                    SET status = 'Đã hủy',
                        payment_status = 'Chờ hoàn cọc 100%',
                        paid_amount = ?,
                        transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?,
                        remaining_amount = 0,
                        refund_amount = ?,
                        " . ($hasCancelCol ? "cancel_policy_applied = 'expired_paid_refund'," : "") . "
                        " . ($hasRefundCols ? "refund_status = 'pending', refund_requested_at = COALESCE(refund_requested_at, NOW())," : "") . "
                        note = CONCAT(IFNULL(note, ''), ?)
                    WHERE id = ?
                ";
                $expNote = ' [Webhook nhận ' . number_format($transferAmount, 0, ',', '.') . 'đ sau khi hết hạn giữ chỗ (' . $reasonLabel . ') - Chờ hoàn 100%]';
                $pdo->prepare($updExpSql)->execute([$newTotalPaid, $transferAmount, $newTotalPaid, $expNote, (int)$booking['id']]);
                if (!$isAutoCancelledLateCandidate) {
                    restore_booking_resources_on_cancel($pdo, $booking, false);
                }

                $matchStatus    = 'unmatched';
                $matchedCode    = null;
                $expectedAmount = 0;
                $discrepancy    = $transferAmount;
                $mismatchReason = "Đơn đã hết hạn giữ chỗ ({$reasonLabel}) — đã chuyển sang hàng Chờ hoàn cọc 100%";
                $auditAction    = 'AUTO_CANCEL_UNDERPAID_EXPIRED';
                $newAuditVal    = "Nhận " . number_format($transferAmount, 0, ',', '.') . "đ cho đơn hết hạn giữ chỗ #{$bCode} ({$reasonLabel}) -> Chờ hoàn cọc 100%";
            };

            $slotBlockedReason = null;
            $lateMaint = function_exists('get_booking_maintenance_detail')
                ? get_booking_maintenance_detail($pdo, $booking)
                : null;
            if ($lateMaint !== null) {
                $slotBlockedReason = 'sân đang có lịch bảo trì';
            } else {
                $bookingWeeks = max(1, (int)($booking['weeks_count'] ?? 1));
                $bookingBaseTs = strtotime((string)($booking['booking_date'] ?? ''));
                $bSlotId = (string)($booking['slot_id'] ?? '');
                $bSlotTime = (string)($booking['slot_time'] ?? '');
                $bStart = '';
                $bEnd = '';
                if ($bSlotId !== '') {
                    $tsInfoStmt = $pdo->prepare("SELECT start_time, end_time, slot_time FROM time_slots WHERE id = ? LIMIT 1");
                    $tsInfoStmt->execute([$bSlotId]);
                    $tsInfoRow = $tsInfoStmt->fetch(PDO::FETCH_ASSOC);
                    if ($tsInfoRow) {
                        $bStart = substr(trim((string)($tsInfoRow['start_time'] ?? '')), 0, 5);
                        $bEnd   = substr(trim((string)($tsInfoRow['end_time'] ?? '')), 0, 5);
                        if ($bSlotTime === '' && !empty($tsInfoRow['slot_time'])) {
                            $bSlotTime = (string)$tsInfoRow['slot_time'];
                        }
                    }
                }
                if (($bStart === '' || $bEnd === '') && strpos($bSlotTime, '-') !== false) {
                    $sp = explode('-', $bSlotTime);
                    $bStart = substr(trim((string)($sp[0] ?? '05:30')), 0, 5);
                    $bEnd   = substr(trim((string)($sp[1] ?? '23:00')), 0, 5);
                }
                if ($bStart === '') { $bStart = '05:30'; }
                if ($bEnd === '')   { $bEnd   = '23:00'; }

                $conflictPids = !empty($linkedPitchIds) ? $linkedPitchIds : get_conflicting_pitch_ids((string)$booking['pitch_id']);
                $cPh = sql_in_placeholders($conflictPids);
                if ($bookingBaseTs !== false && !empty($conflictPids)) {
                    for ($wk = 0; $wk < $bookingWeeks; $wk++) {
                        $chkDate = date('Y-m-d', strtotime("+{$wk} week", $bookingBaseTs));
                        $occStmt = $pdo->prepare("
                            SELECT b.id
                            FROM bookings b
                            LEFT JOIN time_slots ts ON ts.id = b.slot_id
                            WHERE b.id != ?
                              AND b.pitch_id IN ({$cPh})
                              AND (
                                b.booking_date = ?
                                OR (
                                  DATEDIFF(?, b.booking_date) BETWEEN 0 AND 7 * (GREATEST(1, COALESCE(b.weeks_count, 1)) - 1)
                                  AND MOD(DATEDIFF(?, b.booking_date), 7) = 0
                                )
                              )
                              AND SUBSTR(TRIM(IFNULL(NULLIF(ts.start_time, ''), SUBSTRING_INDEX(b.slot_time, '-', 1))), 1, 5) < ?
                              AND SUBSTR(TRIM(IFNULL(NULLIF(ts.end_time, ''), SUBSTRING_INDEX(b.slot_time, '-', -1))), 1, 5) > ?
                              AND b.status NOT IN ('Đã hủy', 'Khách chưa đến')
                              AND b.payment_status NOT IN ('Đã hủy', 'Tịch thu cọc 30%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc')
                            LIMIT 1 FOR UPDATE
                        ");
                        $occStmt->execute(array_merge([(int)$booking['id']], $conflictPids, [$chkDate, $chkDate, $chkDate, $bEnd, $bStart]));
                        if ($occStmt->fetchColumn()) {
                            $slotBlockedReason = 'khung giờ đã có người khác giữ/đặt';
                            break;
                        }
                    }
                }
            }

            if ($slotBlockedReason !== null) {
                $applyLateExpiredRefund($slotBlockedReason);
                $lateHandledAsRefund = true;
            } else {
                $pdo->exec('SAVEPOINT sp_late_reactivate');
                try {
                    $hasCancelCol = db_table_has_column($pdo, 'bookings', 'cancel_policy_applied');
                    $hasRefundCols = function_exists('refund_has_columns') && refund_has_columns($pdo);
                    $reactNote = $isAutoCancelledLateCandidate
                        ? ' [Tự động khôi phục đơn khi nhận chuyển khoản muộn - khung giờ còn trống]'
                        : ' [Nhận chuyển khoản trong/sau thời gian giữ chỗ - khung giờ còn trống]';
                    $reactSql = "
                        UPDATE bookings
                        SET status = 'Giữ chỗ',
                            payment_status = 'Chờ duyệt cọc',
                            refund_amount = 0,
                            " . ($hasCancelCol ? "cancel_policy_applied = NULL," : "") . "
                            " . ($hasRefundCols ? "refund_status = 'none'," : "") . "
                            note = CONCAT(IFNULL(note, ''), ?)
                        WHERE id = ?
                    ";
                    $pdo->prepare($reactSql)->execute([$reactNote, (int)$booking['id']]);

                    if ($isAutoCancelledLateCandidate && in_array($cancelPolicyCur, ['auto_expired', 'draft_released', 'unpaid_noshow_cancel'], true)) {
                        if (!empty($booking['voucher_code']) && db_table_has_column($pdo, 'vouchers', 'used_count')) {
                            $pdo->prepare("UPDATE vouchers SET used_count = used_count + 1 WHERE code = ?")
                                ->execute([(string)$booking['voucher_code']]);
                        }
                        if (!empty($booking['services_json'])) {
                            $reactServices = json_decode((string)$booking['services_json'], true);
                            if (is_array($reactServices)) {
                                $reDeductStmt = $pdo->prepare("UPDATE extra_services SET stock_qty = GREATEST(0, stock_qty - ?) WHERE id = ? AND track_inventory = 1");
                                foreach ($reactServices as $rs) {
                                    if (!is_array($rs)) {
                                        continue;
                                    }
                                    $rsId = sanitize_string($rs['id'] ?? '', 30);
                                    $rsQty = max(0, (int)($rs['quantity'] ?? 0));
                                    $rsPaidItem = !array_key_exists('price', $rs) || (int)$rs['price'] > 0;
                                    if ($rsId !== '' && $rsQty > 0 && $rsPaidItem) {
                                        $reDeductStmt->execute([$rsQty, $rsId]);
                                    }
                                }
                            }
                        }
                    }

                    $pdo->exec('RELEASE SAVEPOINT sp_late_reactivate');
                    $bStatus = 'Giữ chỗ';
                    $pStatus = 'Chờ duyệt cọc';
                    $isCancelledOrClosed = false;
                    $isExpiredHold = false;
                } catch (PDOException $reactEx) {
                    $rSqlState = (string)$reactEx->getCode();
                    $rDriverCode = isset($reactEx->errorInfo[1]) ? (int)$reactEx->errorInfo[1] : 0;
                    if (($rSqlState === '23000' || $rDriverCode === 1062)
                        && (stripos($reactEx->getMessage(), 'uniq_bookings_active_slot_key') !== false || stripos($reactEx->getMessage(), 'active_slot_key') !== false)) {
                        $pdo->exec('ROLLBACK TO SAVEPOINT sp_late_reactivate');
                        $pdo->exec('RELEASE SAVEPOINT sp_late_reactivate');
                        $applyLateExpiredRefund('khung giờ vừa có người khác đặt');
                        $lateHandledAsRefund = true;
                    } else {
                        throw $reactEx;
                    }
                }
            }
        }

        if ($maintDetail !== null) {
            $newTotalPaid = $alreadyPaid + $transferAmount;
            $maintReason = preg_replace('/^(?:Sân\s+)+/iu', 'Sân ', trim((string)($maintDetail['reason'] ?? 'Sân đang bảo trì'))) ?? 'Sân đang bảo trì';
            $hasMaintCols = db_table_has_column($pdo, 'bookings', 'maintenance_affected');
            $hasRefundCols = function_exists('refund_has_columns') && refund_has_columns($pdo);
            $updMaintSql = "
                UPDATE bookings
                SET status = 'Đã hủy',
                    payment_status = 'Chờ hoàn cọc 100%',
                    paid_amount = ?,
                    transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?,
                    remaining_amount = 0,
                    refund_amount = ?,
                    cancel_policy_applied = 'maintenance',
                    " . ($hasRefundCols ? "refund_status = 'pending', refund_requested_at = NOW()," : "") . "
                    " . ($hasMaintCols ? "maintenance_affected = 1, maintenance_reason = ?," : "") . "
                    note = CONCAT(IFNULL(note, ''), ?)
                WHERE id = ?
            ";
            $mNote = " [Webhook nhận " . number_format($transferAmount, 0, ',', '.') . "đ khi sân bảo trì ({$maintReason}) - Chờ hoàn 100%]";
            $mParams = [$newTotalPaid, $transferAmount, $newTotalPaid];
            if ($hasMaintCols) {
                $mParams[] = mb_substr($maintReason, 0, 250);
            }
            $mParams[] = $mNote;
            $mParams[] = (int)$booking['id'];
            $pdo->prepare($updMaintSql)->execute($mParams);

            if (!$isMaintAutoCancelled) {
                restore_booking_resources_on_cancel($pdo, $booking, false);
            }

            $matchStatus    = 'unmatched';
            $matchedCode    = null;
            $expectedAmount = $targetDep;
            $discrepancy    = ($targetDep > 0) ? ($transferAmount - $targetDep) : 0;
            $mismatchReason = "Chờ hoàn 100% do bảo trì ({$maintReason})";
            $auditAction    = 'WEBHOOK_MAINTENANCE_REFUND';
            $newAuditVal    = "Nhận " . number_format($transferAmount, 0, ',', '.') . "đ cho đơn #{$bCode} khi sân bảo trì -> Chờ hoàn cọc 100%";
        } elseif ($lateHandledAsRefund) {
            // Đã xử lý chuyển sang Chờ hoàn cọc 100% ở nhánh late payment candidate
        } elseif ($isCancelledOrClosed) {
            $matchStatus    = 'unmatched';
            $matchedCode    = null;
            $expectedAmount = 0;
            $discrepancy    = $transferAmount;
            $mismatchReason = 'Khách chuyển khoản cho đơn đã bị hủy/quá hạn — cần đối soát hoàn tiền';
            $auditAction    = 'WEBHOOK_UNMATCHED';
            $newAuditVal    = "Nhận " . number_format($transferAmount, 0, ',', '.') . "đ cho đơn đã hủy/quá hạn #{$bCode}";
        } elseif (!in_array($pStatus, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%'], true) && stripos($pStatus, 'Đã cọc') === false) {
            $expectedAmount  = $targetDep;
            $remainingNeeded = max(0, $targetDep - $alreadyPaid);
            $newTotalPaid    = $alreadyPaid + $transferAmount;

            if ($newTotalPaid < $targetDep) {
                $updB = $pdo->prepare("UPDATE bookings SET paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?, remaining_amount = GREATEST(0, total_price - ?) WHERE id = ?");
                $updB->execute([$newTotalPaid, $transferAmount, $newTotalPaid, (int)$booking['id']]);

                $matchStatus    = 'underpaid';
                $matchedCode    = $bCode;
                $discrepancy    = $transferAmount - $remainingNeeded;
                $mismatchReason = "Chuyển thiếu tiền cọc (Nhận " . number_format($newTotalPaid, 0, ',', '.') . "đ / Cần " . number_format($targetDep, 0, ',', '.') . "đ)";
                $auditAction    = 'WEBHOOK_UNDERPAID';
                $newAuditVal    = $mismatchReason;
            } elseif ($newTotalPaid === $targetDep || ($totalPrice > 0 && $newTotalPaid === $totalPrice)) {
                $depLabel     = booking_deposit_label($booking);
                $newPayStatus = ($totalPrice > 0 && $newTotalPaid >= $totalPrice) ? 'Đã thanh toán đủ' : $depLabel;
                $newStatus    = in_array($bStatus, ['Chờ duyệt cọc', 'Giữ chỗ'], true) ? 'Đã xác nhận' : $bStatus;
                $updB = $pdo->prepare("UPDATE bookings SET status = ?, payment_status = ?, payment_method = 'VietQR SePay (Webhook)', paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?, remaining_amount = GREATEST(0, total_price - ?) WHERE id = ?");
                $updB->execute([$newStatus, $newPayStatus, $newTotalPaid, $transferAmount, $newTotalPaid, (int)$booking['id']]);

                if ($alreadyPaid > 0) {
                    $pdo->prepare("UPDATE bank_transactions SET match_status = 'resolved', resolved_at = NOW(), resolved_note = 'Tự động gộp đủ cọc từ giao dịch bù' WHERE (detected_booking_code = ? OR matched_booking_code = ?) AND match_status = 'underpaid'")
                        ->execute([$bCode, $bCode]);
                }

                $matchStatus    = 'matched';
                $matchedCode    = $bCode;
                $expectedAmount = ($totalPrice > 0 && $newTotalPaid === $totalPrice) ? $totalPrice : $targetDep;
                $discrepancy    = 0;
                $mismatchReason = null;
                $resolvedAt     = date('Y-m-d H:i:s');
                $auditAction    = 'WEBHOOK_MATCH';
                $newAuditVal    = "Khớp đủ " . number_format($newTotalPaid, 0, ',', '.') . "đ ({$newPayStatus})";
                $pendingPaidLedger = [$bCode, $newTotalPaid, $targetDep, $referenceCode, $content, $sepayTxId];
                award_booking_loyalty_points($pdo, $booking);
            } else {
                $depLabel     = booking_deposit_label($booking);
                $newPayStatus = ($totalPrice > 0 && $newTotalPaid >= $totalPrice) ? 'Đã thanh toán đủ' : $depLabel;
                $newRem       = ($totalPrice > 0 && $newTotalPaid >= $totalPrice) ? 0 : max(0, $totalPrice - $newTotalPaid);
                $updB = $pdo->prepare("UPDATE bookings SET status = IF(status IN ('Đang đá', 'completed', 'Hoàn thành'), status, 'Đã xác nhận'), payment_status = ?, payment_method = 'VietQR SePay (Webhook)', paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?, remaining_amount = ? WHERE id = ?");
                $updB->execute([$newPayStatus, $newTotalPaid, $transferAmount, $newRem, (int)$booking['id']]);

                if ($alreadyPaid > 0) {
                    $pdo->prepare("UPDATE bank_transactions SET match_status = 'resolved', resolved_at = NOW(), resolved_note = 'Tự động gộp đủ cọc từ giao dịch bù' WHERE (detected_booking_code = ? OR matched_booking_code = ?) AND match_status = 'underpaid'")
                        ->execute([$bCode, $bCode]);
                }

                $baseCompare    = ($totalPrice > 0 && $newTotalPaid > $totalPrice) ? $totalPrice : $targetDep;
                $matchStatus    = 'overpaid';
                $matchedCode    = $bCode;
                $discrepancy    = $newTotalPaid - $baseCompare;
                $mismatchReason = "Chuyển thừa " . number_format($discrepancy, 0, ',', '.') . "đ so với mức quy định";
                $auditAction    = 'WEBHOOK_OVERPAID';
                $newAuditVal    = "Nhận " . number_format($newTotalPaid, 0, ',', '.') . "đ ({$newPayStatus}) - {$mismatchReason}";
                $pendingPaidLedger = [$bCode, $newTotalPaid, $targetDep, $referenceCode, $content, $sepayTxId];
                award_booking_loyalty_points($pdo, $booking);
            }
        } elseif ($pStatus === 'Đã cọc 30%' || $pStatus === 'Đã cọc 60%' || stripos($pStatus, 'Đã cọc') !== false) {
            $paidBase     = max($alreadyPaid, $targetDep);
            $expectedRem  = max(0, (int)($booking['remaining_amount'] ?? max(0, $totalPrice - $paidBase)));
            $newTotalPaid = $paidBase + $transferAmount;
            $expectedAmount = $expectedRem;

            if ($expectedRem > 0 && $transferAmount === $expectedRem) {
                $updB = $pdo->prepare("UPDATE bookings SET status = IF(status IN ('Chờ duyệt cọc', 'Giữ chỗ'), 'Đã xác nhận', status), payment_status = 'Đã thanh toán 100%', payment_method = 'VietQR SePay (Webhook)', paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?, remaining_amount = 0 WHERE id = ?");
                $updB->execute([$newTotalPaid, $transferAmount, (int)$booking['id']]);

                $matchStatus    = 'matched';
                $matchedCode    = $bCode;
                $discrepancy    = 0;
                $mismatchReason = null;
                $resolvedAt     = date('Y-m-d H:i:s');
                $auditAction    = 'WEBHOOK_MATCH';
                $newAuditVal    = "Khớp đủ phần còn lại " . number_format($transferAmount, 0, ',', '.') . "đ (Đã thanh toán 100%)";
                award_booking_loyalty_points($pdo, $booking);
            } elseif ($expectedRem > 0 && $transferAmount < $expectedRem) {
                $updB = $pdo->prepare("UPDATE bookings SET paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?, remaining_amount = GREATEST(0, total_price - ?) WHERE id = ?");
                $updB->execute([$newTotalPaid, $transferAmount, $newTotalPaid, (int)$booking['id']]);

                $matchStatus    = 'underpaid';
                $matchedCode    = $bCode;
                $discrepancy    = $transferAmount - $expectedRem;
                $mismatchReason = "Chuyển thiếu phần tiền còn lại (Nhận " . number_format($transferAmount, 0, ',', '.') . "đ / Cần " . number_format($expectedRem, 0, ',', '.') . "đ)";
                $auditAction    = 'WEBHOOK_UNDERPAID';
                $newAuditVal    = $mismatchReason;
            } elseif ($expectedRem === 0) {
                $updB = $pdo->prepare("UPDATE bookings SET paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ? WHERE id = ?");
                $updB->execute([$newTotalPaid, $transferAmount, (int)$booking['id']]);

                $matchStatus    = 'overpaid';
                $matchedCode    = $bCode;
                $discrepancy    = $transferAmount;
                $mismatchReason = 'Đơn đã thu đủ trước đó, phát sinh tiền thừa (' . number_format($transferAmount, 0, ',', '.') . 'đ)';
                $auditAction    = 'WEBHOOK_OVERPAID';
                $newAuditVal    = $mismatchReason;
            } else {
                $updB = $pdo->prepare("UPDATE bookings SET payment_status = 'Đã thanh toán 100%', payment_method = 'VietQR SePay (Webhook)', paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ?, remaining_amount = 0 WHERE id = ?");
                $updB->execute([$newTotalPaid, $transferAmount, (int)$booking['id']]);
                award_booking_loyalty_points($pdo, $booking);

                $matchStatus    = 'overpaid';
                $matchedCode    = $bCode;
                $discrepancy    = $transferAmount - $expectedRem;
                $mismatchReason = "Chuyển thừa " . number_format($transferAmount - $expectedRem, 0, ',', '.') . "đ so với phần còn lại";
                $auditAction    = 'WEBHOOK_OVERPAID';
                $newAuditVal    = $mismatchReason;
            }
        } else {
            $paidBase = max($alreadyPaid, $totalPrice);
            $newTotalPaid = $paidBase + $transferAmount;
            $updB = $pdo->prepare("UPDATE bookings SET paid_amount = ?, transfer_paid_amount = COALESCE(transfer_paid_amount, 0) + ? WHERE id = ?");
            $updB->execute([$newTotalPaid, $transferAmount, (int)$booking['id']]);

            $matchStatus    = 'overpaid';
            $matchedCode    = $bCode;
            $expectedAmount = 0;
            $discrepancy    = $transferAmount;
            $mismatchReason = 'Đơn đã thu đủ trước đó, phát sinh tiền thừa (' . number_format($transferAmount, 0, ',', '.') . 'đ)';
            $auditAction    = 'WEBHOOK_OVERPAID';
            $newAuditVal    = $mismatchReason;
        }
    }

    $hasBankExtCols = db_table_has_column($pdo, 'bank_transactions', 'original_booking_code');
    if ($hasBankExtCols) {
        $insTx = $pdo->prepare("INSERT INTO bank_transactions (sepay_tx_id, tx_fingerprint, gateway, raw_gateway_env, account_number, reference_code, transaction_content, detected_booking_code, matched_booking_code, original_booking_code, transfer_amount, expected_amount, discrepancy_amount, match_status, mismatch_reason, raw_payload, transaction_date, resolved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $insTx->execute([
            $sepayTxId !== '' ? substr($sepayTxId, 0, 80) : null,
            $txFingerprint,
            $gateway,
            $webhookSource,
            $accountNumber !== '' ? substr($accountNumber, 0, 50) : null,
            $referenceCode !== '' ? substr($referenceCode, 0, 100) : null,
            $content !== '' ? $content : ($explicitCode !== '' ? $explicitCode : '[Không có nội dung CK]'),
            $foundCode !== '' ? $foundCode : null,
            $matchedCode,
            $originalBookCode,
            $transferAmount,
            $expectedAmount,
            $discrepancy,
            $matchStatus,
            $mismatchReason,
            $rawPayload !== '' ? $rawPayload : json_encode($payload, JSON_UNESCAPED_UNICODE),
            $txDateDb,
            $resolvedAt
        ]);
    } else {
        $insTx = $pdo->prepare("INSERT INTO bank_transactions (sepay_tx_id, tx_fingerprint, gateway, reference_code, transaction_content, detected_booking_code, matched_booking_code, transfer_amount, expected_amount, discrepancy_amount, match_status, mismatch_reason, raw_payload, transaction_date, resolved_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $insTx->execute([
            $sepayTxId !== '' ? substr($sepayTxId, 0, 80) : null,
            $txFingerprint,
            $gateway,
            $referenceCode !== '' ? substr($referenceCode, 0, 100) : null,
            $content !== '' ? $content : ($explicitCode !== '' ? $explicitCode : '[Không có nội dung CK]'),
            $foundCode !== '' ? $foundCode : null,
            $matchedCode,
            $transferAmount,
            $expectedAmount,
            $discrepancy,
            $matchStatus,
            $mismatchReason,
            $rawPayload !== '' ? $rawPayload : json_encode($payload, JSON_UNESCAPED_UNICODE),
            $txDateDb,
            $resolvedAt
        ]);
    }
    $txRowId = (int)$pdo->lastInsertId();

    $pdo->commit();

    if (is_array($pendingPaidLedger)) {
        $recordPaidLedger(...$pendingPaidLedger);
    }

    $isSandboxSource = ($webhookSource === 'sandbox');
    $auditActorName = $isSandboxSource ? 'SePay Webhook (Sandbox)' : 'SePay Webhook';
    $auditCustSuffix = '';
    if ($booking) {
        $bPhone = normalize_phone((string)($booking['phone'] ?? '')) ?: trim((string)($booking['phone'] ?? ''));
        $bCust = trim((string)($booking['customer_name'] ?? ''));
        if ($bPhone !== '') {
            $auditCustSuffix = $bCust !== '' ? " - Khách: {$bCust} ({$bPhone})" : " - Khách: ({$bPhone})";
        }
    }
    $auditValOut = ($isSandboxSource ? '[SANDBOX] ' : '') . $newAuditVal . $auditCustSuffix;

    write_audit_log(
        $pdo,
        $auditAction,
        $matchedCode ?? ($foundCode !== '' ? $foundCode : null),
        $oldAuditVal,
        $auditValOut,
        ['id' => null, 'full_name' => $auditActorName, 'role' => 'system']
    );

    // Gửi Telegram & Thông báo khách khi biến động số dư VietQR
    $escCode = tg_escape($matchedCode ?? '');
    $escContent = tg_escape($content);
    $escReason = tg_escape($mismatchReason ?: $content);
    $escStatus = tg_escape($matchStatus);
    $tgSandboxTag = $isSandboxSource ? ' 🧪 [SANDBOX]' : '';
    if ($matchStatus === 'matched') {
        $tgMsg = "💰 <b>TIỀN VỀ TÀI KHOẢN (VIETQR KHỚP ĐƠN){$tgSandboxTag}</b>\n"
               . "• Đơn: <code>{$escCode}</code>\n"
               . "• Số tiền: <b>+" . number_format($transferAmount, 0, ',', '.') . " đ</b>\n"
               . "• Nội dung: <i>{$escContent}</i>\n"
               . "• Trạng thái: <b>{$escStatus}</b>";
        send_telegram_notification($tgMsg, 'new_booking', $pdo);

        if ($booking) {
            send_customer_notification_deferred($pdo, 'booking_confirm', [
                'booking_id'       => (int)$booking['id'],
                'booking_code'     => $matchedCode,
                'code'             => $matchedCode,
                'customer_name'    => (string)($booking['customer_name'] ?? ''),
                'phone'            => (string)($booking['phone'] ?? ''),
                'pitch_name'       => (string)($booking['pitch_id'] ?? ''),
                'date'             => date('d/m/Y', strtotime((string)($booking['booking_date'] ?? date('Y-m-d')))),
                'slot_time'        => (string)($booking['slot_time'] ?? ''),
                'total_price'      => (int)($booking['total_price'] ?? 0),
                'deposit_amount'   => (int)($booking['deposit_amount'] ?? 0),
                'remaining_amount' => (int)($booking['remaining_amount'] ?? 0)
            ]);
        }
    } elseif ($matchStatus === 'overpaid') {
        $tgMsg = "⚠️ <b>VIETQR CHUYỂN THỪA TIỀN{$tgSandboxTag}</b>\n"
               . "• Đơn: <code>{$escCode}</code>\n"
               . "• Số tiền: <b>+" . number_format($transferAmount, 0, ',', '.') . " đ</b>\n"
               . "• Ghi chú: <i>" . $escReason . "</i>";
        send_telegram_notification($tgMsg, 'unmatched_tx', $pdo);
    } elseif ($matchStatus === 'underpaid') {
        $tgMsg = "⚠️ <b>VIETQR CHUYỂN THIẾU TIỀN{$tgSandboxTag}</b>\n"
               . "• Đơn: <code>{$escCode}</code>\n"
               . "• Đã nhận: <b>+" . number_format($transferAmount, 0, ',', '.') . " đ</b> (Còn thiếu: " . number_format(abs($discrepancy), 0, ',', '.') . " đ)\n"
               . "• Nội dung: <i>{$escContent}</i>";
        send_telegram_notification($tgMsg, 'unmatched_tx', $pdo);
    } else {
        $tgMsg = "🚨 <b>GIAO DỊCH VIETQR CHƯA KHỚP ĐƠN{$tgSandboxTag}</b>\n"
               . "• Số tiền: <b>+" . number_format($transferAmount, 0, ',', '.') . " đ</b>\n"
               . "• Nội dung CK: <i>{$escContent}</i>\n"
               . "• Lý do: <i>" . tg_escape($mismatchReason ?: 'Không xác định') . "</i>";
        send_telegram_notification($tgMsg, 'unmatched_tx', $pdo);
    }

    error_log("[SEPAY WEBHOOK] env={$webhookSource} status={$matchStatus} | code={$foundCode} | amount={$transferAmount}");

    header('Content-Type: application/json; charset=utf-8');
    http_response_code(200);
    echo json_encode([
        'success'            => true,
        'env'                => $webhookSource,
        'tx_id'              => $txRowId,
        'match_status'       => $matchStatus,
        'code'               => $foundCode,
        'matched_code'       => $matchedCode,
        'transfer_amount'    => $transferAmount,
        'expected_amount'    => $expectedAmount,
        'discrepancy_amount' => $discrepancy,
        'mismatch_reason'    => $mismatchReason,
        'message'            => 'SePay Webhook processed successfully'
    ], JSON_UNESCAPED_UNICODE);
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $sqlState = $e instanceof PDOException ? (string)$e->getCode() : '';
    $driverCode = ($e instanceof PDOException && isset($e->errorInfo[1])) ? (int)$e->errorInfo[1] : 0;
    if ($sqlState === '23000' || $driverCode === 1062) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(200);
        echo json_encode([
            'success'    => true,
            'idempotent' => true,
            'duplicate'  => true,
            'message'    => 'Giao dịch đã được ghi nhận trước đó (idempotent)'
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    error_log("[SEPAY WEBHOOK DB ERROR] " . $e->getMessage());
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode([
        'success'  => false,
        'message'  => 'Lỗi xử lý webhook đối soát giao dịch.',
        'ref_code' => 'ERR_WEBHOOK_DB'
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
