<?php
declare(strict_types=1);

/**
 * TDD & Vòng 2 Test Suite: Concurrency Race, active_slot_key UNIQUE, Grace Extension,
 * Release Buffer, Late-Payment Matrix, 2-Hold Cap (IP/Phone/User), RBAC & Privacy.
 *
 * Chạy trực tiếp trên Apache local http://localhost/Quan_Ly_San_Bong + MySQL quan_ly_san_bong.
 */

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/config/database.php';
require_once $root . '/api/security_helper.php';
require_once $root . '/api/sepay_helper.php';
require_once $root . '/api/services/booking_quote_service.php';
require_once $root . '/api/services/cancellation_helper.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  [PASS] {$name}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " - {$detail}" : '') . PHP_EOL;
    }
}

$baseUrl = 'http://localhost/Quan_Ly_San_Bong';
$pdo = getDBConnection(false);
check('Kết nối MySQL local & cURL sẵn sàng', ($pdo instanceof PDO) && function_exists('curl_init'));
if (!($pdo instanceof PDO) || !function_exists('curl_init')) {
    echo "SUMMARY: passed={$passed} failed=" . ($failed + 1) . "\n";
    exit(1);
}

$httpCall = static function (string $url, string $method = 'GET', ?array $body = null, string $cookieFile = '', array $headers = []): array {
    $ch = curl_init($url);
    $hdrs = array_merge(['Accept: application/json'], $headers);
    if ($body !== null) {
        $hdrs[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => $hdrs,
        CURLOPT_TIMEOUT        => 25,
    ]);
    if ($cookieFile !== '') {
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    $raw = (string)curl_exec($ch);
    $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return ['http' => $http, 'json' => json_decode($raw, true), 'raw' => $raw, 'err' => $err];
};

$httpMulti = static function (array $reqs): array {
    $mh = curl_multi_init();
    $handles = [];
    foreach ($reqs as $idx => $r) {
        $ch = curl_init($r['url']);
        $hdrs = array_merge(['Accept: application/json', 'Content-Type: application/json'], $r['headers'] ?? []);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $r['method'] ?? 'POST',
            CURLOPT_HTTPHEADER     => $hdrs,
            CURLOPT_TIMEOUT        => 25,
            CURLOPT_POSTFIELDS     => json_encode($r['body'] ?? [], JSON_UNESCAPED_UNICODE),
        ]);
        if (!empty($r['cookieFile'])) {
            curl_setopt($ch, CURLOPT_COOKIEFILE, $r['cookieFile']);
        }
        curl_multi_add_handle($mh, $ch);
        $handles[$idx] = $ch;
    }
    $active = null;
    do {
        $mrc = curl_multi_exec($mh, $active);
        if ($active) {
            curl_multi_select($mh, 0.2);
        }
    } while ($active && $mrc === CURLM_OK);

    $out = [];
    foreach ($handles as $idx => $ch) {
        $raw = (string)curl_multi_getcontent($ch);
        $out[$idx] = [
            'http' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'json' => json_decode($raw, true),
            'raw'  => $raw,
        ];
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_close($mh);
    return $out;
};

$clearRateLimits = static function (PDO $pdo, string $root): void {
    $rlDir = $root . '/logs/ratelimit';
    if (is_dir($rlDir)) {
        foreach (glob($rlDir . '/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }
    try {
        $pdo->exec("DELETE FROM rate_limits");
    } catch (\Throwable $e) {
    }
};

// Luôn tắt telegram notify trên local trong suốt quá trình test
$origTelegramRow = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'telegram_notify_enabled'")->fetchColumn();
$pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('telegram_notify_enabled', '0') ON DUPLICATE KEY UPDATE setting_value = '0'")->execute();

// Lưu lại 5 cấu hình hold gốc để khôi phục trong finally
$holdSettingKeys = ['hold_minutes', 'short_hold_minutes', 'short_hold_before_hours', 'grace_minutes', 'release_buffer_minutes'];
$origHoldSettings = [];
foreach ($holdSettingKeys as $sk) {
    $v = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = " . $pdo->quote($sk))->fetchColumn();
    $origHoldSettings[$sk] = ($v !== false) ? (string)$v : null;
}
// Đảm bảo cấu hình chuẩn 10/5/2/5/2 khi chạy suite
$defaultHoldPairs = [
    'hold_minutes'            => '10',
    'short_hold_minutes'      => '5',
    'short_hold_before_hours' => '2',
    'grace_minutes'           => '5',
    'release_buffer_minutes'  => '2',
];
foreach ($defaultHoldPairs as $k => $v) {
    $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$k, $v, $v]);
}

$pwPlain = 'QaHold#Race2026!';
$pwHash = password_hash($pwPlain, PASSWORD_DEFAULT);
$testUsers = [
    'u1'      => ['username' => 'qa_hr_u1', 'phone' => '0986003001', 'role' => 'user',    'name' => 'Khách Race Một'],
    'u2'      => ['username' => 'qa_hr_u2', 'phone' => '0986003002', 'role' => 'user',    'name' => 'Khách Race Hai'],
    'u3'      => ['username' => 'qa_hr_u3', 'phone' => '0986003003', 'role' => 'user',    'name' => 'Khách Race Ba'],
    'u4'      => ['username' => 'qa_hr_u4', 'phone' => '0986003004', 'role' => 'user',    'name' => 'Khách Race Bốn'],
    'u5'      => ['username' => 'qa_hr_u5', 'phone' => '0986003005', 'role' => 'user',    'name' => 'Khách Race Năm'],
    'staff'   => ['username' => 'qa_hr_st', 'phone' => '0986003011', 'role' => 'staff',   'name' => 'Staff Hold QA'],
    'manager' => ['username' => 'qa_hr_mg', 'phone' => '0986003012', 'role' => 'manager', 'name' => 'Manager Hold QA'],
    'admin'   => ['username' => 'qa_hr_ad', 'phone' => '0986003013', 'role' => 'admin',   'name' => 'Admin Hold QA'],
];

$createdUserIds = [];
$cookieFiles = [];
$csrfTokens = [];
$createdCodes = [];
$createdTxIds = [];
$createdSepayIds = [];
$origP7cStatus = (string)$pdo->query("SELECT status FROM pitches WHERE id = 'P7-C'")->fetchColumn();

$loginViaHttp = static function (string $key, string $phone) use ($baseUrl, $pwPlain, $httpCall, &$cookieFiles, &$csrfTokens): bool {
    $cf = tempnam(sys_get_temp_dir(), "ck_hr_{$key}_");
    $cookieFiles[$key] = $cf;
    $me = $httpCall("{$baseUrl}/api/auth.php?action=me", 'GET', null, $cf);
    $csrf = (string)($me['json']['csrf_token'] ?? '');
    $res = $httpCall("{$baseUrl}/api/auth.php?action=login", 'POST', [
        'action'   => 'login',
        'username' => $phone,
        'password' => $pwPlain,
    ], $cf, $csrf !== '' ? ["X-CSRF-Token: {$csrf}"] : []);
    $csrfTokens[$key] = (string)($res['json']['csrf_token'] ?? $csrf);
    return $res['http'] === 200 && !empty($res['json']['success']);
};

$deleteBookingsByCodes = static function (PDO $pdo, array $codes): void {
    foreach ($codes as $c) {
        if ($c === '') continue;
        $pdo->prepare("DELETE FROM points_log WHERE booking_id IN (SELECT id FROM bookings WHERE code = ?)")->execute([$c]);
        $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$c]);
    }
};

