<?php
// Trợ thủ xác thực 2FA TOTP, Cloudflare Turnstile và cộng điểm hội viên

function totp_base32_decode(string $b32): string {
    $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32));
    if ($b32 === '') {
        return '';
    }
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $buffer = 0;
    $bitsLeft = 0;
    $output = '';
    for ($i = 0, $len = strlen($b32); $i < $len; $i++) {
        $val = strpos($chars, $b32[$i]);
        if ($val === false) {
            continue;
        }
        $buffer = ($buffer << 5) | $val;
        $bitsLeft += 5;
        if ($bitsLeft >= 8) {
            $bitsLeft -= 8;
            $output .= chr(($buffer >> $bitsLeft) & 0xFF);
        }
    }
    return $output;
}

function totp_generate_secret(int $secretLength = 16): string {
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = '';
    for ($i = 0; $i < $secretLength; $i++) {
        $secret .= $chars[random_int(0, 31)];
    }
    return $secret;
}

function totp_calculate_code(string $secret, int $timeSlice): string {
    $secretKey = totp_base32_decode($secret);
    $timePacked = pack('N*', 0) . pack('N*', $timeSlice);
    $hash = hash_hmac('sha1', $timePacked, $secretKey, true);
    $offset = ord(substr($hash, -1)) & 0x0F;
    $truncated = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;
    $pin = $truncated % 1000000;
    return str_pad((string)$pin, 6, '0', STR_PAD_LEFT);
}

function totp_verify_code(string $secret, string $code, int $window = 1): bool {
    $cleanCode = preg_replace('/\s+/', '', (string)$code);
    if (!preg_match('/^[0-9]{6}$/', $cleanCode) || trim($secret) === '') {
        return false;
    }
    $currentTimeSlice = (int)floor(time() / 30);
    $window = max(0, min(3, $window));
    for ($i = -$window; $i <= $window; $i++) {
        $calculated = totp_calculate_code($secret, $currentTimeSlice + $i);
        if (hash_equals($calculated, $cleanCode)) {
            return true;
        }
    }
    return false;
}

function totp_provisioning_uri(string $accountName, string $secret, string $issuer = 'SanBongPro'): string {
    $cleanAccount = rawurlencode(trim($accountName) ?: 'User');
    $cleanIssuer = rawurlencode(trim($issuer) ?: 'SanBongPro');
    $cleanSecret = rawurlencode(strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret)));
    return "otpauth://totp/{$cleanIssuer}:{$cleanAccount}?secret={$cleanSecret}&issuer={$cleanIssuer}&algorithm=SHA1&digits=6&period=30";
}

function verifyTurnstile(?string $token, ?string $remoteIp = null): bool {
    if (function_exists('loadEnv')) {
        loadEnv();
    }
    $turnstileEnabled = strtolower(trim((string)($_ENV['TURNSTILE_ENABLED'] ?? getenv('TURNSTILE_ENABLED') ?: 'true')));
    $secretKey = trim((string)($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: ''));

    if ($secretKey === '' || in_array($turnstileEnabled, ['false', '0', 'off', 'no'], true)) {
        error_log('[TURNSTILE DEBUG] Turnstile is disabled or secret key is empty. Bypassing check.');
        return true;
    }

    $cleanToken = trim((string)$token);
    if ($cleanToken === '') {
        return false;
    }

    $url = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    $ip = $remoteIp ?: (function_exists('get_client_ip') ? get_client_ip() : ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'));
    $postData = http_build_query([
        'secret'   => $secretKey,
        'response' => $cleanToken,
        'remoteip' => $ip
    ]);
    try {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postData);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        if (function_exists('curl_configure_ssl_tls')) {
            curl_configure_ssl_tls($ch);
        } else {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }
        $res = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err || !$res) {
            error_log("[TURNSTILE VERIFY ERROR] " . $err);
            return false;
        }
        $data = json_decode($res, true);
        return !empty($data['success']);
    } catch (Throwable $e) {
        error_log("[TURNSTILE EXCEPTION] " . $e->getMessage());
        return false;
    }
}

