<?php

if (!defined('SANBONG_ADMIN_ROUTER')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Direct access forbidden.', 'ref_code' => 'ERR_FORBIDDEN'], JSON_UNESCAPED_UNICODE);
    exit;
}

    require_once __DIR__ . '/services/admin_finance_reports.php';
    if (handle_admin_finance_reports($action, $method, $pdo, $data, $actor)) {
        exit;
    }

function handle_admin_pending_deposits(PDO $pdo, ?array $actor = null): void {
    $mgr = !empty($actor) ? $actor : require_manager_or_admin($pdo);
    if (!in_array($mgr['role'] ?? '', ['admin', 'manager'], true)) {
        error_log("[SECURITY ALERT] Phát hiện nỗ lực vượt quyền Quản lý/Admin tại pending_deposits từ user ID: " . ($mgr['id'] ?? 'unknown') . " (role: " . ($mgr['role'] ?? 'unknown') . ") | IP: " . get_client_ip());
        json_error('Chức năng này chỉ dành cho Quản lý sân hoặc Chủ sân (Admin).', 403, 'ERR_FORBIDDEN');
    }
    if (!empty($mgr['must_change_password'])) {
        json_error('Bạn cần đổi mật khẩu khởi tạo trước khi tiếp tục thao tác.', 403, 'ERR_MUST_CHANGE_PASSWORD');
    }

    $bookings = function_exists('query_pending_vietqr_deposits')
        ? query_pending_vietqr_deposits($pdo, 100, true)
        : [];

    $pendingList = [];
    $txCheckStmt = null;
    try {
        $txCheckStmt = $pdo->prepare("
            SELECT transfer_amount, match_status
            FROM bank_transactions
            WHERE matched_booking_code = ? OR detected_booking_code = ? OR transaction_content LIKE ?
            ORDER BY id DESC LIMIT 1
        ");
    } catch (Throwable $e) {}

    foreach ($bookings as $b) {
        $bCode = (string)($b['code'] ?? '');
        $amt = (int)($b['deposit_amount'] ?? 0);
        $paidAmt = (int)($b['paid_amount'] ?? 0);
        $txAmt = 0;
        $txStatus = 'missing';
        $txLabel = 'Chưa thấy tiền';

        if ($txCheckStmt && $bCode !== '') {
            try {
                $txCheckStmt->execute([$bCode, $bCode, '%' . $bCode . '%']);
                $tx = $txCheckStmt->fetch();
                if ($tx) {
                    $txAmt = (int)($tx['transfer_amount'] ?? 0);
                    $mStatus = (string)($tx['match_status'] ?? '');
                    if ($mStatus === 'ignored') {
                        // Giao dịch đã bị Quản lý đánh dấu bỏ qua (CK nhầm/hoàn tiền) => không tính là đã nhận tiền,
                        // phải kiểm tra trước khi so sánh số tiền
                        $txAmt = 0;
                        $txStatus = 'missing';
                        $txLabel = 'Chưa thấy tiền';
                    } elseif ($mStatus === 'matched' || $mStatus === 'overpaid' || ($txAmt >= $amt && $amt > 0)) {
                        $txStatus = 'matched';
                        $txLabel = ($txAmt > $amt && $amt > 0) ? 'Nhận thừa' : 'Đã nhận đủ';
                    } elseif ($mStatus === 'underpaid' || ($txAmt > 0 && $txAmt < $amt)) {
                        $txStatus = 'partial';
                        $txLabel = 'Nhận thiếu';
                    } elseif ($mStatus === 'unmatched') {
                        $txStatus = 'unmatched';
                        $txLabel = 'Chưa thấy tiền';
                    } else {
                        $txStatus = 'matched';
                        $txLabel = 'Đã nhận đủ';
                    }
                }
            } catch (Throwable $te) {}
        }

        if ($txStatus === 'missing' && $paidAmt > 0) {
            $txStatus = ($paidAmt >= $amt && $amt > 0) ? 'matched' : 'partial';
            $txLabel = ($paidAmt >= $amt && $amt > 0) ? 'Đã nhận đủ' : 'Nhận thiếu';
            $txAmt = $paidAmt;
        }

        $timeFmt = !empty($b['created_at']) ? date('H:i d/m/Y', strtotime($b['created_at'])) : '';

        $pendingList[] = [
            'id'              => (int)$b['id'],
            'code'            => $bCode,
            'time'            => $timeFmt,
            'name'            => $b['customer_name'] ?? '',
            'phone'           => $b['phone'] ?? '',
            'pitch_name'      => $b['pitch_name'] ?? $b['pitch_id'],
            'date'            => $b['booking_date'] ?? '',
            'slot_time'       => $b['slot_time'] ?? '',
            'amt'             => $amt,
            'deposit_amount'  => $amt,
            'total_price'     => (int)($b['total_price'] ?? 0),
            'bank'            => 'VietQR MBBank',
            'payment_method'  => $b['payment_method'] ?? 'VietQR Chuyển khoản',
            'created_at'      => $b['created_at'] ?? '',
            'created_at_fmt'  => $timeFmt,
            'bankTxStatus'    => $txStatus,
            'bank_tx_status'  => $txLabel,
            'txAmt'           => $txAmt,
            'transfer_amount' => $txAmt,
            'paidAmt'         => $paidAmt,
            'paid_amount'     => $paidAmt
        ];
    }

    json_response(['success' => true, 'data' => $pendingList]);
}

if ($action === 'pending_deposits') {
    handle_admin_pending_deposits($pdo, $actor ?? null);
    exit;
}

    if ($action === 'bank_transactions') {
        $mgr = require_manager_or_admin($pdo);

        if ($method === 'GET') {
            $statusFilter = sanitize_string($_GET['status'] ?? $_GET['filter'] ?? 'pending', 20);
            $qFilter      = trim(sanitize_string($_GET['q'] ?? '', 80));
            $fromFilter   = sanitize_string($_GET['from'] ?? '', 15);
            $toFilter     = sanitize_string($_GET['to'] ?? '', 15);
            $envFilter    = strtolower(sanitize_string($_GET['env'] ?? '', 20));
            $exportType   = strtolower(sanitize_string($_GET['export'] ?? '', 10));
            $page         = max(1, (int)($_GET['page'] ?? 1));
            $limit        = max(10, min(200, (int)($_GET['limit'] ?? 50)));
            $offset       = ($page - 1) * $limit;

            $whereClauses = [];
            $params = [];

            if ($statusFilter === 'pending') {
                $whereClauses[] = "bt.match_status IN ('unmatched', 'underpaid', 'overpaid')";
            } elseif ($statusFilter === 'resolved') {
                $whereClauses[] = "bt.match_status IN ('matched', 'resolved', 'ignored')";
            } elseif (in_array($statusFilter, ['matched', 'underpaid', 'overpaid', 'unmatched', 'resolved', 'ignored'], true)) {
                $whereClauses[] = "bt.match_status = ?";
                $params[] = $statusFilter;
            }

            $hasOriginalCol = db_table_has_column($pdo, 'bank_transactions', 'original_booking_code');
            $hasEnvCol      = db_table_has_column($pdo, 'bank_transactions', 'raw_gateway_env');

            if ($qFilter !== '') {
                $like = '%' . $qFilter . '%';
                if ($hasOriginalCol) {
                    $whereClauses[] = "(bt.transaction_content LIKE ? OR bt.reference_code LIKE ? OR bt.detected_booking_code LIKE ? OR bt.matched_booking_code LIKE ? OR bt.original_booking_code LIKE ?)";
                    array_push($params, $like, $like, $like, $like, $like);
                } else {
                    $whereClauses[] = "(bt.transaction_content LIKE ? OR bt.reference_code LIKE ? OR bt.detected_booking_code LIKE ? OR bt.matched_booking_code LIKE ?)";
                    array_push($params, $like, $like, $like, $like);
                }
            }
            if ($fromFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromFilter)) {
                $whereClauses[] = "DATE(COALESCE(bt.transaction_date, bt.created_at)) >= ?";
                $params[] = $fromFilter;
            }
            if ($toFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $toFilter)) {
                $whereClauses[] = "DATE(COALESCE(bt.transaction_date, bt.created_at)) <= ?";
                $params[] = $toFilter;
            }
            if ($hasEnvCol && in_array($envFilter, ['live', 'sandbox', 'shared'], true)) {
                $whereClauses[] = "bt.raw_gateway_env = ?";
                $params[] = $envFilter;
            }

            $whereSql = !empty($whereClauses) ? ('WHERE ' . implode(' AND ', $whereClauses)) : '';

            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM bank_transactions bt {$whereSql}");
            $cntStmt->execute($params);
            $totalRows = (int)$cntStmt->fetchColumn();

            if ($exportType === 'csv') {
                $expStmt = $pdo->prepare("
                    SELECT bt.*, u.full_name AS resolved_by_name
                    FROM bank_transactions bt
                    LEFT JOIN users u ON bt.resolved_by = u.id
                    {$whereSql}
                    ORDER BY bt.id DESC
                    LIMIT 2000
                ");
                $expStmt->execute($params);
                $expRows = $expStmt->fetchAll(PDO::FETCH_ASSOC);

                header('Content-Type: text/csv; charset=utf-8');
                header('Content-Disposition: attachment; filename="sepay_transactions_' . date('Ymd_His') . '.csv"');
                $out = fopen('php://output', 'w');
                fwrite($out, "\xEF\xBB\xBF");
                fputcsv($out, ['ID', 'Thời gian GD', 'Môi trường', 'Số tiền (VNĐ)', 'Nội dung CK', 'Mã phát hiện', 'Mã gốc', 'Mã đã khớp', 'Trạng thái', 'Lý do lệch', 'Người xử lý']);
                foreach ($expRows as $er) {
                    fputcsv($out, [
                        $er['id'] ?? '',
                        $er['transaction_date'] ?? $er['created_at'] ?? '',
                        $er['raw_gateway_env'] ?? '',
                        $er['transfer_amount'] ?? 0,
                        $er['transaction_content'] ?? '',
                        $er['detected_booking_code'] ?? '',
                        $er['original_booking_code'] ?? '',
                        $er['matched_booking_code'] ?? '',
                        $er['match_status'] ?? '',
                        $er['mismatch_reason'] ?? '',
                        $er['resolved_by_name'] ?? ''
                    ]);
                }
                fclose($out);
                exit;
            }

            $txStmt = $pdo->prepare("
                SELECT bt.*, u.full_name AS resolved_by_name
                FROM bank_transactions bt
                LEFT JOIN users u ON bt.resolved_by = u.id
                {$whereSql}
                ORDER BY bt.id DESC
                LIMIT {$limit} OFFSET {$offset}
            ");
            $txStmt->execute($params);
            $transactions = $txStmt->fetchAll();

            $pendingTxCount = (int)$pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE match_status IN ('unmatched', 'underpaid', 'overpaid')")->fetchColumn();
            $unmatchedCount = (int)$pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE match_status = 'unmatched'")->fetchColumn();
            $pendingBookingCount = (int)$pdo->query("
                SELECT COUNT(*) FROM bookings
                WHERE payment_status IN ('Chờ duyệt cọc', 'Chờ cọc 30%')
                  AND status NOT IN ('Đã hủy', 'Khách chưa đến', 'Hoàn thành')
                  AND (payment_method IS NULL OR (payment_method NOT LIKE '%Khách quen%' AND payment_method NOT LIKE '%Chưa cọc%'))
            ")->fetchColumn();
            $pendingRefundCount = 0;
            if (db_table_has_column($pdo, 'bookings', 'refund_status')) {
                $pendingRefundCount = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE refund_status = 'pending' AND refund_amount > 0")->fetchColumn();
            }
            $pendingCount = $pendingTxCount + $pendingBookingCount;
            $needActionCount = $pendingTxCount + $pendingBookingCount + $pendingRefundCount;

            $candStmt = $pdo->query("
                SELECT b.code, b.customer_name, b.phone, b.pitch_id, b.booking_date, b.slot_time,
                       b.total_price, b.deposit_amount, b.paid_amount, b.remaining_amount,
                       b.status, b.payment_status
                FROM bookings b
                ORDER BY (b.status NOT IN ('Đã hủy', 'Khách chưa đến')) DESC, b.id DESC
                LIMIT 120
            ");
            $candidates = $candStmt ? $candStmt->fetchAll() : [];

            $summary = [
                'pendingCount'        => $pendingCount,
                'pendingTxCount'      => $pendingTxCount,
                'pendingBookingCount' => $pendingBookingCount,
                'pendingRefundCount'  => $pendingRefundCount,
                'unmatchedCount'      => $unmatchedCount,
                'needActionCount'     => $needActionCount,
            ];

            json_response([
                'success' => true,
                'summary' => $summary,
                'data'    => [
                    'transactions'      => $transactions,
                    'pendingCount'      => $pendingCount,
                    'summary'           => $summary,
                    'pagination'        => [
                        'page'       => $page,
                        'limit'      => $limit,
                        'total'      => $totalRows,
                        'totalPages' => max(1, (int)ceil($totalRows / $limit)),
                    ],
                    'candidateBookings' => $candidates
                ]
            ]);
        }

        if ($method === 'POST') {
            $subAction = sanitize_string($data['sub_action'] ?? '', 30);

            if ($subAction === 'assign_booking') {
                $txId            = (int)($data['tx_id'] ?? $data['id'] ?? 0);
                $bookingCode     = strtoupper(sanitize_string($data['booking_code'] ?? $data['code'] ?? '', 40));
                $targetPayStatus = sanitize_string($data['target_payment_status'] ?? $data['target_status'] ?? '', 50);
                $note            = sanitize_string($data['note'] ?? '', 255);

                if ($txId <= 0 || $bookingCode === '') {
                    json_error('Thiếu mã giao dịch hoặc mã đơn cần gán.', 400, 'ERR_MISSING_PARAMS');
                }

                $pdo->beginTransaction();
                try {
                    $txStmt = $pdo->prepare("SELECT * FROM bank_transactions WHERE id = ? LIMIT 1 FOR UPDATE");
                    $txStmt->execute([$txId]);
                    $tx = $txStmt->fetch();
                    if (!$tx) {
                        $pdo->rollBack();
                        json_error('Không tìm thấy giao dịch ngân hàng tương ứng.', 404, 'ERR_TX_NOT_FOUND');
                    }
                    if (in_array($tx['match_status'] ?? '', ['matched', 'resolved', 'ignored'], true)) {
                        $pdo->rollBack();
                        json_error('Giao dịch này đã được đối soát/xử lý trước đó.', 409, 'ERR_TX_ALREADY_RESOLVED');
                    }

                    $cleanCode = str_replace(['-', ' '], '', $bookingCode);
                    $bStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? OR REPLACE(code, '-', '') = ? LIMIT 1 FOR UPDATE");
                    $bStmt->execute([$bookingCode, $cleanCode]);
                    $booking = $bStmt->fetch();
                    if (!$booking) {
                        $pdo->rollBack();
                        json_error("Không tìm thấy đơn đặt sân #{$bookingCode}.", 404, 'ERR_BOOKING_NOT_FOUND');
                    }

                    if (function_exists('get_booking_maintenance_detail') && get_booking_maintenance_detail($pdo, $booking) !== null) {
                        $pdo->rollBack();
                        json_error("Không thể gán giao dịch vào đơn #{$booking['code']} vì sân đang bảo trì trong khung giờ này.", 409, 'ERR_PITCH_MAINTENANCE');
                    }

                    $txAmt = max(0, (int)($tx['transfer_amount'] ?? 0));
                    $totalPrice = max(0, (int)($booking['total_price'] ?? 0));
                    $depositAmt = max(0, (int)($booking['deposit_amount'] ?? 0));
                    $curPaidAmt = max(0, (int)($booking['paid_amount'] ?? 0));

                    if ($totalPrice > 0 && $curPaidAmt >= $totalPrice) {
                        $pdo->rollBack();
                        json_error("Đơn #{$booking['code']} đã thanh toán đủ 100%, không thể gán thêm giao dịch.", 400, 'ERR_ALREADY_PAID_FULL');
                    }

                    $prevMatched = (string)($tx['matched_booking_code'] ?? '');
                    if ($prevMatched !== '' && $prevMatched === $booking['code']) {
                        $newPaid = max($curPaidAmt, $txAmt);
                        $newTransferPaid = max((int)($booking['transfer_paid_amount'] ?? 0), $txAmt);
                    } else {
                        if ($prevMatched !== '' && $prevMatched !== $booking['code']) {
                            $revStmt = $pdo->prepare("UPDATE bookings SET paid_amount = GREATEST(0, COALESCE(paid_amount, 0) - ?), transfer_paid_amount = GREATEST(0, COALESCE(transfer_paid_amount, 0) - ?), remaining_amount = GREATEST(0, total_price - paid_amount) WHERE code = ?");
                            $revStmt->execute([$txAmt, $txAmt, $prevMatched]);
                        }
                        $newPaid = $curPaidAmt + $txAmt;
                        $newTransferPaid = max(0, (int)($booking['transfer_paid_amount'] ?? 0)) + $txAmt;
                    }

                    if ($totalPrice > 0 && $newPaid > $totalPrice) {
                        $pdo->rollBack();
                        json_error("Tổng tiền sau khi gán (" . number_format($newPaid, 0, ',', '.') . "đ) vượt quá tổng đơn (" . number_format($totalPrice, 0, ',', '.') . "đ). Vui lòng xử lý tiền thừa qua mục Chốt/Hoàn tiền.", 400, 'ERR_AMOUNT_EXCEEDS_TOTAL');
                    }

                    $depLabel = function_exists('booking_deposit_label') ? booking_deposit_label($booking) : 'Đã cọc 30%';
                    if (in_array($targetPayStatus, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã thanh toán 100%', 'Đã thanh toán đủ'], true)) {
                        $finalPayStatus = $targetPayStatus;
                    } else {
                        $finalPayStatus = ($totalPrice > 0 && $newPaid >= $totalPrice) ? 'Đã thanh toán đủ' : $depLabel;
                    }

                    $isFullPay = in_array($finalPayStatus, ['Đã thanh toán 100%', 'Đã thanh toán đủ'], true);
                    $finalStatus = $booking['status'] ?? 'Đã xác nhận';
                    $needsReactivation = in_array($finalStatus, ['Đã hủy', 'Khách chưa đến'], true);
                    $holdMinutes = function_exists('get_hold_minutes_setting') ? get_hold_minutes_setting($pdo) : 15;
                    $isExpiredHoldAssign = in_array((string)($booking['payment_status'] ?? ''), ['Chờ duyệt cọc', 'Chờ cọc 30%', 'Chờ cọc 60%'], true)
                        && function_exists('is_pending_deposit_booking_expired')
                        && is_pending_deposit_booking_expired($booking, $holdMinutes);
                    if ($isExpiredHoldAssign) {
                        $pdo->rollBack();
                        json_error("Đơn #{$booking['code']} đã hết hạn giữ chỗ, không thể gán giao dịch để kích hoạt. Vui lòng chuyển xử lý hoàn tiền hoặc gán cho đơn khác.", 409, 'ERR_BOOKING_EXPIRED');
                    }
                    if ($needsReactivation && $depositAmt > 0 && $newPaid < $depositAmt) {
                        $pdo->rollBack();
                        json_error("Số tiền sau khi gán (" . number_format($newPaid, 0, ',', '.') . "đ) chưa đủ mức cọc tối thiểu (" . number_format($depositAmt, 0, ',', '.') . "đ) để khôi phục đơn đã hủy.", 400, 'ERR_INSUFFICIENT_DEPOSIT_REACTIVATE');
                    }
                    if ($needsReactivation) {
                        $assignConflictIds = get_conflicting_pitch_ids((string)$booking['pitch_id']);
                        sort($assignConflictIds, SORT_STRING);
                        $assignPh = sql_in_placeholders($assignConflictIds);
                        $lockPitchStmt = $pdo->prepare("SELECT id FROM pitches WHERE id IN ({$assignPh}) ORDER BY id ASC FOR UPDATE");
                        $lockPitchStmt->execute($assignConflictIds);
                        $lockPitchStmt->fetchAll(PDO::FETCH_COLUMN);

                        $occDates = booking_occurrence_dates($booking);
                        foreach ($occDates as $occDate) {
                            $conflictRow = find_booking_conflict($pdo, (string)$booking['pitch_id'], $occDate, (string)$booking['slot_id'], (string)$booking['code']);
                            if ($conflictRow) {
                                $pdo->rollBack();
                                json_error("Không thể gán & khôi phục đơn #{$booking['code']} vì khung giờ ngày {$occDate} đã có đơn khác (#{$conflictRow['code']}). Vui lòng xử lý hoàn tiền hoặc gán cho đơn khác.", 409, 'ERR_SLOT_CONFLICT');
                            }
                        }
                        $finalStatus = 'Đã xác nhận';
                    } elseif (in_array($finalStatus, ['Chờ duyệt cọc', 'Giữ chỗ'], true)) {
                        $finalStatus = 'Đã xác nhận';
                    }
                    $finalRemaining = $isFullPay ? 0 : max(0, $totalPrice - $newPaid);

                    $updB = $pdo->prepare("UPDATE bookings SET status = ?, payment_status = ?, payment_method = 'VietQR SePay (Đối soát)', paid_amount = ?, transfer_paid_amount = ?, remaining_amount = ? WHERE id = ?");
                    $updB->execute([$finalStatus, $finalPayStatus, $newPaid, $newTransferPaid, $finalRemaining, (int)$booking['id']]);
                    if (function_exists('award_booking_loyalty_points')) {
                        award_booking_loyalty_points($pdo, $booking);
                    }

                    $resolvedNote = $note !== '' ? $note : "Gán thủ công cho đơn {$booking['code']} ({$finalPayStatus})";
                    $updTx = $pdo->prepare("UPDATE bank_transactions SET match_status = 'resolved', matched_booking_code = ?, resolved_by = ?, resolved_note = ?, resolved_at = NOW() WHERE id = ?");
                    $updTx->execute([$booking['code'], (int)$mgr['id'], $resolvedNote, $txId]);

                    $pdo->commit();
                } catch (Exception $txEx) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $txEx;
                }

                write_audit_log(
                    $pdo,
                    'RECONCILE_MANUAL',
                    $booking['code'],
                    "TX #{$txId} ({$tx['match_status']} - " . number_format((int)$tx['transfer_amount']) . "đ)",
                    "Gán đơn {$booking['code']} -> {$finalPayStatus} (Đã trả: " . number_format($newPaid) . "đ) | {$resolvedNote}",
                    $mgr
                );

                if (function_exists('send_telegram_notification')) {
                    $tgMsg = "🔗 <b>ĐỐI SOÁT VIETQR THỦ CÔNG</b>\n"
                           . "• Giao dịch: <b>#TX-{$txId}</b> → Đơn <code>" . tg_escape($booking['code']) . "</code>\n"
                           . "• Số tiền: <b>+" . number_format($txAmt) . " đ</b> (" . tg_escape($finalPayStatus) . ")\n"
                           . "• Người duyệt: " . tg_escape($mgr['full_name'] ?? $mgr['username'] ?? 'Quản lý');
                    send_telegram_notification($tgMsg, 'payment', $pdo);
                }

                json_response([
                    'success' => true,
                    'message' => "Đã gán giao dịch #{$txId} vào đơn {$booking['code']} ({$finalPayStatus}) thành công!",
                    'data'    => [
                        'tx_id'          => $txId,
                        'booking_code'   => $booking['code'],
                        'payment_status' => $finalPayStatus,
                        'paid_amount'    => $newPaid,
                        'match_status'   => 'resolved'
                    ]
                ]);
            }

            if ($subAction === 'resolve') {
                $txId      = (int)($data['tx_id'] ?? $data['id'] ?? 0);
                $resStatus = sanitize_string($data['resolution_status'] ?? $data['status'] ?? 'resolved', 20);
                $note      = sanitize_string($data['note'] ?? '', 255);

                if ($txId <= 0) {
                    json_error('Thiếu mã giao dịch cần xử lý.', 400, 'ERR_MISSING_TX_ID');
                }
                if (!in_array($resStatus, ['resolved', 'ignored'], true)) {
                    json_error('Trạng thái xử lý chỉ chấp nhận resolved hoặc ignored.', 400, 'ERR_INVALID_STATUS');
                }
                if ($note === '') {
                    json_error('Vui lòng nhập ghi chú mô tả cách xử lý giao dịch (VD: Đã hoàn tiền thừa / CK nhầm)!', 400, 'ERR_NOTE_REQUIRED');
                }

                $pdo->beginTransaction();
                try {
                    $txStmt = $pdo->prepare("SELECT * FROM bank_transactions WHERE id = ? LIMIT 1 FOR UPDATE");
                    $txStmt->execute([$txId]);
                    $tx = $txStmt->fetch();
                    if (!$tx) {
                        $pdo->rollBack();
                        json_error('Không tìm thấy giao dịch tương ứng.', 404, 'ERR_TX_NOT_FOUND');
                    }
                    // Không cho đổi trạng thái giao dịch đã khớp/đã xử lý (tránh lệch paid_amount của đơn đã gán)
                    if (in_array($tx['match_status'] ?? '', ['matched', 'resolved', 'ignored'], true)) {
                        $pdo->rollBack();
                        json_error('Giao dịch này đã được đối soát/xử lý trước đó.', 400, 'ERR_TX_ALREADY_RESOLVED');
                    }

                    $updTx = $pdo->prepare("UPDATE bank_transactions SET match_status = ?, resolved_by = ?, resolved_note = ?, resolved_at = NOW() WHERE id = ?");
                    $updTx->execute([$resStatus, (int)$mgr['id'], $note, $txId]);
                    $pdo->commit();
                } catch (Exception $txEx) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $txEx;
                }

                write_audit_log(
                    $pdo,
                    'RECONCILE_RESOLVE',
                    $tx['matched_booking_code'] ?: ($tx['detected_booking_code'] ?: ('TX-' . $txId)),
                    "TX #{$txId} ({$tx['match_status']} - " . number_format((int)$tx['transfer_amount']) . "đ)",
                    "Đánh dấu {$resStatus} | Ghi chú: {$note}",
                    $mgr
                );

                json_response([
                    'success' => true,
                    'message' => "Đã xử lý giao dịch #{$txId} ({$resStatus}) thành công!",
                    'data'    => ['tx_id' => $txId, 'match_status' => $resStatus, 'resolved_note' => $note]
                ]);
            }

            json_error('Hành động đối soát giao dịch không hợp lệ.', 400, 'ERR_INVALID_ACTION');
        }

        json_error('Phương thức không được hỗ trợ.', 405, 'ERR_METHOD_NOT_ALLOWED');
    }

    if ($action === 'run_auto_release') {
        $admin = require_admin($pdo);
        $forceRun = !empty($data['force']);
        $res = run_auto_release_expired_bookings($pdo, $forceRun);
        $res['releasedCount'] = (int)($res['released_count'] ?? 0);

        write_audit_log(
            $pdo,
            'ADMIN_RUN_AUTO_RELEASE',
            null,
            null,
            "Chạy thủ công nhả đơn quá hạn: đã hủy " . ($res['released_count'] ?? 0) . " đơn" . (!empty($res['codes']) ? (' (' . implode(', ', $res['codes']) . ')') : ''),
            $admin
        );

        json_response([
            'success' => true,
            'message' => "Đã kiểm tra & tự động nhả " . (int)($res['released_count'] ?? 0) . " đơn giữ chỗ quá hạn.",
            'data'    => $res
        ]);
    }


    // 6.4 Quản lý chi phí: Danh sách & Tổng chi phí (Staff bị chặn 403)
    if ($action === 'get_expenses') {
        $mgr = require_manager_or_admin($pdo);
        $month = sanitize_string($_GET['month'] ?? '', 10);
        $fromDate = sanitize_string($_GET['from'] ?? '', 15);
        $toDate = sanitize_string($_GET['to'] ?? '', 15);
        $category = sanitize_string($_GET['category'] ?? 'all', 50);

        $where = ["1=1"];
        $params = [];
        if ($fromDate !== '' && finance_is_valid_ymd($fromDate)) {
            $where[] = "expense_date >= ?";
            $params[] = $fromDate;
        }
        if ($toDate !== '' && finance_is_valid_ymd($toDate)) {
            $where[] = "expense_date <= ?";
            $params[] = $toDate;
        }
        if ($fromDate === '' && $toDate === '' && !empty($month) && preg_match('/^\d{4}-\d{2}$/', $month)) {
            $where[] = "expense_date LIKE ?";
            $params[] = $month . '%';
        }
        if ($category !== 'all' && $category !== '') {
            $where[] = "category = ?";
            $params[] = $category;
        }

        $stmt = $pdo->prepare("
            SELECT * FROM expenses
            WHERE " . implode(' AND ', $where) . "
            ORDER BY expense_date DESC, id DESC
        ");
        $stmt->execute($params);
        $expenses = $stmt->fetchAll();

        $totalAmount = 0;
        $byCatMap = [];
        foreach ($expenses as $e) {
            $amt = (int)$e['amount'];
            $totalAmount += $amt;
            $cKey = (string)$e['category'];
            if (!isset($byCatMap[$cKey])) {
                $byCatMap[$cKey] = [
                    'category'     => $cKey,
                    'categoryName' => (string)$e['category_name'],
                    'amount'       => 0,
                    'count'        => 0
                ];
            }
            $byCatMap[$cKey]['amount'] += $amt;
            $byCatMap[$cKey]['count']++;
        }

        json_response([
            'success' => true,
            'data'    => [
                'expenses'    => $expenses,
                'totalAmount' => $totalAmount,
                'byCategory'  => array_values($byCatMap)
            ]
        ]);
    }

    // 6.4 Quản lý chi phí: Thêm khoản chi (Staff bị chặn 403)
    if ($action === 'add_expense') {
        $mgr = require_manager_or_admin($pdo);
        $catMap = [
            'dien_nuoc'       => 'Tiền điện, nước sân',
            'bao_tri'         => 'Bảo trì & Sửa chữa cỏ/đèn',
            'nhap_hang'       => 'Nhập hàng (Nước, Áo, Bóng)',
            'luong_nhan_vien' => 'Lương & Thưởng nhân viên',
            'khac'            => 'Chi phí vận hành khác'
        ];
        $cat = sanitize_string($data['category'] ?? 'khac', 50);
        if (!isset($catMap[$cat])) {
            $cat = 'khac';
        }
        $catName = sanitize_string($data['category_name'] ?? $catMap[$cat], 100);
        $amt = (int)($data['amount'] ?? 0);
        if ($amt < 1000) {
            json_error('Số tiền chi tối thiểu 1.000đ.', 400, 'ERR_INVALID_AMOUNT');
        }
        $date = sanitize_string($data['expense_date'] ?? date('Y-m-d'), 15);
        if (!finance_is_valid_ymd($date)) {
            json_error('Ngày chi không hợp lệ.', 400, 'ERR_INVALID_DATE');
        }
        $payer = sanitize_string($data['payer_name'] ?? ($mgr['full_name'] ?? 'Ban Quản Trị Sân'), 100);
        $note = sanitize_string($data['receipt_note'] ?? '', 255);

        $expCode = 'EXP-' . date('ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(2)), 0, 4));

        $stmt = $pdo->prepare("
            INSERT INTO expenses (expense_code, category, category_name, amount, expense_date, payer_name, staff_id, receipt_note, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        $stmt->execute([$expCode, $cat, $catName, $amt, $date, $payer, $mgr['id'], $note]);

        write_audit_log($pdo, 'EXPENSE_ADD', $expCode, null, "Thêm khoản chi: {$catName} (" . number_format($amt) . "đ) ngày {$date} - {$note}", $mgr);

        if (function_exists('send_telegram_notification')) {
            $tgMsg = "💸 <b>KHOẢN CHI VẬN HÀNH MỚI</b>\n"
                   . "• Mã chi: <code>" . tg_escape($expCode) . "</code>\n"
                   . "• Hạng mục: <b>" . tg_escape($catName) . "</b>\n"
                   . "• Số tiền chi: <b>-" . number_format($amt) . " đ</b> (Ngày: " . tg_escape($date) . ")\n"
                   . "• Người chi: " . tg_escape($payer) . ($note !== '' ? ("\n• Ghi chú: <i>" . tg_escape($note) . "</i>") : '');
            send_telegram_notification($tgMsg, 'payment', $pdo);
        }

        json_response([
            'success'      => true,
            'message'      => "Đã ghi nhận khoản chi " . number_format($amt) . " đ ({$catName}) thành công!",
            'expense_code' => $expCode
        ], 201);
    }

    // 6.4 Quản lý chi phí: Sửa khoản chi (Manager/Admin, Staff bị chặn 403)
    if ($action === 'update_expense') {
        $mgr = require_manager_or_admin($pdo);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            json_error('Thiếu mã định danh khoản chi.', 400, 'ERR_INVALID_ID');
        }
        $catMap = [
            'dien_nuoc'       => 'Tiền điện, nước sân',
            'bao_tri'         => 'Bảo trì & Sửa chữa cỏ/đèn',
            'nhap_hang'       => 'Nhập hàng (Nước, Áo, Bóng)',
            'luong_nhan_vien' => 'Lương & Thưởng nhân viên',
            'khac'            => 'Chi phí vận hành khác'
        ];
        $cat = sanitize_string($data['category'] ?? 'khac', 50);
        if (!isset($catMap[$cat])) {
            $cat = 'khac';
        }
        $catName = sanitize_string($data['category_name'] ?? $catMap[$cat], 100);
        $amt = (int)($data['amount'] ?? 0);
        if ($amt < 1000) {
            json_error('Số tiền chi tối thiểu 1.000đ.', 400, 'ERR_INVALID_AMOUNT');
        }
        $date = sanitize_string($data['expense_date'] ?? date('Y-m-d'), 15);
        if (!finance_is_valid_ymd($date)) {
            json_error('Ngày chi không hợp lệ.', 400, 'ERR_INVALID_DATE');
        }
        $payer = sanitize_string($data['payer_name'] ?? ($mgr['full_name'] ?? 'Ban Quản Trị Sân'), 100);
        $note = sanitize_string($data['receipt_note'] ?? '', 255);

        $existStmt = $pdo->prepare("SELECT id FROM expenses WHERE id = ? LIMIT 1");
        $existStmt->execute([$id]);
        if (!$existStmt->fetchColumn()) {
            json_error("Không tìm thấy khoản chi #{$id}.", 404, 'ERR_EXPENSE_NOT_FOUND');
        }

        $stmt = $pdo->prepare("
            UPDATE expenses
            SET category = ?, category_name = ?, amount = ?, expense_date = ?, payer_name = ?, receipt_note = ?
            WHERE id = ?
        ");
        $stmt->execute([$cat, $catName, $amt, $date, $payer, $note, $id]);

        write_audit_log($pdo, 'EXPENSE_UPDATE', "EXP-#{$id}", null, "Cập nhật khoản chi #{$id}: {$catName} (" . number_format($amt) . "đ) ngày {$date} - {$note}", $mgr);

        json_response([
            'success' => true,
            'message' => "Đã cập nhật khoản chi #" . $id . " thành công!"
        ]);
    }

    // 6.4 Quản lý chi phí: Xóa khoản chi (Chỉ Manager/Admin, Staff bị chặn 403)
    if ($action === 'delete_expense') {
        $mgr = require_manager_or_admin($pdo);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) {
            json_error('Thiếu mã định danh khoản chi.', 400, 'ERR_INVALID_ID');
        }
        $stmt = $pdo->prepare("DELETE FROM expenses WHERE id = ?");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            json_error("Không tìm thấy khoản chi #{$id}.", 404, 'ERR_EXPENSE_NOT_FOUND');
        }
        write_audit_log($pdo, 'EXPENSE_DELETE', "EXP-#{$id}", null, "Xóa khoản chi #{$id}", $mgr);
        json_response(['success' => true, 'message' => "Đã xóa khoản chi!"]);
    }

    require_once __DIR__ . '/services/admin_system_ops.php';
    if (handle_admin_system_ops($action, $method, $pdo, $data, $actor)) {
        exit;
    }
