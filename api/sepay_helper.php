<?php

require_once __DIR__ . '/security_helper.php';
require_once __DIR__ . '/notification_helper.php';

function _sepay_env(string $key, string $default = ''): string {
    $val = getenv($key);
    if ($val === false && isset($_ENV[$key])) {
        $val = $_ENV[$key];
    }
    $trimmed = trim((string)($val === false ? '' : $val));
    return $trimmed !== '' ? $trimmed : $default;
}

function get_sepay_config() {
    loadEnv();
    $env = strtolower(_sepay_env('SEPAY_ENV', 'sandbox'));
    $legacyToken = _sepay_env('SEPAY_API_TOKEN');
    $liveToken = _sepay_env('SEPAY_LIVE_API_TOKEN');
    $sandboxToken = _sepay_env('SEPAY_SANDBOX_API_TOKEN');
    $configuredBaseUrl = _sepay_env('SEPAY_BASE_URL');

    $defaultLiveBase = ($configuredBaseUrl !== '' && stripos($configuredBaseUrl, 'sandbox') === false)
        ? $configuredBaseUrl
        : 'https://userapi.sepay.vn';
    $defaultSandboxBase = ($configuredBaseUrl !== '' && stripos($configuredBaseUrl, 'sandbox') !== false)
        ? $configuredBaseUrl
        : 'https://userapi-sandbox.sepay.vn';

    $liveBaseUrl = _sepay_env('SEPAY_LIVE_BASE_URL', $defaultLiveBase);
    $sandboxBaseUrl = _sepay_env('SEPAY_SANDBOX_BASE_URL', $defaultSandboxBase);

    $targets = [];
    if (in_array($env, ['dual', 'both'], true)) {
        if ($liveToken !== '') {
            $targets[] = ['mode' => 'live', 'base_url' => $liveBaseUrl, 'api_token' => $liveToken];
        }
        if ($sandboxToken !== '') {
            $targets[] = ['mode' => 'sandbox', 'base_url' => $sandboxBaseUrl, 'api_token' => $sandboxToken];
        }
        if (empty($targets) && $legacyToken !== '') {
            $fallbackMode = ($configuredBaseUrl !== '' && stripos($configuredBaseUrl, 'sandbox') === false) ? 'live' : 'sandbox';
            $targets[] = [
                'mode'      => $fallbackMode,
                'base_url'  => $configuredBaseUrl !== '' ? $configuredBaseUrl : 'https://userapi-sandbox.sepay.vn',
                'api_token' => $legacyToken
            ];
        }
    } elseif (in_array($env, ['production', 'prod', 'live'], true)) {
        $tok = $liveToken !== '' ? $liveToken : $legacyToken;
        if ($tok !== '') {
            $targets[] = ['mode' => 'live', 'base_url' => $liveBaseUrl, 'api_token' => $tok];
        }
    } else {
        $tok = $sandboxToken !== '' ? $sandboxToken : $legacyToken;
        if ($tok !== '') {
            $targets[] = ['mode' => 'sandbox', 'base_url' => $sandboxBaseUrl, 'api_token' => $tok];
        }
    }

    $primary = $targets[0] ?? [
        'mode'      => in_array($env, ['production', 'prod', 'live'], true) ? 'live' : 'sandbox',
        'base_url'  => in_array($env, ['production', 'prod', 'live'], true) ? $liveBaseUrl : $sandboxBaseUrl,
        'api_token' => ''
    ];

    return [
        'env'               => $env,
        'api_token'         => $primary['api_token'],
        'base_url'          => $primary['base_url'],
        'live_api_token'    => $liveToken,
        'sandbox_api_token' => $sandboxToken,
        'live_base_url'     => $liveBaseUrl,
        'sandbox_base_url'  => $sandboxBaseUrl,
        'targets'           => $targets,
        'bank_code'         => _sepay_env('SEPAY_BANK_CODE', 'MB'),
        'account_number'    => _sepay_env('SEPAY_ACCOUNT_NUMBER', '0352313548'),
        'account_name'      => _sepay_env('SEPAY_ACCOUNT_NAME', 'NGUYEN QUANG VINH')
    ];
}

