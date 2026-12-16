<?php
// Trợ thủ đánh giá chính sách hủy & cron tự động nhả sân quá hạn cọc

function evaluate_cancellation_policy(array $bookingRow, array $settings = [], ?PDO $pdo = null): array {
    $bookingDate = trim((string)($bookingRow['booking_date'] ?? date('Y-m-d')));
    $slotTime = trim((string)($bookingRow['slot_time'] ?? ''));
    $startTime = '00:00';
    if (preg_match('/(\d{1,2}:\d{2})/', $slotTime, $m)) {
        $parts = explode(':', $m[1]);
        $startTime = sprintf('%02d:%02d', (int)$parts[0], (int)$parts[1]);
    }
    $matchStartStr = $bookingDate . ' ' . $startTime . ':00';
    $matchTs = strtotime($matchStartStr);
    if ($matchTs === false) {
        $matchTs = time();
    }
    $hoursBeforeMatch = round(($matchTs - time()) / 3600.0, 2);

    $refundFullHours = max(1, (int)($settings['refund_full_hours'] ?? 24));
    $refundPartialHours = max(0, min($refundFullHours, (int)($settings['refund_partial_hours'] ?? 4)));

    $paidAmountCol = max(0, (int)($bookingRow['paid_amount'] ?? 0));
    $payStatusCur  = (string)($bookingRow['payment_status'] ?? '');
    $totalPrice    = max(0, (int)($bookingRow['total_price'] ?? 0));
    $depositAmt    = max(0, (int)($bookingRow['deposit_amount'] ?? 0));
    $inferredPaid  = 0;
    if (in_array($payStatusCur, ['Đã thanh toán đủ', 'Đã thanh toán 100%', 'completed', 'paid'], true)) {
        $inferredPaid = $totalPrice;
    } elseif ($payStatusCur === 'Đã cọc 30%' || $payStatusCur === 'Đã cọc 60%' || mb_stripos($payStatusCur, 'Đã cọc') !== false) {
        $inferredPaid = $depositAmt;
    }
    $paidBase = max($paidAmountCol, $inferredPaid);

    $maintDetail = null;
    if (!empty($bookingRow['maintenance_affected'])) {
        $maintDetail = ['reason' => $bookingRow['maintenance_reason'] ?? 'Sân bảo trì'];
    } elseif ($pdo !== null && function_exists('get_booking_maintenance_detail')) {
        $maintDetail = get_booking_maintenance_detail($pdo, $bookingRow);
    }

    if ($paidBase <= 0) {
        $policy = ($maintDetail !== null) ? 'maintenance' : 'unpaid_free_cancel';
        $payStatus = 'Đã hủy';
        $refundAmount = 0;
        $refundStatus = 'none';
    } elseif ($maintDetail !== null) {
        $policy = 'maintenance';
        $payStatus = 'Chờ hoàn cọc 100%';
        $refundAmount = $paidBase;
        $refundStatus = 'pending';
    } elseif ($hoursBeforeMatch >= $refundFullHours) {
        $policy = 'refund_100';
        $payStatus = 'Chờ hoàn cọc 100%';
        $refundAmount = $paidBase;
        $refundStatus = 'pending';
    } elseif ($hoursBeforeMatch >= $refundPartialHours) {
        $policy = 'forfeit_50';
        $payStatus = 'Chờ hoàn cọc 50%';
        $refundAmount = (int)round($paidBase * 0.5);
        $refundStatus = 'pending';
    } else {
        $policy = 'forfeit_100';
        $payStatus = 'Tịch thu cọc 30%';
        $refundAmount = 0;
        $refundStatus = 'none';
    }

    return [
        'policy'               => $policy,
        'payment_status'       => $payStatus,
        'refund_amount'        => $refundAmount,
        'refund_status'        => $refundStatus,
        'paid_base'            => $paidBase,
        'hours_before_match'   => $hoursBeforeMatch,
        'refund_full_hours'    => $refundFullHours,
        'refund_partial_hours' => $refundPartialHours,
        'match_start'          => $matchStartStr,
        'maintenance_affected' => ($maintDetail !== null),
    ];
}