function verify_turnstile_if_configured(?string $token): bool {
    if (function_exists('loadEnv')) {
        loadEnv();
    }
    $turnstileEnabled = strtolower(trim((string)($_ENV['TURNSTILE_ENABLED'] ?? getenv('TURNSTILE_ENABLED') ?: 'true')));
    $secretKey = trim((string)($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: ''));

    // Nếu TURNSTILE_ENABLED === 'false' HOẶC thiếu TURNSTILE_SECRET_KEY (hoặc rỗng): luôn return true (không bao giờ chặn đăng nhập nữa)
    if ($secretKey === '' || in_array($turnstileEnabled, ['false', '0', 'off', 'no'], true)) {
        return true;
    }

    $cleanToken = trim((string)$token);
    if ($cleanToken === '') {
        return false;
    }

    return verifyTurnstile($cleanToken);
}

function check_turnstile_health(): array {
    if (function_exists('loadEnv')) {
        loadEnv();
    }
    $appEnv = strtolower(trim((string)($_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: 'production')));
    $turnstileEnabled = strtolower(trim((string)($_ENV['TURNSTILE_ENABLED'] ?? getenv('TURNSTILE_ENABLED') ?: 'true')));
    $isDisabled = in_array($turnstileEnabled, ['false', '0', 'off', 'no'], true);
    $allowLocalBypass = ($appEnv === 'local' && strtolower(trim((string)($_ENV['ALLOW_LOCAL_TURNSTILE_BYPASS'] ?? getenv('ALLOW_LOCAL_TURNSTILE_BYPASS') ?: 'false'))) === 'true');
    $secretKey = trim((string)($_ENV['TURNSTILE_SECRET_KEY'] ?? getenv('TURNSTILE_SECRET_KEY') ?: ''));
    $siteKey = trim((string)($_ENV['TURNSTILE_SITE_KEY'] ?? getenv('TURNSTILE_SITE_KEY') ?: ''));

    $configured = (!$isDisabled && $secretKey !== '');
    $maskedSiteKey = '';
    if ($siteKey !== '' && !$isDisabled) {
        $maskedSiteKey = substr($siteKey, 0, min(4, strlen($siteKey))) . '****';
    }

    $warning = null;
    if ($isDisabled) {
        $warning = 'Thông báo: Cloudflare Turnstile đang tắt (TURNSTILE_ENABLED=false).';
    } elseif (!$configured) {
        if ($allowLocalBypass) {
            $warning = 'Thông báo: Đang bật cờ ALLOW_LOCAL_TURNSTILE_BYPASS trong môi trường local (bỏ qua Turnstile do chưa cấu hình key).';
        } else {
            $warning = 'Thông báo: Chưa cấu hình TURNSTILE_SECRET_KEY trên môi trường ' . $appEnv . '. Hệ thống đang bỏ qua xác thực Turnstile.';
        }
    }

    return [
        'configured'         => $configured,
        'app_env'            => $appEnv,
        'site_key'           => $maskedSiteKey,
        'warning'            => $warning,
        'allow_local_bypass' => $allowLocalBypass
    ];
}