function generate_sepay_qr_url($amount, $orderCode, ?PDO $pdo = null) {
    $cfg = get_sepay_config();
    $bankCode = $cfg['bank_code'];
    $accNo    = $cfg['account_number'];
    if ($pdo instanceof PDO && function_exists('get_system_settings_map')) {
        try {
            $sys = get_system_settings_map($pdo);
            if (!empty($sys['bank_code'])) {
                $bankCode = trim((string)$sys['bank_code']);
            }
            if (!empty($sys['bank_account'])) {
                $accNo = preg_replace('/\s+/', '', (string)$sys['bank_account']);
            }
        } catch (Throwable $e) {
            error_log('[SEPAY QR SETTINGS WARN] ' . $e->getMessage());
        }
    }
    $bank = urlencode($bankCode);
    $acc = urlencode($accNo);
    $amt = (int)$amount;
    $des = urlencode($orderCode);

    return "https://qr.sepay.vn/img?bank={$bank}&acc={$acc}&template=compact&amount={$amt}&des={$des}";
}

function booking_deposit_label(array $bookingRow, int $defaultRate = 30): string {
    $rate = (int)($bookingRow['deposit_rate'] ?? 0);
    if ($rate <= 0) {
        $isMonthly = (!empty($bookingRow['weeks_count']) && (int)$bookingRow['weeks_count'] > 1)
            || (!empty($bookingRow['booking_mode']) && in_array($bookingRow['booking_mode'], ['monthly', 'quarterly'], true));
        $rate = $isMonthly ? 60 : max(1, min(100, $defaultRate));
    }
    return "Đã cọc {$rate}%";
}

function extract_sepay_booking_codes(string $content, string $explicitCode = ''): array {
    $searchTarget = trim($content . ' ' . $explicitCode);
    if ($searchTarget === '') {
        return ['codes' => [], 'primary' => '', 'ambiguous' => false];
    }

    $asfCodes = [];
    if (preg_match_all('/(?<![A-Z0-9])(ASF[FSE])[\s\-]*([0-9]{6})(?![0-9A-Z])/i', $searchTarget, $mAsf, PREG_SET_ORDER)) {
        foreach ($mAsf as $m) {
            $asfCodes[] = strtoupper($m[1] . $m[2]);
        }
    }
    $asfUnique = array_values(array_unique($asfCodes));
    if (!empty($asfUnique)) {
        return [
            'codes'     => $asfUnique,
            'primary'   => $asfUnique[0],
            'ambiguous' => count($asfUnique) > 1,
        ];
    }

    $legacyCodes = [];
    if (preg_match_all('/(?<![A-Z0-9])(DH[\s\-]?[0-9]{4,10}|SB-[0-9]{8}-[A-Z0-9]{4}|SB[\s\-]?[0-9]{4,12})(?![0-9A-Z])/i', $searchTarget, $mLegacy)) {
        foreach ($mLegacy[1] as $raw) {
            $upper = strtoupper(trim($raw));
            if (preg_match('/^SB-[0-9]{8}-[A-Z0-9]{4}$/', $upper)) {
                $legacyCodes[] = $upper;
            } else {
                $legacyCodes[] = preg_replace('/[\s\-]+/', '', $upper);
            }
        }
    }
    $legacyUnique = array_values(array_unique($legacyCodes));
    if (!empty($legacyUnique)) {
        return [
            'codes'     => $legacyUnique,
            'primary'   => $legacyUnique[0],
            'ambiguous' => count($legacyUnique) > 1,
        ];
    }

    if ($explicitCode !== '') {
        $normExp = preg_replace('/[\s\-]+/', '', strtoupper(trim($explicitCode)));
        if (preg_match('/^(?:ASF[FSE][0-9]{6}|DH[0-9]{4,10}|SB[0-9]{8}[A-Z0-9]{4}|SB[0-9]{4,12})$/', $normExp)) {
            $val = preg_match('/^SB-[0-9]{8}-[A-Z0-9]{4}$/i', trim($explicitCode)) ? strtoupper(trim($explicitCode)) : $normExp;
            return ['codes' => [$val], 'primary' => $val, 'ambiguous' => false];
        }
    }

    return ['codes' => [], 'primary' => '', 'ambiguous' => false];
}

function _sepay_build_transactions_url(string $baseUrl, int $limit): string {
    $safeLimit = max(1, $limit);
    $trimmed = rtrim(trim($baseUrl), '/');
    $path = (string)(parse_url($trimmed, PHP_URL_PATH) ?? '');
    if (stripos($path, '/transactions') !== false) {
        $sep = strpos($trimmed, '?') === false ? '?' : '&';
        return $trimmed . $sep . 'per_page=' . $safeLimit . '&limit=' . $safeLimit;
    }
    if (preg_match('#^/userapi(?:/|$)#i', $path)) {
        return $trimmed . '/transactions/list?limit=' . $safeLimit;
    }
    return $trimmed . '/v2/transactions?per_page=' . $safeLimit . '&limit=' . $safeLimit;
}