function refund_supported_banks(): array {
    return [
        'MB'         => ['code' => 'MB', 'name' => 'MBBank (Quân Đội)', 'aliases' => ['mb', 'mbbank', 'mb bank', 'quan doi']],
        'VCB'        => ['code' => 'VCB', 'name' => 'Vietcombank', 'aliases' => ['vcb', 'vietcombank']],
        'TCB'        => ['code' => 'TCB', 'name' => 'Techcombank', 'aliases' => ['tcb', 'techcombank']],
        'BIDV'       => ['code' => 'BIDV', 'name' => 'BIDV', 'aliases' => ['bidv']],
        'ICB'        => ['code' => 'ICB', 'name' => 'VietinBank', 'aliases' => ['icb', 'vietinbank', 'ctg']],
        'ACB'        => ['code' => 'ACB', 'name' => 'ACB (Á Châu)', 'aliases' => ['acb']],
        'VPB'        => ['code' => 'VPB', 'name' => 'VPBank', 'aliases' => ['vpb', 'vpbank']],
        'TPB'        => ['code' => 'TPB', 'name' => 'TPBank', 'aliases' => ['tpb', 'tpbank']],
        'STB'        => ['code' => 'STB', 'name' => 'Sacombank', 'aliases' => ['stb', 'sacombank']],
        'HDB'        => ['code' => 'HDB', 'name' => 'HDBank', 'aliases' => ['hdb', 'hdbank']],
        'VIB'        => ['code' => 'VIB', 'name' => 'VIB', 'aliases' => ['vib']],
        'SHB'        => ['code' => 'SHB', 'name' => 'SHB', 'aliases' => ['shb']],
        'MSB'        => ['code' => 'MSB', 'name' => 'MSB (Hàng Hải)', 'aliases' => ['msb']],
        'OCB'        => ['code' => 'OCB', 'name' => 'OCB (Phương Đông)', 'aliases' => ['ocb']],
        'VBA'        => ['code' => 'VBA', 'name' => 'Agribank', 'aliases' => ['vba', 'agribank']],
        'EIB'        => ['code' => 'EIB', 'name' => 'Eximbank', 'aliases' => ['eib', 'eximbank']],
        'LPB'        => ['code' => 'LPB', 'name' => 'LPBank', 'aliases' => ['lpb', 'lpbank', 'lienvietpostbank']],
        'SEAB'       => ['code' => 'SEAB', 'name' => 'SeABank', 'aliases' => ['seab', 'seabank']],
        'CAKE'       => ['code' => 'CAKE', 'name' => 'CAKE by VPBank', 'aliases' => ['cake']],
        'TIMO'       => ['code' => 'TIMO', 'name' => 'Timo by BVBank', 'aliases' => ['timo']],
    ];
}

function refund_resolve_vietqr_bank_id(string $bankName): string {
    $clean = trim($bankName);
    if ($clean === '') {
        return '';
    }
    $lower = mb_strtolower($clean, 'UTF-8');
    foreach (refund_supported_banks() as $code => $info) {
        if (strcasecmp($clean, $code) === 0 || mb_strtolower($info['name'], 'UTF-8') === $lower) {
            return $code;
        }
        foreach ($info['aliases'] as $alias) {
            if ($lower === $alias || mb_strpos($lower, $alias) !== false) {
                return $code;
            }
        }
    }
    return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $clean));
}

function mask_refund_account_no(?string $accountNo): string {
    $acc = preg_replace('/\s+/', '', trim((string)$accountNo));
    if ($acc === '') {
        return '';
    }
    $len = strlen($acc);
    if ($len <= 4) {
        return str_repeat('*', $len);
    }
    return str_repeat('*', $len - 4) . substr($acc, -4);
}

