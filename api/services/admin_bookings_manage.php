<?php
declare(strict_types=1);

function _sync_payment_state_after_charge(array $booking, int $newTotal, int $paidAmt): array {
    $newRemaining = max(0, $newTotal - $paidAmt);
    $curPaySt     = (string)($booking['payment_status'] ?? 'Chờ duyệt cọc');
    $curStatus    = (string)($booking['status'] ?? 'Đã xác nhận');
    $wasFullPaid  = in_array($curPaySt, ['Đã thanh toán đủ', 'Đã thanh toán 100%', 'completed', 'paid'], true);

    $newPaySt  = $curPaySt;
    $newStatus = $curStatus;
    if ($newRemaining > 0) {
        if ($wasFullPaid) {
            $newPaySt = 'Còn thiếu phần phát sinh';
        }
        if (in_array($curStatus, ['completed', 'Hoàn thành'], true)) {
            $bDate = (string)($booking['booking_date'] ?? date('Y-m-d'));
            $newStatus = ($bDate < date('Y-m-d')) ? 'Đã đá - chưa tất toán' : 'Đang đá';
        }
    } elseif ($curPaySt === 'Còn thiếu phần phát sinh' && $paidAmt >= $newTotal && $newTotal > 0) {
        $newPaySt = 'Đã thanh toán 100%';
    }

    return [
        'status'           => $newStatus,
        'payment_status'   => $newPaySt,
        'remaining_amount' => $newRemaining
    ];
}