function _sepay_api_state_path(string $mode): string {
    $safeMode = preg_replace('/[^a-z0-9_-]/i', '', $mode) ?: 'default';
    return dirname(__DIR__) . '/logs/.sepay_api_state_' . $safeMode . '.json';
}

function _sepay_read_api_state(string $mode): array {
    $path = _sepay_api_state_path($mode);
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    return is_array($decoded) ? $decoded : [];
}

function _sepay_write_api_state(string $mode, array $state): void {
    $logDir = dirname(__DIR__) . '/logs';
    if (!is_dir($logDir) && !@mkdir($logDir, 0750, true)) {
        return;
    }
    @file_put_contents(_sepay_api_state_path($mode), json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function _sepay_fetch_target(string $baseUrl, string $token, int $limit, string $mode): array {
    $safeLimit = max(1, $limit);
    $now = time();
    $state = _sepay_read_api_state($mode);
    if (($state['base_url'] ?? '') === $baseUrl) {
        if ((int)($state['cooldown_until'] ?? 0) > $now) {
            return [
                'success'   => false,
                'mode'      => $mode,
                'http_code' => (int)($state['http_code'] ?? 0),
                'cooldown'  => true,
                'message'   => (string)($state['message'] ?? 'SePay API tạm giãn cách')
            ];
        }
        if (((int)($state['cached_at'] ?? 0) + 5) > $now && (int)($state['cached_limit'] ?? 0) >= $safeLimit && is_array($state['transactions'] ?? null)) {
            return [
                'success'      => true,
                'mode'         => $mode,
                'transactions' => $state['transactions'],
                'cached'       => true
            ];
        }
    }

    $url = _sepay_build_transactions_url($baseUrl, $safeLimit);

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
        'Content-Type: application/json'
    ]);
    curl_setopt($ch, CURLOPT_USERAGENT, 'SanBongPro-SePay/1.0');
    if (defined('CURL_IPRESOLVE_V4')) {
        curl_setopt($ch, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
    }
    curl_setopt($ch, CURLOPT_DNS_CACHE_TIMEOUT, 120);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_configure_ssl_tls($ch);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($err) {
        $errMsg = 'Lỗi kết nối tới SePay: ' . $err;
        error_log("[SEPAY API CURL ERROR] mode={$mode} " . $err);
        _sepay_write_api_state($mode, [
            'base_url'       => $baseUrl,
            'cooldown_until' => time() + 30,
            'http_code'      => 0,
            'message'        => $errMsg
        ]);
        return ['success' => false, 'mode' => $mode, 'message' => $errMsg];
    }

    $data = json_decode((string)$response, true);
    $rows = null;
    if ($httpCode === 200 && is_array($data)) {
        if (isset($data['data']) && is_array($data['data'])) {
            $rows = $data['data'];
        } elseif (isset($data['transactions']) && is_array($data['transactions'])) {
            $rows = $data['transactions'];
        }
    }
    if ($rows !== null) {
        $tagged = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $row['_sepay_env'] = $mode;
                $tagged[] = $row;
            }
        }
        _sepay_write_api_state($mode, [
            'base_url'       => $baseUrl,
            'cached_at'      => time(),
            'cached_limit'   => $safeLimit,
            'transactions'   => $tagged,
            'cooldown_until' => 0
        ]);
        return ['success' => true, 'mode' => $mode, 'transactions' => $tagged];
    }

    $isHtmlBlock = !is_array($data) && (
        stripos((string)$response, '<html') !== false
        || stripos((string)$response, '<!doctype html') !== false
        || stripos((string)$response, 'cloudflare') !== false
    );
    $errMsg = is_array($data)
        ? ($data['message'] ?? 'Lỗi không xác định từ SePay')
        : ($isHtmlBlock ? 'SePay API bị chặn bởi Cloudflare/WAF (HTTP 403)' : 'Phản hồi không hợp lệ từ SePay');
    error_log("[SEPAY API HTTP ERROR] mode={$mode} http={$httpCode} msg=" . $errMsg);
    if (in_array($httpCode, [401, 403, 429], true)) {
        _sepay_write_api_state($mode, [
            'base_url'       => $baseUrl,
            'cooldown_until' => time() + 60,
            'http_code'      => $httpCode,
            'message'        => $errMsg
        ]);
    }
    return [
        'success'   => false,
        'mode'      => $mode,
        'http_code' => $httpCode,
        'message'   => $errMsg
    ];
}