function normalize_and_validate_refund_payout(array $data): array {
    $methodRaw = strtolower(trim((string)($data['refund_method'] ?? $data['refundMethod'] ?? '')));
    $rawBank = sanitize_string((string)($data['refund_bank_name'] ?? $data['refundBankName'] ?? ''), 80);
    $rawAcc  = preg_replace('/\s+/', '', trim((string)($data['refund_account_no'] ?? $data['refundAccountNo'] ?? '')));
    $rawHolder = sanitize_string((string)($data['refund_account_name'] ?? $data['refundAccountName'] ?? ''), 100);

    if ($methodRaw === 'cash' || mb_strtolower($rawBank, 'UTF-8') === 'tiền mặt tại quầy') {
        return [
            'ok'           => true,
            'method'       => 'cash',
            'bank_name'    => 'Tiền mặt tại quầy',
            'account_no'   => null,
            'account_name' => null,
        ];
    }

    if ($rawBank === '') {
        return [
            'ok'       => false,
            'message'  => 'Vui lòng chọn ngân hàng nhận hoàn cọc hoặc chọn Nhận lại tiền mặt tại quầy.',
            'ref_code' => 'ERR_REFUND_BANK_REQUIRED',
        ];
    }
    if (!preg_match('/^\d{6,20}$/', $rawAcc)) {
        return [
            'ok'       => false,
            'message'  => 'Số tài khoản nhận hoàn cọc phải là chữ số, độ dài từ 6 đến 20 ký tự.',
            'ref_code' => 'ERR_INVALID_REFUND_ACCOUNT',
        ];
    }
    if (mb_strlen($rawHolder, 'UTF-8') < 2) {
        return [
            'ok'       => false,
            'message'  => 'Vui lòng nhập họ tên chủ tài khoản nhận hoàn cọc.',
            'ref_code' => 'ERR_REFUND_HOLDER_REQUIRED',
        ];
    }

    return [
        'ok'           => true,
        'method'       => 'bank',
        'bank_name'    => $rawBank,
        'account_no'   => $rawAcc,
        'account_name' => mb_strtoupper($rawHolder, 'UTF-8'),
    ];
}

function refund_build_vietqr_url(?string $bankName, ?string $accountNo, ?string $accountName, int $amount, string $bookingCode): ?string {
    $bank = trim((string)$bankName);
    $acc  = preg_replace('/\s+/', '', trim((string)$accountNo));
    if ($bank === '' || mb_strtolower($bank, 'UTF-8') === 'tiền mặt tại quầy' || $acc === '' || $amount <= 0) {
        return null;
    }
    $bankId = refund_resolve_vietqr_bank_id($bank);
    if ($bankId === '') {
        return null;
    }
    $addInfo = 'HOAN COC ' . preg_replace('/[^A-Za-z0-9\-_]/', '', $bookingCode);
    $url = 'https://img.vietqr.io/image/' . rawurlencode($bankId) . '-' . rawurlencode($acc) . '-compact2.png'
        . '?amount=' . $amount
        . '&addInfo=' . rawurlencode($addInfo);
    $holder = trim((string)$accountName);
    if ($holder !== '') {
        $url .= '&accountName=' . rawurlencode($holder);
    }
    return $url;
}

function refund_has_columns(?PDO $pdo): bool {
    if (!$pdo) {
        return false;
    }
    return db_table_has_column($pdo, 'bookings', 'refund_status');
}

/**
 * Hoàn trả tồn kho dịch vụ, lượt dùng voucher, điểm đã tiêu và thu hồi điểm đã tặng khi hủy đơn.
 */