$clearActiveTestHoldsFromLocalhost = static function (PDO $pdo, array $codes): void {
    foreach ($codes as $c) {
        if ($c === '') continue;
        $pdo->prepare("UPDATE bookings SET status = 'Đã hủy', payment_status = 'Đã hủy' WHERE code = ?")->execute([$c]);
    }
};

try {
    // 0. Tạo tài khoản tạm & đăng nhập HTTP
    foreach ($testUsers as $k => $u) {
        $pdo->prepare("DELETE FROM bookings WHERE phone = ?")->execute([$u['phone']]);
        $pdo->prepare("DELETE FROM users WHERE phone = ? OR username = ?")->execute([$u['phone'], $u['username']]);
        $pdo->prepare("INSERT INTO users (username, full_name, phone, email, password_hash, role, status, points) VALUES (?, ?, ?, ?, ?, ?, 'active', 200)")
            ->execute([$u['username'], $u['name'], $u['phone'], "{$u['username']}@example.test", $pwHash, $u['role']]);
        $createdUserIds[$k] = (int)$pdo->lastInsertId();
    }

    // Đảm bảo không còn đơn unpaid cũ từ localhost (127.0.0.1 / ::1) làm nhiễu 2-hold cap
    $pdo->prepare("UPDATE bookings SET status = 'Đã hủy', payment_status = 'Đã hủy' WHERE client_ip IN ('127.0.0.1', '::1') AND payment_status IN ('Chờ duyệt cọc', 'Chờ cọc 30%') AND (paid_amount = 0 OR paid_amount IS NULL) AND status NOT IN ('Đã hủy', 'Khách chưa đến')")->execute();

    $ping = $httpCall("{$baseUrl}/api/pitches.php", 'GET');
    check('Apache local HTTP 200 api/pitches.php', $ping['http'] === 200 && !empty($ping['json']['success']));

    foreach (array_keys($testUsers) as $k) {
        check("Đăng nhập HTTP {$k}", $loginViaHttp($k, $testUsers[$k]['phone']));
    }

    // Đọc key webhook từ .env (TUYỆT ĐỐI không in ra stdout)
    loadEnv();
    $whKey = _sepay_env('SEPAY_SANDBOX_WEBHOOK_KEY')
        ?: _sepay_env('SEPAY_WEBHOOK_KEY')
        ?: _sepay_env('SEPAY_LIVE_WEBHOOK_KEY')
        ?: _sepay_env('SEPAY_SANDBOX_API_TOKEN')
        ?: _sepay_env('SEPAY_API_TOKEN');
    $whSecretHmac = _sepay_env('SEPAY_SANDBOX_WEBHOOK_SECRET')
        ?: _sepay_env('SEPAY_WEBHOOK_SECRET')
        ?: _sepay_env('SEPAY_LIVE_WEBHOOK_SECRET');
    $buildWhHeaders = static function (array $payload) use ($whKey, $whSecretHmac): array {
        $h = [];
        if ($whKey !== '') {
            $h[] = "Authorization: Apikey {$whKey}";
        }
        if ($whSecretHmac !== '') {
            $raw = json_encode($payload, JSON_UNESCAPED_UNICODE);
            $h[] = 'X-Sepay-Signature: sha256=' . hash_hmac('sha256', (string)$raw, $whSecretHmac);
        }
        return $h;
    };

    $runTag = (string)time();
    $baseFutureDay = 12; // cách hôm nay 12+ ngày để tránh trùng dữ liệu sẵn có

    // =========================================================================
    // 1. 10x 2-WAY SIMULTANEOUS POST HOLDS (curl_multi_exec)
    // =========================================================================
    echo "\n--- 1. 10x 2-way simultaneous POST holds ---\n";
    $twoWayAllPass = true;
    $twoWayDetails = [];
    for ($i = 0; $i < 10; $i++) {
        $clearRateLimits($pdo, $root);
        $d = date('Y-m-d', strtotime('+' . ($baseFutureDay + $i) . ' days'));
        $slot = 'S04';
        $pitch = 'P5-A';
        $pdo->prepare("DELETE FROM bookings WHERE pitch_id = ? AND booking_date = ? AND slot_id = ?")->execute([$pitch, $d, $slot]);

        $res = $httpMulti([
            'u1' => [
                'url'        => "{$baseUrl}/api/bookings.php",
                'method'     => 'POST',
                'cookieFile' => $cookieFiles['u1'],
                'headers'    => ["X-CSRF-Token: {$csrfTokens['u1']}"],
                'body'       => ['pitchId' => $pitch, 'date' => $d, 'slotId' => $slot, 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'note' => "[TEST] 2-way #{$i} A", 'idempotencyKey' => "qa-hr-2w-{$runTag}-{$i}-a"],
            ],
            'u2' => [
                'url'        => "{$baseUrl}/api/bookings.php",
                'method'     => 'POST',
                'cookieFile' => $cookieFiles['u2'],
                'headers'    => ["X-CSRF-Token: {$csrfTokens['u2']}"],
                'body'       => ['pitchId' => $pitch, 'date' => $d, 'slotId' => $slot, 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'note' => "[TEST] 2-way #{$i} B", 'idempotencyKey' => "qa-hr-2w-{$runTag}-{$i}-b"],
            ],
        ]);

        $winners = [];
        $losers = [];
        $http500 = 0;
        foreach ($res as $k => $r) {
            if ($r['http'] >= 500) $http500++;
            if ($r['http'] === 201) {
                $winners[] = ['k' => $k, 'r' => $r];
            } elseif ($r['http'] === 409) {
                $losers[] = ['k' => $k, 'r' => $r];
            }
        }
        $winCode = (string)($winners[0]['r']['json']['data']['code'] ?? '');
        $winKey  = (string)($winners[0]['k'] ?? '');
        if ($winCode !== '') $createdCodes[] = $winCode;

        $activeDb = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE pitch_id = " . $pdo->quote($pitch) . " AND booking_date = " . $pdo->quote($d) . " AND slot_id = " . $pdo->quote($slot) . " AND active_slot_key IS NOT NULL")->fetchColumn();

        $loserOk = false;
        if (count($losers) === 1 && $winKey !== '') {
            $lj = $losers[0]['r']['json'] ?? [];
            $lRaw = (string)($losers[0]['r']['raw'] ?? '');
            $winUser = $testUsers[$winKey];
            $noLeak = ($winCode !== '' && strpos($lRaw, $winCode) === false)
                && (strpos($lRaw, $winUser['phone']) === false)
                && (strpos($lRaw, $winUser['name']) === false);
            $loserOk = (($lj['code'] ?? '') === 'ERR_SLOT_HELD')
                && ((int)($lj['holdSecondsLeft'] ?? 0) > 0)
                && $noLeak;
        }

        if (!(count($winners) === 1 && $winCode !== '' && count($losers) === 1 && $http500 === 0 && $activeDb === 1 && $loserOk)) {
            $twoWayAllPass = false;
            $twoWayDetails[] = "iter={$i}: w=" . count($winners) . ", l=" . count($losers) . ", 500={$http500}, db={$activeDb}, loserOk=" . ($loserOk ? '1' : '0') . ", http=" . json_encode([$res['u1']['http'], $res['u2']['http']]);
        }

        // Hủy nhanh đơn thắng của vòng này để không vướng 2-hold cap theo IP cho vòng kế tiếp
        if ($winCode !== '') {
            $clearActiveTestHoldsFromLocalhost($pdo, [$winCode]);
        }
    }
    check('10x 2-way race đồng thời: đúng 1 HTTP 201 + 1 HTTP 409 ERR_SLOT_HELD, holdSecondsLeft>0, 0 HTTP 500, 0 leak PII, 1 active DB row',
        $twoWayAllPass,
        $twoWayAllPass ? '10/10 PASS' : implode('; ', $twoWayDetails)
    );

    // =========================================================================
    // 2. 3x 5-WAY SIMULTANEOUS POST HOLDS (curl_multi_exec)
    // =========================================================================
    echo "\n--- 2. 3x 5-way simultaneous POST holds ---\n";
    $fiveWayAllPass = true;
    $fiveWayDetails = [];
    for ($i = 0; $i < 3; $i++) {
        $clearRateLimits($pdo, $root);
        $d = date('Y-m-d', strtotime('+' . ($baseFutureDay + 12 + $i) . ' days'));
        $slot = 'S05';
        $pitch = 'P5-B';
        $pdo->prepare("DELETE FROM bookings WHERE pitch_id = ? AND booking_date = ? AND slot_id = ?")->execute([$pitch, $d, $slot]);

        $reqs = [];
        foreach (['u1', 'u2', 'u3', 'u4', 'u5'] as $uk) {
            $reqs[$uk] = [
                'url'        => "{$baseUrl}/api/bookings.php",
                'method'     => 'POST',
                'cookieFile' => $cookieFiles[$uk],
                'headers'    => ["X-CSRF-Token: {$csrfTokens[$uk]}"],
                'body'       => ['pitchId' => $pitch, 'date' => $d, 'slotId' => $slot, 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'note' => "[TEST] 5-way #{$i} {$uk}", 'idempotencyKey' => "qa-hr-5w-{$runTag}-{$i}-{$uk}"],
            ];
        }
        $res = $httpMulti($reqs);

        $winners = [];
        $losers = [];
        $http500 = 0;
        foreach ($res as $k => $r) {
            if ($r['http'] >= 500) $http500++;
            if ($r['http'] === 201) $winners[] = ['k' => $k, 'r' => $r];
            elseif ($r['http'] === 409) $losers[] = ['k' => $k, 'r' => $r];
        }
        $winCode = (string)($winners[0]['r']['json']['data']['code'] ?? '');
        $winKey  = (string)($winners[0]['k'] ?? '');
        if ($winCode !== '') $createdCodes[] = $winCode;

        $activeDb = (int)$pdo->query("SELECT COUNT(*) FROM bookings WHERE pitch_id = " . $pdo->quote($pitch) . " AND booking_date = " . $pdo->quote($d) . " AND slot_id = " . $pdo->quote($slot) . " AND active_slot_key IS NOT NULL")->fetchColumn();

        $allLosersOk = (count($losers) === 4 && $winKey !== '');
        if ($allLosersOk) {
            $winUser = $testUsers[$winKey];
            foreach ($losers as $l) {
                $lj = $l['r']['json'] ?? [];
                $lRaw = (string)($l['r']['raw'] ?? '');
                if (($lj['code'] ?? '') !== 'ERR_SLOT_HELD'
                    || (int)($lj['holdSecondsLeft'] ?? 0) <= 0
                    || ($winCode !== '' && strpos($lRaw, $winCode) !== false)
                    || strpos($lRaw, $winUser['phone']) !== false
                    || strpos($lRaw, $winUser['name']) !== false
                ) {
                    $allLosersOk = false;
                }
            }
        }
        if (!(count($winners) === 1 && $winCode !== '' && $allLosersOk && $http500 === 0 && $activeDb === 1)) {
            $fiveWayAllPass = false;
            $codesMap = array_map(static fn($r) => $r['http'], $res);
            $fiveWayDetails[] = "iter={$i}: http=" . json_encode($codesMap) . ", db={$activeDb}";
        }

        if ($winCode !== '') {
            $clearActiveTestHoldsFromLocalhost($pdo, [$winCode]);
        }
    }
    check('3x 5-way race đồng thời: đúng 1 HTTP 201 + 4 HTTP 409 ERR_SLOT_HELD, 0 HTTP 500, 0 leak, 1 active DB row',
        $fiveWayAllPass,
        $fiveWayAllPass ? '3/3 PASS' : implode('; ', $fiveWayDetails)
    );

    // =========================================================================
    // 3. CROSS-LOCKED LINKED PITCHES (P7-A <-> P11-GH, P7-C <-> P11-B) + ADJACENT SLOTS
    // =========================================================================
    echo "\n--- 3. Cross-locked linked pitches (sequential & parallel) + adjacent slots ---\n";
    $dCross1 = date('Y-m-d', strtotime('+' . ($baseFutureDay + 16) . ' days'));
    $dCross2 = date('Y-m-d', strtotime('+' . ($baseFutureDay + 17) . ' days'));
    $pdo->prepare("UPDATE pitches SET status = 'Hoạt động' WHERE id = 'P7-C'")->execute();
    $pdo->prepare("DELETE FROM bookings WHERE booking_date IN (?, ?) AND pitch_id IN ('P7-A','P7-B','P11-GH','P7-C','P7-D','P11-B')")->execute([$dCross1, $dCross2]);

    // 3a. Sequential: P7-A S05 -> P11-GH S05 bị 409 ERR_SLOT_HELD, còn P11-GH S06 (liền kề) đạt 201
    $clearRateLimits($pdo, $root);
    $rP7a = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P7-A', 'date' => $dCross1, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-seq-p7a-{$runTag}"
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $cP7a = (string)($rP7a['json']['data']['code'] ?? '');
    if ($cP7a !== '') $createdCodes[] = $cP7a;

    $rP11ghBlocked = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P11-GH', 'date' => $dCross1, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-seq-p11gh-{$runTag}"
    ], $cookieFiles['u2'], ["X-CSRF-Token: {$csrfTokens['u2']}"]);

    $rP11ghAdj = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P11-GH', 'date' => $dCross1, 'slotId' => 'S06', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-seq-p11gh-adj-{$runTag}"
    ], $cookieFiles['u2'], ["X-CSRF-Token: {$csrfTokens['u2']}"]);
    $cP11ghAdj = (string)($rP11ghAdj['json']['data']['code'] ?? '');
    if ($cP11ghAdj !== '') $createdCodes[] = $cP11ghAdj;

    check('Khóa chéo tuần tự P7-A S05 -> P11-GH S05 chặn 409 ERR_SLOT_HELD; ca liền kề S06 đạt 201',
        $rP7a['http'] === 201
        && $rP11ghBlocked['http'] === 409 && (($rP11ghBlocked['json']['code'] ?? '') === 'ERR_SLOT_HELD')
        && $rP11ghAdj['http'] === 201,
        "p7a={$rP7a['http']}, block={$rP11ghBlocked['http']}, adj={$rP11ghAdj['http']}"
    );
    $clearActiveTestHoldsFromLocalhost($pdo, [$cP7a, $cP11ghAdj]);

    // 3b. Parallel: P7-A vs P11-GH cùng lúc và P7-C vs P11-B cùng lúc (0 deadlock, đúng 1x201 + 1x409)
    $clearRateLimits($pdo, $root);
    $parCross1 = $httpMulti([
        'a' => [
            'url' => "{$baseUrl}/api/bookings.php", 'method' => 'POST',
            'cookieFile' => $cookieFiles['u1'], 'headers' => ["X-CSRF-Token: {$csrfTokens['u1']}"],
            'body' => ['pitchId' => 'P7-A', 'date' => $dCross2, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-par-p7a-{$runTag}"]
        ],
        'b' => [
            'url' => "{$baseUrl}/api/bookings.php", 'method' => 'POST',
            'cookieFile' => $cookieFiles['u2'], 'headers' => ["X-CSRF-Token: {$csrfTokens['u2']}"],
            'body' => ['pitchId' => 'P11-GH', 'date' => $dCross2, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-par-p11gh-{$runTag}"]
        ],
    ]);
    $pair1 = [$parCross1['a']['http'], $parCross1['b']['http']];
    sort($pair1);
    $cCross1 = (string)($parCross1['a']['json']['data']['code'] ?? $parCross1['b']['json']['data']['code'] ?? '');
    if ($cCross1 !== '') {
        $createdCodes[] = $cCross1;
        $clearActiveTestHoldsFromLocalhost($pdo, [$cCross1]);
    }

    $clearRateLimits($pdo, $root);
    $parCross2 = $httpMulti([
        'a' => [
            'url' => "{$baseUrl}/api/bookings.php", 'method' => 'POST',
            'cookieFile' => $cookieFiles['u3'], 'headers' => ["X-CSRF-Token: {$csrfTokens['u3']}"],
            'body' => ['pitchId' => 'P7-C', 'date' => $dCross2, 'slotId' => 'S06', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-par-p7c-{$runTag}"]
        ],
        'b' => [
            'url' => "{$baseUrl}/api/bookings.php", 'method' => 'POST',
            'cookieFile' => $cookieFiles['u4'], 'headers' => ["X-CSRF-Token: {$csrfTokens['u4']}"],
            'body' => ['pitchId' => 'P11-B', 'date' => $dCross2, 'slotId' => 'S06', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-par-p11b-{$runTag}"]
        ],
    ]);
    $pair2 = [$parCross2['a']['http'], $parCross2['b']['http']];
    sort($pair2);
    $cCross2 = (string)($parCross2['a']['json']['data']['code'] ?? $parCross2['b']['json']['data']['code'] ?? '');
    if ($cCross2 !== '') {
        $createdCodes[] = $cCross2;
        $clearActiveTestHoldsFromLocalhost($pdo, [$cCross2]);
    }
    $pdo->prepare("UPDATE pitches SET status = ? WHERE id = 'P7-C'")->execute([$origP7cStatus !== '' ? $origP7cStatus : 'Hoạt động']);
    check('Khóa chéo song song P7-A⇄P11-GH và P7-C⇄P11-B: 0 deadlock, đúng 1x201 + 1x409 mỗi cặp',
        $pair1 === [201, 409] && $pair2 === [201, 409],
        'pair1=' . json_encode($pair1) . ', pair2=' . json_encode($pair2)
    );

    // =========================================================================
    // 4. DIRECT SQL UNIQUE INDEX 2ND-LINE-OF-DEFENSE (uniq_bookings_active_slot_key)
    // =========================================================================
    echo "\n--- 4. Direct SQL UNIQUE uniq_bookings_active_slot_key check ---\n";
    $dSql = date('Y-m-d', strtotime('+' . ($baseFutureDay + 18) . ' days'));
    $sqlCode1 = 'ASFUQ1' . substr($runTag, -4);
    $sqlCode2 = 'ASFUQ2' . substr($runTag, -4);
    $sqlCode3 = 'ASFUQ3' . substr($runTag, -4);
    $createdCodes = array_merge($createdCodes, [$sqlCode1, $sqlCode2, $sqlCode3]);
    $pdo->prepare("DELETE FROM bookings WHERE code IN (?, ?, ?)")->execute([$sqlCode1, $sqlCode2, $sqlCode3]);

    $insSql = $pdo->prepare("INSERT INTO bookings (code, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, 'P5-C', ?, 'S03', '09:30 - 11:30', 'SQL Guard', '0986003099', 400000, 120000, 280000, 'Giữ chỗ', 'Chờ duyệt cọc', DATE_ADD(NOW(), INTERVAL 10 MINUTE))");
    $insSql->execute([$sqlCode1, $dSql]);

    $got1062 = false;
    try {
        $insSql->execute([$sqlCode2, $dSql]);
    } catch (\PDOException $ex) {
        $got1062 = ((int)($ex->errorInfo[1] ?? 0) === 1062);
    }

    // Hủy dòng 1 -> active_slot_key phải về NULL và cho phép chèn dòng active mới
    $pdo->prepare("UPDATE bookings SET status = 'Đã hủy', payment_status = 'Đã hủy' WHERE code = ?")->execute([$sqlCode1]);
    $keyAfterCancel = $pdo->query("SELECT active_slot_key FROM bookings WHERE code = " . $pdo->quote($sqlCode1))->fetchColumn();
    $reinsertOk = false;
    try {
        $insSql->execute([$sqlCode3, $dSql]);
        $reinsertOk = true;
    } catch (\Throwable $e) {
        $reinsertOk = false;
    }
    $clearActiveTestHoldsFromLocalhost($pdo, [$sqlCode3]);
    check('SQL UNIQUE uniq_bookings_active_slot_key: chặn trùng mã 1062, hủy đơn -> NULL và cho phép đặt mới',
        $got1062 && ($keyAfterCancel === null) && $reinsertOk,
        "got1062=" . ($got1062 ? '1' : '0') . ", keyAfterCancel=" . var_export($keyAfterCancel, true) . ", reinsertOk=" . ($reinsertOk ? '1' : '0')
    );

    // =========================================================================
    // 5. 2-HOLD CAP (429 ERR_TOO_MANY_PENDING_BOOKINGS), KỂ CẢ ĐỔI USER CÙNG IP
    // =========================================================================
    echo "\n--- 5. 2-Hold cap (429 ERR_TOO_MANY_PENDING_BOOKINGS) including same-IP user switch ---\n";
    $dCap = date('Y-m-d', strtotime('+' . ($baseFutureDay + 19) . ' days'));
    $clearRateLimits($pdo, $root);
    $cap1 = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P5-A', 'date' => $dCap, 'slotId' => 'S02', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-cap1-{$runTag}"
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $cCap1 = (string)($cap1['json']['data']['code'] ?? '');
    if ($cCap1 !== '') $createdCodes[] = $cCap1;

    $cap2 = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P5-A', 'date' => $dCap, 'slotId' => 'S03', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-cap2-{$runTag}"
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $cCap2 = (string)($cap2['json']['data']['code'] ?? '');
    if ($cCap2 !== '') $createdCodes[] = $cCap2;

    // Đơn thứ 3 của chính u1 -> 429
    $cap3Same = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P5-A', 'date' => $dCap, 'slotId' => 'S04', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-cap3a-{$runTag}"
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);

    // Đơn thứ 3 đổi sang u2 (khác user/SĐT nhưng cùng client_ip 127.0.0.1) -> cũng 429
    $cap3DiffUserSameIp = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P5-A', 'date' => $dCap, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-cap3b-{$runTag}"
    ], $cookieFiles['u2'], ["X-CSRF-Token: {$csrfTokens['u2']}"]);

    check('Giới hạn 2 giữ chỗ: đơn 1 & 2 đạt 201; đơn 3 (cùng user HOẶC đổi user cùng IP) bị chặn 429 ERR_TOO_MANY_PENDING_BOOKINGS',
        $cap1['http'] === 201 && $cap2['http'] === 201
        && $cap3Same['http'] === 429 && (($cap3Same['json']['code'] ?? '') === 'ERR_TOO_MANY_PENDING_BOOKINGS')
        && $cap3DiffUserSameIp['http'] === 429 && (($cap3DiffUserSameIp['json']['code'] ?? '') === 'ERR_TOO_MANY_PENDING_BOOKINGS'),
        "c1={$cap1['http']}, c2={$cap2['http']}, c3same={$cap3Same['http']}, c3ip={$cap3DiffUserSameIp['http']}"
    );
    $clearActiveTestHoldsFromLocalhost($pdo, [$cCap1, $cCap2]);

    // =========================================================================
    // 6. HOLD TIMERS (10m FAR / 5m NEAR <2h) & MISSING SETTINGS FALLBACK 10/5/2/5/2
    // =========================================================================
    echo "\n--- 6. Hold timers (far 10m vs near 5m) & missing settings fallback ---\n";
    $dFar = date('Y-m-d', strtotime('+5 days'));
    $qFar = compute_server_booking_quote($pdo, ['pitchId' => 'P5-A', 'date' => $dFar, 'slotId' => 'S05'], false);

    // Tạo ca tạm gần giờ hiện tại VN (+45 phút, < 2h) để kiểm tra shortHoldMinutes = 5
    $tzVn = new DateTimeZone('Asia/Ho_Chi_Minh');
    $nearStartDt = (new DateTimeImmutable('now', $tzVn))->modify('+45 minutes');
    $nearEndDt   = $nearStartDt->modify('+60 minutes');
    $nearDate    = $nearStartDt->format('Y-m-d');
    $nearStart   = $nearStartDt->format('H:i');
    $nearEnd     = $nearEndDt->format('H:i');
    $pdo->prepare("REPLACE INTO time_slots (id, slot_time, start_time, end_time, is_peak, duration) VALUES ('S99', ?, ?, ?, 0, 1.0)")
        ->execute(["{$nearStart} - {$nearEnd}", $nearStart, $nearEnd]);
    $qNear = compute_server_booking_quote($pdo, ['pitchId' => 'P5-A', 'date' => $nearDate, 'slotId' => 'S99'], false);
    $pdo->prepare("DELETE FROM time_slots WHERE id = 'S99'")->execute();

    // Kiểm tra fallback 10/5/2/5/2 khi xóa tạm 5 setting khỏi DB
    $pdo->exec("DELETE FROM settings WHERE setting_key IN ('hold_minutes','short_hold_minutes','short_hold_before_hours','grace_minutes','release_buffer_minutes')");
    $pitchesFallbackRes = $httpCall("{$baseUrl}/api/pitches.php?settings=1", 'GET');
    $fbCfg = $pitchesFallbackRes['json']['data']['systemConfig'] ?? ($pitchesFallbackRes['json']['systemConfig'] ?? []);
    $fbOk = ((int)($fbCfg['holdMinutes'] ?? 0) === 10)
        && ((int)($fbCfg['shortHoldMinutes'] ?? 0) === 5)
        && ((int)($fbCfg['shortHoldBeforeHours'] ?? 0) === 2)
        && ((int)($fbCfg['graceMinutes'] ?? 0) === 5)
        && ((int)($fbCfg['releaseBufferMinutes'] ?? -1) === 2);
    // Khôi phục lại ngay 5 setting chuẩn
    foreach ($defaultHoldPairs as $k => $v) {
        $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$k, $v, $v]);
    }
    check('Thời gian giữ chỗ: ca xa (>2h) = 10p, ca gần (<2h) = 5p (isShortHold=true), thiếu settings fallback đúng 10/5/2/5/2',
        ((int)($qFar['holdMinutes'] ?? 0) === 10 && empty($qFar['isShortHold']))
        && ((int)($qNear['holdMinutes'] ?? 0) === 5 && !empty($qNear['isShortHold']))
        && $fbOk,
        "far={$qFar['holdMinutes']}m, near={$qNear['holdMinutes']}m(short=" . (!empty($qNear['isShortHold']) ? '1' : '0') . "), fb=" . json_encode($fbCfg)
    );

    // =========================================================================
    // 7. ONE-TIME EXTEND_HOLD_GRACE (+5m, AUDIT LOG, 2ND NO-OP, NON-OWNER 403)
    // =========================================================================
    echo "\n--- 7. One-time extend_hold_grace ---\n";
    $dGrace = date('Y-m-d', strtotime('+' . ($baseFutureDay + 20) . ' days'));
    $clearRateLimits($pdo, $root);
    $rGrBook = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P5-A', 'date' => $dGrace, 'slotId' => 'S04', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => "qa-hr-grace-{$runTag}"
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $grCode = (string)($rGrBook['json']['data']['code'] ?? '');
    if ($grCode !== '') $createdCodes[] = $grCode;
    $expBefore = strtotime((string)$pdo->query("SELECT expires_at FROM bookings WHERE code = " . $pdo->quote($grCode))->fetchColumn());

    // Non-owner u2 gọi -> 403
    $rGrNonOwner = $httpCall("{$baseUrl}/api/bookings.php?action=extend_hold_grace", 'POST', [
        'action' => 'extend_hold_grace', 'code' => $grCode
    ], $cookieFiles['u2'], ["X-CSRF-Token: {$csrfTokens['u2']}"]);

    // Owner u1 gọi lần 1 -> extended=true, +5m (300s), ghi audit log EXTEND_HOLD_GRACE
    $rGr1 = $httpCall("{$baseUrl}/api/bookings.php?action=extend_hold_grace", 'POST', [
        'action' => 'extend_hold_grace', 'code' => $grCode
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $expAfter1 = strtotime((string)$pdo->query("SELECT expires_at FROM bookings WHERE code = " . $pdo->quote($grCode))->fetchColumn());
    $auditGraceCnt = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs WHERE action = 'EXTEND_HOLD_GRACE' AND (booking_id = " . $pdo->quote($grCode) . " OR target_id = " . $pdo->quote($grCode) . ")")->fetchColumn();

    // Owner u1 gọi lần 2 -> extended=false, alreadyExtended=true, +0s
    $rGr2 = $httpCall("{$baseUrl}/api/bookings.php?action=extend_hold_grace", 'POST', [
        'action' => 'extend_hold_grace', 'code' => $grCode
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $expAfter2 = strtotime((string)$pdo->query("SELECT expires_at FROM bookings WHERE code = " . $pdo->quote($grCode))->fetchColumn());

    check('extend_hold_grace: non-owner 403, lần 1 +5p & audit EXTEND_HOLD_GRACE, lần 2 alreadyExtended=true (+0s)',
        $rGrNonOwner['http'] === 403
        && $rGr1['http'] === 200 && !empty($rGr1['json']['extended']) && ($expAfter1 - $expBefore) >= 295 && ($expAfter1 - $expBefore) <= 305
        && $auditGraceCnt >= 1
        && $rGr2['http'] === 200 && empty($rGr2['json']['extended']) && !empty($rGr2['json']['alreadyExtended']) && $expAfter2 === $expAfter1,
        "nonOwner={$rGrNonOwner['http']}, delta1=" . ($expAfter1 - $expBefore) . "s, audit={$auditGraceCnt}, delta2=" . ($expAfter2 - $expAfter1) . "s"
    );
    $clearActiveTestHoldsFromLocalhost($pdo, [$grCode]);

    // =========================================================================
    // 8. RELEASE BUFFER (expires_at + 60s KHÔNG xả; expires_at + 125s BỊ xả)
    // =========================================================================
    echo "\n--- 8. Release buffer (2m) check ---\n";
    $dBuf = date('Y-m-d', strtotime('+' . ($baseFutureDay + 21) . ' days'));
    $bufCode = 'ASFBUF' . substr($runTag, -4);
    $createdCodes[] = $bufCode;
    $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$bufCode]);
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-C', ?, 'S04', '14:30 - 16:30', 'Buffer QA', '0986003001', 400000, 120000, 280000, 'Giữ chỗ', 'Chờ duyệt cọc', DATE_SUB(NOW(), INTERVAL 60 SECOND))")
        ->execute([$bufCode, $createdUserIds['u1'], $dBuf]);

    run_auto_release_expired_bookings($pdo, true);
    $stInBuf = (string)$pdo->query("SELECT status FROM bookings WHERE code = " . $pdo->quote($bufCode))->fetchColumn();

    // Đẩy quá hạn 125s (vượt qua buffer 120s) -> phải tự xả
    $pdo->prepare("UPDATE bookings SET expires_at = DATE_SUB(NOW(), INTERVAL 125 SECOND) WHERE code = ?")->execute([$bufCode]);
    run_auto_release_expired_bookings($pdo, true);
    $stAfterBuf = (string)$pdo->query("SELECT status FROM bookings WHERE code = " . $pdo->quote($bufCode))->fetchColumn();
    check('Release buffer 2 phút: expires_at+60s chưa bị xả, expires_at+125s tự xả thành Đã hủy',
        $stInBuf !== 'Đã hủy' && $stAfterBuf === 'Đã hủy',
        "at+60s={$stInBuf}, at+125s={$stAfterBuf}"
    );

    // =========================================================================
    // 9. LATE PAYMENT MATRIX (a: slot FREE -> confirm; b: slot TAKEN -> refund 100%; c: concurrent webhook + cron)
    // =========================================================================
    echo "\n--- 9. Late payment matrix & 5x parallel SePay webhook ---\n";
    $dLate = date('Y-m-d', strtotime('+' . ($baseFutureDay + 22) . ' days'));
    $pdo->prepare("DELETE FROM bookings WHERE booking_date = ? AND pitch_id = 'P5-A'")->execute([$dLate]);

    // 9a. Webhook đến sau khi auto-expire nhưng sân vẫn TRỐNG -> kích hoạt lại & xác nhận cọc (matched)
    $sixDigitBase = 910000 + ((int)substr($runTag, -4) % 8000) * 10;
    $lateCodeA = 'ASFE' . sprintf('%06d', ($sixDigitBase + 1) % 1000000);
    $createdCodes[] = $lateCodeA;
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, cancel_policy_applied, expires_at) VALUES (?, ?, 'P5-A', ?, 'S02', '07:30 - 09:30', 'Khách Race Một', '0986003001', 400000, 120000, 280000, 'Đã hủy', 'Đã hủy', 'auto_expired', DATE_SUB(NOW(), INTERVAL 300 SECOND))")
        ->execute([$lateCodeA, $createdUserIds['u1'], $dLate]);

    $txLateA = 'QA_HR_LATEA_' . $runTag;
    $sepayIdA = 950000 + (int)(substr($runTag, -4)) * 10 + 1;
    $createdTxIds[] = $txLateA;
    $createdSepayIds[] = $sepayIdA;
    $whPayloadA = [
        'id' => $sepayIdA, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
        'accountNumber' => '0352313548', 'transferType' => 'in',
        'transferAmount' => 120000, 'content' => "{$lateCodeA} {$txLateA}", 'referenceCode' => $txLateA,
    ];
    $rLateA = $httpCall("{$baseUrl}/api/sepay_webhook.php", 'POST', $whPayloadA, '', $buildWhHeaders($whPayloadA));
    $rowLateA = $pdo->query("SELECT status, payment_status FROM bookings WHERE code = " . $pdo->quote($lateCodeA))->fetch(PDO::FETCH_ASSOC);
    $txRowA   = $pdo->query("SELECT match_status, matched_booking_code FROM bank_transactions WHERE sepay_tx_id = {$sepayIdA} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('Late payment (a) sân còn trống -> tự kích hoạt lại thành Đã xác nhận / Đã cọc 30% & matched',
        $rLateA['http'] === 200
        && ($rowLateA['status'] ?? '') === 'Đã xác nhận'
        && ($rowLateA['payment_status'] ?? '') === 'Đã cọc 30%'
        && ($txRowA['match_status'] ?? '') === 'matched',
        "http={$rLateA['http']}, booking=" . json_encode($rowLateA, JSON_UNESCAPED_UNICODE) . ", tx=" . json_encode($txRowA, JSON_UNESCAPED_UNICODE)
    );

    // 9b. Webhook đến trễ khi User B đã chiếm slot -> unmatched + original_booking_code + Chờ hoàn cọc 100%, đơn B nguyên vẹn
    $lateCodeB1 = 'ASFE' . sprintf('%06d', ($sixDigitBase + 2) % 1000000);
    $lateCodeB2 = 'ASFE' . sprintf('%06d', ($sixDigitBase + 3) % 1000000);
    $createdCodes = array_merge($createdCodes, [$lateCodeB1, $lateCodeB2]);
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, cancel_policy_applied, expires_at) VALUES (?, ?, 'P5-A', ?, 'S03', '09:30 - 11:30', 'Khách Race Một', '0986003001', 400000, 120000, 280000, 'Đã hủy', 'Đã hủy', 'auto_expired', DATE_SUB(NOW(), INTERVAL 300 SECOND))")
        ->execute([$lateCodeB1, $createdUserIds['u1'], $dLate]);
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-A', ?, 'S03', '09:30 - 11:30', 'Khách Race Hai', '0986003002', 400000, 120000, 280000, 'Giữ chỗ', 'Chờ duyệt cọc', DATE_ADD(NOW(), INTERVAL 10 MINUTE))")
        ->execute([$lateCodeB2, $createdUserIds['u2'], $dLate]);

    $txLateB = 'QA_HR_LATEB_' . $runTag;
    $sepayIdB = $sepayIdA + 1;
    $createdTxIds[] = $txLateB;
    $createdSepayIds[] = $sepayIdB;
    $whPayloadB = [
        'id' => $sepayIdB, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
        'accountNumber' => '0352313548', 'transferType' => 'in',
        'transferAmount' => 120000, 'content' => "{$lateCodeB1} {$txLateB}", 'referenceCode' => $txLateB,
    ];
    $rLateB = $httpCall("{$baseUrl}/api/sepay_webhook.php", 'POST', $whPayloadB, '', $buildWhHeaders($whPayloadB));
    $rowB1 = $pdo->query("SELECT status, payment_status FROM bookings WHERE code = " . $pdo->quote($lateCodeB1))->fetch(PDO::FETCH_ASSOC);
    $rowB2 = $pdo->query("SELECT status, payment_status FROM bookings WHERE code = " . $pdo->quote($lateCodeB2))->fetch(PDO::FETCH_ASSOC);
    $txRowB = $pdo->query("SELECT match_status, matched_booking_code, original_booking_code FROM bank_transactions WHERE sepay_tx_id = {$sepayIdB} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    check('Late payment (b) sân đã bị User B giữ -> unmatched + original_booking_code, A thành Chờ hoàn cọc 100%, B giữ nguyên',
        $rLateB['http'] === 200
        && ($rowB1['payment_status'] ?? '') === 'Chờ hoàn cọc 100%'
        && ($rowB2['status'] ?? '') === 'Giữ chỗ'
        && ($txRowB['match_status'] ?? '') === 'unmatched'
        && ($txRowB['original_booking_code'] ?? '') === $lateCodeB1,
        "b1=" . json_encode($rowB1, JSON_UNESCAPED_UNICODE) . ", b2=" . json_encode($rowB2, JSON_UNESCAPED_UNICODE) . ", tx=" . json_encode($txRowB, JSON_UNESCAPED_UNICODE)
    );
    $clearActiveTestHoldsFromLocalhost($pdo, [$lateCodeB2]);

    // 9c. Webhook + cron/auto_release_expired.php chạy đồng thời -> trạng thái nhất quán (slot FREE -> Đã xác nhận)
    $lateCodeC = 'ASFE' . sprintf('%06d', ($sixDigitBase + 4) % 1000000);
    $createdCodes[] = $lateCodeC;
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-A', ?, 'S04', '14:30 - 16:30', 'Khách Race Ba', '0986003003', 400000, 120000, 280000, 'Giữ chỗ', 'Chờ duyệt cọc', DATE_SUB(NOW(), INTERVAL 130 SECOND))")
        ->execute([$lateCodeC, $createdUserIds['u3'], $dLate]);

    $txLateC = 'QA_HR_LATEC_' . $runTag;
    $sepayIdC = $sepayIdA + 2;
    $createdTxIds[] = $txLateC;
    $createdSepayIds[] = $sepayIdC;
    $whPayloadC = [
        'id' => $sepayIdC, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
        'accountNumber' => '0352313548', 'transferType' => 'in',
        'transferAmount' => 120000, 'content' => "{$lateCodeC} {$txLateC}", 'referenceCode' => $txLateC,
    ];
    // Chạy cron PHP CLI ở tiến trình song song ngay lúc bắn HTTP webhook
    $phpBin = (defined('PHP_BINARY') && PHP_BINARY) ? PHP_BINARY : 'php';
    $cronProc = proc_open("\"{$phpBin}\" \"" . $root . DIRECTORY_SEPARATOR . "cron" . DIRECTORY_SEPARATOR . "auto_release_expired.php\"", [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    $rLateC = $httpCall("{$baseUrl}/api/sepay_webhook.php", 'POST', $whPayloadC, '', $buildWhHeaders($whPayloadC));
    if (is_resource($cronProc)) {
        fclose($pipes[0]);
        stream_get_contents($pipes[1]); fclose($pipes[1]);
        stream_get_contents($pipes[2]); fclose($pipes[2]);
        proc_close($cronProc);
    }
    $rowLateC = $pdo->query("SELECT status, payment_status, paid_amount FROM bookings WHERE code = " . $pdo->quote($lateCodeC))->fetch(PDO::FETCH_ASSOC);
    check('Late payment (c) Webhook + cron/auto_release_expired.php chạy đồng thời -> trạng thái nhất quán (Đã xác nhận, đủ tiền)',
        $rLateC['http'] === 200
        && ($rowLateC['status'] ?? '') === 'Đã xác nhận'
        && (int)($rowLateC['paid_amount'] ?? 0) === 120000,
        json_encode($rowLateC, JSON_UNESCAPED_UNICODE)
    );

    // 9d. 5 parallel identical SePay webhooks (QA...) -> đúng 1 dòng bank_transactions, cộng tiền & điểm 1 lần
    $parCode = 'ASFE' . sprintf('%06d', ($sixDigitBase + 5) % 1000000);
    $createdCodes[] = $parCode;
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-A', ?, 'S05', '16:30 - 18:30', 'Khách Race Bốn', '0986003004', 500000, 150000, 350000, 'Giữ chỗ', 'Chờ duyệt cọc', DATE_ADD(NOW(), INTERVAL 10 MINUTE))")
        ->execute([$parCode, $createdUserIds['u4'], $dLate]);

    $ptsBeforeU4 = (int)$pdo->query("SELECT points FROM users WHERE id = " . (int)$createdUserIds['u4'])->fetchColumn();
    $txPar5 = 'QA_HR_PAR5_' . $runTag;
    $sepayIdPar5 = $sepayIdA + 3;
    $createdTxIds[] = $txPar5;
    $createdSepayIds[] = $sepayIdPar5;
    $whPayloadPar5 = [
        'id' => $sepayIdPar5, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
        'accountNumber' => '0352313548', 'transferType' => 'in',
        'transferAmount' => 150000, 'content' => "{$parCode} {$txPar5}", 'referenceCode' => $txPar5,
    ];
    $httpMulti(array_fill(0, 5, [
        'url'     => "{$baseUrl}/api/sepay_webhook.php",
        'method'  => 'POST',
        'headers' => $buildWhHeaders($whPayloadPar5),
        'body'    => $whPayloadPar5,
    ]));
    $txParCnt = (int)$pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE sepay_tx_id = {$sepayIdPar5}")->fetchColumn();
    $parBookingRow = $pdo->query("SELECT status, paid_amount FROM bookings WHERE code = " . $pdo->quote($parCode))->fetch(PDO::FETCH_ASSOC);
    $ptsAfterU4 = (int)$pdo->query("SELECT points FROM users WHERE id = " . (int)$createdUserIds['u4'])->fetchColumn();
    $ptsLogCnt = (int)$pdo->query("SELECT COUNT(*) FROM points_log WHERE booking_id IN (SELECT id FROM bookings WHERE code = " . $pdo->quote($parCode) . ")")->fetchColumn();
    check('5 SePay webhook trùng song song -> đúng 1 bank_transactions, paid_amount=150000, cộng điểm 1 lần duy nhất',
        $txParCnt === 1
        && ($parBookingRow['status'] ?? '') === 'Đã xác nhận'
        && (int)($parBookingRow['paid_amount'] ?? 0) === 150000
        && $ptsLogCnt <= 1
        && $ptsAfterU4 >= $ptsBeforeU4,
        "txCnt={$txParCnt}, paid=" . ($parBookingRow['paid_amount'] ?? 0) . ", ptsLogCnt={$ptsLogCnt}, ptsDelta=" . ($ptsAfterU4 - $ptsBeforeU4)
    );

    // =========================================================================
    // 10. F10 EXPIRED DEPOSIT APPROVAL (409), F19 PAST MATCHMAKING (400), RBAC (403), BOOKED_SLOTS PRIVACY
    // =========================================================================
    echo "\n--- 10. F10 (409), F19 (400), RBAC (403) & booked_slots privacy ---\n";

    // 10a. F10: Duyệt cọc đơn hết hạn giữ chỗ bị chặn 409
    $expAppCode = 'ASFE' . sprintf('%06d', ($sixDigitBase + 6) % 1000000);
    $createdCodes[] = $expAppCode;
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-B', ?, 'S02', '07:30 - 09:30', 'F10 QA', '0986003001', 400000, 120000, 280000, 'Chờ duyệt cọc', 'Chờ duyệt cọc', DATE_SUB(NOW(), INTERVAL 20 MINUTE))")
        ->execute([$expAppCode, $createdUserIds['u1'], $dLate]);
    $rF10 = $httpCall("{$baseUrl}/api/admin.php?action=update_payment", 'POST', [
        'action' => 'update_payment', 'code' => $expAppCode, 'status' => 'Đã cọc 30%', 'reference_code' => 'QA_HR_F10'
    ], $cookieFiles['admin'], ["X-CSRF-Token: {$csrfTokens['admin']}"]);
    check('F10: Admin duyệt cọc đơn đã hết hạn giữ chỗ bị chặn HTTP 409',
        $rF10['http'] === 409,
        "http={$rF10['http']}, code=" . ($rF10['json']['code'] ?? $rF10['json']['ref_code'] ?? '')
    );

    // 10b. F19: Đăng tin bắt kèo vào khung giờ quá khứ bị chặn HTTP 400
    $pastDate = date('Y-m-d', strtotime('-2 days'));
    $rF19 = $httpCall("{$baseUrl}/api/matchmaking.php", 'POST', [
        'teamName'    => '[TEST] FC Quá Khứ',
        'contactPhone'=> '0986003001',
        'pitchType'   => 7,
        'playDate'    => $pastDate,
        'playTime'    => '05:30 - 07:30',
        'skillLevel'  => 'Trung bình',
        'note'        => '[TEST] F19 past slot',
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    check('F19: Đăng tin tìm đối khung giờ quá khứ bị chặn HTTP 400',
        $rF19['http'] === 400,
        "http={$rF19['http']}"
    );

    // 10c. RBAC: staff & manager gọi admin-only endpoints (settings, audit_logs) nhận HTTP 403
    $rStSettings = $httpCall("{$baseUrl}/api/admin.php?action=settings", 'POST', ['action' => 'settings', 'holdMinutes' => 15], $cookieFiles['staff'], ["X-CSRF-Token: {$csrfTokens['staff']}"]);
    $rMgSettings = $httpCall("{$baseUrl}/api/admin.php?action=settings", 'POST', ['action' => 'settings', 'holdMinutes' => 15], $cookieFiles['manager'], ["X-CSRF-Token: {$csrfTokens['manager']}"]);
    $rStAudit    = $httpCall("{$baseUrl}/api/admin.php?action=audit_logs", 'GET', null, $cookieFiles['staff']);
    $rMgAudit    = $httpCall("{$baseUrl}/api/admin.php?action=audit_logs", 'GET', null, $cookieFiles['manager']);
    check('RBAC: staff & manager gọi settings/audit_logs bị chặn HTTP 403',
        $rStSettings['http'] === 403 && $rMgSettings['http'] === 403 && $rStAudit['http'] === 403 && $rMgAudit['http'] === 403,
        "stSet={$rStSettings['http']}, mgSet={$rMgSettings['http']}, stAud={$rStAudit['http']}, mgAud={$rMgAudit['http']}"
    );

    // 10d. booked_slots trả đủ slotState (held/confirmed), holdSecondsLeft, isMine, serverNow và ZERO PII/code leak cho người khác / khách vãng lai
    $dPriv = date('Y-m-d', strtotime('+' . ($baseFutureDay + 23) . ' days'));
    $privHoldCode = 'ASFPH' . substr($runTag, -5);
    $privConfCode = 'ASFPC' . substr($runTag, -5);
    $createdCodes = array_merge($createdCodes, [$privHoldCode, $privConfCode]);
    $pdo->prepare("DELETE FROM bookings WHERE booking_date = ? AND pitch_id = 'P5-A'")->execute([$dPriv]);
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-A', ?, 'S04', '14:30 - 16:30', 'Khách Race Một', '0986003001', 400000, 120000, 0, 400000, 'Giữ chỗ', 'Chờ duyệt cọc', DATE_ADD(NOW(), INTERVAL 8 MINUTE))")
        ->execute([$privHoldCode, $createdUserIds['u1'], $dPriv]);
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-A', ?, 'S05', '16:30 - 18:30', 'Khách Race Hai', '0986003002', 500000, 150000, 150000, 350000, 'Đã xác nhận', 'Đã cọc 30%', NULL)")
        ->execute([$privConfCode, $createdUserIds['u2'], $dPriv]);

    $bsOwner = $httpCall("{$baseUrl}/api/bookings.php?action=booked_slots&pitch_id=P5-A&date={$dPriv}", 'GET', null, $cookieFiles['u1']);
    $bsOther = $httpCall("{$baseUrl}/api/bookings.php?action=booked_slots&pitch_id=P5-A&date={$dPriv}", 'GET', null, $cookieFiles['u3']);
    $bsGuest = $httpCall("{$baseUrl}/api/bookings.php?action=booked_slots&pitch_id=P5-A&date={$dPriv}", 'GET');

    $findSlot = static function (array $res, string $sid): ?array {
        foreach (($res['json']['data'] ?? []) as $item) {
            if (($item['slotId'] ?? '') === $sid) return $item;
        }
        return null;
    };
    $oS04 = $findSlot($bsOwner, 'S04');
    $oS05 = $findSlot($bsOwner, 'S05');
    $xS04 = $findSlot($bsOther, 'S04');
    $gS04 = $findSlot($bsGuest, 'S04');

    $otherRaw = (string)($bsOther['raw'] ?? '');
    $guestRaw = (string)($bsGuest['raw'] ?? '');
    $noLeakOther = (strpos($otherRaw, $privHoldCode) === false && strpos($otherRaw, $privConfCode) === false && strpos($otherRaw, '0986003001') === false && strpos($otherRaw, 'Khách Race Một') === false);
    $noLeakGuest = (strpos($guestRaw, $privHoldCode) === false && strpos($guestRaw, $privConfCode) === false && strpos($guestRaw, '0986003001') === false && strpos($guestRaw, 'Khách Race Một') === false);

    check('booked_slots: trả slotState (held/confirmed), holdSecondsLeft, isMine, serverNow và ZERO leak PII/code cho user khác & guest',
        $oS04 !== null && ($oS04['slotState'] ?? '') === 'held' && !empty($oS04['isMine']) && (int)($oS04['holdSecondsLeft'] ?? 0) > 0 && ($oS04['code'] ?? '') === $privHoldCode
        && $oS05 !== null && ($oS05['slotState'] ?? '') === 'confirmed' && empty($oS05['isMine']) && !isset($oS05['code'])
        && !empty($bsOwner['json']['serverNow']) && !empty($bsOwner['json']['serverNowTs'])
        && $xS04 !== null && empty($xS04['isMine']) && !isset($xS04['code']) && !isset($xS04['phone'])
        && $gS04 !== null && empty($gS04['isMine']) && !isset($gS04['code']) && !isset($gS04['phone'])
        && $noLeakOther && $noLeakGuest,
        "oS04=" . json_encode($oS04, JSON_UNESCAPED_UNICODE) . ", noLeak=" . ($noLeakOther && $noLeakGuest ? '1' : '0')
    );

} catch (\Throwable $fatalEx) {
    check('Uncaught exception in test_hold_race_and_slot_states', false, $fatalEx->getMessage() . ' @ line ' . $fatalEx->getLine());
} finally {
    // Dọn dẹp toàn bộ dữ liệu test tạm để DB luôn sạch
    foreach ($createdSepayIds as $sid) {
        try { $pdo->prepare("DELETE FROM bank_transactions WHERE sepay_tx_id = ?")->execute([$sid]); } catch (\Throwable $e) {}
    }
    foreach ($createdTxIds as $tx) {
        try { $pdo->prepare("DELETE FROM bank_transactions WHERE transaction_content LIKE ? OR reference_code = ?")->execute(["%{$tx}%", $tx]); } catch (\Throwable $e) {}
    }
    $deleteBookingsByCodes($pdo, array_values(array_unique($createdCodes)));
    foreach ($createdUserIds as $uid) {
        try { $pdo->prepare("DELETE FROM points_log WHERE user_id = ?")->execute([$uid]); } catch (\Throwable $e) {}
        try { $pdo->prepare("DELETE FROM bookings WHERE user_id = ?")->execute([$uid]); } catch (\Throwable $e) {}
        try { $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]); } catch (\Throwable $e) {}
    }
    try {
        $pdo->prepare("DELETE FROM audit_logs WHERE (booking_id LIKE 'ASF%' OR target_id LIKE 'ASF%') AND created_at >= DATE_SUB(NOW(), INTERVAL 10 MINUTE) AND action IN ('EXTEND_HOLD_GRACE','AUTO_CANCEL_UNDERPAID_EXPIRED')")->execute();
    } catch (\Throwable $e) {}
    foreach ($origHoldSettings as $k => $v) {
        if ($v !== null) {
            $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$k, $v, $v]);
        }
    }
    $pdo->prepare("UPDATE pitches SET status = ? WHERE id = 'P7-C'")->execute([$origP7cStatus !== '' ? $origP7cStatus : 'Hoạt động']);
    if ($origTelegramRow !== false) {
        $pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('telegram_notify_enabled', ?) ON DUPLICATE KEY UPDATE setting_value = ?")->execute([$origTelegramRow, $origTelegramRow]);
    }
    foreach ($cookieFiles as $cf) {
        if (is_file($cf)) @unlink($cf);
    }
    $clearRateLimits($pdo, $root);
}

echo "\nSUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