function fetch_sepay_transactions($limit = 20) {
    $cfg = get_sepay_config();
    $targets = $cfg['targets'] ?? [];
    if (empty($targets)) {
        return ['success' => false, 'message' => 'Chưa cấu hình SePay API Token'];
    }

    $merged = [];
    $seenIds = [];
    $okModes = [];
    $errors = [];
    $lastFailure = null;

    foreach ($targets as $target) {
        $mode = (string)($target['mode'] ?? 'sandbox');
        $res = _sepay_fetch_target((string)$target['base_url'], (string)$target['api_token'], (int)$limit, $mode);
        if (!empty($res['success'])) {
            $okModes[] = $mode;
            foreach ($res['transactions'] as $tx) {
                $txId = trim((string)($tx['id'] ?? $tx['transaction_id'] ?? ''));
                if ($txId !== '') {
                    $dedupKey = $mode . ':' . $txId;
                    if (isset($seenIds[$dedupKey])) {
                        continue;
                    }
                    $seenIds[$dedupKey] = true;
                }
                $merged[] = $tx;
            }
        } else {
            $lastFailure = $res;
            $errors[$mode] = $res['message'] ?? 'Lỗi không xác định';
        }
    }

    if (!empty($okModes)) {
        $out = [
            'success'      => true,
            'transactions' => $merged,
            'sources'      => $okModes
        ];
        if (!empty($errors)) {
            $out['errors'] = $errors;
        }
        return $out;
    }

    return $lastFailure ?: ['success' => false, 'message' => 'Lỗi không xác định từ SePay'];
}

function get_expected_deposit_amount($pdo, $bookingCode) {
    $cleanCode = str_replace(['-', ' '], '', strtoupper($bookingCode));

    if ($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT deposit_amount FROM bookings WHERE code = ? OR REPLACE(code, '-', '') = ? LIMIT 1");
            $stmt->execute([$bookingCode, $cleanCode]);
            $row = $stmt->fetch();
            if ($row && isset($row['deposit_amount']) && (int)$row['deposit_amount'] > 0) {
                return (int)$row['deposit_amount'];
            }
        } catch (Exception $e) {
            error_log("[GET EXPECTED DEPOSIT DB ERROR] " . $e->getMessage());
        }
    }

    $expectedFile = __DIR__ . '/../logs/expected_orders.json';
    if (file_exists($expectedFile)) {
        $orders = json_decode(@file_get_contents($expectedFile), true);
        if (is_array($orders) && isset($orders[$cleanCode])) {
            return (int)($orders[$cleanCode]['deposit_amount'] ?? 0);
        }
    }

    return 0;
}

