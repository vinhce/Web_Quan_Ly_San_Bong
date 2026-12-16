<?php
// Dịch vụ tra cứu đơn đặt sân, kiểm tra slot trống và No-Show
require_once __DIR__ . '/pitch_links.php';
function handle_booking_query(string $action, ?PDO $pdo): bool {
    if ($action === 'check_phone_noshow') {
        if ($pdo && !check_rate_limit($pdo, 'check_noshow', 30, 300)) {
            json_error('Bạn tra cứu quá nhanh. Vui lòng thử lại sau.', 429, 'ERR_RATE_LIMITED');
        }
        if ($pdo) {
            increment_rate_limit($pdo, 'check_noshow');
        }
        $rawPhone = sanitize_string($_GET['phone'] ?? '', 25);
        $cleanPhone = normalize_phone($rawPhone);
        $currentUser = get_authenticated_user($pdo);
        if (!is_portal_operator($currentUser)) {
            json_response([
                'success' => true,
                'data'    => [
                    'phone' => $cleanPhone, 'noShowCount' => 0, 'warning' => false, 'restricted' => true,
                    'totalBookings' => 0
                ]
            ]);
        }
        if ($cleanPhone === '' || $pdo === null) {
            json_response([
                'success' => true,
                'data'    => [
                    'phone' => $cleanPhone, 'noShowCount' => 0, 'warning' => false, 'isBlacklisted' => false,
                    'customerTier' => 'standard', 'adminNote' => '', 'totalBookings' => 0
                ]
            ]);
        }
        try {
            $stmt = $pdo->prepare("SELECT
                COUNT(*) AS total_bookings,
                COALESCE(SUM(CASE WHEN status = 'Khách chưa đến' OR payment_status = 'Tịch thu cọc 30%' THEN 1 ELSE 0 END), 0) AS noshow_count
                FROM bookings
                WHERE REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', '') = ?");
            $stmt->execute([$cleanPhone]);
            $stats = $stmt->fetch();
            $noShowCount   = (int)($stats['noshow_count'] ?? 0);
            $totalBookings = (int)($stats['total_bookings'] ?? 0);

            $isBlacklisted = is_phone_blacklisted($pdo, $cleanPhone);
            $customerTier = 'standard';
            $adminNote = '';
            try {
                $crmStmt = $pdo->prepare("SELECT customer_tier, admin_note, is_blacklisted FROM customer_crm WHERE REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', '') = ? LIMIT 1");
                $crmStmt->execute([$cleanPhone]);
                $crmInfo = $crmStmt->fetch();
                if ($crmInfo) {
                    $customerTier = (string)($crmInfo['customer_tier'] ?? 'standard');
                    $adminNote = (string)($crmInfo['admin_note'] ?? '');
                    if ((int)($crmInfo['is_blacklisted'] ?? 0) === 1) {
                        $isBlacklisted = true;
                    }
                }
            } catch (Exception $ce) {}

            json_response([
                'success' => true,
                'data'    => [
                    'phone'         => $cleanPhone,
                    'noShowCount'   => $noShowCount,
                    'warning'       => ($noShowCount >= 2 || $isBlacklisted),
                    'isBlacklisted' => $isBlacklisted,
                    'customerTier'  => $customerTier,
                    'adminNote'     => $adminNote,
                    'totalBookings' => $totalBookings
                ]
            ]);
        } catch (Exception $e) {
            error_log("[CHECK PHONE NOSHOW WARN] " . $e->getMessage());
            json_response([
                'success' => true,
                'data'    => [
                    'phone' => $cleanPhone, 'noShowCount' => 0, 'warning' => false, 'isBlacklisted' => false,
                    'customerTier' => 'standard', 'adminNote' => '', 'totalBookings' => 0
                ]
            ]);
        }
        return true;
    }

    if ($action === 'booked_slots') {
        $rawDate = array_key_exists('date', $_GET) ? $_GET['date'] : date('Y-m-d');
        if (!is_string($rawDate)) {
            json_error('Ngày kiểm tra khung giờ không hợp lệ (định dạng YYYY-MM-DD).', 400, 'ERR_INVALID_DATE');
        }
        $date = trim($rawDate);
        $dtObj = DateTime::createFromFormat('Y-m-d', $date);
        if (!$dtObj || $dtObj->format('Y-m-d') !== $date) {
            json_error('Ngày kiểm tra khung giờ không hợp lệ (định dạng YYYY-MM-DD).', 400, 'ERR_INVALID_DATE');
        }

        $rawPitchId = $_GET['pitch_id'] ?? $_GET['pitchId'] ?? '';
        if (!is_string($rawPitchId)) {
            json_error('Mã sân không hợp lệ.', 400, 'ERR_INVALID_PITCH_ID');
        }
        $pitchId = trim($rawPitchId);
        if ($pitchId !== '') {
            if (!preg_match('/^[A-Z0-9][A-Z0-9\-_]{1,19}$/', $pitchId)) {
                json_error('Mã sân không hợp lệ.', 400, 'ERR_INVALID_PITCH_ID');
            }
            if ($pdo !== null) {
                $pChk = $pdo->prepare("SELECT id FROM pitches WHERE id = ? LIMIT 1");
                $pChk->execute([$pitchId]);
                if (!$pChk->fetchColumn()) {
                    json_error('Không tìm thấy sân bóng tương ứng.', 400, 'ERR_INVALID_PITCH_ID');
                }
            }
        }

        try {
            if ($pdo === null) {
                json_response([
                    'success'            => true,
                    'data'               => [],
                    'maintenanceWindows' => [],
                    'serverNow'          => date('c'),
                    'serverNowTs'        => time()
                ]);
            }
            maybe_run_auto_release_throttled($pdo, 10);
            $currentUser = get_authenticated_user($pdo);
            $isStaffOrAdmin = is_portal_operator($currentUser);
            $sessionCodes = $_SESSION['owned_booking_codes'] ?? [];
            if (!is_array($sessionCodes)) {
                $sessionCodes = [];
            }

            $recurCond = "(
                b.booking_date = ?
                OR (
                    DATEDIFF(?, b.booking_date) BETWEEN 0 AND 7 * (GREATEST(1, COALESCE(b.weeks_count, 1)) - 1)
                    AND MOD(DATEDIFF(?, b.booking_date), 7) = 0
                )
            )";
            $conflictIds = !empty($pitchId) ? get_conflicting_pitch_ids($pitchId) : [];
            if (!empty($conflictIds)) {
                $ph = sql_in_placeholders($conflictIds);
                $stmt = $pdo->prepare("SELECT b.code, b.pitch_id, b.slot_id, b.slot_time, ts.start_time, ts.end_time, b.status, b.payment_status, b.paid_amount, b.expires_at, b.customer_name, b.phone, b.user_id
                                       FROM bookings b
                                       LEFT JOIN time_slots ts ON ts.id = b.slot_id
                                       WHERE b.pitch_id IN ({$ph}) AND {$recurCond}
                                         AND b.status NOT IN ('Đã hủy', 'Khách chưa đến')
                                         AND b.payment_status NOT IN ('Đã hủy', 'Tịch thu cọc 30%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc')
                                       ORDER BY ts.start_time ASC, b.slot_id ASC");
                $stmt->execute(array_merge($conflictIds, [$date, $date, $date]));
            } else {
                $stmt = $pdo->prepare("SELECT b.code, b.pitch_id, b.slot_id, b.slot_time, ts.start_time, ts.end_time, b.status, b.payment_status, b.paid_amount, b.expires_at, b.customer_name, b.phone, b.user_id
                                       FROM bookings b
                                       LEFT JOIN time_slots ts ON ts.id = b.slot_id
                                       WHERE {$recurCond}
                                         AND b.status NOT IN ('Đã hủy', 'Khách chưa đến')
                                         AND b.payment_status NOT IN ('Đã hủy', 'Tịch thu cọc 30%', 'Đã hoàn cọc 100%', 'Đã hoàn cọc 50%', 'Chờ hoàn cọc 100%', 'Chờ hoàn cọc 50%', 'Bảo lưu cọc 30%', 'Phạt 50% cọc')
                                       ORDER BY b.pitch_id ASC, ts.start_time ASC, b.slot_id ASC");
                $stmt->execute([$date, $date, $date]);
            }

            $rows = $stmt->fetchAll() ?: [];
            $nowTs = time();
            $slots = [];
            foreach ($rows as $r) {
                $rawStart = !empty($r['start_time']) ? trim($r['start_time']) : trim(explode('-', (string)$r['slot_time'])[0] ?? '');
                $rawEnd   = !empty($r['end_time'])   ? trim($r['end_time'])   : trim(explode('-', (string)$r['slot_time'])[1] ?? '');

                $paidRowAmt = max(0, (int)($r['paid_amount'] ?? 0));
                $isDeposited = ($paidRowAmt > 0)
                    || in_array($r['payment_status'], ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%', 'Còn thiếu phần phát sinh', 'deposited', 'completed', 'paid'], true)
                    || (mb_stripos((string)$r['payment_status'], 'Đã cọc') !== false)
                    || in_array($r['status'], ['Đang đá', 'completed', 'Hoàn thành', 'Đã đá - chưa tất toán'], true);
                $isConfirmedSlot = $isDeposited || ((string)($r['status'] ?? '') === 'Đã xác nhận' && empty($r['expires_at']));
                $slotState = $isConfirmedSlot ? 'confirmed' : 'held';
                $expTs = (!$isConfirmedSlot && !empty($r['expires_at'])) ? strtotime((string)$r['expires_at']) : false;
                $holdSecondsLeft = !$isConfirmedSlot
                    ? ($expTs !== false ? max(0, $expTs - $nowTs) : 0)
                    : null;
                $expiresAtIso = (!$isConfirmedSlot && $expTs !== false) ? date('c', $expTs) : null;

                $isOwner = false;
                if ($currentUser) {
                    $uPhone = preg_replace('/\D+/', '', (string)($currentUser['phone'] ?? $currentUser['username'] ?? ''));
                    $bPhone = preg_replace('/\D+/', '', (string)($r['phone'] ?? ''));
                    if (!empty($r['user_id']) && (int)$r['user_id'] === (int)$currentUser['id']) {
                        $isOwner = true;
                    } elseif (!empty($uPhone) && !empty($bPhone) && $uPhone === $bPhone) {
                        $isOwner = true;
                    }
                }
                if (!$isOwner && in_array($r['code'], $sessionCodes, true)) {
                    $isOwner = true;
                }

                $entry = [
                    'pitchId'         => $r['pitch_id'],
                    'slotId'          => $r['slot_id'],
                    'slotTime'        => $r['slot_time'],
                    'startTime'       => $rawStart,
                    'endTime'         => $rawEnd,
                    'status'          => $r['status'],
                    'paymentStatus'   => $r['payment_status'],
                    'isDeposited'     => $isDeposited,
                    'slotState'       => $slotState,
                    'isOwner'         => $isOwner,
                    'isMine'          => $isOwner,
                    'holdSecondsLeft' => $holdSecondsLeft,
                    'expiresAt'       => $expiresAtIso
                ];
                if ($isStaffOrAdmin || $isOwner) {
                    $entry['code'] = $r['code'];
                }
                if ($isStaffOrAdmin) {
                    $entry['customerName'] = $r['customer_name'];
                    $entry['phone'] = $r['phone'];
                }
                $slots[] = $entry;
            }

            $maintWindows = [];
            try {
                if (!empty($conflictIds)) {
                    $mPh = sql_in_placeholders($conflictIds);
                    $mStmt = $pdo->prepare("SELECT id, pitch_id, start_date, end_date, start_time, end_time, reason, status FROM pitch_maintenance WHERE pitch_id IN ({$mPh}) AND status IN ('scheduled', 'in_progress') AND ? BETWEEN start_date AND end_date ORDER BY start_time ASC");
                    $mStmt->execute(array_merge($conflictIds, [$date]));
                } else {
                    $mStmt = $pdo->prepare("SELECT id, pitch_id, start_date, end_date, start_time, end_time, reason, status FROM pitch_maintenance WHERE status IN ('scheduled', 'in_progress') AND ? BETWEEN start_date AND end_date ORDER BY pitch_id ASC, start_time ASC");
                    $mStmt->execute([$date]);
                }
                $maintWindows = $mStmt->fetchAll() ?: [];
                if (!empty($conflictIds)) {
                    $mPh = sql_in_placeholders($conflictIds);
                    $psStmt = $pdo->prepare("SELECT id, name FROM pitches WHERE id IN ({$mPh}) AND status = 'Bảo trì'");
                    $psStmt->execute($conflictIds);
                    foreach ($psStmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $mpRow) {
                        $maintWindows[] = [
                            'id'         => 0,
                            'pitch_id'   => (string)$mpRow['id'],
                            'start_date' => $date,
                            'end_date'   => $date,
                            'start_time' => '05:30',
                            'end_time'   => '23:00',
                            'reason'     => ((string)($mpRow['name'] ?: $mpRow['id'])) . ' đang ở trạng thái Bảo trì',
                            'status'     => 'in_progress'
                        ];
                    }
                } else {
                    $psStmt = $pdo->query("SELECT id, name FROM pitches WHERE status = 'Bảo trì'");
                    foreach ($psStmt ? ($psStmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $mpRow) {
                        foreach (get_conflicting_pitch_ids((string)$mpRow['id']) as $cPid) {
                            $maintWindows[] = [
                                'id'         => 0,
                                'pitch_id'   => $cPid,
                                'start_date' => $date,
                                'end_date'   => $date,
                                'start_time' => '05:30',
                                'end_time'   => '23:00',
                                'reason'     => ((string)($mpRow['name'] ?: $mpRow['id'])) . ' đang ở trạng thái Bảo trì',
                                'status'     => 'in_progress'
                            ];
                        }
                    }
                }
            } catch (Exception $me) {
                $maintWindows = [];
            }

            json_response([
                'success'            => true,
                'data'               => $slots,
                'maintenanceWindows' => $maintWindows,
                'serverNow'          => date('c'),
                'serverNowTs'        => time()
            ]);
        } catch (Throwable $t) {
            error_log("[BOOKED SLOTS WARN] " . $t->getMessage());
            json_response([
                'success'            => true,
                'data'               => [],
                'maintenanceWindows' => [],
                'serverNow'          => date('c'),
                'serverNowTs'        => time()
            ]);
        }
        return true;
    }

    if ($action === 'by_date' || $action === 'admin_list' || $action === 'today_bookings') {
        $actor = require_staff_or_admin($pdo);
        if ($pdo === null) {
            json_response(['success' => true, 'data' => []]);
        }
        $filterDate = sanitize_string($_GET['date'] ?? date('Y-m-d'), 15);
        $stmt = $pdo->prepare("SELECT b.*, p.name as pitch_name, p.type_name, p.variant 
                               FROM bookings b 
                               JOIN pitches p ON b.pitch_id = p.id 
                               WHERE b.booking_date = ? 
                               ORDER BY b.slot_time ASC, b.id DESC");
        $stmt->execute([$filterDate]);
        $list = $stmt->fetchAll();
        foreach ($list as &$item) {
            $item = map_booking_row($item);
        }
        json_response(['success' => true, 'data' => $list]);
        return true;
    }

    $code = sanitize_string($_GET['code'] ?? '', 40);
    if (!empty($code)) {
        if ($pdo === null) {
            json_error('Không tìm thấy đơn đặt sân hoặc bạn không có quyền truy cập.', 404, 'ERR_BOOKING_NOT_FOUND');
        }
        $stmt = $pdo->prepare("SELECT b.*, p.name as pitch_name, p.type_name, p.variant 
                               FROM bookings b 
                               JOIN pitches p ON b.pitch_id = p.id 
                               WHERE b.code = ? LIMIT 1");
        $stmt->execute([$code]);
        $booking = $stmt->fetch();

        if (!$booking) {
            json_response([
                'success'  => false,
                'message'  => 'Không tìm thấy đơn đặt sân hoặc bạn không có quyền truy cập.',
                'ref_code' => 'ERR_BOOKING_NOT_FOUND'
            ], 404);
        }

        if (!empty($_SESSION['user_id'])) {
            $refreshed = refresh_session_user($pdo);
            if (is_array($refreshed) && !empty($refreshed['_locked'])) {
                json_error('Tài khoản của bạn đã bị Chủ sân tạm khóa. Vui lòng liên hệ Quản trị viên.', 403, 'ERR_ACCOUNT_LOCKED');
            }
        }
        $currentUser = $_SESSION['user'] ?? null;
        $isStaffOrAdmin = is_portal_operator($currentUser);
        if (!$isStaffOrAdmin) {
            $ownedCodes = (isset($_SESSION['owned_booking_codes']) && is_array($_SESSION['owned_booking_codes'])) ? $_SESSION['owned_booking_codes'] : [];
            $ownsBySessionCode = in_array(strtoupper($code), array_map(static fn($c) => strtoupper((string)$c), $ownedCodes), true);
            $ownsByUser = false;
            if ($currentUser) {
                $userPhone = normalize_phone((string)($currentUser['phone'] ?? ''));
                $bookPhone = normalize_phone((string)($booking['phone'] ?? ''));
                $ownsById = !empty($booking['user_id']) && ((int)$booking['user_id'] === (int)$currentUser['id']);
                $ownsByPhone = ($userPhone !== '' && $bookPhone !== '' && $userPhone === $bookPhone);
                $ownsByUser = $ownsById || $ownsByPhone;
            }
            if (!$ownsByUser && !$ownsBySessionCode) {
                json_response([
                    'success'  => false,
                    'message'  => 'Không tìm thấy đơn đặt sân hoặc bạn không có quyền truy cập.',
                    'ref_code' => 'ERR_BOOKING_NOT_FOUND'
                ], 404);
            }
            if (!$currentUser) {
                if (!empty($booking['phone']) && strlen($booking['phone']) >= 7) {
                    $booking['phone'] = substr($booking['phone'], 0, 4) . '***' . substr($booking['phone'], -3);
                }
                if (!empty($booking['email']) && strpos($booking['email'], '@') !== false) {
                    $parts = explode('@', $booking['email']);
                    $booking['email'] = substr($parts[0], 0, 1) . '***@' . $parts[1];
                }
            }
        }

        $booking = map_booking_row($booking);
        json_response([
            'success' => true,
            'data'    => $booking
        ]);
        return true;
    }

    if ($action === 'eligible_vouchers') {
        require_once __DIR__ . '/pricing_tier_helper.php';
        if ($pdo === null) {
            json_response(['success' => true, 'data' => []]);
            return true;
        }
        $currentUser = get_authenticated_user($pdo);
        $userTier = $currentUser ? ($currentUser['customer_tier'] ?? 'standard') : null;
        $userId = $currentUser ? (int)$currentUser['id'] : null;
        $userPhone = $currentUser ? normalize_phone($currentUser['phone'] ?? '') : '';

        $hasMaxDiscCol = db_table_has_column($pdo, 'vouchers', 'max_discount_amount');
        $stmt = $pdo->prepare("
            SELECT code, description, discount_type, discount_value" . ($hasMaxDiscCol ? ", max_discount_amount" : "") . ", min_order, required_tier, max_usage, used_count, max_per_user
            FROM vouchers
            WHERE is_active = 1
              AND (valid_from IS NULL OR valid_from <= CURDATE())
              AND (valid_to IS NULL OR valid_to >= CURDATE())
              AND (max_usage <= 0 OR used_count < max_usage)
            ORDER BY discount_value DESC
        ");
        $stmt->execute();
        $allVouchers = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $eligible = [];
        foreach ($allVouchers as $v) {
            $reqTier = trim((string)($v['required_tier'] ?? ''));
            if (!$currentUser) {
                if ($reqTier !== '' && $reqTier !== 'all' && $reqTier !== 'regular' && $reqTier !== 'standard') {
                    continue;
                }
            } else {
                if (!is_tier_allowed_for_voucher($userTier, $reqTier)) {
                    continue;
                }
                $maxPerUser = (int)($v['max_per_user'] ?? 1);
                if ($maxPerUser > 0) {
                    $uCheck = $pdo->prepare("
                        SELECT COUNT(*) FROM bookings
                        WHERE voucher_code = ?
                          AND (user_id = ? OR (? != '' AND REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', '') = ?))
                          AND status NOT IN ('Đã hủy', 'Khách chưa đến')
                    ");
                    $uCheck->execute([$v['code'], $userId, $userPhone, $userPhone]);
                    if ((int)$uCheck->fetchColumn() >= $maxPerUser) {
                        continue;
                    }
                }
            }
            $eligible[] = [
                'code'              => $v['code'],
                'description'       => $v['description'],
                'type'              => $v['discount_type'],
                'value'             => (int)$v['discount_value'],
                'maxDiscountAmount' => (int)($v['max_discount_amount'] ?? 0),
                'minOrder'          => (int)$v['min_order'],
                'requiredTier'      => $reqTier
            ];
        }
        json_response(['success' => true, 'data' => $eligible]);
        return true;
    }

    if ($action === 'validate_voucher') {
        require_once __DIR__ . '/pricing_tier_helper.php';
        if ($pdo === null) {
            json_error('Cơ sở dữ liệu không khả dụng.', 503, 'ERR_DB_UNAVAILABLE');
            return true;
        }
        if (!check_rate_limit($pdo, 'invalid_voucher_attempts', 5, 300)) {
            json_error('Bạn đã thử mã ưu đãi sai quá nhiều lần. Vui lòng thử lại sau 5 phút.', 429, 'ERR_RATE_LIMITED');
            return true;
        }
        $code = strtoupper(sanitize_string($_GET['code'] ?? '', 30));
        if ($code === '') {
            json_error('Vui lòng nhập mã ưu đãi.', 400, 'ERR_MISSING_CODE');
            return true;
        }
        $vStmt = $pdo->prepare("SELECT * FROM vouchers WHERE code = ? LIMIT 1");
        $vStmt->execute([$code]);
        $v = $vStmt->fetch(PDO::FETCH_ASSOC);
        if (!$v || (int)$v['is_active'] !== 1) {
            increment_rate_limit($pdo, 'invalid_voucher_attempts');
            json_error('Mã giảm giá không tồn tại hoặc đã ngừng áp dụng.', 400, 'ERR_INVALID_VOUCHER');
            return true;
        }
        $nowDate = date('Y-m-d');
        if ((!empty($v['valid_from']) && $nowDate < $v['valid_from']) || (!empty($v['valid_to']) && $nowDate > $v['valid_to'])) {
            increment_rate_limit($pdo, 'invalid_voucher_attempts');
            json_error('Mã giảm giá chưa đến ngày áp dụng hoặc đã hết hạn.', 400, 'ERR_INVALID_VOUCHER');
            return true;
        }
        if ((int)($v['max_usage'] ?? 0) > 0 && (int)($v['used_count'] ?? 0) >= (int)$v['max_usage']) {
            increment_rate_limit($pdo, 'invalid_voucher_attempts');
            json_error('Mã giảm giá đã hết lượt sử dụng.', 400, 'ERR_INVALID_VOUCHER');
            return true;
        }
        $currentUser = get_authenticated_user($pdo);
        $reqTier = trim((string)($v['required_tier'] ?? ''));
        if ($reqTier !== '' && strtolower($reqTier) !== 'standard' && strtolower($reqTier) !== 'all') {
            if (!$currentUser) {
                increment_rate_limit($pdo, 'invalid_voucher_attempts');
                json_error('Mã giảm giá này chỉ áp dụng cho thành viên đã đăng nhập.', 403, 'ERR_VOUCHER_TIER_REQUIRED');
                return true;
            }
            $userTier = $currentUser['customer_tier'] ?? 'standard';
            if (!is_tier_allowed_for_voucher($userTier, $reqTier)) {
                increment_rate_limit($pdo, 'invalid_voucher_attempts');
                json_error('Hạng thành viên hiện tại chưa đủ điều kiện áp dụng mã ưu đãi này.', 403, 'ERR_VOUCHER_TIER_MISMATCH');
                return true;
            }
        }
        json_response([
            'success' => true,
            'data' => [
                'code'              => $v['code'],
                'description'       => $v['description'],
                'type'              => $v['discount_type'],
                'value'             => (int)$v['discount_value'],
                'maxDiscountAmount' => (int)($v['max_discount_amount'] ?? 0),
                'minOrder'          => (int)$v['min_order'],
                'requiredTier'      => $reqTier
            ]
        ]);
        return true;
    }

    return false;
}