function handle_admin_update_payment(PDO $pdo, array $data, string $method, array $actor): void {
    $mgr = require_manager_or_admin($pdo);
    if ($method !== 'POST') {
        json_error('Phương thức không được hỗ trợ.', 405, 'ERR_METHOD_NOT_ALLOWED');
    }
    $code = sanitize_string($data['code'] ?? '', 40);
    $status = sanitize_string($data['status'] ?? '', 50);

    $allowedStatuses = [
        'Chờ duyệt cọc', 'Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%',
        'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc', 'Đã hủy',
        'Tịch thu cọc 30%', 'Chưa cọc (Khách quen)', 'completed', 'Hoàn thành'
    ];
    if (!in_array($status, $allowedStatuses, true)) {
        json_response(['success' => false, 'message' => 'Trạng thái thanh toán không hợp lệ.'], 400);
    }
    if (in_array($status, ['Đã hoàn cọc 100%', 'Đã hoàn cọc 50%'], true)) {
        json_error('Vui lòng xác nhận hoàn cọc tại mục Danh sách Chờ hoàn cọc kèm mã giao dịch chuyển khoản.', 400, 'ERR_USE_CONFIRM_REFUND');
    }

    $isActivatingDeposit = in_array($status, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%'], true);
    $prePitchId = '';
    if ($isActivatingDeposit && $code !== '') {
        $preStmt = $pdo->prepare("SELECT pitch_id FROM bookings WHERE code = ? LIMIT 1");
        $preStmt->execute([$code]);
        $prePitchId = (string)($preStmt->fetchColumn() ?: '');
    }

    $pdo->beginTransaction();
    try {
        if ($isActivatingDeposit && $prePitchId !== '' && function_exists('get_conflicting_pitch_ids')) {
            $lockPitchIds = get_conflicting_pitch_ids($prePitchId);
            sort($lockPitchIds, SORT_STRING);
            $lockPh = implode(', ', array_fill(0, count($lockPitchIds), '?'));
            $lockPitchStmt = $pdo->prepare("SELECT id FROM pitches WHERE id IN ({$lockPh}) ORDER BY id ASC FOR UPDATE");
            $lockPitchStmt->execute($lockPitchIds);
            $lockPitchStmt->fetchAll(PDO::FETCH_COLUMN);
        }

        $oldStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
        $oldStmt->execute([$code]);
        $oldRow = $oldStmt->fetch();
        if (!$oldRow) {
            $pdo->rollBack();
            json_error('Không tìm thấy đơn đặt sân tương ứng.', 404, 'ERR_BOOKING_NOT_FOUND');
        }

        $txCheck = $pdo->prepare("SELECT COUNT(*) FROM bank_transactions WHERE (matched_booking_code = ? OR detected_booking_code = ?) AND transfer_amount > 0 AND match_status IN ('matched', 'underpaid', 'overpaid', 'resolved')");
        $txCheck->execute([$code, $code]);
        $hasBankMoney = ((int)$txCheck->fetchColumn() > 0);
        $hasPaidMoney = ((int)($oldRow['paid_amount'] ?? 0) > 0 || $hasBankMoney);

        if ($status === 'Đã hủy' && $hasPaidMoney) {
            $pdo->rollBack();
            json_error('Đơn đặt sân này đã có giao dịch chuyển tiền! Không được phép từ chối hủy ngang. Vui lòng dùng chức năng "Hủy & hoàn cọc" của Quản lý.', 400, 'ERR_CANNOT_REJECT_PAID_BOOKING');
        }

        $oldPaymentStatus = $oldRow['payment_status'] . ' (' . $oldRow['status'] . ')';

        $isTerminalStatus = in_array((string)($oldRow['status'] ?? ''), ['Đã hủy', 'Khách chưa đến'], true);

        if ($status === 'Đã cọc 30%' || $status === 'Đã cọc 60%' || $status === 'Đã cọc') {
            if ($isTerminalStatus) {
                $pdo->rollBack();
                json_error('Không thể duyệt cọc cho đơn đã hủy hoặc khách chưa đến.', 409, 'ERR_INVALID_BOOKING_STATUS');
            }
            $txRowStmt = $pdo->prepare("SELECT * FROM bank_transactions WHERE (matched_booking_code = ? OR detected_booking_code = ?) ORDER BY id DESC LIMIT 1");
            $txRowStmt->execute([$code, $code]);
            $txRow = $txRowStmt->fetch();

            $depAmt = (int)($oldRow['deposit_amount'] ?? 0);
            $txAmt = (int)($txRow['transfer_amount'] ?? 0);
            $matchSt = (string)($txRow['match_status'] ?? '');
            $oldPaid = max(0, (int)($oldRow['paid_amount'] ?? 0));
            $receivedMoney = max($oldPaid, ($matchSt !== 'ignored' ? $txAmt : 0));

            $holdMinutes = function_exists('get_hold_minutes_setting') ? get_hold_minutes_setting($pdo) : 15;
            $isPendingPay = in_array((string)($oldRow['payment_status'] ?? ''), ['Chờ duyệt cọc', 'Chờ cọc 30%', 'Chờ cọc 60%'], true);
            if ($isPendingPay && function_exists('is_pending_deposit_booking_expired') && is_pending_deposit_booking_expired($oldRow, $holdMinutes)) {
                if ($receivedMoney > 0) {
                    $hasRefundCols = function_exists('refund_has_columns') && refund_has_columns($pdo);
                    $hasCancelCol = db_table_has_column($pdo, 'bookings', 'cancel_policy_applied');
                    $expSql = "
                        UPDATE bookings
                        SET status = 'Đã hủy',
                            payment_status = 'Chờ hoàn cọc 100%',
                            paid_amount = ?,
                            transfer_paid_amount = GREATEST(COALESCE(transfer_paid_amount, 0), ?),
                            remaining_amount = 0,
                            refund_amount = ?,
                            " . ($hasCancelCol ? "cancel_policy_applied = 'expired_paid_refund'," : "") . "
                            " . ($hasRefundCols ? "refund_status = 'pending', refund_requested_at = COALESCE(refund_requested_at, NOW())," : "") . "
                            note = CONCAT(IFNULL(note, ''), ?)
                        WHERE id = ?
                    ";
                    $pdo->prepare($expSql)->execute([$receivedMoney, $receivedMoney, $receivedMoney, ' [Duyệt cọc đơn hết hạn đã nhận tiền - Chuyển chờ hoàn 100%]', (int)$oldRow['id']]);
                    if (function_exists('restore_booking_resources_on_cancel')) {
                        restore_booking_resources_on_cancel($pdo, $oldRow, true);
                    }
                    write_audit_log($pdo, 'AUTO_CANCEL_UNDERPAID_EXPIRED', $code, $oldPaymentStatus, 'Chờ hoàn cọc 100% (Hết hạn giữ chỗ)', $mgr);
                    $pdo->commit();
                    json_error("Đơn #{$code} đã hết hạn giữ chỗ nhưng đã nhận tiền (" . number_format($receivedMoney, 0, ',', '.') . "đ) — đã chuyển sang hàng Chờ hoàn cọc 100%.", 409, 'ERR_BOOKING_EXPIRED_REFUND');
                }
                $pdo->rollBack();
                json_error("Đơn giữ chỗ #{$code} đã hết hạn, không thể duyệt cọc.", 409, 'ERR_BOOKING_EXPIRED');
            }

            if (function_exists('get_booking_maintenance_detail') && get_booking_maintenance_detail($pdo, $oldRow) !== null) {
                $pdo->rollBack();
                json_error("Không thể duyệt cọc đơn #{$code} vì sân đang có lịch bảo trì trùng khung giờ.", 409, 'ERR_PITCH_MAINTENANCE');
            }

            if (function_exists('booking_occurrence_dates') && function_exists('find_booking_conflict')) {
                foreach (booking_occurrence_dates($oldRow) as $occDate) {
                    $conflictRow = find_booking_conflict($pdo, (string)$oldRow['pitch_id'], $occDate, (string)$oldRow['slot_id'], $code);
                    if ($conflictRow) {
                        if ($isPendingPay && $receivedMoney > 0) {
                            $hasRefundCols = function_exists('refund_has_columns') && refund_has_columns($pdo);
                            $hasCancelCol = db_table_has_column($pdo, 'bookings', 'cancel_policy_applied');
                            $confSql = "
                                UPDATE bookings
                                SET status = 'Đã hủy',
                                    payment_status = 'Chờ hoàn cọc 100%',
                                    paid_amount = ?,
                                    transfer_paid_amount = GREATEST(COALESCE(transfer_paid_amount, 0), ?),
                                    remaining_amount = 0,
                                    refund_amount = ?,
                                    " . ($hasCancelCol ? "cancel_policy_applied = 'slot_conflict_refund'," : "") . "
                                    " . ($hasRefundCols ? "refund_status = 'pending', refund_requested_at = COALESCE(refund_requested_at, NOW())," : "") . "
                                    note = CONCAT(IFNULL(note, ''), ?)
                                WHERE id = ?
                            ";
                            $pdo->prepare($confSql)->execute([$receivedMoney, $receivedMoney, $receivedMoney, " [Trùng slot với #{$conflictRow['code']} - Chuyển chờ hoàn 100%]", (int)$oldRow['id']]);
                            if (function_exists('restore_booking_resources_on_cancel')) {
                                restore_booking_resources_on_cancel($pdo, $oldRow, true);
                            }
                            write_audit_log($pdo, 'UPDATE_PAYMENT', $code, $oldPaymentStatus, "Chờ hoàn cọc 100% (Trùng slot #{$conflictRow['code']})", $mgr);
                            $pdo->commit();
                            json_error("Khung giờ ngày {$occDate} đã có đơn khác (#{$conflictRow['code']}). Đơn #{$code} đã chuyển sang hàng Chờ hoàn cọc 100%.", 409, 'ERR_SLOT_CONFLICT');
                        }
                        $pdo->rollBack();
                        json_error("Không thể duyệt cọc đơn #{$code} vì khung giờ ngày {$occDate} đã có đơn khác (#{$conflictRow['code']}).", 409, 'ERR_SLOT_CONFLICT');
                    }
                }
            }

            $noteAdd = '';
            $clientNote = trim((string)($data['note'] ?? ''));
            $clientRef = trim((string)($data['reference_code'] ?? ''));

            if ($matchSt === 'underpaid' || ($txAmt > 0 && $txAmt < $depAmt)) {
                if ($clientNote === '') {
                    $pdo->rollBack();
                    json_error('Bắt buộc nhập ghi chú xử lý chênh lệch đối với đơn nhận thiếu cọc!', 400, 'ERR_DISCREPANCY_NOTE_REQUIRED');
                }
                $noteAdd = " [Duyệt thiếu cọc: {$clientNote}]";
            } elseif ($matchSt === 'overpaid' || ($txAmt > $depAmt && $depAmt > 0)) {
                if ($clientNote === '') {
                    $pdo->rollBack();
                    json_error('Bắt buộc nhập ghi chú xử lý chênh lệch đối với đơn nhận thừa cọc!', 400, 'ERR_DISCREPANCY_NOTE_REQUIRED');
                }
                $noteAdd = " [Duyệt thừa cọc: {$clientNote}]";
            } elseif (!$txRow || $matchSt === 'unmatched') {
                if ($clientNote === '' && $clientRef === '') {
                    $pdo->rollBack();
                    json_error('Duyệt thủ công đơn chưa thấy tiền bắt buộc nhập mã tham chiếu hoặc ghi chú giao dịch!', 400, 'ERR_MANUAL_REF_REQUIRED');
                }
                $refStr = $clientRef !== '' ? "Mã GD: {$clientRef}" : "";
                $noteAdd = " [Duyệt thủ công: " . trim("{$refStr} {$clientNote}") . "]";
            }

            $weeksCount = max(1, (int)($oldRow['weeks_count'] ?? 1));
            $approvedPayLabel = ($status === 'Đã cọc') ? ($weeksCount > 1 ? 'Đã cọc 60%' : 'Đã cọc 30%') : $status;
            $nextBookingStatus = in_array((string)($oldRow['status'] ?? ''), ['Đang đá', 'completed', 'Hoàn thành'], true)
                ? (string)$oldRow['status']
                : 'Đã xác nhận';

            $oldPaid = max(0, (int)($oldRow['paid_amount'] ?? 0));
            $targetPaid = max($oldPaid, (int)($oldRow['deposit_amount'] ?? 0));
            $deltaPaid = max(0, $targetPaid - $oldPaid);
            $oldPayMethod = (string)($oldRow['payment_method'] ?? '');
            $isOldCash = (mb_stripos($oldPayMethod, 'Tiền mặt') !== false);
            $oldCash = max(0, (int)($oldRow['cash_paid_amount'] ?? 0));
            $oldTransfer = max(0, (int)($oldRow['transfer_paid_amount'] ?? 0));
            if ($oldPaid > 0 && $oldCash === 0 && $oldTransfer === 0) {
                if ($isOldCash) { $oldCash = $oldPaid; } else { $oldTransfer = $oldPaid; }
            }
            if ($isOldCash) { $oldCash += $deltaPaid; } else { $oldTransfer += $deltaPaid; }

            $stmt = $pdo->prepare("UPDATE bookings SET payment_status = ?, status = ?, paid_amount = GREATEST(paid_amount, deposit_amount), cash_paid_amount = ?, transfer_paid_amount = ?, remaining_amount = GREATEST(0, total_price - GREATEST(paid_amount, deposit_amount)), note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
            $stmt->execute([$approvedPayLabel, $nextBookingStatus, $oldCash, $oldTransfer, $noteAdd, $code]);
            award_booking_loyalty_points($pdo, $oldRow);
            $status = $approvedPayLabel;
        } elseif ($status === 'Chờ hoàn cọc 100%') {
            $reqAt = date('Y-m-d H:i:s');
            $stmt = $pdo->prepare("UPDATE bookings SET payment_status = ?, status = 'Đã hủy', remaining_amount = 0, cancel_policy_applied = 'refund_100', refund_amount = GREATEST(paid_amount, deposit_amount), refund_status = 'pending', refund_requested_at = COALESCE(refund_requested_at, ?) WHERE code = ?");
            $stmt->execute([$status, $reqAt, $code]);
            if (!$isTerminalStatus) {
                restore_booking_resources_on_cancel($pdo, $oldRow, true);
            }
        } elseif ($status === 'Chờ hoàn cọc 50%' || $status === 'Phạt 50% cọc') {
            $reqAt = date('Y-m-d H:i:s');
            $stmt = $pdo->prepare("UPDATE bookings SET payment_status = 'Chờ hoàn cọc 50%', status = 'Đã hủy', remaining_amount = 0, cancel_policy_applied = 'forfeit_50', refund_amount = ROUND(GREATEST(paid_amount, deposit_amount) * 0.5), refund_status = 'pending', refund_requested_at = COALESCE(refund_requested_at, ?) WHERE code = ?");
            $stmt->execute([$reqAt, $code]);
            if (!$isTerminalStatus) {
                restore_booking_resources_on_cancel($pdo, $oldRow, true);
            }
        } elseif ($status === 'Bảo lưu cọc 30%') {
            $stmt = $pdo->prepare("UPDATE bookings SET payment_status = ?, status = 'Đã hủy', remaining_amount = 0, cancel_policy_applied = 'reserve', refund_amount = 0 WHERE code = ?");
            $stmt->execute([$status, $code]);
            if (!$isTerminalStatus) {
                restore_booking_resources_on_cancel($pdo, $oldRow, true);
            }
        } elseif ($status === 'Đã hủy') {
            $stmt = $pdo->prepare("UPDATE bookings SET payment_status = ?, status = 'Đã hủy', remaining_amount = 0, cancel_policy_applied = COALESCE(cancel_policy_applied, 'admin_reject'), refund_amount = 0 WHERE code = ?");
            $stmt->execute([$status, $code]);
            if (!$isTerminalStatus) {
                restore_booking_resources_on_cancel($pdo, $oldRow, true);
            }
        } elseif ($status === 'Đã thanh toán 100%' || $status === 'Đã thanh toán đủ') {
            if ($isTerminalStatus) {
                $pdo->rollBack();
                json_error('Không thể cập nhật thanh toán đủ cho đơn đã hủy hoặc khách chưa đến.', 400, 'ERR_INVALID_BOOKING_STATUS');
            }
            $oldPaid = max(0, (int)($oldRow['paid_amount'] ?? 0));
            $totPriceRow = max(0, (int)($oldRow['total_price'] ?? 0));
            $deltaPaid = max(0, $totPriceRow - $oldPaid);
            $oldPayMethod = (string)($oldRow['payment_method'] ?? '');
            $isPayCash = (mb_stripos($oldPayMethod, 'Tiền mặt') !== false);
            $oldCash = max(0, (int)($oldRow['cash_paid_amount'] ?? 0));
            $oldTransfer = max(0, (int)($oldRow['transfer_paid_amount'] ?? 0));
            if ($oldPaid > 0 && $oldCash === 0 && $oldTransfer === 0) {
                if ($isPayCash) { $oldCash = $oldPaid; } else { $oldTransfer = $oldPaid; }
            }
            if ($isPayCash) { $oldCash += $deltaPaid; } else { $oldTransfer += $deltaPaid; }

            $stmt = $pdo->prepare("UPDATE bookings SET payment_status = ?, status = 'completed', paid_amount = total_price, cash_paid_amount = ?, transfer_paid_amount = ?, remaining_amount = 0 WHERE code = ?");
            $stmt->execute([$status, $oldCash, $oldTransfer, $code]);
            award_booking_loyalty_points($pdo, $oldRow);
        } elseif ($status === 'completed' || $status === 'Hoàn thành') {
            if ($isTerminalStatus) {
                $pdo->rollBack();
                json_error('Không thể hoàn tất đơn đặt sân đã hủy hoặc khách chưa đến.', 400, 'ERR_INVALID_BOOKING_STATUS');
            }
            $totPrice = (int)($oldRow['total_price'] ?? 0);
            $paidAmt  = (int)($oldRow['paid_amount'] ?? 0);
            if ($totPrice > $paidAmt) {
                $pdo->rollBack();
                $diff = $totPrice - $paidAmt;
                json_error("Không thể hoàn tất đơn đặt sân khi chưa thanh toán đủ (Còn thiếu: " . number_format($diff, 0, ',', '.') . "đ). Vui lòng thu đủ hoặc Điều chỉnh giảm trước khi hoàn tất.", 400, 'ERR_UNPAID_COMPLETION');
            }
            $stmt = $pdo->prepare("UPDATE bookings SET status = 'completed', remaining_amount = GREATEST(0, total_price - paid_amount) WHERE code = ?");
            $stmt->execute([$code]);
            award_booking_loyalty_points($pdo, $oldRow);
        } else {
            $stmt = $pdo->prepare("UPDATE bookings SET payment_status = ? WHERE code = ?");
            $stmt->execute([$status, $code]);
        }

        write_audit_log($pdo, 'UPDATE_PAYMENT', $code, $oldPaymentStatus, $status, $mgr);
        $pdo->commit();

        if (function_exists('send_telegram_notification')) {
            if (in_array($status, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán 100%', 'Đã thanh toán đủ'], true)) {
                $tgDelta = max(0, (int)($deltaPaid ?? 0));
                $tgMsg = "💳 <b>DUYỆT / CẬP NHẬT THANH TOÁN</b>\n"
                       . "• Mã vé: <code>" . tg_escape($code) . "</code>\n"
                       . "• Khách: <b>" . tg_escape($oldRow['customer_name'] ?? '') . "</b>\n"
                       . "• Trạng thái: <b>" . tg_escape($status) . "</b>" . ($tgDelta > 0 ? (" (+<b>" . number_format($tgDelta, 0, ',', '.') . " đ</b>)") : '') . "\n"
                       . "• Người duyệt: " . tg_escape($mgr['full_name'] ?? $mgr['username'] ?? 'Quản lý');
                send_telegram_notification($tgMsg, 'payment', $pdo);
            } elseif (in_array($status, ['Đã hoàn cọc 100%', 'Phạt 50% cọc', 'Bảo lưu cọc 30%', 'Đã hủy'], true)) {
                $tgMsg = "⚠️ <b>CẬP NHẬT HỦY / HOÀN CỌC</b>\n"
                       . "• Mã vé: <code>" . tg_escape($code) . "</code>\n"
                       . "• Khách: <b>" . tg_escape($oldRow['customer_name'] ?? '') . "</b>\n"
                       . "• Kết quả: <b>" . tg_escape($status) . "</b>\n"
                       . "• Người xử lý: " . tg_escape($mgr['full_name'] ?? $mgr['username'] ?? 'Quản lý');
                send_telegram_notification($tgMsg, 'cancel', $pdo);
            }
        }

        json_response([
            'success' => true,
            'message' => "Đã cập nhật trạng thái đơn {$code} thành: {$status}"
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[UPDATE_PAYMENT ERROR] " . $e->getMessage());
        json_error('Lỗi hệ thống khi cập nhật trạng thái thanh toán.', 500, 'ERR_UPDATE_PAYMENT_FAILED');
    }
}

function handle_admin_manage_booking(PDO $pdo, array $data, string $method, array $actor): void {
    if ($method !== 'POST') {
        json_error('Phương thức HTTP không được hỗ trợ.', 405, 'ERR_METHOD_NOT_ALLOWED');
    }
    $code = sanitize_string($data['code'] ?? '', 40);
    $subAction = sanitize_string($data['sub_action'] ?? '', 40);
    if (empty($code) || empty($subAction)) {
        json_response(['success' => false, 'message' => 'Thiếu mã đơn hoặc hành động xử lý.'], 400);
    }

    $oldStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1");
    $oldStmt->execute([$code]);
    $oldBooking = $oldStmt->fetch() ?: [];

    if ($subAction === 'overtime') {
        $minutes = max(15, min(180, (int)($data['minutes'] ?? 30)));
        $fee = max(0, min(10000000, (int)($data['fee'] ?? 0)));
        if ($fee === 0) {
            require_manager_or_admin($pdo);
        } elseif ($fee < 10000) {
            json_error('Phụ phí đá thêm giờ phải tối thiểu 10.000đ (hoặc Quản lý/Admin miễn phí = 0đ).', 400, 'ERR_INVALID_FEE');
        }

        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
            $lockStmt->execute([$code]);
            $lockedBooking = $lockStmt->fetch();
            if (!$lockedBooking) {
                $pdo->rollBack();
                json_error('Không tìm thấy đơn đặt sân cần gia hạn.', 404, 'ERR_BOOKING_NOT_FOUND');
            }
            if (in_array((string)($lockedBooking['status'] ?? ''), ['Đã hủy', 'Khách chưa đến'], true)) {
                $pdo->rollBack();
                json_error('Không thể đá thêm giờ cho đơn đã hủy hoặc khách chưa đến.', 400, 'ERR_INVALID_BOOKING_STATUS');
            }
            if (in_array((string)($lockedBooking['status'] ?? ''), ['completed', 'Hoàn thành'], true) && (string)($lockedBooking['booking_date'] ?? '') < date('Y-m-d')) {
                $pdo->rollBack();
                json_error('Không thể đá thêm giờ cho đơn đã hoàn tất của ngày trước.', 400, 'ERR_INVALID_BOOKING_STATUS');
            }

            $oldTotal = max(0, (int)($lockedBooking['total_price'] ?? 0));
            $paidAmt  = max(0, (int)($lockedBooking['paid_amount'] ?? 0));
            $newTotal = $oldTotal + $fee;
            $syncedState = _sync_payment_state_after_charge($lockedBooking, $newTotal, $paidAmt);

            $noteAdd = " [Đá thêm {$minutes}p: +" . number_format($fee, 0, ',', '.') . "đ]";
            $stmt = $pdo->prepare("UPDATE bookings SET total_price = ?, remaining_amount = ?, status = ?, payment_status = ?, note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
            $stmt->execute([$newTotal, $syncedState['remaining_amount'], $syncedState['status'], $syncedState['payment_status'], $noteAdd, $code]);

            write_audit_log($pdo, 'ADD_OVERTIME', $code, (string)$oldTotal, "{$newTotal} (+{$minutes}p)", $actor);
            $pdo->commit();

            json_response([
                'success' => true,
                'message' => "Đã cộng thêm {$minutes} phút đá thêm giờ.",
                'data'    => [
                    'totalPrice'      => $newTotal,
                    'remainingAmount' => $syncedState['remaining_amount'],
                    'status'          => $syncedState['status'],
                    'paymentStatus'   => $syncedState['payment_status'],
                    'minutes'         => $minutes,
                    'fee'             => $fee
                ]
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[ADD_OVERTIME ERROR] " . $e->getMessage());
            json_error('Lỗi hệ thống khi gia hạn giờ đá.', 500, 'ERR_OVERTIME_FAILED');
        }
    }

    if ($subAction === 'transfer_pitch') {
        $newPitchId = sanitize_string($data['new_pitch_id'] ?? '', 20);
        $adjustPrice = !array_key_exists('adjust_price', $data) || !empty($data['adjust_price']);
        $reason = sanitize_string($data['reason'] ?? '', 150);
        if (empty($oldBooking)) {
            json_error('Không tìm thấy đơn đặt sân cần chuyển.', 404, 'ERR_BOOKING_NOT_FOUND');
        }
        if ($newPitchId === '' || $newPitchId === ($oldBooking['pitch_id'] ?? '')) {
            json_error('Vui lòng chọn sân đích khác với sân hiện tại.', 400, 'ERR_INVALID_TARGET_PITCH');
        }

        try {
            $pdo->beginTransaction();
            $npStmt = $pdo->prepare("SELECT id, name, type, base_price, peak_price, weekend_price, status FROM pitches WHERE id = ? LIMIT 1 FOR UPDATE");
            $npStmt->execute([$newPitchId]);
            $targetPitch = $npStmt->fetch();
            if (!$targetPitch || in_array($targetPitch['status'], ['Bảo trì', 'Ẩn'], true)) {
                $pdo->rollBack();
                json_error('Sân chuyển đến không tồn tại hoặc đang bảo trì/tạm ẩn.', 400, 'ERR_PITCH_UNAVAILABLE');
            }

            $lockOldStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
            $lockOldStmt->execute([$code]);
            $oldBooking = $lockOldStmt->fetch();
            if (!$oldBooking) {
                $pdo->rollBack();
                json_error('Không tìm thấy đơn đặt sân cần chuyển.', 404, 'ERR_BOOKING_NOT_FOUND');
            }
            if ($newPitchId === (string)$oldBooking['pitch_id']) {
                $pdo->rollBack();
                json_error('Vui lòng chọn sân đích khác với sân hiện tại.', 400, 'ERR_INVALID_TARGET_PITCH');
            }

            $occurrenceDates = booking_occurrence_dates($oldBooking);
            foreach ($occurrenceDates as $occurrenceDate) {
                $busyBooking = find_booking_conflict($pdo, $newPitchId, $occurrenceDate, (string)$oldBooking['slot_id'], $code);
                if ($busyBooking) {
                    $pdo->rollBack();
                    $targetLabel = function_exists('format_pitch_display_label') ? format_pitch_display_label((string)$targetPitch['name'], true) : (string)$targetPitch['name'];
                    json_error("{$targetLabel} ngày {$occurrenceDate} khung giờ {$oldBooking['slot_time']} đã có đơn #{$busyBooking['code']}!", 409, 'ERR_DOUBLE_BOOKING');
                }
                if ($mRow = find_active_maintenance_for_slot($pdo, $newPitchId, $occurrenceDate, (string)$oldBooking['slot_time'])) {
                    $pdo->rollBack();
                    $targetLabel = function_exists('format_pitch_display_label') ? format_pitch_display_label((string)$targetPitch['name'], true) : (string)$targetPitch['name'];
                    json_error("{$targetLabel} đang bảo trì ngày {$occurrenceDate} khung giờ này: {$mRow['reason']}.", 400, 'ERR_PITCH_MAINTENANCE');
                }
            }

            $diffPrice = 0;
            $oldTotal = max(0, (int)($oldBooking['total_price'] ?? 0));
            $oldOriginal = max($oldTotal, (int)($oldBooking['original_price'] ?? $oldTotal));
            if ($adjustPrice) {
                $opStmt = $pdo->prepare("SELECT id, name, type, base_price, peak_price, weekend_price FROM pitches WHERE id = ? LIMIT 1");
                $opStmt->execute([$oldBooking['pitch_id']]);
                $oldPitch = $opStmt->fetch();

                $slStmt = $pdo->prepare("SELECT id, slot_time, is_peak, duration FROM time_slots WHERE id = ? LIMIT 1");
                $slStmt->execute([$oldBooking['slot_id']]);
                $slotRow = $slStmt->fetch();

                if ($oldPitch && $slotRow) {
                    $bookingTs = strtotime((string)$oldBooking['booking_date']) ?: time();
                    $isPeak = !empty($slotRow['is_peak']);
                    $dayOfWeek = (int)date('w', $bookingTs);
                    $isWeekend = ($dayOfWeek === 0 || $dayOfWeek === 6);
                    $ghDay = (int)date('N', $bookingTs);
                    $duration = (float)($slotRow['duration'] ?? 1.0) ?: 1.0;
                    $weeksCount = max(1, (int)($oldBooking['weeks_count'] ?? 1));
                    $pkgRate = ($weeksCount >= 12) ? 0.15 : (($weeksCount >= 8) ? 0.10 : (($weeksCount >= 4) ? 0.05 : 0.0));

                    $computeMatchPrice = static function (array $pRow) use ($pdo, $isPeak, $isWeekend, $duration, $weeksCount, $pkgRate, $ghDay, $slotRow) {
                        $wkPrice = (int)($pRow['weekend_price'] ?? 0);
                        if ($isWeekend && $wkPrice > 0) {
                            $unitBase = $isPeak ? max((int)$pRow['peak_price'], $wkPrice) : $wkPrice;
                        } else {
                            $unitBase = $isPeak ? (int)$pRow['peak_price'] : (int)$pRow['base_price'];
                        }
                        $raw = (int)round($unitBase * $weeksCount * (1 - $pkgRate));
                        $gh = resolve_golden_hour_adjustment($pdo, (int)$pRow['type'], $ghDay, (string)$slotRow['id'], $raw);
                        return (int)$gh['adjustedPitchPrice'];
                    };

                    $oldPitchPrice = $computeMatchPrice($oldPitch);
                    $newPitchPrice = $computeMatchPrice($targetPitch);
                    $diffPrice = $newPitchPrice - $oldPitchPrice;
                }
            }

            $newTotal = max(0, $oldTotal + $diffPrice);
            $newOriginal = max(0, $oldOriginal + $diffPrice);
            $paidBase = max(0, (int)($oldBooking['paid_amount'] ?? 0));
            $payCur   = (string)($oldBooking['payment_status'] ?? '');
            if ($paidBase === 0 && (in_array($payCur, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc'], true) || mb_stripos($payCur, 'Đã cọc') !== false)) {
                $paidBase = max(0, (int)($oldBooking['deposit_amount'] ?? 0));
            } elseif ($paidBase === 0 && in_array($payCur, ['Đã thanh toán đủ', 'Đã thanh toán 100%'], true)) {
                $paidBase = $oldTotal;
            }
            $syncedState = _sync_payment_state_after_charge($oldBooking, $newTotal, $paidBase);
            $newRemaining = $syncedState['remaining_amount'];

            $diffLabel = ($adjustPrice && $diffPrice !== 0) ? (' ' . ($diffPrice > 0 ? '+' : '') . number_format($diffPrice, 0, ',', '.') . 'đ') : ($adjustPrice ? '' : ' Giữ nguyên giá');
            $targetLabelLow = function_exists('format_pitch_display_label') ? format_pitch_display_label((string)$targetPitch['name'], false) : (string)$targetPitch['name'];
            $noteAdd = " [Đổi sang {$targetLabelLow} ({$newPitchId}){$diffLabel}" . ($reason ? ": {$reason}" : "") . "]";

            $hasMaintClear = db_table_has_column($pdo, 'bookings', 'maintenance_affected');
            $maintClearSql = $hasMaintClear ? ', maintenance_affected = 0, maintenance_reason = NULL' : '';
            $stmt = $pdo->prepare("UPDATE bookings SET pitch_id = ?, original_price = ?, total_price = ?, remaining_amount = ?, status = ?, payment_status = ?{$maintClearSql}, note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
            $stmt->execute([$newPitchId, $newOriginal, $newTotal, $newRemaining, $syncedState['status'], $syncedState['payment_status'], $noteAdd, $code]);
            $pdo->commit();
        } catch (Throwable $trEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[TRANSFER_PITCH ERROR] " . $trEx->getMessage());
            json_error('Lỗi hệ thống khi chuyển sân cho đơn đặt.', 500, 'ERR_TRANSFER_PITCH_FAILED');
        }

        write_audit_log($pdo, 'TRANSFER_PITCH', $code, ($oldBooking['pitch_id'] ?? '') . " (Tổng {$oldTotal}đ)", "{$newPitchId} (Tổng {$newTotal}đ, chênh lệch {$diffPrice}đ)" . ($reason ? " ({$reason})" : ''), $actor);

        send_customer_notification($pdo, 'transfer_pitch', [
            'booking_id'    => (int)$oldBooking['id'],
            'booking_code'  => $code,
            'code'          => $code,
            'customer_name' => (string)($oldBooking['customer_name'] ?? ''),
            'phone'         => (string)($oldBooking['phone'] ?? ''),
            'pitch_name'    => (string)$targetPitch['name'],
            'date'          => date('d/m/Y', strtotime((string)$oldBooking['booking_date'])),
            'slot_time'     => (string)($oldBooking['slot_time'] ?? '')
        ]);

        if (!empty($oldBooking['pitch_id']) && $newPitchId !== $oldBooking['pitch_id']) {
            trigger_waitlist_notification($pdo, (string)$oldBooking['pitch_id'], (string)$oldBooking['booking_date'], (string)$oldBooking['slot_id'], (string)($oldBooking['slot_time'] ?? ''), $actor, $code);
        }

        $targetLabelLow = function_exists('format_pitch_display_label') ? format_pitch_display_label((string)$targetPitch['name'], false) : (string)$targetPitch['name'];
        json_response([
            'success' => true,
            'message' => "Đã chuyển đơn {$code} sang {$targetLabelLow} ({$newPitchId}).",
            'data'    => [
                'pitchId'         => $newPitchId,
                'pitchName'       => $targetPitch['name'],
                'diffPrice'       => $diffPrice,
                'originalPrice'   => $newOriginal,
                'totalPrice'      => $newTotal,
                'remainingAmount' => $newRemaining
            ]
        ]);
    }

    if ($subAction === 'add_service') {
        if (empty($oldBooking)) {
            json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
        }
        $srvId = sanitize_string($data['service_id'] ?? '', 30);
        $srvNameFallback = sanitize_string($data['service_name'] ?? '', 100);
        $qty = max(1, min(50, (int)($data['quantity'] ?? 1)));

        try {
            $pdo->beginTransaction();
            $lockStmt = $pdo->prepare("SELECT id, code, booking_date, status, payment_status, services_json, total_price, paid_amount, remaining_amount FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
            $lockStmt->execute([$code]);
            $lockedBooking = $lockStmt->fetch();
            if (!$lockedBooking) {
                $pdo->rollBack();
                json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
            }
            if (in_array((string)($lockedBooking['status'] ?? ''), ['Đã hủy', 'Khách chưa đến'], true)) {
                $pdo->rollBack();
                json_error('Không thể gọi thêm dịch vụ cho đơn đã hủy hoặc khách chưa đến.', 400, 'ERR_INVALID_BOOKING_STATUS');
            }

            if ($srvId !== '') {
                $srvStmt = $pdo->prepare("SELECT id, name, price, unit, stock_qty, track_inventory FROM extra_services WHERE id = ? AND is_active = 1 LIMIT 1 FOR UPDATE");
                $srvStmt->execute([$srvId]);
            } else {
                $srvStmt = $pdo->prepare("SELECT id, name, price, unit, stock_qty, track_inventory FROM extra_services WHERE name = ? AND is_active = 1 LIMIT 1 FOR UPDATE");
                $srvStmt->execute([$srvNameFallback]);
            }
            $srvRow = $srvStmt->fetch();
            if (!$srvRow) {
                $pdo->rollBack();
                json_error('Dịch vụ không tồn tại hoặc đã ngừng kinh doanh.', 400, 'ERR_INVALID_SERVICE');
            }

            if ((int)($srvRow['track_inventory'] ?? 1) === 1 && (int)($srvRow['stock_qty'] ?? 0) < $qty) {
                $pdo->rollBack();
                json_error("Kho {$srvRow['name']} chỉ còn {$srvRow['stock_qty']} {$srvRow['unit']}, không đủ xuất {$qty}!", 400, 'ERR_INSUFFICIENT_STOCK');
            }

            $unitPrice = max(0, (int)$srvRow['price']);
            $addedCost = $unitPrice * $qty;

            $existingServices = !empty($lockedBooking['services_json']) ? json_decode((string)$lockedBooking['services_json'], true) : [];
            if (!is_array($existingServices)) {
                $existingServices = [];
            }
            $merged = false;
            foreach ($existingServices as &$exItem) {
                if (is_array($exItem) && ($exItem['id'] ?? '') === $srvRow['id']) {
                    $exQty = max(0, (int)($exItem['quantity'] ?? 0)) + $qty;
                    $exItem['name'] = $srvRow['name'];
                    $exItem['price'] = $unitPrice;
                    $exItem['unit'] = $srvRow['unit'];
                    $exItem['quantity'] = $exQty;
                    $exItem['lineTotal'] = $exQty * $unitPrice;
                    $exItem['total'] = $exQty * $unitPrice;
                    $merged = true;
                    break;
                }
            }
            unset($exItem);
            if (!$merged) {
                $existingServices[] = [
                    'id'        => $srvRow['id'],
                    'name'      => $srvRow['name'],
                    'price'     => $unitPrice,
                    'quantity'  => $qty,
                    'unit'      => $srvRow['unit'],
                    'lineTotal' => $addedCost,
                    'total'     => $addedCost
                ];
            }

            $servicesJson = json_encode($existingServices, JSON_UNESCAPED_UNICODE);
            $newTotal     = max(0, (int)$lockedBooking['total_price']) + $addedCost;
            $paidAmtCur   = max(0, (int)($lockedBooking['paid_amount'] ?? 0));
            $syncedState  = _sync_payment_state_after_charge($lockedBooking, $newTotal, $paidAmtCur);
            $noteAdd = " [Gọi thêm: {$srvRow['name']} x{$qty} (+" . number_format($addedCost, 0, ',', '.') . "đ)]";
            $updStmt = $pdo->prepare("UPDATE bookings SET services_json = ?, total_price = ?, remaining_amount = ?, status = ?, payment_status = ?, note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
            $updStmt->execute([$servicesJson, $newTotal, $syncedState['remaining_amount'], $syncedState['status'], $syncedState['payment_status'], $noteAdd, $code]);

            deduct_service_inventory($pdo, $srvRow['id'], $qty, $code, $unitPrice, 'Gọi thêm vào đơn sân', "Gọi thêm cho đơn #{$code}", $actor['id'] ?? null);
            $pdo->commit();
        } catch (Throwable $srvEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[ADD_SERVICE ERROR] " . $srvEx->getMessage());
            json_error('Lỗi hệ thống khi thêm dịch vụ vào đơn đặt sân.', 500, 'ERR_ADD_SERVICE_FAILED');
        }

        write_audit_log($pdo, 'ADD_SERVICE', $code, null, "{$srvRow['name']} x{$qty} (+{$addedCost}đ)", $actor);

        json_response([
            'success' => true,
            'message' => "Đã thêm {$srvRow['name']} x{$qty} vào đơn {$code}.",
            'data'    => [
                'services'        => $existingServices,
                'addedCost'       => $addedCost,
                'totalPrice'      => $newTotal,
                'remainingAmount' => $syncedState['remaining_amount'],
                'status'          => $syncedState['status'],
                'paymentStatus'   => $syncedState['payment_status']
            ]
        ]);
    }

    if ($subAction === 'early_cancel' || $subAction === 'cancel') {
        $requestedPolicy = sanitize_string($data['policy'] ?? 'auto', 30);
        if ($requestedPolicy !== 'auto' && $requestedPolicy !== '') {
            require_manager_or_admin($pdo);
        }
        $rawReason = trim((string)($data['reason'] ?? ''));

        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
            $lockStmt->execute([$code]);
            $lockedBooking = $lockStmt->fetch();
            if (!$lockedBooking) {
                $pdo->rollBack();
                json_error('Không tìm thấy đơn đặt sân cần hủy.', 404, 'ERR_BOOKING_NOT_FOUND');
            }
            if (in_array((string)($lockedBooking['status'] ?? ''), ['Đã hủy', 'Khách chưa đến', 'completed', 'Hoàn thành'], true)) {
                $pdo->rollBack();
                json_error('Đơn đặt sân này không thể hủy do trạng thái hiện tại là: ' . $lockedBooking['status'], 400, 'ERR_INVALID_BOOKING_STATUS');
            }

            $isPaidOrDeposited = (
                (int)($lockedBooking['paid_amount'] ?? 0) > 0 ||
                in_array($lockedBooking['payment_status'] ?? '', ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%', 'Còn thiếu phần phát sinh', 'deposited', 'completed', 'paid'], true) ||
                (mb_stripos((string)($lockedBooking['payment_status'] ?? ''), 'Đã cọc') !== false)
            );
            if ($isPaidOrDeposited && $rawReason === '') {
                $pdo->rollBack();
                json_error('Đơn đã thu tiền/đặt cọc bắt buộc phải nhập lý do hủy!', 400, 'ERR_CANCEL_REASON_REQUIRED');
            }
            $reason = $rawReason !== '' ? sanitize_string($rawReason, 150) : 'Hủy lịch trước thời hạn';
            $oldStateStr = ($lockedBooking['status'] ?? '') . ' (' . ($lockedBooking['payment_status'] ?? '') . ')';

            $sysSettings = get_system_settings_map($pdo);
            $eval = evaluate_cancellation_policy($lockedBooking, $sysSettings, $pdo);
            $policyRecommended = $eval['policy'];
            $hoursBeforeMatch  = $eval['hours_before_match'];
            $paidBase          = $eval['paid_base'];

            $targetStatus = 'Đã hủy';
            if ($requestedPolicy === '' || $requestedPolicy === 'auto') {
                $appliedPolicy = $eval['policy'];
                $payStatus     = $eval['payment_status'];
                $refundAmount  = $eval['refund_amount'];
            } elseif ($requestedPolicy === 'noshow_forfeit') {
                $targetStatus  = 'Khách chưa đến';
                $appliedPolicy = 'noshow_forfeit';
                $payStatus     = 'Tịch thu cọc 30%';
                $refundAmount  = 0;
            } elseif ($requestedPolicy === 'maintenance') {
                $appliedPolicy = 'maintenance';
                $payStatus     = 'Chờ hoàn cọc 100%';
                $refundAmount  = $paidBase;
            } elseif ($requestedPolicy === 'refund_100') {
                $appliedPolicy = 'refund_100';
                $payStatus     = 'Chờ hoàn cọc 100%';
                $refundAmount  = $paidBase;
            } elseif ($requestedPolicy === 'reserve') {
                $appliedPolicy = 'reserve';
                $payStatus     = 'Bảo lưu cọc 30%';
                $refundAmount  = 0;
            } elseif ($requestedPolicy === 'forfeit_50') {
                $appliedPolicy = 'forfeit_50';
                $payStatus     = 'Chờ hoàn cọc 50%';
                $refundAmount  = (int)round($paidBase * 0.5);
            } elseif ($requestedPolicy === 'forfeit_100') {
                $appliedPolicy = 'forfeit_100';
                $payStatus     = 'Tịch thu cọc 30%';
                $refundAmount  = 0;
            } else {
                $appliedPolicy = $eval['policy'];
                $payStatus     = $eval['payment_status'];
                $refundAmount  = $eval['refund_amount'];
            }

            if ($paidBase <= 0) {
                // T5-01: Đơn chưa thanh toán/chưa cọc bất kể chọn hủy hay no-show đều chuyển thành Đã hủy (doanh thu = 0đ)
                $targetStatus  = 'Đã hủy';
                $appliedPolicy = ($requestedPolicy === 'noshow_forfeit') ? 'unpaid_noshow_cancel' : 'unpaid_free_cancel';
                $payStatus     = 'Đã hủy';
                $refundAmount  = 0;
            }

            $policyNoteMap = [
                'unpaid_free_cancel'   => 'Chưa thanh toán cọc',
                'unpaid_noshow_cancel' => 'Quá giờ chưa cọc',
                'maintenance'          => 'Sân bảo trì - Hoàn 100%',
                'refund_100'           => 'Chờ hoàn cọc 100%',
                'forfeit_50'           => 'Chờ hoàn cọc 50%',
                'forfeit_100'          => 'Không hoàn cọc',
                'reserve'              => 'Bảo lưu cọc',
            ];
            $policyNoteLabel = $policyNoteMap[$appliedPolicy] ?? $payStatus;
            $noteAdd = ($targetStatus === 'Khách chưa đến')
                ? " [Quá 15p khách chưa đến - Đã nhả sân trống: {$reason}]"
                : " [Hủy trước hạn ({$policyNoteLabel}, hoàn " . number_format($refundAmount, 0, ',', '.') . "đ) - {$payStatus}: {$reason}]";

            $refundStatusVal = ($refundAmount > 0 && $targetStatus === 'Đã hủy') ? 'pending' : 'none';
            $refundReqAtVal = ($refundStatusVal === 'pending') ? date('Y-m-d H:i:s') : null;
            $refundBankVal = null;
            $refundAccVal = null;
            $refundHolderVal = null;
            if ($refundStatusVal === 'pending') {
                $payoutTry = normalize_and_validate_refund_payout($data);
                if (!empty($payoutTry['ok'])) {
                    $refundBankVal = $payoutTry['bank_name'];
                    $refundAccVal = $payoutTry['account_no'];
                    $refundHolderVal = $payoutTry['account_name'];
                } else {
                    $refundBankVal = 'Tiền mặt tại quầy';
                }
            }

            if (function_exists('refund_has_columns') && refund_has_columns($pdo)) {
                $stmt = $pdo->prepare("UPDATE bookings SET status = ?, payment_status = ?, remaining_amount = 0, cancel_policy_applied = ?, refund_amount = ?, refund_status = ?, refund_bank_name = ?, refund_account_no = ?, refund_account_name = ?, refund_requested_at = ?, note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
                $stmt->execute([$targetStatus, $payStatus, $appliedPolicy, $refundAmount, $refundStatusVal, $refundBankVal, $refundAccVal, $refundHolderVal, $refundReqAtVal, $noteAdd, $code]);
            } else {
                $stmt = $pdo->prepare("UPDATE bookings SET status = ?, payment_status = ?, remaining_amount = 0, cancel_policy_applied = ?, refund_amount = ?, note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
                $stmt->execute([$targetStatus, $payStatus, $appliedPolicy, $refundAmount, $noteAdd, $code]);
            }

            restore_booking_resources_on_cancel($pdo, $lockedBooking, ($paidBase > 0));
            write_audit_log($pdo, 'CANCEL_BOOKING', $code, $oldStateStr, "{$targetStatus} ({$payStatus}) | Chính sách: {$appliedPolicy} (Đề xuất: {$policyRecommended}, còn {$hoursBeforeMatch}h) | Hoàn: " . number_format($refundAmount, 0, ',', '.') . "đ | Lý do: {$reason}", $actor);
            $pdo->commit();
        } catch (Throwable $cancelEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[ADMIN CANCEL ERROR] " . $cancelEx->getMessage());
            json_error('Lỗi hệ thống khi hủy đơn đặt sân.', 500, 'ERR_CANCEL_FAILED');
        }

        $pNameStmt = $pdo->prepare("SELECT name FROM pitches WHERE id = ? LIMIT 1");
        $pNameStmt->execute([$lockedBooking['pitch_id']]);
        $cancelPitchName = (string)($pNameStmt->fetchColumn() ?: $lockedBooking['pitch_id']);

        $tgMaskedAcc = (!empty($refundAccVal) && function_exists('mask_refund_account_no')) ? mask_refund_account_no($refundAccVal) : '';
        $tgRefundLine = ($refundAmount > 0)
            ? ("• Trạng thái hoàn: ⏳ <b>Chờ hoàn cọc (trong 24h)</b> · " . tg_escape((string)($refundBankVal ?? 'Tiền mặt tại quầy')) . ($tgMaskedAcc !== '' ? (" (<code>" . tg_escape($tgMaskedAcc) . "</code>)") : '') . "\n")
            : '';
        $tgMsg = "⚠️ <b>HỦY CA / NHẢ SÂN TỪ QUẦY</b>\n"
               . "• Mã vé: <code>" . tg_escape($code) . "</code>\n"
               . "• Khách: <b>" . tg_escape($lockedBooking['customer_name'] ?? '') . "</b> (" . tg_escape($lockedBooking['phone'] ?? '') . ")\n"
               . "• Sân: <b>" . tg_escape($cancelPitchName) . "</b> ngày <b>" . date('d/m/Y', strtotime((string)$lockedBooking['booking_date'])) . "</b> (" . tg_escape($lockedBooking['slot_time'] ?? '') . ")\n"
               . "• Kết quả: <b>" . tg_escape($targetStatus) . " (" . tg_escape($payStatus) . ")</b> | Hoàn: " . number_format($refundAmount, 0, ',', '.') . " đ\n"
               . $tgRefundLine
               . "• Lý do: <i>" . tg_escape($reason) . "</i>";
        send_telegram_notification($tgMsg, 'cancel', $pdo);

        send_customer_notification($pdo, 'cancel_booking', [
            'booking_id'    => (int)$lockedBooking['id'],
            'booking_code'  => $code,
            'code'          => $code,
            'customer_name' => (string)$lockedBooking['customer_name'],
            'phone'         => (string)$lockedBooking['phone'],
            'pitch_name'    => $cancelPitchName,
            'date'          => date('d/m/Y', strtotime((string)$lockedBooking['booking_date'])),
            'slot_time'     => (string)$lockedBooking['slot_time'],
            'reason'        => $reason
        ]);

        trigger_waitlist_notification($pdo, (string)$lockedBooking['pitch_id'], (string)$lockedBooking['booking_date'], (string)$lockedBooking['slot_id'], (string)($lockedBooking['slot_time'] ?? ''), $actor, $code);

        json_response([
            'success' => true,
            'message' => ($targetStatus === 'Khách chưa đến')
                ? "Đã chuyển đơn {$code} sang trạng thái Khách chưa đến ({$payStatus})."
                : "Đã hủy đơn {$code} ({$payStatus}).",
            'data' => [
                'code'                => $code,
                'status'              => $targetStatus,
                'paymentStatus'       => $payStatus,
                'cancelPolicyApplied' => $appliedPolicy,
                'policyRecommended'   => $policyRecommended,
                'hoursBeforeMatch'    => $hoursBeforeMatch,
                'refundAmount'        => $refundAmount
            ]
        ]);
    }

    if ($subAction === 'qa_set_test_expiry') {
        require_admin($pdo);
        $noteStr = (string)($oldBooking['note'] ?? '');
        $custStr = (string)($oldBooking['customer_name'] ?? '');
        if (strpos($noteStr, '[TEST]') === false || stripos($custStr, 'Test QA') === false) {
            json_error('Chỉ áp dụng cho đơn kiểm thử [TEST] của Test QA.', 403, 'ERR_QA_TEST_ONLY');
        }
        $offsetSec = max(-7200, min(7200, (int)($data['offset_seconds'] ?? -60)));
        $stmt = $pdo->prepare("UPDATE bookings SET expires_at = DATE_ADD(NOW(), INTERVAL ? SECOND) WHERE code = ?");
        $stmt->execute([$offsetSec, $code]);
        $expStmt = $pdo->prepare("SELECT expires_at FROM bookings WHERE code = ? LIMIT 1");
        $expStmt->execute([$code]);
        json_response([
            'success'    => true,
            'code'       => $code,
            'expires_at' => $expStmt->fetchColumn(),
        ]);
    }

    if ($subAction === 'pay_remaining') {
        $payMethod = sanitize_string($data['pay_method'] ?? 'Tiền mặt tại quầy', 60);
        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
            $lockStmt->execute([$code]);
            $lockedBooking = $lockStmt->fetch();
            if (!$lockedBooking) {
                $pdo->rollBack();
                json_error('Không tìm thấy đơn đặt sân cần tất toán.', 404, 'ERR_BOOKING_NOT_FOUND');
            }
            $curStatus = (string)($lockedBooking['status'] ?? '');
            if (in_array($curStatus, ['Đã hủy', 'Khách chưa đến'], true)) {
                $pdo->rollBack();
                json_error('Không thể thu tiền tất toán cho đơn đã hủy hoặc khách chưa đến.', 400, 'ERR_INVALID_BOOKING_STATUS');
            }
            $totPrice = (int)($lockedBooking['total_price'] ?? 0);
            $paidAmt  = (int)($lockedBooking['paid_amount'] ?? 0);
            $remAmount = max(0, (int)($lockedBooking['remaining_amount'] ?? max(0, $totPrice - $paidAmt)));
            if (in_array($curStatus, ['completed', 'Hoàn thành'], true) && $remAmount <= 0 && $paidAmt >= $totPrice) {
                $pdo->rollBack();
                json_error('Đơn này đã hoàn tất và thanh toán đủ 100%.', 400, 'ERR_ALREADY_PAID');
            }

            $deltaPaid = max(0, $totPrice - $paidAmt);
            $existingCash = max(0, (int)($lockedBooking['cash_paid_amount'] ?? 0));
            $existingTransfer = max(0, (int)($lockedBooking['transfer_paid_amount'] ?? 0));
            $origPayMethod = (string)($lockedBooking['payment_method'] ?? '');
            if ($paidAmt > 0 && $existingCash === 0 && $existingTransfer === 0) {
                if (mb_stripos($origPayMethod, 'Tiền mặt') !== false) {
                    $existingCash = $paidAmt;
                } else {
                    $existingTransfer = $paidAmt;
                }
            }
            if (mb_stripos($payMethod, 'Tiền mặt') !== false) {
                $existingCash += $deltaPaid;
            } else {
                $existingTransfer += $deltaPaid;
            }

            $noteAdd = " [Đã tất toán 100% qua {$payMethod}]";
            $existingNote = (string)($lockedBooking['note'] ?? '');
            $appendNote = ($existingNote !== '' && mb_stripos($existingNote, trim($noteAdd)) !== false) ? '' : $noteAdd;
            $stmt = $pdo->prepare("UPDATE bookings SET status = 'completed', payment_status = 'Đã thanh toán 100%', paid_amount = total_price, cash_paid_amount = ?, transfer_paid_amount = ?, remaining_amount = 0, note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
            $stmt->execute([$existingCash, $existingTransfer, $appendNote, $code]);

            award_booking_loyalty_points($pdo, $lockedBooking, 'Tích điểm tất toán đơn');
            write_audit_log($pdo, 'COLLECT_PAYMENT', $code, (string)$remAmount, "Đã thu đủ 100% qua {$payMethod} (Số tiền: {$remAmount}đ)", $actor);
            $pdo->commit();

            if ($deltaPaid > 0 && function_exists('send_telegram_notification')) {
                $tgMsg = "💵 <b>TẤT TOÁN PHẦN CÒN LẠI</b>\n"
                       . "• Mã vé: <code>" . tg_escape($code) . "</code>\n"
                       . "• Khách: <b>" . tg_escape($lockedBooking['customer_name'] ?? '') . "</b>\n"
                       . "• Thu thêm: <b>+" . number_format($deltaPaid, 0, ',', '.') . " đ</b> (" . tg_escape($payMethod) . ")\n"
                       . "• Tổng đã thu: <b>" . number_format($totPrice, 0, ',', '.') . " đ</b> (100%)\n"
                       . "• Người thu: " . tg_escape($actor['full_name'] ?? $actor['username'] ?? 'Nhân viên');
                send_telegram_notification($tgMsg, 'payment', $pdo);
            }

            json_response(['success' => true, 'message' => "Đã hoàn tất thu tiền 100% cho đơn {$code}."]);
        } catch (Throwable $payEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[PAY_REMAINING ERROR] " . $payEx->getMessage());
            json_error('Lỗi hệ thống khi tất toán đơn đặt sân.', 500, 'ERR_PAY_REMAINING_FAILED');
        }
    }

    if ($subAction === 'complete' || $subAction === 'complete_order') {
        $pdo->beginTransaction();
        try {
            $lockStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
            $lockStmt->execute([$code]);
            $lockedBooking = $lockStmt->fetch();
            if (!$lockedBooking) {
                $pdo->rollBack();
                json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
            }
            $curStatus = (string)($lockedBooking['status'] ?? '');
            if (in_array($curStatus, ['Đã hủy', 'Khách chưa đến'], true)) {
                $pdo->rollBack();
                json_error('Không thể hoàn tất đơn đặt sân đã hủy hoặc khách chưa đến.', 400, 'ERR_INVALID_BOOKING_STATUS');
            }
            if (in_array($curStatus, ['completed', 'Hoàn thành'], true)) {
                $pdo->rollBack();
                json_response(['success' => true, 'idempotent' => true, 'message' => "Đơn {$code} đã ở trạng thái hoàn tất."]);
            }
            $totPrice = (int)($lockedBooking['total_price'] ?? 0);
            $paidAmt  = (int)($lockedBooking['paid_amount'] ?? 0);
            if ($totPrice > $paidAmt) {
                $pdo->rollBack();
                $diff = $totPrice - $paidAmt;
                json_error("Không thể hoàn tất đơn đặt sân khi chưa thanh toán đủ (Còn thiếu: " . number_format($diff, 0, ',', '.') . "đ). Vui lòng thu đủ hoặc Điều chỉnh giảm trước khi hoàn tất.", 400, 'ERR_UNPAID_COMPLETION');
            }
            $stmt = $pdo->prepare("UPDATE bookings SET status = 'completed', remaining_amount = GREATEST(0, total_price - paid_amount) WHERE code = ?");
            $stmt->execute([$code]);
            award_booking_loyalty_points($pdo, $lockedBooking, 'Tích điểm tất toán đơn');
            write_audit_log($pdo, 'COMPLETE_BOOKING', $code, $curStatus, 'completed', $actor);
            $pdo->commit();
            json_response(['success' => true, 'message' => "Đã chuyển đơn {$code} sang trạng thái hoàn tất."]);
        } catch (Throwable $compEx) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[COMPLETE BOOKING ERROR] " . $compEx->getMessage());
            json_error('Lỗi hệ thống khi hoàn tất đơn đặt sân.', 500, 'ERR_COMPLETE_FAILED');
        }
    }

    json_response(['success' => false, 'message' => 'Hành động con không hợp lệ.'], 400);
}

function handle_admin_adjust_discount(PDO $pdo, array $data, string $method, array $actor): void {
    if ($method !== 'POST') {
        json_error('Phương thức không được hỗ trợ.', 405, 'ERR_METHOD_NOT_ALLOWED');
    }
    // Bắt buộc quyền Quản trị viên (Admin)
    $admin = require_admin($pdo);

    $code = trim(sanitize_string($data['code'] ?? $data['booking_code'] ?? '', 40));
    if ($code === '') {
        json_error('Thiếu mã đơn đặt sân (code).', 400, 'ERR_MISSING_BOOKING_CODE');
    }

    $reason = trim(sanitize_string($data['reason'] ?? '', 500));
    if ($reason === '') {
        json_error('Bắt buộc nhập lý do điều chỉnh giảm giá đơn đặt sân.', 400, 'ERR_MISSING_REASON');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$code]);
        $booking = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error('Không tìm thấy đơn đặt sân tương ứng.', 404, 'ERR_BOOKING_NOT_FOUND');
        }

        $oldTotal = (int)($booking['total_price'] ?? 0);
        $paidAmt  = (int)($booking['paid_amount'] ?? 0);

        if (isset($data['new_total_price'])) {
            $newTotal = max(0, (int)$data['new_total_price']);
            $diffDiscount = max(0, $oldTotal - $newTotal);
        } elseif (isset($data['discount_amount']) || isset($data['discount']) || isset($data['amount'])) {
            $diffDiscount = max(0, (int)($data['discount_amount'] ?? $data['discount'] ?? $data['amount'] ?? 0));
            if ($diffDiscount <= 0) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                json_error('Số tiền điều chỉnh giảm phải lớn hơn 0.', 400, 'ERR_INVALID_DISCOUNT');
            }
            $newTotal = max(0, $oldTotal - $diffDiscount);
        } else {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            json_error('Thiếu số tiền giảm giá (discount_amount hoặc new_total_price).', 400, 'ERR_MISSING_AMOUNT');
        }

        $newRemaining = max(0, $newTotal - $paidAmt);
        $noteAdd = " [Điều chỉnh giảm " . number_format($diffDiscount, 0, ',', '.') . "đ. Lý do: {$reason}]";

        $updStmt = $pdo->prepare("UPDATE bookings SET total_price = ?, remaining_amount = ?, note = CONCAT(IFNULL(note,''), ?) WHERE code = ?");
        $updStmt->execute([$newTotal, $newRemaining, $noteAdd, $code]);

        $ip = get_client_ip();
        $adminId = (int)$admin['id'];
        $oldVal = "total_price: {$oldTotal}";
        $newVal = "total_price: {$newTotal} | discount: {$diffDiscount} | Lý do: {$reason}";

        write_audit_log($pdo, 'ADJUST_DISCOUNT', $code, $oldVal, $newVal, $admin);

        require_once __DIR__ . '/AdminLogService.php';
        AdminLogService::record(
            $pdo,
            $adminId,
            'ADJUST_DISCOUNT',
            'booking',
            $code,
            ['total_price' => $oldTotal, 'remaining_amount' => (int)($booking['remaining_amount'] ?? 0)],
            ['total_price' => $newTotal, 'remaining_amount' => $newRemaining, 'reason' => $reason],
            $ip
        );

        $pdo->commit();

        json_response([
            'success' => true,
            'message' => "Đã điều chỉnh giảm tổng tiền đơn {$code} từ " . number_format($oldTotal, 0, ',', '.') . "đ xuống " . number_format($newTotal, 0, ',', '.') . "đ.",
            'data'    => [
                'code'            => $code,
                'old_total_price' => $oldTotal,
                'new_total_price' => $newTotal,
                'discount_amount' => $diffDiscount,
                'paid_amount'     => $paidAmt,
                'remaining_amount'=> $newRemaining,
                'reason'          => $reason
            ]
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[ADJUST_DISCOUNT ERROR] " . $e->getMessage());
        json_error('Lỗi hệ thống khi điều chỉnh giảm giá đơn.', 500, 'ERR_ADJUST_DISCOUNT_FAILED');
    }
}

function get_manager_refund_limit_vnd(?PDO $pdo): int {
    if (!$pdo) {
        return 500000;
    }
    $settings = get_system_settings_map($pdo);
    return max(0, (int)($settings['manager_refund_limit_vnd'] ?? 500000));
}

function handle_admin_pending_refunds(PDO $pdo, array $actor): void {
    $actor = require_staff_or_admin($pdo);
    if (function_exists('transition_expired_paid_deposits_to_refund')) {
        transition_expired_paid_deposits_to_refund($pdo);
    }
    $role = strtolower((string)($actor['role'] ?? 'staff'));
    $filter = strtolower(sanitize_string($_GET['status'] ?? $_GET['filter'] ?? 'pending', 20));
    if (!in_array($filter, ['pending', 'done', 'all'], true)) {
        $filter = 'pending';
    }

    if (!function_exists('refund_has_columns') || !refund_has_columns($pdo)) {
        json_response([
            'success' => true,
            'data'    => [],
            'summary' => [
                'pendingCount'          => 0,
                'pendingAmount'         => 0,
                'overdue24hCount'       => 0,
                'managerRefundLimitVnd' => get_manager_refund_limit_vnd($pdo),
                'actorRole'             => $role,
            ]
        ]);
    }

    $limitVnd = get_manager_refund_limit_vnd($pdo);
    $whereClause = "b.refund_status = 'pending'";
    if ($filter === 'done') {
        $whereClause = "b.refund_status = 'done'";
    } elseif ($filter === 'all') {
        $whereClause = "b.refund_status IN ('pending', 'done')";
    }

    $stmt = $pdo->query("
        SELECT b.id, b.code, b.customer_name, b.phone, b.pitch_id, COALESCE(p.name, b.pitch_id) AS pitch_name,
               b.booking_date, b.slot_time, b.total_price, b.deposit_amount, b.paid_amount,
               b.status, b.payment_status, b.cancel_policy_applied, b.refund_amount, b.refund_status,
               b.refund_bank_name, b.refund_account_no, b.refund_account_name,
               b.refund_requested_at, b.refund_done_at, b.refund_done_by, b.refund_transfer_ref,
               u.full_name AS done_by_name, u.username AS done_by_username
        FROM bookings b
        LEFT JOIN pitches p ON p.id = b.pitch_id
        LEFT JOIN users u ON u.id = b.refund_done_by
        WHERE {$whereClause}
        ORDER BY (b.refund_status = 'pending') DESC, COALESCE(b.refund_requested_at, b.created_at) ASC, b.id DESC
        LIMIT 200
    ");
    $rows = $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];

    $nowTs = time();
    $isMgrOrAdmin = in_array($role, ['admin', 'manager'], true);
    $isAdmin = ($role === 'admin');
    $list = [];
    foreach ($rows as $r) {
        $refundAmt = max(0, (int)($r['refund_amount'] ?? 0));
        $reqAt = (string)($r['refund_requested_at'] ?? '');
        $reqTs = $reqAt !== '' ? strtotime($reqAt) : false;
        $hoursWaiting = ($reqTs !== false) ? round(max(0, ($nowTs - $reqTs) / 3600.0), 1) : 0.0;
        $isPending = ((string)($r['refund_status'] ?? 'none') === 'pending');
        $isOverdue24h = $isPending && ($hoursWaiting >= 24.0);
        $bankName = (string)($r['refund_bank_name'] ?? '');
        $isCash = (mb_strtolower($bankName, 'UTF-8') === 'tiền mặt tại quầy');
        $overLimit = ($refundAmt >= $limitVnd);

        $list[] = [
            'id'                   => (int)$r['id'],
            'code'                 => (string)$r['code'],
            'customerName'         => (string)($r['customer_name'] ?? ''),
            'phone'                => (string)($r['phone'] ?? ''),
            'pitchName'            => (string)($r['pitch_name'] ?? $r['pitch_id']),
            'bookingDate'          => (string)($r['booking_date'] ?? ''),
            'slotTime'             => (string)($r['slot_time'] ?? ''),
            'paymentStatus'        => (string)($r['payment_status'] ?? ''),
            'refundAmount'         => $refundAmt,
            'refundStatus'         => (string)($r['refund_status'] ?? 'none'),
            'refundBankName'       => $bankName,
            'refundAccountMasked'  => mask_refund_account_no($r['refund_account_no'] ?? null),
            'refundAccountName'    => (string)($r['refund_account_name'] ?? ''),
            'isCashRefund'         => $isCash,
            'refundRequestedAt'    => $reqAt,
            'refundDoneAt'         => (string)($r['refund_done_at'] ?? ''),
            'refundDoneByName'     => (string)($r['done_by_name'] ?? $r['done_by_username'] ?? ''),
            'refundTransferRef'    => (string)($r['refund_transfer_ref'] ?? ''),
            'hoursWaiting'         => $hoursWaiting,
            'isOverdue24h'         => $isOverdue24h,
            'overManagerLimit'     => $overLimit,
            'canRevealAccount'     => $isMgrOrAdmin,
            'canConfirm'           => $isPending && ($isAdmin || ($role === 'manager' && !$overLimit)),
            'canEditOrCancel'      => $isPending && $isAdmin,
        ];
    }

    $aggRow = $pdo->query("
        SELECT
            COUNT(*) AS cnt,
            COALESCE(SUM(refund_amount), 0) AS total_amt,
            COALESCE(SUM(CASE WHEN refund_requested_at IS NOT NULL AND refund_requested_at <= DATE_SUB(NOW(), INTERVAL 24 HOUR) THEN 1 ELSE 0 END), 0) AS overdue_cnt
        FROM bookings
        WHERE refund_status = 'pending'
    ")->fetch(PDO::FETCH_ASSOC) ?: [];

    json_response([
        'success' => true,
        'data'    => $list,
        'summary' => [
            'pendingCount'          => (int)($aggRow['cnt'] ?? 0),
            'pendingAmount'         => (int)($aggRow['total_amt'] ?? 0),
            'overdue24hCount'       => (int)($aggRow['overdue_cnt'] ?? 0),
            'managerRefundLimitVnd' => $limitVnd,
            'actorRole'             => $role,
        ]
    ]);
}

function handle_admin_refund_reveal_account(PDO $pdo, array $data, array $actor): void {
    $mgr = require_manager_or_admin($pdo);
    $role = strtolower((string)($mgr['role'] ?? ''));
    $code = sanitize_string($data['code'] ?? '', 40);
    if ($code === '') {
        json_error('Thiếu mã đơn đặt sân.', 400, 'ERR_MISSING_CODE');
    }

    $stmt = $pdo->prepare("SELECT id, code, customer_name, phone, refund_amount, refund_status, refund_bank_name, refund_account_no, refund_account_name, refund_requested_at, payment_status FROM bookings WHERE code = ? LIMIT 1");
    $stmt->execute([$code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
    }
    if (!in_array((string)($row['refund_status'] ?? 'none'), ['pending', 'done'], true)) {
        json_error('Đơn đặt sân này không có yêu cầu hoàn cọc.', 400, 'ERR_NO_REFUND_REQUEST');
    }

    $refundAmt = max(0, (int)($row['refund_amount'] ?? 0));
    $bankName = (string)($row['refund_bank_name'] ?? '');
    $fullAcc = (string)($row['refund_account_no'] ?? '');
    $maskedAcc = mask_refund_account_no($fullAcc);
    $accName = (string)($row['refund_account_name'] ?? '');
    $isCash = (mb_strtolower($bankName, 'UTF-8') === 'tiền mặt tại quầy');
    $limitVnd = get_manager_refund_limit_vnd($pdo);
    $overLimit = ($refundAmt >= $limitVnd);

    $auditNew = "Xem thông tin STK nhận hoàn cọc (" . ($isCash ? 'Tiền mặt tại quầy' : "{$bankName} - {$maskedAcc}") . ") | Số tiền: " . number_format($refundAmt, 0, ',', '.') . "đ";
    write_audit_log($pdo, 'REFUND_ACCOUNT_VIEW', $code, null, $auditNew, $mgr);

    $transferContent = 'HOAN COC ' . $code;
    $vietqrUrl = $isCash ? null : refund_build_vietqr_url($bankName, $fullAcc, $accName, $refundAmt, $code);

    json_response([
        'success' => true,
        'data'    => [
            'code'                  => $code,
            'customerName'          => (string)($row['customer_name'] ?? ''),
            'phone'                 => (string)($row['phone'] ?? ''),
            'paymentStatus'         => (string)($row['payment_status'] ?? ''),
            'refundAmount'          => $refundAmt,
            'refundStatus'          => (string)$row['refund_status'],
            'refundBankName'        => $bankName,
            'refundAccountNo'       => $fullAcc,
            'refundAccountMasked'   => $maskedAcc,
            'refundAccountName'     => $accName,
            'isCashRefund'          => $isCash,
            'transferContent'       => $transferContent,
            'vietqrUrl'             => $vietqrUrl,
            'overManagerLimit'      => $overLimit,
            'managerRefundLimitVnd' => $limitVnd,
            'canConfirm'            => ((string)$row['refund_status'] === 'pending') && ($role === 'admin' || ($role === 'manager' && !$overLimit)),
        ]
    ]);
}

function handle_admin_confirm_refund(PDO $pdo, array $data, array $actor): void {
    $mgr = require_manager_or_admin($pdo);
    $role = strtolower((string)($mgr['role'] ?? ''));
    $code = sanitize_string($data['code'] ?? '', 40);
    $transferRef = sanitize_string((string)($data['refund_transfer_ref'] ?? $data['transferRef'] ?? $data['transfer_ref'] ?? ''), 100);

    if ($code === '') {
        json_error('Thiếu mã đơn đặt sân.', 400, 'ERR_MISSING_CODE');
    }
    if (mb_strlen($transferRef, 'UTF-8') < 2) {
        json_error('Vui lòng nhập mã giao dịch chuyển khoản / số phiếu chi xác nhận đã hoàn.', 400, 'ERR_REFUND_REF_REQUIRED');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
        }
        if ((string)($row['refund_status'] ?? 'none') !== 'pending') {
            $pdo->rollBack();
            json_error('Yêu cầu hoàn cọc này đã được xác nhận trước đó hoặc không ở trạng thái chờ hoàn.', 409, 'ERR_REFUND_NOT_PENDING');
        }

        $refundAmt = max(0, (int)($row['refund_amount'] ?? 0));
        $limitVnd = get_manager_refund_limit_vnd($pdo);
        if ($role === 'manager' && $refundAmt >= $limitVnd) {
            $pdo->rollBack();
            json_error('Đơn hoàn cọc từ ' . number_format($limitVnd, 0, ',', '.') . 'đ trở lên vượt hạn mức Quản lý — chỉ Chủ sân (Admin) được xác nhận.', 403, 'ERR_REFUND_LIMIT_EXCEEDED');
        }

        $curPayStatus = (string)($row['payment_status'] ?? '');
        $isPartial50 = ((string)($row['cancel_policy_applied'] ?? '') === 'forfeit_50')
            || (mb_stripos($curPayStatus, '50%') !== false);
        $newPayStatus = $isPartial50 ? 'Đã hoàn cọc 50%' : 'Đã hoàn cọc 100%';
        $doneAt = date('Y-m-d H:i:s');
        $doneBy = !empty($mgr['id']) ? (int)$mgr['id'] : null;

        $upd = $pdo->prepare("UPDATE bookings SET refund_status = 'done', payment_status = ?, refund_done_at = ?, refund_done_by = ?, refund_transfer_ref = ? WHERE id = ? AND refund_status = 'pending'");
        $upd->execute([$newPayStatus, $doneAt, $doneBy, $transferRef, (int)$row['id']]);
        if ($upd->rowCount() !== 1) {
            $pdo->rollBack();
            json_error('Yêu cầu hoàn cọc này vừa được xử lý trước đó.', 409, 'ERR_REFUND_NOT_PENDING');
        }

        $maskedAcc = mask_refund_account_no($row['refund_account_no'] ?? null);
        $bankName = (string)($row['refund_bank_name'] ?? 'Tiền mặt tại quầy');
        $auditNew = "{$newPayStatus} | Số tiền: " . number_format($refundAmt, 0, ',', '.') . "đ | Mã GD: {$transferRef} | NH: {$bankName}" . ($maskedAcc !== '' ? " ({$maskedAcc})" : '');
        write_audit_log($pdo, 'REFUND_DONE', $code, $curPayStatus . ' (pending)', $auditNew, $mgr);

        $pdo->commit();

        if (function_exists('send_telegram_notification')) {
            $tgMsg = "✅ <b>ĐÃ HOÀN CỌC CHO KHÁCH</b>\n"
                   . "• Mã đơn: <code>" . tg_escape($code) . "</code>\n"
                   . "• Khách: <b>" . tg_escape($row['customer_name'] ?? '') . "</b>\n"
                   . "• Số tiền: <b>" . number_format($refundAmt, 0, ',', '.') . " đ</b> ({$newPayStatus})\n"
                   . "• Kênh: " . tg_escape($bankName) . ($maskedAcc !== '' ? " (<code>" . tg_escape($maskedAcc) . "</code>)" : '') . "\n"
                   . "• Mã GD: <code>" . tg_escape($transferRef) . "</code>\n"
                   . "• Người xác nhận: " . tg_escape($mgr['full_name'] ?? $mgr['username'] ?? 'Quản lý');
            send_telegram_notification($tgMsg, 'cancel', $pdo);
        }

        json_response([
            'success' => true,
            'message' => "Đã xác nhận hoàn cọc " . number_format($refundAmt, 0, ',', '.') . "đ cho đơn {$code} ({$newPayStatus}).",
            'data'    => [
                'code'              => $code,
                'refundStatus'      => 'done',
                'paymentStatus'     => $newPayStatus,
                'refundAmount'      => $refundAmt,
                'refundTransferRef' => $transferRef,
                'refundDoneAt'      => $doneAt,
            ]
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[CONFIRM_REFUND ERROR] " . $e->getMessage());
        json_error('Lỗi hệ thống khi xác nhận hoàn cọc.', 500, 'ERR_CONFIRM_REFUND_FAILED');
    }
}

function handle_admin_update_refund_request(PDO $pdo, array $data, array $actor): void {
    $admin = require_admin($pdo);
    $code = sanitize_string($data['code'] ?? '', 40);
    if ($code === '') {
        json_error('Thiếu mã đơn đặt sân.', 400, 'ERR_MISSING_CODE');
    }
    $payout = normalize_and_validate_refund_payout($data);
    if (empty($payout['ok'])) {
        json_error($payout['message'] ?? 'Thông tin ngân hàng nhận hoàn cọc không hợp lệ.', 400, $payout['ref_code'] ?? 'ERR_INVALID_REFUND_ACCOUNT');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
        }
        if ((string)($row['refund_status'] ?? 'none') !== 'pending') {
            $pdo->rollBack();
            json_error('Chỉ được sửa thông tin nhận hoàn khi đơn đang ở trạng thái chờ hoàn.', 409, 'ERR_REFUND_NOT_PENDING');
        }

        $oldMasked = mask_refund_account_no($row['refund_account_no'] ?? null);
        $oldDesc = (string)($row['refund_bank_name'] ?? '') . ($oldMasked !== '' ? " ({$oldMasked})" : '');
        $newMasked = mask_refund_account_no($payout['account_no']);
        $newDesc = (string)$payout['bank_name'] . ($newMasked !== '' ? " ({$newMasked})" : '');

        $upd = $pdo->prepare("UPDATE bookings SET refund_bank_name = ?, refund_account_no = ?, refund_account_name = ? WHERE id = ? AND refund_status = 'pending'");
        $upd->execute([$payout['bank_name'], $payout['account_no'], $payout['account_name'], (int)$row['id']]);
        write_audit_log($pdo, 'REFUND_UPDATE', $code, $oldDesc, $newDesc, $admin);
        $pdo->commit();

        json_response([
            'success' => true,
            'message' => "Đã cập nhật thông tin nhận hoàn cọc cho đơn {$code}.",
            'data'    => [
                'code'                => $code,
                'refundBankName'      => $payout['bank_name'],
                'refundAccountMasked' => $newMasked,
                'refundAccountName'   => $payout['account_name'],
            ]
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[UPDATE_REFUND_REQUEST ERROR] " . $e->getMessage());
        json_error('Lỗi hệ thống khi cập nhật yêu cầu hoàn cọc.', 500, 'ERR_UPDATE_REFUND_FAILED');
    }
}

function handle_admin_cancel_refund_request(PDO $pdo, array $data, array $actor): void {
    $admin = require_admin($pdo);
    $code = sanitize_string($data['code'] ?? '', 40);
    $reason = sanitize_string((string)($data['reason'] ?? ''), 255);
    if ($code === '') {
        json_error('Thiếu mã đơn đặt sân.', 400, 'ERR_MISSING_CODE');
    }
    if (mb_strlen(trim($reason), 'UTF-8') < 5) {
        json_error('Vui lòng nhập lý do hủy yêu cầu hoàn cọc (tối thiểu 5 ký tự).', 400, 'ERR_REASON_REQUIRED');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            $pdo->rollBack();
            json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
        }
        if ((string)($row['refund_status'] ?? 'none') !== 'pending') {
            $pdo->rollBack();
            json_error('Chỉ được hủy yêu cầu hoàn cọc khi đơn đang ở trạng thái chờ hoàn.', 409, 'ERR_REFUND_NOT_PENDING');
        }

        $oldAmt = max(0, (int)($row['refund_amount'] ?? 0));
        $oldMasked = mask_refund_account_no($row['refund_account_no'] ?? null);
        $oldVal = (string)($row['payment_status'] ?? '') . " | " . number_format($oldAmt, 0, ',', '.') . "đ" . ($oldMasked !== '' ? " ({$oldMasked})" : '');
        $noteAdd = " [Admin hủy yêu cầu hoàn cọc: {$reason}]";

        $upd = $pdo->prepare("UPDATE bookings SET refund_status = 'none', refund_amount = 0, payment_status = 'Đã hủy', note = CONCAT(IFNULL(note,''), ?) WHERE id = ? AND refund_status = 'pending'");
        $upd->execute([$noteAdd, (int)$row['id']]);
        write_audit_log($pdo, 'REFUND_CANCEL', $code, $oldVal, "Đã hủy yêu cầu hoàn cọc | Lý do: {$reason}", $admin);
        $pdo->commit();

        json_response([
            'success' => true,
            'message' => "Đã hủy yêu cầu hoàn cọc của đơn {$code}.",
            'data'    => ['code' => $code, 'refundStatus' => 'none', 'paymentStatus' => 'Đã hủy']
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[CANCEL_REFUND_REQUEST ERROR] " . $e->getMessage());
        json_error('Lỗi hệ thống khi hủy yêu cầu hoàn cọc.', 500, 'ERR_CANCEL_REFUND_FAILED');
    }
}

function process_maintenance_activation(PDO $pdo, string $pitchId, string $startDate, string $endDate, string $startTime, string $endTime, string $reason, array $actor): array {
    $autoCancelledCodes = [];
    $affectedBookings = [];
    try {
        $mStart = parse_time_to_minutes($startTime) ?? (5 * 60 + 30);
        $mEnd   = parse_time_to_minutes($endTime) ?? (23 * 60);
        $conflictIds = get_conflicting_pitch_ids($pitchId);
        $ph = sql_in_placeholders($conflictIds);
        $hasMaintCols = db_table_has_column($pdo, 'bookings', 'maintenance_affected');

        $stmt = $pdo->prepare("
            SELECT b.*, p.name AS pitch_name
            FROM bookings b
            LEFT JOIN pitches p ON p.id = b.pitch_id
            WHERE b.pitch_id IN ({$ph})
              AND b.booking_date BETWEEN ? AND ?
              AND b.status NOT IN ('Đã hủy', 'Khách chưa đến', 'Hoàn thành')
              AND b.payment_status NOT IN ('Đã hủy', 'Tịch thu cọc 30%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc')
            ORDER BY b.booking_date ASC, b.slot_time ASC
        ");
        $stmt->execute(array_merge($conflictIds, [$startDate, $endDate]));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            $slotRange = parse_slot_time_range((string)($row['slot_time'] ?? ''));
            if ($slotRange !== null && $mEnd > $mStart && !time_ranges_overlap($slotRange['startMin'], $slotRange['endMin'], $mStart, $mEnd)) {
                continue;
            }
            $paidAmt = max(0, (int)($row['paid_amount'] ?? 0));
            $paySt   = (string)($row['payment_status'] ?? '');
            $payMeth = (string)($row['payment_method'] ?? '');
            $isPaid  = $paidAmt > 0
                || (mb_stripos($paySt, 'Đã cọc') !== false)
                || in_array($paySt, ['Đã thanh toán đủ', 'Đã thanh toán 100%', 'deposited', 'completed', 'paid'], true);
            $isWalkinUnpaidHold = (mb_stripos($payMeth, 'Khách quen') !== false || mb_stripos($payMeth, 'Chưa cọc') !== false);

            if (!$isPaid && !$isWalkinUnpaidHold && in_array($paySt, ['Chờ duyệt cọc', 'Chờ cọc 30%'], true)) {
                $pdo->prepare("UPDATE bookings SET status = 'Đã hủy', payment_status = 'Đã hủy', remaining_amount = 0, refund_amount = 0, cancel_policy_applied = 'maintenance_auto_cancel', note = CONCAT(IFNULL(note, ''), ?) WHERE id = ? AND status NOT IN ('Đã hủy', 'Khách chưa đến')")
                    ->execute([" [Tự động hủy do sân bảo trì: {$reason}]", (int)$row['id']]);
                if (function_exists('restore_booking_resources_on_cancel')) {
                    restore_booking_resources_on_cancel($pdo, $row, false);
                }
                write_audit_log($pdo, 'MAINTENANCE_AUTO_CANCEL_HOLD', (string)$row['code'], "{$row['status']} ({$paySt})", "Đã hủy tự động giữ chỗ chưa cọc do bảo trì {$pitchId}: {$reason}", $actor);
                $autoCancelledCodes[] = (string)$row['code'];
            } else {
                if ($hasMaintCols) {
                    $pdo->prepare("UPDATE bookings SET maintenance_affected = 1, maintenance_reason = ? WHERE id = ?")
                        ->execute([mb_substr($reason, 0, 250), (int)$row['id']]);
                }
                if (function_exists('send_customer_notification_deferred')) {
                    send_customer_notification_deferred($pdo, 'maintenance_affected', [
                        'booking_id'    => (int)$row['id'],
                        'booking_code'  => (string)$row['code'],
                        'code'          => (string)$row['code'],
                        'customer_name' => (string)($row['customer_name'] ?? ''),
                        'phone'         => (string)($row['phone'] ?? ''),
                        'pitch_name'    => (string)($row['pitch_name'] ?? $row['pitch_id']),
                        'date'          => date('d/m/Y', strtotime((string)$row['booking_date'])),
                        'slot_time'     => (string)($row['slot_time'] ?? ''),
                        'reason'        => $reason,
                    ]);
                }
                $affectedBookings[] = [
                    'id'                => (int)$row['id'],
                    'code'              => (string)$row['code'],
                    'pitchId'           => (string)$row['pitch_id'],
                    'pitchName'         => (string)($row['pitch_name'] ?? $row['pitch_id']),
                    'customerName'      => (string)($row['customer_name'] ?? ''),
                    'phone'             => (string)($row['phone'] ?? ''),
                    'bookingDate'       => (string)$row['booking_date'],
                    'slotId'            => (string)$row['slot_id'],
                    'slotTime'          => (string)($row['slot_time'] ?? ''),
                    'status'            => (string)$row['status'],
                    'paymentStatus'     => $paySt,
                    'totalPrice'        => (int)($row['total_price'] ?? 0),
                    'paidAmount'        => $paidAmt,
                    'maintenanceReason' => $reason,
                ];
            }
        }
    } catch (Throwable $e) {
        error_log('[PROCESS MAINTENANCE ACTIVATION WARN] ' . $e->getMessage());
    }
    return [
        'autoCancelledCodes' => $autoCancelledCodes,
        'affectedBookings'   => $affectedBookings,
    ];
}

function clear_maintenance_flags_for_pitch(PDO $pdo, string $pitchId): void {
    try {
        if (!db_table_has_column($pdo, 'bookings', 'maintenance_affected')) {
            return;
        }
        $conflictIds = get_conflicting_pitch_ids($pitchId);
        $ph = sql_in_placeholders($conflictIds);
        $stmt = $pdo->prepare("SELECT id, pitch_id, booking_date, slot_id, slot_time, weeks_count FROM bookings WHERE pitch_id IN ({$ph}) AND maintenance_affected = 1 AND status NOT IN ('Đã hủy', 'Khách chưa đến', 'Hoàn thành')");
        $stmt->execute($conflictIds);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $stillInMaint = false;
            foreach (booking_occurrence_dates($row) as $occDate) {
                if (is_pitch_in_maintenance($pdo, (string)$row['pitch_id'], $occDate, (string)($row['slot_time'] ?? ''), (string)($row['slot_id'] ?? ''))) {
                    $stillInMaint = true;
                    break;
                }
            }
            if (!$stillInMaint) {
                $pdo->prepare("UPDATE bookings SET maintenance_affected = 0, maintenance_reason = NULL WHERE id = ?")->execute([(int)$row['id']]);
            }
        }
    } catch (Throwable $e) {
        error_log('[CLEAR MAINTENANCE FLAGS WARN] ' . $e->getMessage());
    }
}

function handle_admin_reschedule_booking(PDO $pdo, array $data, array $actor): void {
    $code      = strtoupper(sanitize_string($data['code'] ?? '', 40));
    $newDate   = sanitize_string($data['new_date'] ?? $data['date'] ?? '', 15);
    $newSlotId = sanitize_string($data['new_slot_id'] ?? $data['slot_id'] ?? '', 20);
    $newPitch  = sanitize_string($data['new_pitch_id'] ?? $data['pitch_id'] ?? '', 20);
    $reason    = sanitize_string($data['reason'] ?? 'Dời lịch do bảo trì sân', 150);

    if ($code === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate) || $newSlotId === '') {
        json_error('Thiếu mã đơn, ngày mới hoặc khung giờ mới hợp lệ.', 400, 'ERR_INVALID_PARAMS');
    }
    if ($newDate < date('Y-m-d')) {
        json_error('Không thể dời lịch về ngày trong quá khứ.', 400, 'ERR_PAST_DATE');
    }

    try {
        $pdo->beginTransaction();
        $bStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? LIMIT 1 FOR UPDATE");
        $bStmt->execute([$code]);
        $booking = $bStmt->fetch(PDO::FETCH_ASSOC);
        if (!$booking) {
            $pdo->rollBack();
            json_error('Không tìm thấy đơn đặt sân.', 404, 'ERR_BOOKING_NOT_FOUND');
        }
        if (in_array((string)$booking['status'], ['Đã hủy', 'Khách chưa đến', 'Hoàn thành', 'completed'], true)) {
            $pdo->rollBack();
            json_error('Không thể dời lịch đơn ở trạng thái hiện tại.', 400, 'ERR_INVALID_BOOKING_STATUS');
        }

        $targetPitchId = $newPitch !== '' ? $newPitch : (string)$booking['pitch_id'];
        $pStmt = $pdo->prepare("SELECT id, name, type, status FROM pitches WHERE id = ? LIMIT 1 FOR UPDATE");
        $pStmt->execute([$targetPitchId]);
        $pitch = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$pitch || in_array($pitch['status'], ['Bảo trì', 'Ẩn'], true)) {
            $pdo->rollBack();
            json_error('Sân đích không tồn tại hoặc đang bảo trì/tạm ẩn.', 400, 'ERR_PITCH_UNAVAILABLE');
        }

        $sStmt = $pdo->prepare("SELECT id, slot_time, start_time FROM time_slots WHERE id = ? LIMIT 1");
        $sStmt->execute([$newSlotId]);
        $slot = $sStmt->fetch(PDO::FETCH_ASSOC);
        if (!$slot) {
            $pdo->rollBack();
            json_error('Khung giờ mới không hợp lệ.', 400, 'ERR_INVALID_SLOT');
        }

        if ($newDate === date('Y-m-d')) {
            $sStart = substr(trim((string)($slot['start_time'] ?? explode('-', (string)$slot['slot_time'])[0])), 0, 5);
            if ($sStart !== '' && $sStart <= date('H:i')) {
                $pdo->rollBack();
                json_error('Khung giờ mới hôm nay đã qua.', 400, 'ERR_SLOT_IN_PAST');
            }
        }

        $weeksCount = max(1, (int)($booking['weeks_count'] ?? 1));
        $baseTs = strtotime($newDate);
        for ($k = 0; $k < $weeksCount; $k++) {
            $checkDate = date('Y-m-d', strtotime("+{$k} week", $baseTs));
            $conflict = find_booking_conflict($pdo, $targetPitchId, $checkDate, $newSlotId, $code);
            if ($conflict) {
                $pdo->rollBack();
                json_error("Khung giờ {$slot['slot_time']} ngày {$checkDate} tại {$pitch['name']} đã có đơn #{$conflict['code']}.", 409, 'ERR_DOUBLE_BOOKING');
            }
            if (is_pitch_in_maintenance($pdo, $targetPitchId, $checkDate, (string)$slot['slot_time'], $newSlotId)) {
                $pdo->rollBack();
                $pitchLabel = function_exists('format_pitch_display_label') ? format_pitch_display_label((string)$pitch['name'], true) : (string)$pitch['name'];
                json_error("{$pitchLabel} đang có lịch bảo trì vào ngày {$checkDate} khung giờ {$slot['slot_time']}.", 400, 'ERR_PITCH_MAINTENANCE');
            }
        }

        $oldInfo = "{$booking['pitch_id']} | {$booking['booking_date']} ({$booking['slot_time']})";
        $newInfo = "{$targetPitchId} | {$newDate} ({$slot['slot_time']})";
        $hasMaintCols = db_table_has_column($pdo, 'bookings', 'maintenance_affected');
        $maintSql = $hasMaintCols ? ', maintenance_affected = 0, maintenance_reason = NULL' : '';
        $noteAdd = " [Dời lịch từ {$oldInfo} sang {$newInfo}: {$reason}]";

        $upd = $pdo->prepare("UPDATE bookings SET pitch_id = ?, booking_date = ?, slot_id = ?, slot_time = ?{$maintSql}, note = CONCAT(IFNULL(note, ''), ?) WHERE id = ?");
        $upd->execute([$targetPitchId, $newDate, $newSlotId, $slot['slot_time'], $noteAdd, (int)$booking['id']]);
        $pdo->commit();

        write_audit_log($pdo, 'RESCHEDULE_BOOKING', $code, $oldInfo, "{$newInfo} | Bảo lưu cọc (" . number_format((int)$booking['paid_amount'], 0, ',', '.') . "đ) | {$reason}", $actor);
        if (function_exists('send_customer_notification_deferred')) {
            send_customer_notification_deferred($pdo, 'reschedule_booking', [
                'booking_id'    => (int)$booking['id'],
                'booking_code'  => $code,
                'code'          => $code,
                'customer_name' => (string)($booking['customer_name'] ?? ''),
                'phone'         => (string)($booking['phone'] ?? ''),
                'pitch_name'    => (string)$pitch['name'],
                'date'          => date('d/m/Y', strtotime($newDate)),
                'slot_time'     => (string)$slot['slot_time'],
            ]);
        }

        json_response([
            'success' => true,
            'message' => "Đã dời lịch đơn {$code} sang ngày {$newDate} ({$slot['slot_time']}) tại {$pitch['name']} và bảo lưu cọc.",
            'data'    => [
                'code'        => $code,
                'pitchId'     => $targetPitchId,
                'pitchName'   => $pitch['name'],
                'bookingDate' => $newDate,
                'slotId'      => $newSlotId,
                'slotTime'    => $slot['slot_time'],
            ]
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('[RESCHEDULE_BOOKING ERROR] ' . $e->getMessage());
        json_error('Lỗi hệ thống khi dời lịch đơn đặt sân.', 500, 'ERR_RESCHEDULE_FAILED');
    }
}