function verify_sepay_payment($bookingCode, $expectedAmount = 0) {
    $expectedAmount = (int)$expectedAmount;
    if ($expectedAmount <= 0) {
        return [
            'success'        => false,
            'paid'           => false,
            'payment_status' => 'Chờ thanh toán',
            'message'        => 'Số tiền cọc kỳ vọng không hợp lệ hoặc không xác định được'
        ];
    }
    $cleanCode = str_replace(['-', ' '], '', strtoupper($bookingCode));

    $ledgerFile = file_exists(__DIR__ . '/../logs/sepay_paid_orders.json')
        ? __DIR__ . '/../logs/sepay_paid_orders.json'
        : __DIR__ . '/sepay_paid_orders.json';
    if (file_exists($ledgerFile)) {
        $paidOrders = json_decode(@file_get_contents($ledgerFile), true);
        if (is_array($paidOrders) && isset($paidOrders[$cleanCode])) {
            $entry = $paidOrders[$cleanCode];
            $entryAmt = (int)($entry['amount'] ?? 0);
            if ($entryAmt > 0 && $entryAmt >= $expectedAmount) {
                return [
                    'success'        => true,
                    'paid'           => true,
                    'payment_status' => 'Đã cọc 30%',
                    'transaction'    => $entry,
                    'message'        => 'Đã xác nhận giao dịch SePay qua Webhook thành công!'
                ];
            }
        }
    }

    $result = fetch_sepay_transactions(30);
    if (!empty($result['success']) && !empty($result['transactions'])) {
        foreach ($result['transactions'] as $tx) {
            $txType = strtolower((string)($tx['transfer_type'] ?? $tx['transferType'] ?? 'in'));
            $amountOut = (int)round((float)($tx['amount_out'] ?? 0));
            $amountIn = (int)round((float)($tx['amount_in'] ?? $tx['transferAmount'] ?? 0));
            if ($txType === 'out' || ($amountOut > 0 && $amountIn <= 0) || $amountIn <= 0) {
                continue;
            }
            $content = strtoupper($tx['transaction_content'] ?? $tx['content'] ?? '');
            $cleanContent = str_replace(['-', ' ', '.', ':'], '', $content);

            $isMatch = preg_match('/(?<![A-Z0-9])' . preg_quote(strtoupper((string)$bookingCode), '/') . '(?![A-Z0-9])/i', $content)
                || preg_match('/(?<![A-Z0-9])' . preg_quote($cleanCode, '/') . '(?![A-Z0-9])/i', $cleanContent);
            if ($isMatch && $amountIn >= $expectedAmount) {
                return [
                    'success'        => true,
                    'paid'           => true,
                    'payment_status' => 'Đã cọc 30%',
                    'transaction'    => [
                        'id'        => $tx['id'] ?? $tx['transaction_id'] ?? '',
                        'amount'    => $amountIn,
                        'reference' => $tx['reference_number'] ?? $tx['referenceCode'] ?? '',
                        'content'   => $content,
                        'date'      => $tx['transaction_date'] ?? $tx['transactionDate'] ?? date('Y-m-d H:i:s')
                    ],
                    'message'        => 'Đã xác nhận giao dịch SePay thành công!'
                ];
            }
        }
    }

    return [
        'success'        => true,
        'paid'           => false,
        'payment_status' => 'Chờ thanh toán',
        'message'        => 'Chưa nhận được giao dịch chuyển khoản'
    ];
}

function verify_sepay_payment_for_booking($pdo, $bookingCode, $expectedAmount = 0) {
    if ($expectedAmount <= 0) {
        $expectedAmount = get_expected_deposit_amount($pdo, $bookingCode);
    }
    if ($expectedAmount <= 0) {
        return [
            'success'        => false,
            'paid'           => false,
            'payment_status' => 'Chờ thanh toán',
            'message'        => 'Số tiền cọc kỳ vọng không hợp lệ hoặc không xác định được'
        ];
    }
    $result = verify_sepay_payment($bookingCode, $expectedAmount);
    if (!empty($result['paid']) && $pdo) {
        try {
            $pdo->beginTransaction();
            $bStmt = $pdo->prepare("SELECT * FROM bookings WHERE code = ? FOR UPDATE");
            $bStmt->execute([$bookingCode]);
            $bRow = $bStmt->fetch();
            if ($bRow && in_array($bRow['payment_status'] ?? '', ['Chờ duyệt cọc', 'Chờ cọc 30%', 'Chờ cọc 60%'], true)) {
                $depAmt = max(0, (int)($bRow['deposit_amount'] ?? 0), (int)($result['transaction']['amount'] ?? 0));
                $paidAmt = max((int)($bRow['paid_amount'] ?? 0), $depAmt);
                $remAmt = max(0, (int)($bRow['total_price'] ?? 0) - $paidAmt);
                $depLabel = booking_deposit_label($bRow);
                $newPayStatus = ($remAmt <= 0 && (int)($bRow['total_price'] ?? 0) > 0) ? 'Đã thanh toán đủ' : $depLabel;
                $updateStmt = $pdo->prepare("UPDATE bookings SET status = 'Đã xác nhận', payment_status = ?, payment_method = 'VietQR SePay (Tự động)', paid_amount = ?, transfer_paid_amount = GREATEST(COALESCE(transfer_paid_amount, 0), ?), remaining_amount = ? WHERE id = ?");
                $updateStmt->execute([$newPayStatus, $paidAmt, $paidAmt, $remAmt, (int)$bRow['id']]);
                award_booking_loyalty_points($pdo, $bRow);
            }
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log("[SEPAY UPDATE BOOKING ERROR] " . $e->getMessage());
        }
    }
    return $result;
}

function _sepay_env_list(array $keys): array {
    $vals = [];
    foreach ($keys as $k) {
        $v = _sepay_env($k);
        if ($v !== '') {
            $vals[] = $v;
        }
    }
    return array_values(array_unique($vals));
}