function restore_booking_resources_on_cancel(PDO $pdo, array $booking, bool $revokeAwardedPoints = true): void {
    $bookingId = (int)($booking['id'] ?? 0);
    $userId = (int)($booking['user_id'] ?? 0);
    $hasVoucherUsed = db_table_has_column($pdo, 'vouchers', 'used_count');
    $hasUserPoints = db_table_has_column($pdo, 'users', 'points');
    $restoreInv = $pdo->prepare("UPDATE extra_services SET stock_qty = stock_qty + ? WHERE id = ? AND track_inventory = 1");

    if (!empty($booking['voucher_code']) && $hasVoucherUsed) {
        try {
            $pdo->prepare("UPDATE vouchers SET used_count = GREATEST(0, used_count - 1) WHERE code = ?")
                ->execute([(string)$booking['voucher_code']]);
        } catch (Throwable $ve) {
            error_log("[CANCEL VOUCHER RESTORE WARN] " . $ve->getMessage());
        }
    }

    $ptsUsed = max(0, (int)($booking['points_used'] ?? 0));
    if ($ptsUsed > 0 && $userId > 0 && $bookingId > 0) {
        try {
            $insPtsLog = $pdo->prepare("INSERT IGNORE INTO points_log (user_id, booking_id, delta, reason, created_at) VALUES (?, ?, ?, 'Hoàn điểm do hủy đơn', NOW())");
            $insPtsLog->execute([$userId, $bookingId, $ptsUsed]);
            if ($insPtsLog->rowCount() > 0 && $hasUserPoints) {
                $pdo->prepare("UPDATE users SET points = IFNULL(points, 0) + ? WHERE id = ?")->execute([$ptsUsed, $userId]);
                require_once __DIR__ . '/AdminLogService.php';
                AdminLogService::record(
                    $pdo,
                    0,
                    'ADJUST_POINTS',
                    'user',
                    (string)($booking['phone'] ?? ('USER-' . $userId)),
                    null,
                    ['delta' => $ptsUsed, 'booking_code' => (string)($booking['code'] ?? ''), 'reason' => 'Hoàn điểm do hủy đơn'],
                    '127.0.0.1'
                );
            }
        } catch (Throwable $pe) {
            error_log("[CANCEL POINTS RESTORE WARN] " . $pe->getMessage());
        }
    }

    if ($revokeAwardedPoints && $userId > 0 && $bookingId > 0 && !empty($booking['points_awarded']) && (int)$booking['points_awarded'] === 1) {
        try {
            $awardedStmt = $pdo->prepare("SELECT COALESCE(SUM(delta), 0) FROM points_log WHERE booking_id = ? AND user_id = ? AND delta > 0 AND reason IN ('Tích điểm đặt sân', 'Tích điểm tất toán đơn', 'Tích điểm hoàn tất ca đá')");
            $awardedStmt->execute([$bookingId, $userId]);
            $awardedPts = (int)$awardedStmt->fetchColumn();
            if ($awardedPts <= 0) {
                $settings = get_system_settings_map($pdo);
                $ptsPer10k = max(1, (int)($settings['loyalty_points_per_10k'] ?? 1));
                $paidAmtForPts = max(0, (int)($booking['paid_amount'] ?? 0));
                if ($paidAmtForPts > 0) {
                    $awardedPts = max(1, (int)floor($paidAmtForPts / 10000) * $ptsPer10k);
                }
            }
            if ($awardedPts > 0) {
                $revLogStmt = $pdo->prepare("INSERT IGNORE INTO points_log (user_id, booking_id, delta, reason, created_at) VALUES (?, ?, ?, 'Thu hồi điểm do hủy đơn', NOW())");
                $revLogStmt->execute([$userId, $bookingId, -$awardedPts]);
                if ($revLogStmt->rowCount() > 0) {
                    if ($hasUserPoints) {
                        $pdo->prepare("UPDATE users SET points = GREATEST(0, IFNULL(points, 0) - ?) WHERE id = ?")->execute([$awardedPts, $userId]);
                    }
                    if (db_table_has_column($pdo, 'bookings', 'points_awarded')) {
                        $hasPtsAmtCol = db_table_has_column($pdo, 'bookings', 'points_awarded_amount');
                        $sqlResetPts = $hasPtsAmtCol ? "UPDATE bookings SET points_awarded = 0, points_awarded_amount = 0 WHERE id = ?" : "UPDATE bookings SET points_awarded = 0 WHERE id = ?";
                        $pdo->prepare($sqlResetPts)->execute([$bookingId]);
                    }
                    require_once __DIR__ . '/AdminLogService.php';
                    AdminLogService::record(
                        $pdo,
                        0,
                        'ADJUST_POINTS',
                        'user',
                        (string)($booking['phone'] ?? ('USER-' . $userId)),
                        null,
                        ['delta' => -$awardedPts, 'booking_code' => (string)($booking['code'] ?? ''), 'reason' => 'Thu hồi điểm do hủy đơn'],
                        '127.0.0.1'
                    );
                }
            }
        } catch (Throwable $re) {
            error_log("[CANCEL POINTS REVOKE WARN] " . $re->getMessage());
        }
    }

    if (!empty($booking['services_json'])) {
        $services = json_decode((string)$booking['services_json'], true);
        if (is_array($services)) {
            foreach ($services as $srv) {
                if (!is_array($srv)) {
                    continue;
                }
                $srvId = sanitize_string($srv['id'] ?? '', 30);
                $qty = max(0, (int)($srv['quantity'] ?? 0));
                $isPaidItem = !array_key_exists('price', $srv) || (int)$srv['price'] > 0;
                if ($srvId !== '' && $qty > 0 && $isPaidItem) {
                    $restoreInv->execute([$qty, $srvId]);
                }
            }
        }
    }

    if (!empty($booking['gift_deducted']) && (int)$booking['gift_deducted'] === 1) {
        $weeks = (int)($booking['weeks_count'] ?? 1);
        if ($weeks >= 12) {
            $restoreInv->execute([2, 'SRV-WATER']);
        } elseif ($weeks >= 8) {
            $restoreInv->execute([1, 'SRV-WATER']);
            $restoreInv->execute([1, 'SRV-BIB']);
        }
        if ($bookingId > 0 && db_table_has_column($pdo, 'bookings', 'gift_deducted')) {
            $pdo->prepare("UPDATE bookings SET gift_deducted = 0 WHERE id = ?")->execute([$bookingId]);
        }
    }
}

