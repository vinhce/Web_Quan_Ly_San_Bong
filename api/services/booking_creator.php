<?php
// Dịch vụ khởi tạo đơn đặt sân trực tuyến & tại quầy
require_once __DIR__ . '/booking_quote_service.php';
require_once __DIR__ . '/pitch_links.php';

function try_reuse_idempotent_booking(?PDO $pdo, string $idempotencyKey, ?int $actorUserId, bool $isWalkin): void {
    if ($pdo === null || $idempotencyKey === '' || !db_table_has_column($pdo, 'bookings', 'idempotency_key')) {
        return;
    }
    try {
        $stmt = $pdo->prepare("SELECT b.*, p.name AS pitch_name, p.type_name, p.variant
                               FROM bookings b
                               LEFT JOIN pitches p ON b.pitch_id = p.id
                               WHERE b.idempotency_key = ?
                               LIMIT 1");
        $stmt->execute([$idempotencyKey]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return;
        }

        $ownerOk = $isWalkin || ($actorUserId !== null && (int)($existing['user_id'] ?? 0) === $actorUserId);
        if (!$ownerOk) {
            return;
        }

        $st      = (string)($existing['status'] ?? '');
        $paidAmt = max(0, (int)($existing['paid_amount'] ?? 0));
        $expAt   = (string)($existing['expires_at'] ?? '');
        $isExpired = ($expAt !== '' && strtotime($expAt) <= time() && $paidAmt <= 0);
        if (in_array($st, ['Đã hủy', 'Khách chưa đến'], true) || $isExpired) {
            $pdo->prepare("UPDATE bookings SET idempotency_key = NULL WHERE id = ?")->execute([(int)$existing['id']]);
            return;
        }

        if (!isset($_SESSION['owned_booking_codes']) || !is_array($_SESSION['owned_booking_codes'])) {
            $_SESSION['owned_booking_codes'] = [];
        }
        if (!in_array($existing['code'], $_SESSION['owned_booking_codes'], true)) {
            $_SESSION['owned_booking_codes'][] = $existing['code'];
        }

        $mapped = function_exists('map_booking_row') ? map_booking_row($existing) : $existing;
        json_response([
            'success' => true,
            'reused'  => true,
            'message' => 'Đã khôi phục đơn giữ chỗ hiện tại.',
            'data'    => $mapped
        ], 200);
    } catch (Throwable $e) {
        error_log('[IDEMPOTENCY LOOKUP WARN] ' . $e->getMessage());
    }
}

function handle_create_booking(?PDO $pdo, array $data): void {
    $isWalkin = !empty($data['isWalkin']) || !empty($data['is_walkin']);
    $idempotencyKey = trim(sanitize_string($data['idempotencyKey'] ?? $data['idempotency_key'] ?? '', 64));
    $customer = null;
    if ($isWalkin) {
        $walkinActor = require_staff_or_admin($pdo);
        $userId = null;
        try_reuse_idempotent_booking($pdo, $idempotencyKey, null, true);
        $customerName = validate_clean_full_name((string)($data['customerName'] ?? $data['customer_name'] ?? ''), 60, 'Họ và tên khách tại quầy phải từ 2 đến 60 ký tự.');
        $phone = normalize_phone(sanitize_string($data['phone'] ?? '', 25));
        if (!preg_match('/^0\d{9}$/', $phone)) {
            json_error('Số điện thoại khách tại quầy không hợp lệ (cần đúng 10 chữ số bắt đầu bằng 0).', 400, 'ERR_INVALID_PHONE');
        }
    } else {
        $authUser = get_authenticated_user($pdo);
        if ($authUser && is_portal_operator($authUser)) {
            json_response([
                'success'  => false,
                'message'  => 'Tài khoản vận hành không đặt sân qua luồng khách hàng. Vui lòng tạo đơn tại mục Đặt sân tại quầy trong Cổng Quản Trị.',
                'ref_code' => 'ERR_FORBIDDEN'
            ], 403);
        }
        $customer = currentCustomer($pdo);
        if (!$customer) {
            json_response([
                'success'  => false,
                'message'  => 'Vui lòng đăng nhập để đặt sân trực tuyến.',
                'ref_code' => 'ERR_UNAUTHORIZED'
            ], 401);
        }

        // Kiểm tra idempotency TRƯỚC Turnstile và rate-limit để F5 / gửi trùng không bao giờ tạo đơn kép hay lỗi Turnstile
        try_reuse_idempotent_booking($pdo, $idempotencyKey, (int)$customer['id'], false);

        $consent = !empty($data['privacy_consent']) || !empty($data['privacyConsent']);
        if (!$consent) {
            json_response([
                'success'  => false,
                'message'  => 'Vui lòng đọc và tích chọn đồng ý với Chính sách bảo mật & Điều khoản dịch vụ khi đặt sân trực tuyến.',
                'ref_code' => 'ERR_PRIVACY_CONSENT_REQUIRED'
            ], 422);
        }

        $turnstileToken = $data['turnstile_token'] ?? $data['cf-turnstile-response'] ?? null;
        if (!verify_turnstile_if_configured($turnstileToken)) {
            json_response([
                'success'  => false,
                'message'  => 'Xác thực Turnstile (chống bot) không thành công. Vui lòng tải lại trang và thử lại.',
                'ref_code' => 'ERR_BOT_CHECK_FAILED'
            ], 400);
        }

        if (!check_rate_limit($pdo, 'create_booking', 10, 300)) {
            json_response([
                'success'  => false,
                'message'  => 'Bạn thao tác quá nhanh. Vui lòng thử lại sau vài phút.',
                'ref_code' => 'ERR_RATE_LIMITED'
            ], 429);
        }

        // Bỏ qua mọi user_id client gửi lên, lấy tuyệt đối từ session server chống IDOR
        $userId = (int)$customer['id'];
        $isBookingForFriend = !empty($data['is_booking_for_friend']) || !empty($data['isBookingForFriend']);

        if ($isBookingForFriend) {
            // Đặt hộ bạn bè: Nhận họ tên & SĐT từ form, lưu vào đơn, KHÔNG đổi hồ sơ của khách đang đăng nhập
            $customerName = validate_clean_full_name((string)($data['customerName'] ?? $data['customer_name'] ?? ''), 60, 'Họ tên người được đặt hộ phải từ 2 đến 60 ký tự.');
            $phone = normalize_phone(sanitize_string($data['phone'] ?? '', 25));
            if (!preg_match('/^0\d{9}$/', $phone)) {
                json_error('Số điện thoại người được đặt hộ không hợp lệ (cần đúng 10 chữ số bắt đầu bằng 0).', 400, 'ERR_INVALID_PHONE');
            }
        } else {
            // Đặt cho mình: Lấy mặc định từ hồ sơ server, bỏ qua dữ liệu mặc định client gửi lên chống mạo danh
            $customerName = trim((string)($customer['full_name'] ?? $customer['name'] ?? ''));
            $phone = normalize_phone((string)($customer['phone'] ?? ''));

            if ($phone === '') {
                $providedPhone = normalize_phone(sanitize_string($data['phone'] ?? '', 25));
                if (!preg_match('/^0\d{9}$/', $providedPhone)) {
                    json_error('Hồ sơ của bạn chưa có số điện thoại. Vui lòng nhập số điện thoại hợp lệ (10 chữ số bắt đầu bằng 0).', 400, 'ERR_INVALID_PHONE');
                }
                $phone = $providedPhone;
                if ($pdo) {
                    $dupPhoneStmt = $pdo->prepare("SELECT id FROM users WHERE (phone = ? OR REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', '') = ?) AND id != ? LIMIT 1");
                    $dupPhoneStmt->execute([$phone, $phone, (int)$customer['id']]);
                    if ($dupPhoneStmt->fetch()) {
                        json_error('Số điện thoại này đã được liên kết với tài khoản khác. Nếu đặt hộ người khác, vui lòng bật chế độ Đặt hộ bạn bè.', 409, 'ERR_PHONE_IN_USE');
                    }
                    try {
                        $updPhone = $pdo->prepare("UPDATE users SET phone = ? WHERE id = ?");
                        $updPhone->execute([$phone, (int)$customer['id']]);
                        $_SESSION['user_phone'] = $phone;
                        if (isset($_SESSION['user']) && is_array($_SESSION['user'])) {
                            $_SESSION['user']['phone'] = $phone;
                        }
                    } catch (Throwable $pEx) {
                        error_log('[BOOKING PHONE UPDATE ERROR] ' . $pEx->getMessage());
                        json_error('Không thể cập nhật số điện thoại hồ sơ lúc này. Vui lòng thử lại.', 409, 'ERR_PHONE_UPDATE_FAILED');
                    }
                }
            }
            if ($customerName === '') {
                $customerName = validate_clean_full_name((string)($data['customerName'] ?? $data['customer_name'] ?? 'Hội viên'), 60, 'Họ và tên người đặt phải từ 2 đến 60 ký tự.');
            }
            if (mb_strlen($customerName) < 2 || mb_strlen($customerName) > 60) {
                json_error('Họ và tên người đặt phải từ 2 đến 60 ký tự.', 400, 'ERR_INVALID_NAME');
            }
        }
    }

    $rawNote = (string)($data['note'] ?? '');
    $userOnlyNote = trim((string)preg_replace('/\s*\|?\s*\[(?:Gói cố định|Tài trợ mỗi trận|Gói \d+ tháng)[^\]]*\]/u', '', $rawNote));
    if (mb_strlen($userOnlyNote) > 300) {
        json_error('Ghi chú cho ban quản lý tối đa 300 ký tự.', 400, 'ERR_NOTE_TOO_LONG');
    }
    $note = sanitize_plain_text($rawNote, 1000);

    $email = filter_var($data['email'] ?? 'khachhang@sanbongpro.vn', FILTER_VALIDATE_EMAIL) ?: 'khachhang@sanbongpro.vn';
    $pitchId = sanitize_string($data['pitchId'] ?? $data['pitch_id'] ?? '', 20);
    $date = sanitize_string($data['date'] ?? $data['booking_date'] ?? '', 15);
    $slotId = sanitize_string($data['slotId'] ?? $data['slot_id'] ?? '', 10);
    $servicesInput = is_array($data['services'] ?? null) ? $data['services'] : [];
    $voucherCode = strtoupper(sanitize_string($data['voucherCode'] ?? $data['voucher_code'] ?? '', 30));
    $paymentMethod = sanitize_string($data['paymentMethod'] ?? $data['payment_method'] ?? 'VietQR Chuyển khoản', 50);

    $rawWeeks = (int)($data['weeksCount'] ?? $data['weeks_count'] ?? 1);
    $weeksCount = in_array($rawWeeks, [1, 4, 8, 12], true) ? $rawWeeks : 1;
    $bookingMode = sanitize_string($data['bookingMode'] ?? $data['booking_mode'] ?? ($weeksCount >= 12 ? 'quarterly' : ($weeksCount >= 4 ? 'monthly' : 'single')), 20);
    $payFull = !empty($data['payFull']) || !empty($data['pay_full']);

    if (!$isWalkin && $phone !== '') {
        if (!check_rate_limit($pdo, 'create_booking_phone', 4, 600, $phone)) {
            json_response([
                'success'  => false,
                'message'  => 'Số điện thoại này đang tạo đơn quá nhanh. Vui lòng thử lại sau 10 phút.',
                'ref_code' => 'ERR_RATE_LIMITED'
            ], 429);
        }
    }

    $clientIp = function_exists('get_client_ip') ? (string)get_client_ip() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $validClientIp = ($clientIp !== '' && filter_var($clientIp, FILTER_VALIDATE_IP) !== false) ? $clientIp : '';
    $authUserId = !empty($userId) ? (int)$userId : (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0);
    $sessionOwnedCodes = (isset($_SESSION['owned_booking_codes']) && is_array($_SESSION['owned_booking_codes']))
        ? array_values(array_unique(array_filter(array_map(static fn($c) => trim((string)$c), $_SESSION['owned_booking_codes']))))
        : [];

    if (!$isWalkin && $pdo !== null) {
        maybe_run_auto_release_throttled($pdo, 5);
        try {
            $cleanPh = preg_replace('/[^0-9]/', '', $phone);
            $identityClauses = [];
            $identityParams  = [];
            if ($cleanPh !== '') {
                $identityClauses[] = "REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', '') = ?";
                $identityParams[]  = $cleanPh;
            }
            if ($authUserId > 0) {
                $identityClauses[] = "user_id = ?";
                $identityParams[]  = $authUserId;
            }
            if ($validClientIp !== '' && db_table_has_column($pdo, 'bookings', 'client_ip')) {
                $identityClauses[] = "client_ip = ?";
                $identityParams[]  = $validClientIp;
            }
            if (!empty($sessionOwnedCodes)) {
                $recentSessionCodes = array_slice($sessionOwnedCodes, -50);
                $codePh = sql_in_placeholders($recentSessionCodes);
                $identityClauses[] = "code IN ({$codePh})";
                $identityParams = array_merge($identityParams, $recentSessionCodes);
            }

            if (!empty($identityClauses)) {
                $holdStmt = $pdo->prepare("
                    SELECT COUNT(*) FROM bookings
                    WHERE (" . implode(' OR ', $identityClauses) . ")
                      AND payment_status IN ('Chờ duyệt cọc', 'Chờ cọc 30%')
                      AND (paid_amount = 0 OR paid_amount IS NULL)
                      AND status NOT IN ('Đã hủy', 'Khách chưa đến')
                      AND (expires_at IS NULL OR expires_at > NOW())
                ");
                $holdStmt->execute($identityParams);
                if ((int)$holdStmt->fetchColumn() >= 2) {
                    json_response([
                        'success'  => false,
                        'code'     => 'ERR_TOO_MANY_PENDING_BOOKINGS',
                        'ref_code' => 'ERR_TOO_MANY_PENDING_BOOKINGS',
                        'message'  => 'Bạn đang có 2 đơn đặt sân chờ thanh toán cọc. Vui lòng hoàn tất thanh toán hoặc chờ đơn hết hạn trước khi tạo thêm.'
                    ], 429);
                }
            }
        } catch (Throwable $phEx) {
            error_log("[PENDING HOLD CHECK WARN] " . $phEx->getMessage());
        }
    }

    if ($weeksCount >= 12) {
        $packageDiscountRate = 0.15;
        $giftNote = '[Gói 3 tháng (12 tuần) - Tặng 2 thùng nước + 1 trọng tài/trận]';
        if (mb_stripos($note, 'Gói 3 tháng') === false && mb_stripos($note, 'Tài trợ mỗi trận') === false) {
            $note = trim($note . ' ' . $giftNote);
        }
    } elseif ($weeksCount >= 8) {
        $packageDiscountRate = 0.10;
    } elseif ($weeksCount >= 4) {
        $packageDiscountRate = 0.05;
    } else {
        $packageDiscountRate = 0.0;
    }

    if ($isWalkin && mb_stripos($note, 'tại quầy') === false) {
        $note = trim($note . ' [Đặt trực tiếp tại quầy]');
    }

    if (empty($customerName) || empty($phone) || empty($pitchId) || empty($date) || empty($slotId)) {
        json_response([
            'success'  => false,
            'message'  => 'Vui lòng điền đầy đủ các trường thông tin bắt buộc.',
            'ref_code' => 'ERR_MISSING_REQUIRED'
        ], 400);
    }

    if (!preg_match('/^0[0-9]{9,10}$/', $phone)) {
        json_response([
            'success'  => false,
            'message'  => 'Số điện thoại không hợp lệ (cần đúng định dạng 10-11 chữ số Việt Nam).',
            'ref_code' => 'ERR_INVALID_PHONE'
        ], 400);
    }

    $bookingDateTime = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? strtotime($date) : false;
    if (!$bookingDateTime) {
        json_error('Ngày đặt sân không hợp lệ.', 400, 'ERR_INVALID_DATE');
    }

    $now = new DateTime('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
    $todayStr = $now->format('Y-m-d');
    $currentTime = $now->format('H:i');
    $today = strtotime($todayStr);
    $bookingDateStr = date('Y-m-d', $bookingDateTime);

    if ($bookingDateStr < $todayStr) {
        json_error('Không thể đặt sân cho ngày trong quá khứ.', 400, 'ERR_DATE_IN_PAST');
    }
    $maxFutureDateStr = date('Y-m-d', strtotime('+180 days', $today));
    if ($bookingDateStr > $maxFutureDateStr) {
        json_error('Chỉ hỗ trợ đặt lịch trước tối đa 180 ngày.', 400, 'ERR_DATE_TOO_FAR');
    }

    $allowPastSlot = !empty($data['allow_past_slot']) || !empty($data['allowPastSlot']);
    $pastSlotReason = trim((string)($data['past_slot_reason'] ?? $data['pastSlotReason'] ?? $data['allow_past_slot_reason'] ?? ''));
    $isPastSlot = false;

    if ($bookingDateStr === $todayStr) {
        $slotTime = '';
        if ($pdo !== null) {
            try {
                $slotLookupStmt = $pdo->prepare("SELECT slot_time, start_time FROM time_slots WHERE id = ?");
                $slotLookupStmt->execute([$slotId]);
                $slotLookupRow = $slotLookupStmt->fetch(PDO::FETCH_ASSOC);
                if ($slotLookupRow) {
                    $slotTime = (string)($slotLookupRow['start_time'] ?: ($slotLookupRow['slot_time'] ?? ''));
                }
            } catch (Throwable $e) {
                error_log("[SLOT LOOKUP WARN] " . $e->getMessage());
            }
        }
        if ($slotTime === '') {
            $fallbackSlotTimes = [
                'S01' => '05:30 - 07:30', 'S02' => '07:30 - 09:30', 'S03' => '09:30 - 11:30',
                'S04' => '14:30 - 16:30', 'S05' => '16:30 - 18:30', 'S06' => '18:30 - 20:30',
                'S07' => '20:30 - 22:30'
            ];
            $slotTime = $fallbackSlotTimes[$slotId] ?? (string)($data['slotTime'] ?? $data['slot_time'] ?? '');
        }

        $startSlotTime = '';
        if ($slotTime !== '') {
            $slotParts = explode('-', $slotTime);
            $startSlotTime = trim($slotParts[0]);
            if (strlen($startSlotTime) > 5) {
                $startSlotTime = substr($startSlotTime, 0, 5);
            }
        }

        if ($startSlotTime !== '' && $startSlotTime <= $currentTime) {
            if ($isWalkin) {
                if (!$allowPastSlot) {
                    json_error('Khung giờ này đã qua, vui lòng chọn khung giờ khác.', 400, 'ERR_SLOT_IN_PAST');
                }
                if ($pastSlotReason === '') {
                    json_error('Vui lòng nhập lý do cho phép đặt khung giờ đã qua.', 400, 'ERR_PAST_SLOT_REASON_REQUIRED');
                }
                $isPastSlot = true;
            } else {
                json_error('Khung giờ này đã qua, vui lòng chọn khung giờ khác.', 400, 'ERR_SLOT_IN_PAST');
            }
        }
    }

    if ($isPastSlot && $pastSlotReason !== '') {
        $note = trim($note . " [Duyệt slot quá khứ: {$pastSlotReason}]");
    }

    if ($pdo === null) {
        json_error('Lỗi kết nối cơ sở dữ liệu hệ thống.', 503, 'ERR_DB_UNAVAILABLE');
    }

    if (!$isWalkin) {
        increment_rate_limit($pdo, 'create_booking');
        if ($phone !== '') {
            increment_rate_limit($pdo, 'create_booking_phone', $phone);
        }
    }

    if (stripos($pitchId, 'P5') === 0) {
        $prefix = 'ASFF';
    } elseif (stripos($pitchId, 'P11') === 0) {
        $prefix = 'ASFE';
    } else {
        $prefix = 'ASFS';
    }
    $code = $prefix . random_int(100000, 999999);

    maybe_run_auto_release_throttled($pdo, 5);

    $respondSlotHeld = static function (?array $busyRow): void {
        $busyPaidAmt = max(0, (int)($busyRow['paid_amount'] ?? 0));
        $busyPaySt   = (string)($busyRow['payment_status'] ?? '');
        $busySt      = (string)($busyRow['status'] ?? '');
        $isExistingPaid = ($busyPaidAmt > 0)
            || in_array($busyPaySt, ['Đã cọc 30%', 'Đã cọc 60%', 'Đã cọc', 'Đã thanh toán đủ', 'Đã thanh toán 100%', 'Còn thiếu phần phát sinh', 'deposited', 'completed', 'paid'], true)
            || (mb_stripos($busyPaySt, 'Đã cọc') !== false)
            || in_array($busySt, ['Đang đá', 'completed', 'Hoàn thành', 'Đã đá - chưa tất toán'], true);
        $holdSecondsLeft = (!$isExistingPaid && !empty($busyRow['expires_at']))
            ? max(0, (int)(strtotime((string)$busyRow['expires_at']) - time()))
            : 0;
        $msg = $isExistingPaid
            ? 'Khung giờ này đã có người đặt cọc. Vui lòng chọn khung giờ khác.'
            : 'Khung giờ này vừa có người giữ chỗ. Vui lòng chọn khung giờ khác hoặc thử lại sau ít phút.';
        json_response([
            'success'         => false,
            'code'            => 'ERR_SLOT_HELD',
            'ref_code'        => 'ERR_SLOT_HELD',
            'message'         => $msg,
            'holdSecondsLeft' => $holdSecondsLeft
        ], 409);
    };

    $sortedConflictIds = [];
    $sStart = '05:30';
    $sEnd   = '23:00';

    try {
        $pdo->beginTransaction();
        $conflictPitchIds = get_conflicting_pitch_ids($pitchId);
        $sortedConflictIds = $conflictPitchIds;
        sort($sortedConflictIds, SORT_STRING);
        $pitchPlaceholders = sql_in_placeholders($sortedConflictIds);
        $pitchStmt = $pdo->prepare("SELECT id, name, type, base_price, peak_price, weekend_price, status FROM pitches WHERE id IN ({$pitchPlaceholders}) ORDER BY id ASC FOR UPDATE");
        $pitchStmt->execute($sortedConflictIds);
        $lockedPitches = $pitchStmt->fetchAll(PDO::FETCH_ASSOC);
        $pitch = null;
        foreach ($lockedPitches as $lp) {
            if (strcasecmp((string)$lp['id'], $pitchId) === 0) {
                $pitch = $lp;
                break;
            }
        }

        $linkedMaintPitch = null;
        foreach ($lockedPitches as $lp) {
            if (strcasecmp((string)$lp['id'], $pitchId) !== 0 && ($lp['status'] ?? '') === 'Bảo trì') {
                $linkedMaintPitch = $lp;
                break;
            }
        }

        if (!$pitch || $pitch['status'] === 'Bảo trì' || $pitch['status'] === 'Ẩn') {
            $pdo->rollBack();
            json_error('Sân bóng này hiện đang bảo trì, tạm ẩn hoặc không tồn tại.', 400, 'ERR_PITCH_UNAVAILABLE');
        }
        if ($linkedMaintPitch !== null) {
            $pdo->rollBack();
            json_error('Sân liên kết (' . ($linkedMaintPitch['name'] ?? $linkedMaintPitch['id']) . ') hiện đang bảo trì nên không thể đặt sân này.', 400, 'ERR_PITCH_MAINTENANCE');
        }

        $slotStmt = $pdo->prepare("SELECT id, slot_time, start_time, end_time, is_peak, duration FROM time_slots WHERE id = ?");
        $slotStmt->execute([$slotId]);
        $slot = $slotStmt->fetch();
        if (!$slot) {
            $pdo->rollBack();
            json_error('Khung giờ đặt không hợp lệ.', 400, 'ERR_INVALID_SLOT');
        }

        $sStart = !empty($slot['start_time']) ? trim((string)$slot['start_time']) : '';
        $sEnd   = !empty($slot['end_time'])   ? trim((string)$slot['end_time'])   : '';
        if ($sStart === '' || $sEnd === '') {
            $slotParts = explode('-', (string)$slot['slot_time']);
            $sStart = trim($slotParts[0] ?? '05:30');
            $sEnd   = trim($slotParts[1] ?? '23:00');
        }
        if (strlen($sStart) > 5) { $sStart = substr($sStart, 0, 5); }
        if (strlen($sEnd) > 5) { $sEnd = substr($sEnd, 0, 5); }

        if ($bookingDateStr === $todayStr && !$isPastSlot) {
            $slotParts = explode('-', (string)$slot['slot_time']);
            $sTime = trim($slotParts[0] ?? '');
            if (strlen($sTime) > 5) {
                $sTime = substr($sTime, 0, 5);
            }
            if ($sTime !== '' && $sTime <= $currentTime) {
                $pdo->rollBack();
                json_error('Khung giờ này đã qua, vui lòng chọn khung giờ khác.', 400, 'ERR_SLOT_IN_PAST');
            }
        }

        for ($k = 0; $k < $weeksCount; $k++) {
            $checkDate = date('Y-m-d', strtotime("+{$k} week", $bookingDateTime));
            $checkDuplicateStmt = $pdo->prepare("
                SELECT b.code, b.pitch_id, b.slot_id, b.slot_time, b.expires_at, b.paid_amount, b.payment_status, b.status
                FROM bookings b
                LEFT JOIN time_slots ts ON ts.id = b.slot_id
                WHERE b.pitch_id IN ({$pitchPlaceholders})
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
            $checkDuplicateStmt->execute(array_merge($sortedConflictIds, [$checkDate, $checkDate, $checkDate, $sEnd, $sStart]));
            $existingBusy = $checkDuplicateStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingBusy) {
                $pdo->rollBack();
                $respondSlotHeld($existingBusy);
            }

            $maintRow = find_active_maintenance_for_slot($pdo, $pitchId, $checkDate, (string)$slot['slot_time']);
            if ($maintRow) {
                $pdo->rollBack();
                $mRange = trim(($maintRow['start_time'] ?? '05:30') . ' - ' . ($maintRow['end_time'] ?? '23:00'));
                $weekNote = ($weeksCount > 1) ? (" ngày {$checkDate} (tuần " . ($k + 1) . ")") : "";
                json_error("Sân bóng đang có lịch bảo trì{$weekNote} ({$mRange}): {$maintRow['reason']}. Vui lòng chọn khung giờ hoặc sân khác.", 400, 'ERR_PITCH_MAINTENANCE');
            }
        }

        if (is_phone_blacklisted($pdo, $phone)) {
            $pdo->rollBack();
            json_error('Số điện thoại này hiện đang bị tạm khóa quyền đặt sân do lịch sử vi phạm chính sách. Vui lòng liên hệ hotline.', 403, 'ERR_BLACKLISTED');
        }

        if ($isWalkin) {
            $cleanCustPhone = normalize_phone($phone);
            if ($cleanCustPhone !== '') {
                $uStmt = $pdo->prepare("SELECT id FROM users WHERE phone = ? OR REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', '') = ? LIMIT 1");
                $uStmt->execute([$cleanCustPhone, $cleanCustPhone]);
                $foundUser = $uStmt->fetch(PDO::FETCH_ASSOC);
                if ($foundUser) {
                    $userId = (int)$foundUser['id'];
                } else {
                    $uname = 'kh_' . $cleanCustPhone;
                    $cName = $customerName ?: ('Khách hàng ' . substr($cleanCustPhone, -4));
                    $rawInputEmail = trim((string)($data['email'] ?? ''));
                    $cEmail = ($rawInputEmail !== '' && $rawInputEmail !== 'khachhang@sanbongpro.vn' && filter_var($rawInputEmail, FILTER_VALIDATE_EMAIL))
                        ? $rawInputEmail
                        : ($cleanCustPhone . '@sanbongpro.local');
                    $chkDup = $pdo->prepare("SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1");
                    $chkDup->execute([$uname, $cEmail]);
                    $dupUser = $chkDup->fetch(PDO::FETCH_ASSOC);
                    if ($dupUser) {
                        $userId = (int)$dupUser['id'];
                    } else {
                        $pwdHash = '$argon2id$v=19$m=65536,t=4,p=1$DISABLED_NON_LOGIN$disabled';
                        $newUStmt = $pdo->prepare("INSERT INTO users (username, full_name, phone, email, password_hash, role, status) VALUES (?, ?, ?, ?, ?, 'user', 'active')");
                        $newUStmt->execute([$uname, $cName, $cleanCustPhone, $cEmail, $pwdHash]);
                        $userId = (int)$pdo->lastInsertId();
                    }
                }
            } else {
                $wStmt = $pdo->prepare("SELECT id FROM users WHERE role = 'walkin' LIMIT 1");
                $wStmt->execute();
                $walkinUser = $wStmt->fetch(PDO::FETCH_ASSOC);
                if ($walkinUser) {
                    $userId = (int)$walkinUser['id'];
                } else {
                    $insW = $pdo->prepare("INSERT INTO users (username, full_name, phone, email, password_hash, role, status) VALUES ('khachle', 'Khách lẻ', '0000000000', 'khachle@sanbongpro.local', 'disabled', 'walkin', 'active')");
                    $insW->execute();
                    $userId = (int)$pdo->lastInsertId();
                }
            }
        } else {
            $userId = $_SESSION['user_id'] ?? ($customer ? (int)$customer['id'] : null);
        }

        // Gọi nguồn tính giá duy nhất compute_server_booking_quote (for_update=true để khóa tồn kho & voucher)
        $quote = compute_server_booking_quote($pdo, [
            'pitchId'         => $pitchId,
            'date'            => $date,
            'slotId'          => $slotId,
            'services'        => $servicesInput,
            'voucherCode'     => $voucherCode,
            'weeksCount'      => $weeksCount,
            'bookingMode'     => $bookingMode,
            'userId'          => $userId,
            'phone'           => $phone,
            'redeemedBottles' => $data['redeemedBottles'] ?? $data['redeemed_bottles'] ?? 0,
        ], true);

        if (!empty($quote['error'])) {
            $pdo->rollBack();
            $err = $quote['error'];
            json_error($err['message'], (int)($err['status'] ?? 400), $err['ref_code'] ?? 'ERR_QUOTE_FAILED');
        }

        $settings              = $quote['settings'];
        $cleanServices         = $quote['cleanServices'];
        $rawPitchPriceFull     = $quote['rawPitchPriceFull'];
        $pitchPrice            = $quote['pitchPrice'];
        $totalServicesPrice    = $quote['servicesTotal'];
        $monthlyDiscountAmount = $quote['monthlyDiscountAmount'];
        $voucherDiscountAmount = $quote['voucherDiscountAmount'];
        $appliedVoucher        = $quote['appliedVoucher'];
        $rejectedVoucherCode   = $quote['rejectedVoucherCode'];
        $appliedDiscountSource = $quote['appliedDiscountSource'];
        $appliedGoldenHourRule = $quote['appliedGoldenHourRule'];
        $originalPrice         = $quote['originalPrice'];
        $discountAmount        = $quote['discountAmount'];
        $totalPrice            = $quote['totalPrice'];
        $depositRate           = $quote['depositRate'];
        $depositAmount         = $quote['depositAmount'];
        $remainingAmount       = $quote['remainingAmount'];
        $holdMinutes           = $quote['holdMinutes'];
        $bottleCost            = $quote['bottleCost'];
        $redeemedBottles       = $quote['redeemedBottles'];
        $pointsUsed            = $quote['pointsUsed'];

        if ($redeemedBottles > 0) {
            if (!$userId) {
                $pdo->rollBack();
                json_error('Bạn cần đăng nhập tài khoản để đổi điểm tích lũy lấy nước suối.', 403, 'ERR_UNAUTHORIZED');
            }
            if (db_table_has_column($pdo, 'users', 'points')) {
                $ptStmt = $pdo->prepare("UPDATE users SET points = points - ? WHERE id = ? AND points >= ?");
                $ptStmt->execute([$pointsUsed, $userId, $pointsUsed]);
                if ($ptStmt->rowCount() <= 0) {
                    $pdo->rollBack();
                    json_error('Số điểm tích lũy không đủ để đổi ' . $redeemedBottles . ' chai nước (' . $pointsUsed . ' điểm).', 400, 'ERR_INSUFFICIENT_POINTS');
                }
            }
            $cleanServices[] = ['id' => 'SRV-WATER-BOTTLE', 'name' => 'Nước suối (Đổi điểm tích lũy)', 'price' => 0, 'quantity' => $redeemedBottles, 'unit' => 'chai', 'total' => 0];
        }

        if ($appliedDiscountSource === 'voucher' && $monthlyDiscountAmount === 0 && $weeksCount >= 4 && $appliedVoucher !== null) {
            $choiceTag = "[Áp dụng Voucher {$appliedVoucher}, không cộng dồn gói tháng]";
            if (mb_stripos($note, 'không cộng dồn') === false) {
                $note = trim($note . ' ' . $choiceTag);
            }
        } elseif ($appliedDiscountSource === 'monthly_package' && $rejectedVoucherCode !== null) {
            $choiceTag = "[Áp dụng ưu đãi gói tháng, không cộng dồn voucher {$rejectedVoucherCode}]";
            if (mb_stripos($note, 'không cộng dồn') === false) {
                $note = trim($note . ' ' . $choiceTag);
            }
        }

        // Tăng vouchers.used_count nguyên tử trong cùng DB transaction chỉ khi voucher thực sự được áp dụng
        if ($appliedVoucher !== null && db_table_has_column($pdo, 'vouchers', 'used_count')) {
            $updVStmt = $pdo->prepare("UPDATE vouchers SET used_count = used_count + 1 WHERE code = ? AND is_active = 1 AND (max_usage = 0 OR used_count < max_usage)");
            $updVStmt->execute([$appliedVoucher]);
            if ($updVStmt->rowCount() === 0) {
                $pdo->rollBack();
                json_error('Mã giảm giá vừa hết lượt sử dụng. Vui lòng thử lại.', 409, 'ERR_VOUCHER_LIMIT_REACHED');
            }
        }

        // T3-06: Đơn đặt online mới chưa cọc bắt đầu ở trạng thái 'Giữ chỗ' (isDeposited = false -> kích hoạt Waitlist);
        // chỉ chuyển sang 'Đã xác nhận' khi có tiền cọc hoặc webhook SePay xác nhận.
        $bookingStatus = 'Giữ chỗ';
        $paymentStatus = 'Chờ duyệt cọc';
        $paidAmount = 0;
        $expiresAt = (!$isWalkin && !$payFull) ? date('Y-m-d H:i:s', time() + ($holdMinutes * 60)) : null;

        if ($isWalkin) {
            $expiresAt = null;
            if ($paymentMethod === 'Khách quen (Chưa cọc)' || mb_stripos($paymentMethod, 'Chưa cọc') !== false) {
                $bookingStatus = 'Đã xác nhận';
                $paymentStatus = 'Chờ duyệt cọc';
                $depositAmount = 0;
                $paidAmount = 0;
                $remainingAmount = $totalPrice;
            } elseif ($payFull) {
                $bookingStatus = ($isPastSlot || $date < $todayStr) ? 'completed' : 'Đã xác nhận';
                $paymentStatus = 'Đã thanh toán 100%';
                $depositAmount = $totalPrice;
                $paidAmount = $totalPrice;
                $remainingAmount = 0;
            } else {
                $bookingStatus = 'Đã xác nhận';
                $paymentStatus = "Đã cọc {$depositRate}%";
                $paidAmount = $depositAmount;
                $remainingAmount = max(0, $totalPrice - $depositAmount);
            }
        } elseif ($payFull && !$isWalkin) {
            $expiresAt = date('Y-m-d H:i:s', time() + ($holdMinutes * 60));
        }

        $servicesJson = json_encode($cleanServices, JSON_UNESCAPED_UNICODE);
        $hasPtsUsedCol = db_table_has_column($pdo, 'bookings', 'points_used');
        $hasBottlesCol = db_table_has_column($pdo, 'bookings', 'redeemed_bottles');
        $hasConsentCol = db_table_has_column($pdo, 'bookings', 'privacy_consent_at');

        $isCashInit = (mb_stripos($paymentMethod, 'Tiền mặt') !== false);
        $initCashPaid = ($paidAmount > 0 && $isCashInit) ? $paidAmount : 0;
        $initTransferPaid = ($paidAmount > 0 && !$isCashInit) ? $paidAmount : 0;

        $bCols = ['code', 'user_id', 'customer_name', 'phone', 'email', 'pitch_id', 'booking_date', 'slot_id', 'slot_time', 'services_json', 'voucher_code', 'original_price', 'discount_amount', 'total_price', 'deposit_amount', 'paid_amount', 'cash_paid_amount', 'transfer_paid_amount', 'remaining_amount', 'status', 'payment_status', 'payment_method', 'weeks_count', 'booking_mode', 'note', 'expires_at'];
        $bVals = [$code, $userId, $customerName, $phone, $email, $pitchId, $date, $slotId, $slot['slot_time'], $servicesJson, $appliedVoucher, $originalPrice, $discountAmount, $totalPrice, $depositAmount, $paidAmount, $initCashPaid, $initTransferPaid, $remainingAmount, $bookingStatus, $paymentStatus, $paymentMethod, $weeksCount, $bookingMode, $note, $expiresAt];

        $hasDepRateCol = db_table_has_column($pdo, 'bookings', 'deposit_rate');
        if ($hasDepRateCol) { $bCols[] = 'deposit_rate'; $bVals[] = (int)$depositRate; }
        if ($hasPtsUsedCol) { $bCols[] = 'points_used'; $bVals[] = $pointsUsed; }
        if ($hasBottlesCol) { $bCols[] = 'redeemed_bottles'; $bVals[] = $redeemedBottles; }
        if ($hasConsentCol && !$isWalkin) { $bCols[] = 'privacy_consent_at'; $bVals[] = date('Y-m-d H:i:s'); }
        $hasIdemCol = db_table_has_column($pdo, 'bookings', 'idempotency_key');
        if ($hasIdemCol && $idempotencyKey !== '') { $bCols[] = 'idempotency_key'; $bVals[] = $idempotencyKey; }
        $hasClientIpCol = db_table_has_column($pdo, 'bookings', 'client_ip');
        if ($hasClientIpCol && $validClientIp !== '') { $bCols[] = 'client_ip'; $bVals[] = $validClientIp; }
        $hasStaffCol = db_table_has_column($pdo, 'bookings', 'staff_id');
        if ($hasStaffCol && $isWalkin && isset($walkinActor['id'])) { $bCols[] = 'staff_id'; $bVals[] = (int)$walkinActor['id']; }

        $bColsSql = '`' . implode('`, `', $bCols) . '`';
        $bPhSql   = implode(', ', array_fill(0, count($bCols), '?'));
        $insertStmt = $pdo->prepare("INSERT INTO bookings ({$bColsSql}) VALUES ({$bPhSql})");
        $insertStmt->execute($bVals);
        $bookingId = (int)$pdo->lastInsertId();

        if ($pointsUsed > 0 && $userId) {
            $plStmt = $pdo->prepare("INSERT IGNORE INTO points_log (user_id, booking_id, delta, reason, created_at) VALUES (?, ?, ?, 'Đổi điểm lấy nước khi đặt sân', NOW())");
            $plStmt->execute([(int)$userId, $bookingId, -$pointsUsed]);
            if ($plStmt->rowCount() > 0) {
                require_once __DIR__ . '/AdminLogService.php';
                AdminLogService::record(
                    $pdo,
                    0,
                    'ADJUST_POINTS',
                    'user',
                    (string)$phone,
                    null,
                    ['delta' => -$pointsUsed, 'booking_code' => $code, 'reason' => 'Đổi điểm lấy nước khi đặt sân'],
                    function_exists('get_client_ip') ? get_client_ip() : '127.0.0.1'
                );
            }
        }

        $staffActorId = isset($walkinActor['id']) ? (int)$walkinActor['id'] : ($userId ? (int)$userId : null);
        foreach ($cleanServices as $cs) {
            if ($cs['price'] > 0) {
                deduct_service_inventory($pdo, $cs['id'], (int)$cs['quantity'], $code, (int)$cs['price'], $paymentMethod, 'Đi kèm đơn đặt sân #' . $code, $staffActorId);
            }
        }

        $pdo->commit();

        try {
            $expectedFile = __DIR__ . '/../../logs/expected_orders.json';
            $cleanCode = str_replace(['-', ' '], '', strtoupper($code));
            $fpExp = @fopen($expectedFile, 'c+');
            if ($fpExp) {
                if (@flock($fpExp, LOCK_EX)) {
                    $rawExp = stream_get_contents($fpExp);
                    $expectedOrders = is_string($rawExp) ? json_decode($rawExp, true) : null;
                    if (!is_array($expectedOrders)) {
                        $expectedOrders = [];
                    }
                    $expectedOrders[$cleanCode] = [
                        'code'           => $code,
                        'deposit_amount' => $depositAmount,
                        'total_price'    => $totalPrice,
                        'updated_at'     => date('Y-m-d H:i:s')
                    ];
                    if (count($expectedOrders) > 500) {
                        $expectedOrders = array_slice($expectedOrders, -500, null, true);
                    }
                    ftruncate($fpExp, 0);
                    rewind($fpExp);
                    fwrite($fpExp, json_encode($expectedOrders, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                    fflush($fpExp);
                    @flock($fpExp, LOCK_UN);
                }
                @fclose($fpExp);
            }
        } catch (Throwable $expFileEx) {
            error_log('[EXPECTED ORDERS LOG WARN] ' . $expFileEx->getMessage());
        }

        if (!isset($_SESSION['owned_booking_codes']) || !is_array($_SESSION['owned_booking_codes'])) {
            $_SESSION['owned_booking_codes'] = [];
        }
        if (!in_array($code, $_SESSION['owned_booking_codes'], true)) {
            $_SESSION['owned_booking_codes'][] = $code;
        }

        if ($isWalkin) {
            $logPhone = normalize_phone($phone) ?: trim((string)$phone);
            $logCustInfo = $logPhone !== '' ? " - Khách: {$customerName} ({$logPhone})" : " - Khách: {$customerName}";
            write_audit_log($pdo, 'WALKIN_BOOKING', $code, null, "Tạo đơn tại quầy: {$pitch['name']} ({$date} {$slot['slot_time']}){$logCustInfo} - Gốc: {$originalPrice}đ - Giảm: {$discountAmount}đ - Tổng: {$totalPrice}đ - TT: {$paymentMethod}", $walkinActor ?? null);
            if ($isPastSlot) {
                write_audit_log($pdo, 'WALKIN_PAST_SLOT', $code, null, "Duyệt đặt slot quá khứ: {$slot['slot_time']} ngày {$date}{$logCustInfo}. Lý do: {$pastSlotReason}", $walkinActor ?? null);
            }
        }

        $tgMsg = "⚽ <b>ĐƠN ĐẶT SÂN MỚI</b>\n"
               . "• Mã vé: <code>" . tg_escape($code) . "</code>\n"
               . "• Khách: <b>" . tg_escape($customerName) . "</b> (" . tg_escape($phone) . ")\n"
               . "• Sân: <b>" . tg_escape($pitch['name']) . "</b>\n"
               . "• Ngày đá: <b>" . date('d/m/Y', strtotime($date)) . "</b> (" . tg_escape($slot['slot_time']) . ")\n"
               . "• Tổng tiền: <b>" . number_format($totalPrice, 0, ',', '.') . " đ</b> (Cọc: " . number_format($depositAmount, 0, ',', '.') . " đ)\n"
               . "• Hình thức: <i>" . tg_escape($paymentMethod) . "</i>";
        send_telegram_notification($tgMsg, 'new_booking', $pdo);

        send_customer_notification($pdo, 'booking_confirm', [
            'booking_id'       => $bookingId,
            'booking_code'     => $code,
            'code'             => $code,
            'customer_name'    => $customerName,
            'phone'            => $phone,
            'pitch_name'       => $pitch['name'],
            'date'             => date('d/m/Y', strtotime($date)),
            'slot_time'        => $slot['slot_time'],
            'total_price'      => $totalPrice,
            'deposit_amount'   => $depositAmount,
            'remaining_amount' => $remainingAmount
        ]);

        $noShowCount = 0;
        try {
            $cleanPhone = preg_replace('/[^0-9]/', '', $phone);
            if ($cleanPhone !== '') {
                $nsStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE REPLACE(REPLACE(REPLACE(phone, ' ', ''), '.', ''), '-', '') = ? AND (status = 'Khách chưa đến' OR payment_status = 'Tịch thu cọc 30%')");
                $nsStmt->execute([$cleanPhone]);
                $noShowCount = (int)$nsStmt->fetchColumn();
            }
        } catch (Exception $nsEx) {
            error_log("[NOSHOW COUNT WARN] " . $nsEx->getMessage());
        }

        $expiresAtIso = $expiresAt ? date('c', strtotime($expiresAt)) : null;

        json_response([
            'success' => true,
            'message' => 'Tạo đơn đặt sân thành công!',
            'data'    => [
                'id'                    => $bookingId,
                'code'                  => $code,
                'idempotencyKey'        => ($idempotencyKey !== '' ? $idempotencyKey : null),
                'pitchId'               => $pitchId,
                'pitchName'             => $pitch['name'],
                'date'                  => $date,
                'slotId'                => $slotId,
                'slotTime'              => $slot['slot_time'],
                'customerName'          => $customerName,
                'phone'                 => $phone,
                'email'                 => $email,
                'weeksCount'            => $weeksCount,
                'bookingMode'           => $bookingMode,
                'originalPrice'         => $originalPrice,
                'discountAmount'        => $discountAmount,
                'monthlyDiscountAmount' => $monthlyDiscountAmount,
                'voucherDiscountAmount' => $voucherDiscountAmount,
                'appliedDiscountSource' => $appliedDiscountSource,
                'goldenHourRule'        => $appliedGoldenHourRule,
                'totalPrice'            => $totalPrice,
                'depositRate'           => $depositRate,
                'depositAmount'         => $depositAmount,
                'paidAmount'            => $paidAmount,
                'remainingAmount'       => $remainingAmount,
                'status'                => $bookingStatus,
                'paymentStatus'         => $paymentStatus,
                'paymentMethod'         => $paymentMethod,
                'holdMinutes'           => $holdMinutes,
                'isShortHold'           => !empty($quote['isShortHold']),
                'expiresAt'             => $expiresAtIso,
                'bottleCost'            => $bottleCost,
                'pointsUsed'            => $pointsUsed,
                'redeemedBottles'       => $redeemedBottles,
                'services'              => $cleanServices,
                'voucherCode'           => $appliedVoucher,
                'note'                  => $note,
                'noShowCount'           => $noShowCount,
                'noShowWarning'         => ($noShowCount >= 2)
            ]
        ], 201);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $sqlState   = $e instanceof PDOException ? (string)$e->getCode() : '';
        $driverCode = ($e instanceof PDOException && isset($e->errorInfo[1])) ? (int)$e->errorInfo[1] : 0;
        $errMsg     = $e->getMessage();
        $isActiveSlotDup = ($sqlState === '23000' || $driverCode === 1062)
            && (stripos($errMsg, 'uniq_bookings_active_slot_key') !== false || stripos($errMsg, 'active_slot_key') !== false);
        $isDeadlock = ($driverCode === 1213 || $sqlState === '40001');

        if ($isActiveSlotDup || $isDeadlock) {
            $recheckBusy = null;
            try {
                $lookupIds = !empty($sortedConflictIds) ? $sortedConflictIds : get_conflicting_pitch_ids($pitchId);
                if (!empty($lookupIds)) {
                    $rePh = sql_in_placeholders($lookupIds);
                    for ($rk = 0; $rk < $weeksCount; $rk++) {
                        $rDate = date('Y-m-d', strtotime("+{$rk} week", $bookingDateTime));
                        $reStmt = $pdo->prepare("
                            SELECT b.expires_at, b.paid_amount, b.payment_status, b.status
                            FROM bookings b
                            LEFT JOIN time_slots ts ON ts.id = b.slot_id
                            WHERE b.pitch_id IN ({$rePh})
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
                            LIMIT 1
                        ");
                        $reStmt->execute(array_merge($lookupIds, [$rDate, $rDate, $rDate, $sEnd, $sStart]));
                        $recheckBusy = $reStmt->fetch(PDO::FETCH_ASSOC) ?: null;
                        if ($recheckBusy) {
                            break;
                        }
                    }
                }
            } catch (Throwable $reEx) {
                error_log('[BOOKING CONFLICT RECHECK WARN] ' . $reEx->getMessage());
            }
            if ($isActiveSlotDup || $recheckBusy !== null) {
                $respondSlotHeld($recheckBusy);
            }
        }

        error_log("[BOOKING ERROR] " . $errMsg);
        json_response([
            'success'  => false,
            'message'  => 'Đã xảy ra sự cố khi xử lý đơn đặt sân. Vui lòng thử lại.',
            'ref_code' => 'ERR_CREATE_BOOKING'
        ], 500);
    }
}