function award_booking_loyalty_points(?PDO $pdo, array $bookingRow, string $reason = 'Tích điểm đặt sân'): void {
    if (!$pdo) {
        return;
    }
    $bookingId = (int)($bookingRow['id'] ?? 0);
    if ($bookingId <= 0) {
        return;
    }

    $startedTx = false;
    try {
        if (!$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $startedTx = true;
        }

        $stmt = $pdo->prepare("SELECT b.*, u.role AS user_role FROM bookings b LEFT JOIN users u ON u.id = b.user_id WHERE b.id = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$bookingId]);
        $fresh = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$fresh) {
            if ($startedTx && $pdo->inTransaction()) { $pdo->rollBack(); }
            return;
        }

        $userId = (int)($fresh['user_id'] ?? 0);
        $userRole = strtolower(trim((string)($fresh['user_role'] ?? '')));
        if ($userId <= 0 || $userRole === 'walkin') {
            if ($startedTx && $pdo->inTransaction()) { $pdo->rollBack(); }
            return;
        }
        if (in_array((string)($fresh['status'] ?? ''), ['Đã hủy', 'Khách chưa đến'], true)) {
            if ($startedTx && $pdo->inTransaction()) { $pdo->rollBack(); }
            return;
        }

        $payStatus = (string)($fresh['payment_status'] ?? '');
        $paidAmount = max(0, (int)($fresh['paid_amount'] ?? 0));
        $totalPrice = max(0, (int)($fresh['total_price'] ?? 0));
        $isPaidOrDeposited = ($paidAmount > 0) || in_array($payStatus, ['Đã cọc 30%', 'Đã cọc 50%', 'Đã cọc 60%', 'Đã thanh toán đủ', 'Đã thanh toán 100%'], true);
        if (!$isPaidOrDeposited || $paidAmount <= 0) {
            if ($startedTx && $pdo->inTransaction()) { $pdo->rollBack(); }
            return;
        }

        $eligiblePaid = ($totalPrice > 0) ? min($paidAmount, $totalPrice) : $paidAmount;
        $settings = get_system_settings_map($pdo);
        $pointsPer10k = max(1, (int)($settings['loyalty_points_per_10k'] ?? 1));
        $targetPts = ($eligiblePaid >= 10000)
            ? ((int)floor($eligiblePaid / 10000) * $pointsPer10k)
            : ($eligiblePaid > 0 ? 1 : 0);

        $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(delta), 0) FROM points_log WHERE booking_id = ? AND user_id = ? AND delta > 0 AND reason IN ('Tích điểm đặt sân', 'Tích điểm tất toán đơn', 'Tích điểm hoàn tất ca đá')");
        $sumStmt->execute([$bookingId, $userId]);
        $alreadyPts = max(0, (int)$sumStmt->fetchColumn());

        $deltaPts = max(0, $targetPts - $alreadyPts);
        if ($deltaPts <= 0) {
            if ($startedTx && $pdo->inTransaction()) { $pdo->commit(); }
            return;
        }

        $effectiveReason = ($alreadyPts > 0 && $reason === 'Tích điểm đặt sân') ? 'Tích điểm tất toán đơn' : $reason;
        $logStmt = $pdo->prepare("INSERT IGNORE INTO points_log (user_id, booking_id, delta, reason, created_at) VALUES (?, ?, ?, ?, NOW())");
        $logStmt->execute([$userId, $bookingId, $deltaPts, $effectiveReason]);
        if ($logStmt->rowCount() > 0 && db_table_has_column($pdo, 'users', 'points')) {
            $pdo->prepare("UPDATE users SET points = IFNULL(points, 0) + ? WHERE id = ?")->execute([$deltaPts, $userId]);
            require_once __DIR__ . '/AdminLogService.php';
            AdminLogService::record(
                $pdo,
                0,
                'ADJUST_POINTS',
                'user',
                'USER-' . $userId,
                null,
                ['delta' => $deltaPts, 'booking_id' => $bookingId, 'reason' => $effectiveReason],
                '127.0.0.1'
            );
        }

        if (db_table_has_column($pdo, 'bookings', 'points_awarded')) {
            if (db_table_has_column($pdo, 'bookings', 'points_awarded_amount')) {
                $pdo->prepare("UPDATE bookings SET points_awarded = 1, points_awarded_amount = ? WHERE id = ?")->execute([$eligiblePaid, $bookingId]);
            } else {
                $pdo->prepare("UPDATE bookings SET points_awarded = 1 WHERE id = ?")->execute([$bookingId]);
            }
        }

        if ($startedTx && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTx && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("[AWARD POINTS WARN] " . $e->getMessage());
    }
}