function _sepay_match_any(array $candidates, string $target): bool {
    foreach ($candidates as $item) {
        if (hash_equals($item, $target)) {
            return true;
        }
    }
    return false;
}

function resolve_sepay_webhook_auth(string $rawPayload, string $authHeader, string $sigHeader, array $payload = [], string $referenceCode = ''): array {
    loadEnv();
    $liveSecrets    = _sepay_env_list(['SEPAY_LIVE_WEBHOOK_SECRET']);
    $sandboxSecrets = _sepay_env_list(['SEPAY_SANDBOX_WEBHOOK_SECRET']);
    $sharedSecrets  = _sepay_env_list(['SEPAY_WEBHOOK_SECRET']);

    $liveAuthKeys    = _sepay_env_list(['SEPAY_LIVE_WEBHOOK_KEY', 'SEPAY_LIVE_API_TOKEN']);
    $sandboxAuthKeys = _sepay_env_list(['SEPAY_SANDBOX_WEBHOOK_KEY', 'SEPAY_SANDBOX_API_TOKEN']);
    $sharedAuthKeys  = _sepay_env_list(['SEPAY_WEBHOOK_KEY', 'SEPAY_API_TOKEN']);

    $providedKey = preg_match('/^(?:Apikey|Bearer)\s+(.+)$/i', trim($authHeader), $m)
        ? trim($m[1])
        : trim($authHeader);

    if ((!empty($liveSecrets) || !empty($sandboxSecrets) || !empty($sharedSecrets)) && $sigHeader !== '') {
        $cleanSig = strtolower(preg_replace('/^sha256=/i', '', trim($sigHeader)));
        $matchHmac = static function (array $secrets) use ($rawPayload, $cleanSig): bool {
            foreach ($secrets as $s) {
                if (hash_equals(hash_hmac('sha256', $rawPayload, $s), $cleanSig)) {
                    return true;
                }
            }
            return false;
        };
        if ($matchHmac($liveSecrets)) {
            return ['authorized' => true, 'hmac_failed' => false, 'invalid_key' => false, 'source' => 'live', 'provided_key' => $providedKey];
        }
        if ($matchHmac($sandboxSecrets)) {
            return ['authorized' => true, 'hmac_failed' => false, 'invalid_key' => false, 'source' => 'sandbox', 'provided_key' => $providedKey];
        }
        if ($matchHmac($sharedSecrets)) {
            $src = !empty($liveSecrets) ? 'sandbox' : 'shared';
            return ['authorized' => true, 'hmac_failed' => false, 'invalid_key' => false, 'source' => $src, 'provided_key' => $providedKey];
        }
        return ['authorized' => false, 'hmac_failed' => true, 'invalid_key' => ($providedKey !== ''), 'source' => 'unknown', 'provided_key' => $providedKey];
    }

    if ($providedKey === '') {
        return ['authorized' => false, 'hmac_failed' => false, 'invalid_key' => false, 'source' => 'unknown', 'provided_key' => ''];
    }

    $matchedLive    = _sepay_match_any($liveAuthKeys, $providedKey);
    $matchedSandbox = _sepay_match_any($sandboxAuthKeys, $providedKey);
    $matchedShared  = _sepay_match_any($sharedAuthKeys, $providedKey);

    if (!$matchedLive && !$matchedSandbox && !$matchedShared) {
        return ['authorized' => false, 'hmac_failed' => false, 'invalid_key' => true, 'source' => 'unknown', 'provided_key' => $providedKey];
    }

    $payloadLooksSandbox = !empty($payload['is_sandbox'])
        || !empty($payload['sandbox'])
        || strtolower(trim((string)($payload['environment'] ?? $payload['env'] ?? ''))) === 'sandbox';
    $refLooksSandbox = ($referenceCode !== '' && preg_match('/^SB[0-9A-F]{10,16}$/i', $referenceCode) === 1);

    $source = 'shared';
    if ($matchedSandbox && !$matchedLive) {
        $source = 'sandbox';
    } elseif ($matchedLive) {
        $source = ($payloadLooksSandbox || ($matchedShared && $refLooksSandbox)) ? 'sandbox' : 'live';
    } elseif ($matchedShared) {
        $source = ($payloadLooksSandbox || $refLooksSandbox || !empty($liveAuthKeys)) ? 'sandbox' : 'shared';
    }

    return ['authorized' => true, 'hmac_failed' => false, 'invalid_key' => false, 'source' => $source, 'provided_key' => $providedKey];
}
