<?php

require_once __DIR__ . '/sepay_helper.php';
require_once __DIR__ . '/notification_helper.php';
require_once __DIR__ . '/services/booking_conflict_helper.php';
require_once __DIR__ . '/services/cancellation_helper.php';

secure_session_start();
$pdo = getDBConnection(false);

$code = sanitize_string($_GET['code'] ?? '', 40);

if (empty($code)) {
    json_response([
        'success'  => false,
        'message'  => 'Mã đơn không hợp lệ.',
        'ref_code' => 'ERR_INVALID_CODE'
    ], 400);
}

try {
    $booking = null;
    $inBuffer = false;
    $holdSecondsLeft = null;
    $expTs = false;
    $holdMinutesCfg = 10;
    $releaseBufferMinutes = 2;
    if ($pdo) {
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? OR REPLACE(code, '-', '') = ? LIMIT 1");
        $cleanCode = str_replace('-', '', strtoupper($code));
        $stmt->execute([$code, $cleanCode]);
        $booking = $stmt->fetch();

        if ($booking) {
            $authUser = get_authenticated_user($pdo);
            $sessionCodes = $_SESSION['owned_booking_codes'] ?? [];
            if (!is_array($sessionCodes)) {
                $sessionCodes = [];
            }
            $isOwnerBySession = in_array($booking['code'], $sessionCodes, true) || in_array(str_replace('-', '', strtoupper($booking['code'])), $sessionCodes, true);
            $isOwnerByUser = ($authUser && (int)$authUser['id'] === (int)($booking['user_id'] ?? 0));
            $isOperator = is_portal_operator($authUser);

            if (!$isOwnerBySession && !$isOwnerByUser && !$isOperator) {
                json_response([
                    'success'  => false,
                    'message'  => 'Bạn không có quyền tra cứu đơn đặt sân này.',
                    'ref_code' => 'ERR_FORBIDDEN'
                ], 403);
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            $sysSettings = function_exists('get_system_settings_map') ? get_system_settings_map($pdo) : [];
            $holdMinutesCfg = max(1, min(120, (int)($sysSettings['hold_minutes'] ?? 10)));
            $releaseBufferMinutes = max(0, min(30, (int)($sysSettings['release_buffer_minutes'] ?? 2)));

            $depositAmt = max(0, (int)($booking['deposit_amount'] ?? 0));
            $paidAmt    = max(0, (int)($booking['paid_amount'] ?? 0));
            $payStatus  = (string)($booking['payment_status'] ?? '');
            $bStatus    = (string)($booking['status'] ?? '');
            $nowTs      = time();
            $expTs      = !empty($booking['expires_at']) ? strtotime((string)$booking['expires_at']) : false;
            $holdSecondsLeft = ($expTs !== false) ? max(0, $expTs - $nowTs) : null;

            $isPaidByStatus = in_array($payStatus, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%'], true) || (stripos($payStatus, 'Đã cọc') !== false);
            $isPaidByAmount = ($depositAmt > 0 && $paidAmt >= $depositAmt);
            $isCancelledOrExpiredStatus = (
                $bStatus === 'Đã hủy' ||
                $bStatus === 'Khách chưa đến' ||
                in_array($payStatus, ['Đã hủy', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Tịch thu cọc 30%', 'Phạt 50% cọc', 'Bảo lưu cọc 30%'], true)
            );
            $isPastHold = (
                $expTs !== false &&
                ($expTs + ($releaseBufferMinutes * 60)) <= $nowTs &&
                $paidAmt <= 0 &&
                !$isPaidByStatus
            );
            $inBuffer = (
                $expTs !== false &&
                $expTs <= $nowTs &&
                $nowTs < ($expTs + ($releaseBufferMinutes * 60)) &&
                $paidAmt <= 0 &&
                !$isPaidByStatus &&
                !$isCancelledOrExpiredStatus
            );
            $isUnderpaidPastHold = (
                $expTs !== false &&
                $expTs <= $nowTs &&
                $paidAmt > 0 &&
                $depositAmt > 0 &&
                $paidAmt < $depositAmt &&
                !$isCancelledOrExpiredStatus &&
                !$isPaidByStatus
            );

            if ($isCancelledOrExpiredStatus || $isPastHold) {
                $releasedNow = false;
                $stillExpired = $isCancelledOrExpiredStatus;
                if (!$isCancelledOrExpiredStatus && $isPastHold && $paidAmt <= 0) {
                    $pdo->beginTransaction();
                    try {
                        $lockExpStmt = $pdo->prepare("SELECT * FROM bookings WHERE id = ? LIMIT 1 FOR UPDATE");
                        $lockExpStmt->execute([(int)$booking['id']]);
                        $freshExp = $lockExpStmt->fetch(PDO::FETCH_ASSOC);
                        $freshExpTs = ($freshExp && !empty($freshExp['expires_at'])) ? strtotime((string)$freshExp['expires_at']) : false;
                        $freshStillPastBuffer = ($freshExpTs !== false && ($freshExpTs + ($releaseBufferMinutes * 60)) <= time());
                        if ($freshExp && in_array((string)$freshExp['status'], ['Đã hủy', 'Khách chưa đến'], true)) {
                            $stillExpired = true;
                            $payStatus = (string)($freshExp['payment_status'] ?? 'Đã hủy');
                            $bStatus = (string)$freshExp['status'];
                        } elseif ($freshExp && $freshStillPastBuffer && (int)($freshExp['paid_amount'] ?? 0) <= 0) {
                            $hasIdem = db_table_has_column($pdo, 'bookings', 'idempotency_key');
                            $updExpSql = "UPDATE bookings SET status = 'Đã hủy', payment_status = 'Đã hủy', remaining_amount = 0, refund_amount = 0, cancel_policy_applied = 'auto_expired'" . ($hasIdem ? ", idempotency_key = NULL" : "") . ", note = CONCAT(IFNULL(note, ''), ' [Tự động hủy & nhả sân do hết thời gian giữ chỗ]') WHERE id = ?";
                            $pdo->prepare($updExpSql)->execute([(int)$freshExp['id']]);
                            restore_booking_resources_on_cancel($pdo, $freshExp, false);
                            $releasedNow = true;
                            $stillExpired = true;
                            $payStatus = 'Đã hủy';
                            $bStatus = 'Đã hủy';
                        } elseif ($freshExp) {
                            $booking = $freshExp;
                            $expTs = $freshExpTs;
                            $holdSecondsLeft = ($expTs !== false) ? max(0, $expTs - time()) : null;
                            $inBuffer = ($expTs !== false && $expTs <= time() && time() < ($expTs + ($releaseBufferMinutes * 60)));
                        }
                        $pdo->commit();
                        if ($releasedNow) {
                            $sysActor = ['id' => null, 'full_name' => 'Hệ thống (Check Payment)', 'role' => 'system'];
                            write_audit_log($pdo, 'AUTO_CANCEL_EXPIRED', (string)$freshExp['code'], ($freshExp['status'] ?? '') . ' (' . ($freshExp['payment_status'] ?? '') . ')', 'Đã hủy (Hết hạn giữ chỗ qua check_payment)', $sysActor);
                            trigger_waitlist_notification($pdo, (string)$freshExp['pitch_id'], (string)$freshExp['booking_date'], (string)$freshExp['slot_id'], (string)($freshExp['slot_time'] ?? ''), $sysActor, (string)$freshExp['code']);
                        }
                    } catch (Throwable $expEx) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        error_log('[CHECK_PAYMENT AUTO RELEASE WARN] ' . $expEx->getMessage());
                    }
                }
                if ($stillExpired) {
                    json_response([
                        'success'        => true,
                        'paid'           => false,
                        'expired'        => true,
                        'isExpired'      => true,
                        'released'       => $releasedNow,
                        'code'           => $booking['code'],
                        'status'         => $bStatus,
                        'payment_status' => $payStatus,
                        'paidAmount'     => $paidAmt,
                        'expectedAmount' => $depositAmt,
                        'message'        => 'Đơn đặt sân đã quá hạn giữ chỗ và được tự động nhả sân trống.'
                    ]);
                }
            }

            if ($isPaidByStatus || $isPaidByAmount) {
                json_response([
                    'success'        => true,
                    'paid'           => true,
                    'code'           => $booking['code'],
                    'payment_status' => $payStatus,
                    'paidAmount'     => max($paidAmt, $depositAmt),
                    'expectedAmount' => $depositAmt,
                    'message'        => 'Đơn đã được xác nhận thanh toán'
                ]);
            }
        }

        if (!$booking) {
            json_response([
                'success'  => false,
                'message'  => 'Không tìm thấy đơn đặt sân tương ứng.',
                'ref_code' => 'ERR_NOT_FOUND'
            ], 404);
        }
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $expectedAmount = $booking ? (int)$booking['deposit_amount'] : get_expected_deposit_amount($pdo, $code);

    $result = ['paid' => false, 'message' => 'Chưa nhận được giao dịch chuyển khoản'];
    if ($expectedAmount > 0) {
        try {
            $result = verify_sepay_payment($code, $expectedAmount);
        } catch (Throwable $sEx) {
            error_log("[SEPAY VERIFY WARN] " . $sEx->getMessage());
            $result = ['paid' => false, 'message' => 'Hệ thống SePay đang bận, vui lòng thử lại sau'];
        }
    }
    $receivedAmount = (int)($result['transaction']['amount'] ?? 0);

    if (!empty($result['paid']) && $expectedAmount > 0 && $receivedAmount >= $expectedAmount) {
        $targetAmount = $receivedAmount > 0 ? $receivedAmount : $expectedAmount;
        $newPaid = $booking ? max((int)($booking['paid_amount'] ?? 0), $targetAmount) : $targetAmount;
        $newPaymentStatus = 'Đã cọc 30%';
        if ($pdo && $booking) {
            $justConfirmed = false;
            $notifyTxAmount = 0;
            $notifyTxContent = '';
            try {
                $pdo->beginTransaction();
                $lockStmt = $pdo->prepare("SELECT id, user_id, code, status, payment_status, total_price, deposit_amount, paid_amount, weeks_count, booking_mode FROM bookings WHERE id = ? FOR UPDATE");
                $lockStmt->execute([(int)$booking['id']]);
                $freshBooking = $lockStmt->fetch();
                if ($freshBooking) {
                    $freshStatus = (string)($freshBooking['status'] ?? '');
                    $freshPayStatus = (string)($freshBooking['payment_status'] ?? '');
                    $currentPaid = max(0, (int)($freshBooking['paid_amount'] ?? 0));
                    $freshDeposit = max(0, (int)($freshBooking['deposit_amount'] ?? 0));

                    if ($freshStatus === 'Đã hủy' || $freshStatus === 'Khách chưa đến') {
                        $pdo->rollBack();
                        json_response([
                            'success'        => true,
                            'paid'           => false,
                            'expired'        => true,
                            'code'           => $freshBooking['code'],
                            'payment_status' => $freshPayStatus,
                            'paidAmount'     => $currentPaid,
                            'expectedAmount' => $freshDeposit,
                            'message'        => 'Đơn đặt sân đã quá hạn giữ chỗ hoặc đã bị hủy.'
                        ]);
                    }

                    if (function_exists('get_booking_maintenance_detail') && get_booking_maintenance_detail($pdo, $booking) !== null) {
                        $pdo->rollBack();
                        json_response([
                            'success'             => true,
                            'paid'                => false,
                            'maintenanceAffected' => true,
                            'code'                => $freshBooking['code'],
                            'payment_status'      => $freshPayStatus,
                            'paidAmount'          => $currentPaid,
                            'expectedAmount'      => $freshDeposit,
                            'message'             => 'Sân bóng đang bảo trì, giao dịch sẽ được đưa vào hàng đợi hoàn 100%.'
                        ]);
                    }

                    $alreadyConfirmed = in_array($freshPayStatus, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%'], true)
                        || (stripos($freshPayStatus, 'Đã cọc') !== false)
                        || ($freshDeposit > 0 && $currentPaid >= $freshDeposit);

                    if ($alreadyConfirmed) {
                        $newPaid = $currentPaid;
                        $newPaymentStatus = $freshPayStatus;
                    } else {
                        $txInfo = is_array($result['transaction'] ?? null) ? $result['transaction'] : [];
                        $txSepayId = trim((string)($txInfo['id'] ?? $txInfo['transaction_id'] ?? $txInfo['tx_id'] ?? ''));
                        $txRef     = trim((string)($txInfo['reference'] ?? $txInfo['reference_code'] ?? $txInfo['reference_number'] ?? $txInfo['referenceCode'] ?? ''));
                        $txContent = trim((string)($txInfo['content'] ?? $txInfo['transaction_content'] ?? $freshBooking['code']));
                        $txDateRaw = trim((string)($txInfo['date'] ?? $txInfo['paid_at'] ?? $txInfo['transaction_date'] ?? ''));
                        $txDateTs  = $txDateRaw !== '' ? strtotime($txDateRaw) : false;
                        $txDateDb  = $txDateTs ? date('Y-m-d H:i:s', $txDateTs) : date('Y-m-d H:i:s');
                        $txAmount  = $receivedAmount > 0 ? $receivedAmount : $expectedAmount;
                        $txFingerprint = hash(
                            'sha256',
                            $txSepayId !== ''
                                ? "ID:{$txSepayId}"
                                : ($txRef !== ''
                                    ? "REF:{$txRef}|AMT:{$txAmount}"
                                    : "AMT:{$txAmount}|CNT:{$txContent}|DT:{$txDateDb}")
                        );
                        $refFingerprint = ($txRef !== '')
                            ? hash('sha256', "REF:{$txRef}|AMT:{$txAmount}")
                            : '';
                        $dupTxStmt = $pdo->prepare("
                            SELECT id FROM bank_transactions
                            WHERE (? != '' AND sepay_tx_id = ?)
                               OR tx_fingerprint = ?
                               OR (? != '' AND tx_fingerprint = ?)
                               OR (? != '' AND reference_code = ? AND transfer_amount = ? AND matched_booking_code IS NOT NULL)
                            LIMIT 1 FOR UPDATE
                        ");
                        $dupTxStmt->execute([$txSepayId, $txSepayId, $txFingerprint, $refFingerprint, $refFingerprint, $txRef, $txRef, $txAmount]);
                        if (!$dupTxStmt->fetchColumn()) {
                            $matchStatusTx = ($txAmount > $expectedAmount) ? 'overpaid' : 'matched';
                            $insTx = $pdo->prepare("
                                INSERT IGNORE INTO bank_transactions
                                    (sepay_tx_id, tx_fingerprint, reference_code, transaction_content, detected_booking_code, matched_booking_code, transfer_amount, expected_amount, match_status, transaction_date, created_at, resolved_at)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                            ");
                            $insTx->execute([
                                $txSepayId !== '' ? substr($txSepayId, 0, 80) : null,
                                $txFingerprint,
                                $txRef !== '' ? substr($txRef, 0, 100) : null,
                                $txContent !== '' ? $txContent : $freshBooking['code'],
                                $freshBooking['code'],
                                $freshBooking['code'],
                                $txAmount,
                                $expectedAmount,
                                $matchStatusTx,
                                $txDateDb
                            ]);
                        }

                        $targetAmount = $receivedAmount > 0 ? $receivedAmount : $expectedAmount;
                        $newPaid = max($currentPaid, $targetAmount);
                        $remainingAmount = max(0, (int)($freshBooking['total_price'] ?? 0) - $newPaid);
                        $depLabel = function_exists('booking_deposit_label') ? booking_deposit_label($freshBooking) : 'Đã cọc 30%';
                        $newPaymentStatus = ($remainingAmount <= 0) ? 'Đã thanh toán đủ' : $depLabel;
                        $newStatus = in_array($freshStatus, ['Chờ duyệt cọc', 'Giữ chỗ'], true) ? 'Đã xác nhận' : $freshStatus;
                        $updateStmt = $pdo->prepare("UPDATE bookings SET status = ?, payment_status = ?, payment_method = 'VietQR SePay (Tự động)', paid_amount = ?, transfer_paid_amount = GREATEST(COALESCE(transfer_paid_amount, 0), ?), remaining_amount = GREATEST(0, total_price - ?) WHERE id = ?");
                        $updateStmt->execute([$newStatus, $newPaymentStatus, $newPaid, $newPaid, $newPaid, (int)$freshBooking['id']]);
                        award_booking_loyalty_points($pdo, $freshBooking);
                        $justConfirmed = true;
                        $notifyTxAmount = $txAmount;
                        $notifyTxContent = $txContent;
                    }
                }
                $pdo->commit();
                $result['payment_status'] = $newPaymentStatus;
                if ($justConfirmed && function_exists('send_telegram_notification')) {
                    $tgMsg = "💰 <b>TIỀN VỀ TÀI KHOẢN (VIETQR TỰ ĐỘNG)</b>\n"
                           . "• Đơn: <code>" . tg_escape($freshBooking['code']) . "</code>\n"
                           . "• Khách: <b>" . tg_escape($booking['customer_name'] ?? '') . "</b>\n"
                           . "• Số tiền: <b>+" . number_format($notifyTxAmount, 0, ',', '.') . " đ</b>\n"
                           . "• Nội dung: <i>" . tg_escape($notifyTxContent) . "</i>\n"
                           . "• Trạng thái: <b>" . tg_escape($newPaymentStatus) . "</b>";
                    send_telegram_notification($tgMsg, 'payment', $pdo);
                }
            } catch (Throwable $updEx) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log("[CHECK PAYMENT UPDATE WARN] " . $updEx->getMessage());
            }
        }
        $result['code'] = $booking['code'] ?? $code;
        $result['paidAmount'] = $newPaid;
        $result['expectedAmount'] = $expectedAmount;
        json_response($result);
    }

    $currentPaid = $booking ? max(0, (int)($booking['paid_amount'] ?? 0)) : 0;
    $isUnderpaid = ($currentPaid > 0 && $expectedAmount > 0 && $currentPaid < $expectedAmount);
    $remainingDeposit = $isUnderpaid ? max(0, $expectedAmount - $currentPaid) : max(0, $expectedAmount);
    $holdOverdue = !empty($isUnderpaidPastHold);
    if ($isUnderpaid && $holdOverdue) {
        $defaultMsg = "Đã quá {$holdMinutesCfg} phút giữ chỗ nhưng hệ thống đã ghi nhận bạn chuyển thiếu cọc ("
            . number_format($currentPaid, 0, ',', '.') . 'đ / ' . number_format($expectedAmount, 0, ',', '.')
            . 'đ). Vui lòng chuyển bù ngay ' . number_format($remainingDeposit, 0, ',', '.')
            . 'đ đúng mã đơn hoặc liên hệ hotline để được giữ sân/hoàn tiền.';
    } elseif ($isUnderpaid) {
        $defaultMsg = 'Chuyển thiếu tiền cọc: đã nhận '
            . number_format($currentPaid, 0, ',', '.') . 'đ / ' . number_format($expectedAmount, 0, ',', '.')
            . 'đ (còn thiếu ' . number_format($remainingDeposit, 0, ',', '.') . 'đ).';
    } elseif ($inBuffer) {
        $defaultMsg = 'Đang đồng bộ giao dịch ngân hàng (trong thời gian chờ đối soát)...';
    } else {
        $defaultMsg = $result['message'] ?? 'Chưa nhận được giao dịch chuyển khoản';
    }

    json_response([
        'success'          => true,
        'paid'             => false,
        'inBuffer'         => $inBuffer,
        'holdSecondsLeft'  => $inBuffer ? 0 : $holdSecondsLeft,
        'expiresAt'        => ($expTs !== false ? date('c', $expTs) : null),
        'underpaid'        => $isUnderpaid,
        'holdOverdue'      => $holdOverdue,
        'code'             => $booking['code'] ?? $code,
        'payment_status'   => $booking['payment_status'] ?? 'Chờ thanh toán',
        'paidAmount'       => $currentPaid,
        'expectedAmount'   => $expectedAmount,
        'remainingDeposit' => $remainingDeposit,
        'message'          => $defaultMsg
    ]);
} catch (Throwable $e) {
    error_log("[CHECK PAYMENT ERROR] " . $e->getMessage());
    json_response([
        'success'  => false,
        'message'  => 'Lỗi kiểm tra trạng thái thanh toán.',
        'ref_code' => 'ERR_CHECK_PAYMENT'
    ], 500);
}