function run_auto_release_expired_bookings(?PDO $pdo, bool $force = false): array {
    try {
        if (!$pdo) {
            return ['released_count' => 0, 'codes' => [], 'hold_minutes' => 10, 'skipped' => 'no_db'];
        }
        if ($pdo->inTransaction()) {
            return ['released_count' => 0, 'codes' => [], 'hold_minutes' => 10, 'skipped' => 'in_transaction'];
        }

        $settings = get_system_settings_map($pdo);
        $autoCancelEnabled = (string)($settings['auto_cancel_enabled'] ?? '1');
        $holdMinutes = max(1, min(120, (int)($settings['hold_minutes'] ?? 10)));
        $releaseBufferMinutes = max(0, min(30, (int)($settings['release_buffer_minutes'] ?? 2)));
        $totalReleaseMinutes = $holdMinutes + $releaseBufferMinutes;

        if (!$force && $autoCancelEnabled === '0') {
            $wlExp = expire_stale_waitlist_holds($pdo);
            return [
                'released_count'   => 0,
                'codes'            => [],
                'hold_minutes'     => $holdMinutes,
                'waitlist_expired' => $wlExp['expired_count'] ?? 0,
                'skipped'          => 'disabled'
            ];
        }

        $releasedRows = [];
        $underpaidReleasedRows = [];
        $codes = [];

        try {
            $pdo->beginTransaction();

            $selStmt = $pdo->prepare("
                SELECT *
                FROM bookings
                WHERE payment_status IN ('Chờ duyệt cọc', 'Chờ cọc 30%')
                  AND status IN ('Đã xác nhận', 'Giữ chỗ')
                  AND (paid_amount = 0 OR paid_amount IS NULL)
                  AND (payment_method IS NULL OR (payment_method NOT LIKE '%Khách quen%' AND payment_method NOT LIKE '%Chưa cọc%'))
                  AND code NOT IN (SELECT matched_booking_code FROM bank_transactions WHERE matched_booking_code IS NOT NULL AND match_status IN ('matched', 'underpaid', 'overpaid', 'resolved'))
                  AND code NOT IN (SELECT detected_booking_code FROM bank_transactions WHERE detected_booking_code IS NOT NULL)
                  AND (
                      (expires_at IS NOT NULL AND DATE_ADD(expires_at, INTERVAL ? MINUTE) <= NOW())
                      OR (expires_at IS NULL AND created_at <= DATE_SUB(NOW(), INTERVAL ? MINUTE))
                  )
                FOR UPDATE
            ");
            $selStmt->execute([$releaseBufferMinutes, $totalReleaseMinutes]);
            $expiredRows = $selStmt->fetchAll(PDO::FETCH_ASSOC);

            $underpaidGraceMinutes = $holdMinutes + 30;
            $selUnderStmt = $pdo->prepare("
                SELECT *
                FROM bookings
                WHERE payment_status IN ('Chờ duyệt cọc', 'Chờ cọc 30%')
                  AND status IN ('Đã xác nhận', 'Giữ chỗ')
                  AND paid_amount > 0
                  AND paid_amount < deposit_amount
                  AND (
                      (expires_at IS NOT NULL AND DATE_ADD(expires_at, INTERVAL 30 MINUTE) <= NOW())
                      OR (expires_at IS NULL AND created_at <= DATE_SUB(NOW(), INTERVAL ? MINUTE))
                  )
                FOR UPDATE
            ");
            $selUnderStmt->execute([$underpaidGraceMinutes]);
            $expiredUnderpaidRows = $selUnderStmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($expiredRows)) {
                $noteSuffix = " [Tự động hủy do quá hạn {$holdMinutes}p chưa đặt cọc]";
                $hasCancelCol = db_table_has_column($pdo, 'bookings', 'cancel_policy_applied');
                $hasGiftDeducted = db_table_has_column($pdo, 'bookings', 'gift_deducted');

                $updBookingSql = "
                    UPDATE bookings
                    SET status = 'Đã hủy',
                        payment_status = 'Đã hủy',
                        remaining_amount = 0,
                        refund_amount = 0,
                        " . ($hasCancelCol ? "cancel_policy_applied = 'auto_expired'," : "") . "
                        " . ($hasGiftDeducted ? "gift_deducted = 0," : "") . "
                        note = CONCAT(IFNULL(note, ''), ?)
                    WHERE id = ?
                ";
                $updBooking = $pdo->prepare($updBookingSql);

                foreach ($expiredRows as $row) {
                    $updBooking->execute([$noteSuffix, (int)$row['id']]);
                    $codes[] = $row['code'];
                    $releasedRows[] = $row;

                    restore_booking_resources_on_cancel($pdo, $row, false);
                }
            }

            if (!empty($expiredUnderpaidRows)) {
                $hasCancelCol = db_table_has_column($pdo, 'bookings', 'cancel_policy_applied');
                $hasRefundCols = function_exists('refund_has_columns') && refund_has_columns($pdo);
                $updUnderSql = "
                    UPDATE bookings
                    SET status = 'Đã hủy',
                        payment_status = 'Chờ hoàn cọc 100%',
                        remaining_amount = 0,
                        refund_amount = paid_amount,
                        " . ($hasCancelCol ? "cancel_policy_applied = 'underpaid_expired'," : "") . "
                        " . ($hasRefundCols ? "refund_status = 'pending', refund_requested_at = NOW()," : "") . "
                        note = CONCAT(IFNULL(note, ''), ?)
                    WHERE id = ?
                ";
                $updUnder = $pdo->prepare($updUnderSql);
                foreach ($expiredUnderpaidRows as $uRow) {
                    $uNote = " [Tự động hủy do chuyển thiếu cọc và quá hạn bù +30p - Chờ hoàn " . number_format((int)$uRow['paid_amount'], 0, ',', '.') . "đ]";
                    $updUnder->execute([$uNote, (int)$uRow['id']]);
                    $codes[] = $uRow['code'];
                    $underpaidReleasedRows[] = $uRow;
                    restore_booking_resources_on_cancel($pdo, $uRow, true);
                }
            }

            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[AUTO RELEASE EXPIRED ERROR] " . $e->getMessage());
            return [
                'released_count' => 0,
                'codes'          => [],
                'hold_minutes'   => $holdMinutes,
                'error'          => 'auto_release_failed'
            ];
        }

        if (!empty($releasedRows) || !empty($underpaidReleasedRows)) {
            $systemActor = ['id' => null, 'full_name' => 'Hệ thống (Cron)', 'role' => 'system'];
            foreach ($releasedRows as $row) {
                write_audit_log(
                    $pdo,
                    'AUTO_CANCEL_EXPIRED',
                    $row['code'],
                    ($row['status'] ?? '') . ' (' . ($row['payment_status'] ?? '') . ')',
                    "Đã hủy (Tự động nhả sân sau {$holdMinutes} phút chưa cọc)",
                    $systemActor
                );

                trigger_waitlist_notification(
                    $pdo,
                    (string)$row['pitch_id'],
                    (string)$row['booking_date'],
                    (string)$row['slot_id'],
                    (string)($row['slot_time'] ?? ''),
                    $systemActor,
                    (string)$row['code']
                );
            }
            foreach ($underpaidReleasedRows as $uRow) {
                write_audit_log(
                    $pdo,
                    'AUTO_CANCEL_UNDERPAID_EXPIRED',
                    $uRow['code'],
                    ($uRow['status'] ?? '') . ' (' . ($uRow['payment_status'] ?? '') . ')',
                    "Chờ hoàn cọc 100% (" . number_format((int)$uRow['paid_amount'], 0, ',', '.') . "đ - Quá hạn bù tiền thiếu +30p)",
                    $systemActor
                );

                trigger_waitlist_notification(
                    $pdo,
                    (string)$uRow['pitch_id'],
                    (string)$uRow['booking_date'],
                    (string)$uRow['slot_id'],
                    (string)($uRow['slot_time'] ?? ''),
                    $systemActor,
                    (string)$uRow['code']
                );
            }
        }

        $wlExp = expire_stale_waitlist_holds($pdo);

        return [
            'released_count'         => count($codes),
            'codes'                  => $codes,
            'hold_minutes'           => $holdMinutes,
            'release_buffer_minutes' => $releaseBufferMinutes,
            'waitlist_expired'       => $wlExp['expired_count'] ?? 0,
            'waitlist_promoted'      => $wlExp['promoted_count'] ?? 0
        ];
    } catch (Throwable $outerEx) {
        error_log("[AUTO RELEASE EXPIRED FATAL PREVENTED] " . $outerEx->getMessage());
        return ['released_count' => 0, 'codes' => [], 'hold_minutes' => 10, 'error' => 'outer_exception'];
    }
}

function maybe_run_auto_release_throttled(?PDO $pdo, int $intervalSeconds = 30): void {
    try {
        if (!$pdo || $pdo->inTransaction()) {
            return;
        }
        $throttleFile = __DIR__ . '/../../logs/.last_auto_release';
        $now = time();
        if (is_file($throttleFile)) {
            $lastRun = (int)@file_get_contents($throttleFile);
            if ($lastRun > 0 && ($now - $lastRun) < $intervalSeconds) {
                return;
            }
        }
        $logDir = dirname($throttleFile);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0750, true);
        }
        @file_put_contents($throttleFile, (string)$now, LOCK_EX);
        run_auto_release_expired_bookings($pdo, false);
    } catch (Throwable $te) {
        error_log("[MAYBE RUN AUTO RELEASE THROTTLED FATAL PREVENTED] " . $te->getMessage());
    }
}
