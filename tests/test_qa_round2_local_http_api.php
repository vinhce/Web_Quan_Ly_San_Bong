<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/config/database.php';
require_once $root . '/api/security_helper.php';
require_once $root . '/api/sepay_helper.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  [PASS] {$name}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " - {$detail})" : '') . PHP_EOL;
    }
}

$baseUrl = 'http://localhost/Quan_Ly_San_Bong';
$pdo = getDBConnection(false);
check('Kết nối MySQL local cho Vòng 2 HTTP', $pdo instanceof PDO);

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
        CURLOPT_TIMEOUT        => 20,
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
            CURLOPT_TIMEOUT        => 20,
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
            'raw'  => $raw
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

// Bảo đảm telegram_notify_enabled=0 trong suốt test
$origTelegramRow = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'telegram_notify_enabled'")->fetchColumn();
$pdo->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('telegram_notify_enabled', '0') ON DUPLICATE KEY UPDATE setting_value = '0'")->execute();

// Tạo user tạm cho Vòng 2
$pwPlain = 'QaRound2#Pass99';
$pwHash = password_hash($pwPlain, PASSWORD_DEFAULT);
$testUsers = [
    'u1'      => ['username' => 'qa_r2_u1', 'phone' => '0987002001', 'role' => 'user',    'name' => 'Khách QA Một'],
    'u2'      => ['username' => 'qa_r2_u2', 'phone' => '0987002002', 'role' => 'user',    'name' => 'Khách QA Hai'],
    'u3'      => ['username' => 'qa_r2_u3', 'phone' => '0987002006', 'role' => 'user',    'name' => 'Khách QA Ba'],
    'u4'      => ['username' => 'qa_r2_u4', 'phone' => '0987002007', 'role' => 'user',    'name' => 'Khách QA Bốn'],
    'u5'      => ['username' => 'qa_r2_u5', 'phone' => '0987002008', 'role' => 'user',    'name' => 'Khách QA Năm'],
    'u6'      => ['username' => 'qa_r2_u6', 'phone' => '0987002009', 'role' => 'user',    'name' => 'Khách QA Sáu'],
    'staff'   => ['username' => 'qa_r2_st', 'phone' => '0987002003', 'role' => 'staff',   'name' => 'Staff QA'],
    'manager' => ['username' => 'qa_r2_mg', 'phone' => '0987002004', 'role' => 'manager', 'name' => 'Manager QA'],
    'admin'   => ['username' => 'qa_r2_ad', 'phone' => '0987002005', 'role' => 'admin',   'name' => 'Admin QA'],
];
$createdUserIds = [];
$cookieFiles = [];
$csrfTokens = [];
$createdCodes = [];
$createdTxIds = [];
$createdKeoCodes = [];
$createdMaintIds = [];
$origP5dStatus = (string)$pdo->query("SELECT status FROM pitches WHERE id = 'P5-D'")->fetchColumn();
$origP7cStatus = (string)$pdo->query("SELECT status FROM pitches WHERE id = 'P7-C'")->fetchColumn();

$loginViaHttp = static function (string $key, string $phone) use ($baseUrl, $pwPlain, $httpCall, &$cookieFiles, &$csrfTokens): bool {
    $cf = tempnam(sys_get_temp_dir(), "ck_{$key}_");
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

try {
    foreach ($testUsers as $k => $u) {
        $pdo->prepare("DELETE FROM users WHERE phone = ? OR username = ?")->execute([$u['phone'], $u['username']]);
        $pdo->prepare("INSERT INTO users (username, full_name, phone, email, password_hash, role, status, points) VALUES (?, ?, ?, ?, ?, ?, 'active', 200)")
            ->execute([$u['username'], $u['name'], $u['phone'], "{$u['username']}@example.test", $pwHash, $u['role']]);
        $createdUserIds[$k] = (int)$pdo->lastInsertId();
    }

    // Xác nhận server HTTP sẵn sàng
    $ping = $httpCall("{$baseUrl}/api/pitches.php", 'GET');
    check('Apache local phục vụ HTTP 200 cho api/pitches.php', $ping['http'] === 200 && !empty($ping['json']['success']));

    foreach (['u1', 'u2', 'u3', 'u4', 'u5', 'u6', 'staff', 'manager', 'admin'] as $k) {
        check("Đăng nhập HTTP thành công cho {$k}", $loginViaHttp($k, $testUsers[$k]['phone']));
    }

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
    $targetDate = date('Y-m-d', strtotime('+6 days'));
    $targetDate2 = date('Y-m-d', strtotime('+7 days'));

    // 1. 2 tài khoản đặt cùng sân cùng giờ cùng lúc -> 1 thành công (201), 1 xung đột (409)
    $clearRateLimits($pdo, $root);
    $raceRes = $httpMulti([
        'u1' => [
            'url'        => "{$baseUrl}/api/bookings.php",
            'method'     => 'POST',
            'cookieFile' => $cookieFiles['u1'],
            'headers'    => ["X-CSRF-Token: {$csrfTokens['u1']}"],
            'body'       => ['pitchId' => 'P5-B', 'date' => $targetDate, 'slotId' => 'S04', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-race-1-' . time()]
        ],
        'u2' => [
            'url'        => "{$baseUrl}/api/bookings.php",
            'method'     => 'POST',
            'cookieFile' => $cookieFiles['u2'],
            'headers'    => ["X-CSRF-Token: {$csrfTokens['u2']}"],
            'body'       => ['pitchId' => 'P5-B', 'date' => $targetDate, 'slotId' => 'S04', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-race-2-' . time()]
        ],
    ]);
    $httpPair = [$raceRes['u1']['http'], $raceRes['u2']['http']];
    sort($httpPair);
    $winCode = (string)($raceRes['u1']['json']['data']['code'] ?? $raceRes['u2']['json']['data']['code'] ?? '');
    if ($winCode !== '') {
        $createdCodes[] = $winCode;
        // Giả lập mỗi user test thuộc IP riêng để không vướng 2-hold cap theo client_ip=127.0.0.1 giữa các kịch bản độc lập
        $pdo->prepare("UPDATE bookings SET client_ip = '10.99.0.1' WHERE code = ?")->execute([$winCode]);
    }
    check('2 tài khoản đặt cùng sân cùng giờ cùng lúc: 1 thành công (201) và 1 nhận 409',
        $httpPair === [201, 409] && $winCode !== '',
        json_encode([$raceRes['u1']['http'], $raceRes['u2']['http'], $winCode])
    );

    // 2. Khóa chéo hai chiều HTTP: đặt P7-A S05 -> P11-GH S05 bị chặn 409, nhưng P11-GH S06 (liền kề) đặt được 201
    $clearRateLimits($pdo, $root);
    $p7aBook = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P7-A', 'date' => $targetDate2, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p7a-' . time()
    ], $cookieFiles['u3'], ["X-CSRF-Token: {$csrfTokens['u3']}"]);
    $p7aCode = (string)($p7aBook['json']['data']['code'] ?? '');
    if ($p7aCode !== '') {
        $createdCodes[] = $p7aCode;
        $pdo->prepare("UPDATE bookings SET client_ip = '10.99.0.3' WHERE code = ?")->execute([$p7aCode]);
    }
    $p11ghConflict = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P11-GH', 'date' => $targetDate2, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p11gh-' . time()
    ], $cookieFiles['u4'], ["X-CSRF-Token: {$csrfTokens['u4']}"]);
    $p11ghAdj = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P11-GH', 'date' => $targetDate2, 'slotId' => 'S06', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p11gh-adj-' . time()
    ], $cookieFiles['u4'], ["X-CSRF-Token: {$csrfTokens['u4']}"]);
    if (!empty($p11ghAdj['json']['data']['code'])) {
        $createdCodes[] = (string)$p11ghAdj['json']['data']['code'];
        $pdo->prepare("UPDATE bookings SET client_ip = '10.99.0.4' WHERE code = ?")->execute([(string)$p11ghAdj['json']['data']['code']]);
    }
    check('Khóa chéo P7-A -> P11-GH chặn 409, ca liền kề S06 vẫn đặt được 201',
        $p7aBook['http'] === 201 && $p11ghConflict['http'] === 409 && $p11ghAdj['http'] === 201,
        "p7a={$p7aBook['http']}, conflict={$p11ghConflict['http']}, adj={$p11ghAdj['http']}"
    );

    // 2b. Khóa chéo hai chiều P7-C / P7-D <-> P11-B (F13, kể cả kiểm tra bảo trì chéo)
    $clearRateLimits($pdo, $root);
    $targetDate3 = date('Y-m-d', strtotime('+5 days'));
    if ($origP7cStatus === 'Bảo trì') {
        $p11bMaintBlock = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
            'pitchId' => 'P11-B', 'date' => $targetDate3, 'slotId' => 'S04', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p11b-mnt-' . time()
        ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
        check('Khóa chéo bảo trì F13: P7-C đang Bảo trì -> chặn đặt P11-B (HTTP 400)',
            $p11bMaintBlock['http'] === 400,
            "http={$p11bMaintBlock['http']}"
        );
    }
    $pdo->prepare("UPDATE pitches SET status = 'Hoạt động' WHERE id = 'P7-C'")->execute();
    $clearRateLimits($pdo, $root);
    $p7cBook = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P7-C', 'date' => $targetDate3, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p7c-' . time()
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    if (!empty($p7cBook['json']['data']['code'])) {
        $createdCodes[] = (string)$p7cBook['json']['data']['code'];
        $pdo->prepare("UPDATE bookings SET client_ip = '10.99.0.5' WHERE code = ?")->execute([(string)$p7cBook['json']['data']['code']]);
    }
    $p11bConflict = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P11-B', 'date' => $targetDate3, 'slotId' => 'S05', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p11b-' . time()
    ], $cookieFiles['u2'], ["X-CSRF-Token: {$csrfTokens['u2']}"]);
    $p11bBook = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P11-B', 'date' => $targetDate3, 'slotId' => 'S06', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p11b-s06-' . time()
    ], $cookieFiles['u3'], ["X-CSRF-Token: {$csrfTokens['u3']}"]);
    if (!empty($p11bBook['json']['data']['code'])) {
        $createdCodes[] = (string)$p11bBook['json']['data']['code'];
        $pdo->prepare("UPDATE bookings SET client_ip = '10.99.0.6' WHERE code = ?")->execute([(string)$p11bBook['json']['data']['code']]);
    }
    $clearRateLimits($pdo, $root);
    $p7dConflict = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P7-D', 'date' => $targetDate3, 'slotId' => 'S06', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-p7d-' . time()
    ], $cookieFiles['u5'], ["X-CSRF-Token: {$csrfTokens['u5']}"]);
    $pdo->prepare("UPDATE pitches SET status = ? WHERE id = 'P7-C'")->execute([$origP7cStatus !== '' ? $origP7cStatus : 'Hoạt động']);
    check('Khóa chéo hai chiều F13: P7-C -> P11-B chặn 409 và P11-B -> P7-D chặn 409',
        $p7cBook['http'] === 201 && $p11bConflict['http'] === 409 && $p11bBook['http'] === 201 && $p7dConflict['http'] === 409,
        "p7c={$p7cBook['http']}, p11bConflict={$p11bConflict['http']}, p11bBook={$p11bBook['http']}, p7dConflict={$p7dConflict['http']}"
    );

    // 3. Ma trận tiền SePay Webhook + 5 webhook song song cùng giao dịch
    if ($winCode !== '') {
        $depAmt = (int)$pdo->query("SELECT deposit_amount FROM bookings WHERE code = " . $pdo->quote($winCode))->fetchColumn();
        $txUnder = 'QA_R2_UND_' . time();
        $createdTxIds[] = $txUnder;
        $underPayload = [
            'id' => 900101, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
            'accountNumber' => '0352313548', 'transferType' => 'in',
            'transferAmount' => max(1, $depAmt - 1), 'content' => "{$winCode} QA_R2_UNDER", 'referenceCode' => $txUnder
        ];
        $rUnder = $httpCall("{$baseUrl}/api/sepay_webhook.php", 'POST', $underPayload, '', $buildWhHeaders($underPayload));
        $paidAfterUnder = (int)$pdo->query("SELECT paid_amount FROM bookings WHERE code = " . $pdo->quote($winCode))->fetchColumn();
        check('Webhook thiếu 1đ không mở vé cọc đủ (trạng thái chưa xác nhận cọc đủ)',
            $rUnder['http'] === 200 && $paidAfterUnder < $depAmt,
            "http={$rUnder['http']}, paid={$paidAfterUnder}, dep={$depAmt}"
        );

        // Bắn 5 webhook song song với cùng giao dịch đủ tiền
        $txPar = 'QA_R2_PAR_' . time();
        $createdTxIds[] = $txPar;
        $parPayload = [
            'id' => 900202, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
            'accountNumber' => '0352313548', 'transferType' => 'in',
            'transferAmount' => $depAmt, 'content' => "{$winCode} {$txPar}", 'referenceCode' => $txPar
        ];
        $parRes = $httpMulti(array_fill(0, 5, [
            'url' => "{$baseUrl}/api/sepay_webhook.php", 'method' => 'POST', 'headers' => $buildWhHeaders($parPayload), 'body' => $parPayload
        ]));
        $txCnt = (int)$pdo->query("SELECT COUNT(*) FROM bank_transactions WHERE sepay_tx_id = 900202 OR transaction_content LIKE " . $pdo->quote("%{$txPar}%"))->fetchColumn();
        $stAfterPar = (string)$pdo->query("SELECT status FROM bookings WHERE code = " . $pdo->quote($winCode))->fetchColumn();
        check('5 webhook song song cùng giao dịch chỉ ghi đúng 1 bank_transactions & duyệt cọc 1 lần',
            $txCnt === 1 && $stAfterPar === 'Đã xác nhận',
            "txCnt={$txCnt}, status={$stAfterPar}, par0_http=" . ($parRes[0]['http'] ?? 0) . ", raw=" . ($parRes[0]['raw'] ?? '')
        );

        // 3b. Webhook thừa tiền + Webhook trùng lặp (idempotent) trên đơn mới
        $clearRateLimits($pdo, $root);
        $overBook = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
            'pitchId' => 'P5-A', 'date' => $targetDate3, 'slotId' => 'S04', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-over-' . time()
        ], $cookieFiles['u2'], ["X-CSRF-Token: {$csrfTokens['u2']}"]);
        $overCode = (string)($overBook['json']['data']['code'] ?? '');
        if ($overCode !== '') {
            $createdCodes[] = $overCode;
            $overDep = (int)$pdo->query("SELECT deposit_amount FROM bookings WHERE code = " . $pdo->quote($overCode))->fetchColumn();
            $txOver = 'QA_R2_OVR_' . time();
            $createdTxIds[] = $txOver;
            $overPayload = [
                'id' => 900303, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
                'accountNumber' => '0352313548', 'transferType' => 'in',
                'transferAmount' => $overDep + 50000, 'content' => "{$overCode} {$txOver}", 'referenceCode' => $txOver
            ];
            $rOver1 = $httpCall("{$baseUrl}/api/sepay_webhook.php", 'POST', $overPayload, '', $buildWhHeaders($overPayload));
            $paidAfterOver1 = (int)$pdo->query("SELECT paid_amount FROM bookings WHERE code = " . $pdo->quote($overCode))->fetchColumn();
            $ptsAfterOver1 = (int)$pdo->query("SELECT points FROM users WHERE id = " . (int)$createdUserIds['u2'])->fetchColumn();
            $stAfterOver1 = (string)$pdo->query("SELECT status FROM bookings WHERE code = " . $pdo->quote($overCode))->fetchColumn();
            $rOver2 = $httpCall("{$baseUrl}/api/sepay_webhook.php", 'POST', $overPayload, '', $buildWhHeaders($overPayload));
            $paidAfterOver2 = (int)$pdo->query("SELECT paid_amount FROM bookings WHERE code = " . $pdo->quote($overCode))->fetchColumn();
            $ptsAfterOver2 = (int)$pdo->query("SELECT points FROM users WHERE id = " . (int)$createdUserIds['u2'])->fetchColumn();
            check('Webhook thừa tiền duyệt cọc đủ & replay trùng lặp idempotent (không cộng tiền/điểm lần 2)',
                $rOver1['http'] === 200 && $rOver2['http'] === 200 && $stAfterOver1 === 'Đã xác nhận' && $paidAfterOver1 === ($overDep + 50000) && $paidAfterOver2 === $paidAfterOver1 && $ptsAfterOver2 === $ptsAfterOver1,
                "over1={$paidAfterOver1}, over2={$paidAfterOver2}, pts1={$ptsAfterOver1}, pts2={$ptsAfterOver2}, st={$stAfterOver1}"
            );
        } else {
            check('Tạo đơn kiểm thử webhook thừa tiền', false, json_encode($overBook));
        }
    }

    // 4. Duyệt cọc đơn hết hạn giữ chỗ bị chặn 409 (F10)
    $expCode = 'ASFR2EXP';
    $createdCodes[] = $expCode;
    $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$expCode]);
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status, expires_at) VALUES (?, ?, 'P5-C', ?, 'S03', '09:30 - 11:30', 'Expired F10', ?, 349000, 104700, 0, 349000, 'Giữ chỗ', 'Chờ duyệt cọc', DATE_SUB(NOW(), INTERVAL 5 MINUTE))")
        ->execute([$expCode, $createdUserIds['u1'], $targetDate2, $testUsers['u1']['phone']]);
    $f10Res = $httpCall("{$baseUrl}/api/admin.php?action=update_payment", 'POST', [
        'code' => $expCode, 'status' => 'Đã cọc 30%', 'reference_code' => 'QA_REF_EXP'
    ], $cookieFiles['admin'], ["X-CSRF-Token: {$csrfTokens['admin']}"]);
    check('API duyệt cọc đơn hết hạn bị chặn HTTP 409 (F10)', $f10Res['http'] === 409, json_encode($f10Res));

    // 5. Matchmaking từ chối ca đã qua (400, F19) & cho phép đăng + bắt kèo hợp lệ tương lai
    $clearRateLimits($pdo, $root);
    $mmPastDate = $httpCall("{$baseUrl}/api/matchmaking.php?action=create_post", 'POST', [
        'team_name' => 'FC Test Past', 'captain_name' => 'Khách QA Một', 'phone' => $testUsers['u1']['phone'],
        'pitch_type' => 7, 'match_date' => '2020-01-01', 'slot_time' => '18:30 - 20:30', 'note' => '[TEST] F19'
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $pastSlotOk = true;
    $pastSlotDetail = '';
    if (date('H:i') >= '07:35') {
        $mmPastSlot = $httpCall("{$baseUrl}/api/matchmaking.php?action=create_post", 'POST', [
            'team_name' => 'FC Test Past Slot', 'captain_name' => 'Khách QA Một', 'phone' => $testUsers['u1']['phone'],
            'pitch_type' => 7, 'match_date' => date('Y-m-d'), 'slot_time' => '05:30 - 07:30', 'note' => '[TEST] F19 slot'
        ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
        $pastSlotOk = $mmPastSlot['http'] === 400 && ($mmPastSlot['json']['ref_code'] ?? '') === 'ERR_PAST_SLOT';
        $pastSlotDetail = ' slot=' . ($mmPastSlot['json']['ref_code'] ?? $mmPastSlot['http']);
    }
    check('Matchmaking từ chối ngày/ca đã qua (HTTP 400)',
        $mmPastDate['http'] === 400 && ($mmPastDate['json']['ref_code'] ?? '') === 'ERR_INVALID_DATE' && $pastSlotOk,
        'date=' . ($mmPastDate['json']['ref_code'] ?? $mmPastDate['http']) . $pastSlotDetail
    );

    $mmValid = $httpCall("{$baseUrl}/api/matchmaking.php?action=create_post", 'POST', [
        'team_name' => 'FC QA Future', 'captain_name' => 'Khách QA Một', 'phone' => $testUsers['u1']['phone'],
        'pitch_type' => 7, 'match_date' => $targetDate, 'slot_time' => '18:30 - 20:30', 'note' => '[TEST] Tìm đối giao lưu'
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $keoCode = (string)($mmValid['json']['post_code'] ?? '');
    if ($keoCode !== '') $createdKeoCodes[] = $keoCode;
    $mmJoinOk = false;
    $mmJoinHttp = 0;
    if ($keoCode !== '') {
        $mmJoin = $httpCall("{$baseUrl}/api/matchmaking.php?action=join_match", 'POST', [
            'action' => 'join_match', 'post_code' => $keoCode,
            'opponent_team' => 'FC QA Đối', 'opponent_captain' => 'Khách QA Hai', 'opponent_phone' => $testUsers['u2']['phone']
        ], $cookieFiles['u2'], ["X-CSRF-Token: {$csrfTokens['u2']}"]);
        $mmJoinHttp = $mmJoin['http'];
        $mmJoinOk = $mmJoin['http'] === 200 && !empty($mmJoin['json']['success']);
    }
    check('Matchmaking đăng tin hợp lệ (201) & bắt kèo thành công (200)',
        $mmValid['http'] === 201 && $keoCode !== '' && $mmJoinOk,
        "create={$mmValid['http']}, code={$keoCode}, join={$mmJoinHttp}"
    );

    // 5b. Bảo trì B/C/D & Chính sách hủy >=24h (100%), 4-24h (50%), <4h (0đ)
    $clearRateLimits($pdo, $root);
    $targetDate4 = date('Y-m-d', strtotime('+4 days'));
    $mHoldBook = $httpCall("{$baseUrl}/api/bookings.php", 'POST', [
        'pitchId' => 'P5-D', 'date' => $targetDate4, 'slotId' => 'S04', 'bookingMode' => 'single', 'weeksCount' => 1, 'privacy_consent' => true, 'idempotencyKey' => 'qa-r2-maint-' . time()
    ], $cookieFiles['u6'], ["X-CSRF-Token: {$csrfTokens['u6']}"]);
    $mHoldCode = (string)($mHoldBook['json']['data']['code'] ?? '');
    if ($mHoldCode !== '') $createdCodes[] = $mHoldCode;
    $mHoldDep = $mHoldCode !== '' ? (int)$pdo->query("SELECT deposit_amount FROM bookings WHERE code = " . $pdo->quote($mHoldCode))->fetchColumn() : 0;

    $pdo->prepare("UPDATE pitches SET status = 'Bảo trì' WHERE id = 'P5-D'")->execute();
    $txMaint = 'QA_R2_MNT_' . time();
    $createdTxIds[] = $txMaint;
    $maintWhPayload = [
        'id' => 900404, 'gateway' => 'MBBank', 'transactionDate' => date('Y-m-d H:i:s'),
        'accountNumber' => '0352313548', 'transferType' => 'in',
        'transferAmount' => max(100000, $mHoldDep), 'content' => "{$mHoldCode} {$txMaint}", 'referenceCode' => $txMaint
    ];
    $rMaintWh = $httpCall("{$baseUrl}/api/sepay_webhook.php", 'POST', $maintWhPayload, '', $buildWhHeaders($maintWhPayload));
    $mRow = $mHoldCode !== '' ? ($pdo->query("SELECT status, payment_status, refund_status FROM bookings WHERE code = " . $pdo->quote($mHoldCode))->fetch(PDO::FETCH_ASSOC) ?: []) : ['book_http' => $mHoldBook['http'], 'book_raw' => $mHoldBook['raw']];
    check('Webhook đơn thuộc sân bảo trì KHÔNG mở vé cọc đủ & đưa vào hàng chờ hoàn 100%',
        $mHoldBook['http'] === 201 && $rMaintWh['http'] === 200 && ($mRow['status'] ?? '') !== 'Đã xác nhận' && ($mRow['refund_status'] ?? '') === 'pending',
        json_encode($mRow, JSON_UNESCAPED_UNICODE)
    );

    $maintPaidCode = 'ASFR2MNT';
    $createdCodes[] = $maintPaidCode;
    $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$maintPaidCode]);
    $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status) VALUES (?, ?, 'P5-D', ?, 'S05', '17:30 - 19:30', 'Maint Checkin', ?, 349000, 104700, 104700, 244300, 'Đã xác nhận', 'Đã cọc 30%')")
        ->execute([$maintPaidCode, $createdUserIds['u1'], $targetDate4, $testUsers['u1']['phone']]);
    $chkMaint = $httpCall("{$baseUrl}/api/bookings.php?action=checkin", 'POST', [
        'action' => 'checkin', 'code' => $maintPaidCode
    ], $cookieFiles['staff'], ["X-CSRF-Token: {$csrfTokens['staff']}"]);
    $canMaint = $httpCall("{$baseUrl}/api/bookings.php?action=early_cancel", 'POST', [
        'action' => 'early_cancel', 'code' => $maintPaidCode, 'reason' => '[TEST] Bảo trì',
        'refund_bank_name' => 'MBBank', 'refund_account_no' => '0987002001', 'refund_account_name' => 'KHACH QA MOT'
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    check('Sân bảo trì chặn check-in HTTP 409 & hủy đơn sân bảo trì hoàn 100%',
        $chkMaint['http'] === 409 && $canMaint['http'] === 200 && (int)($canMaint['json']['data']['refund_amount'] ?? -1) === 104700,
        "checkin={$chkMaint['http']}, cancel={$canMaint['http']}, refund=" . ($canMaint['json']['data']['refund_amount'] ?? 'null')
    );

    $pdo->prepare("UPDATE pitches SET status = ? WHERE id = 'P5-D'")->execute([$origP5dStatus !== '' ? $origP5dStatus : 'Hoạt động']);

    // 3 mốc hủy đơn thường: >=24h (100%), 4-24h (50%), <4h (0đ)
    $c24 = 'ASFR2C24';
    $cMid = 'ASFR2CMI';
    $cNear = 'ASFR2CNR';
    foreach ([$c24, $cMid, $cNear] as $cc) {
        $createdCodes[] = $cc;
        $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$cc]);
    }
    $midTs = time() + 10 * 3600;
    $nearTs = time() + 2 * 3600;
    $insCanStmt = $pdo->prepare("INSERT INTO bookings (code, user_id, pitch_id, booking_date, slot_id, slot_time, customer_name, phone, total_price, deposit_amount, paid_amount, remaining_amount, status, payment_status) VALUES (?, ?, 'P5-C', ?, 'S06', ?, 'Cancel Policy', ?, 349000, 100000, 100000, 249000, 'Đã xác nhận', 'Đã cọc 30%')");
    $insCanStmt->execute([$c24, $createdUserIds['u1'], date('Y-m-d', strtotime('+5 days')), '19:30 - 21:30', $testUsers['u1']['phone']]);
    $insCanStmt->execute([$cMid, $createdUserIds['u1'], date('Y-m-d', $midTs), date('H:i', $midTs) . ' - ' . date('H:i', $midTs + 7200), $testUsers['u1']['phone']]);
    $insCanStmt->execute([$cNear, $createdUserIds['u1'], date('Y-m-d', $nearTs), date('H:i', $nearTs) . ' - ' . date('H:i', $nearTs + 7200), $testUsers['u1']['phone']]);

    $r24NoBank = $httpCall("{$baseUrl}/api/bookings.php?action=early_cancel", 'POST', [
        'action' => 'early_cancel', 'code' => $c24, 'reason' => '[TEST] Hủy thiếu STK'
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $r24Ok = $httpCall("{$baseUrl}/api/bookings.php?action=early_cancel", 'POST', [
        'action' => 'early_cancel', 'code' => $c24, 'reason' => '[TEST] Hủy >=24h',
        'refund_bank_name' => 'MBBank', 'refund_account_no' => '0987002001', 'refund_account_name' => 'KHACH QA MOT'
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $rMidOk = $httpCall("{$baseUrl}/api/bookings.php?action=early_cancel", 'POST', [
        'action' => 'early_cancel', 'code' => $cMid, 'reason' => '[TEST] Hủy 4-24h',
        'refund_bank_name' => 'MBBank', 'refund_account_no' => '0987002001', 'refund_account_name' => 'KHACH QA MOT'
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    $rNearOk = $httpCall("{$baseUrl}/api/bookings.php?action=early_cancel", 'POST', [
        'action' => 'early_cancel', 'code' => $cNear, 'reason' => '[TEST] Hủy <4h'
    ], $cookieFiles['u1'], ["X-CSRF-Token: {$csrfTokens['u1']}"]);
    check('Chính sách hủy: >=24h bắt buộc STK & hoàn 100%, 4-24h hoàn 50%, <4h hoàn 0đ',
        $r24NoBank['http'] === 400
        && $r24Ok['http'] === 200 && (int)($r24Ok['json']['data']['refund_amount'] ?? -1) === 100000
        && $rMidOk['http'] === 200 && (int)($rMidOk['json']['data']['refund_amount'] ?? -1) === 50000
        && $rNearOk['http'] === 200 && (int)($rNearOk['json']['data']['refund_amount'] ?? -1) === 0,
        "noBank={$r24NoBank['http']}, r24=" . ($r24Ok['json']['data']['refund_amount'] ?? $r24Ok['http']) . ", rMid=" . ($rMidOk['json']['data']['refund_amount'] ?? $rMidOk['http']) . ", rNear=" . ($rNearOk['json']['data']['refund_amount'] ?? $rNearOk['http'])
    );

    // 6. RBAC: staff & manager gọi API chỉ dành cho admin phải 403
    $stSet = $httpCall("{$baseUrl}/api/admin.php?action=settings", 'GET', null, $cookieFiles['staff']);
    $mgSet = $httpCall("{$baseUrl}/api/admin.php?action=settings", 'GET', null, $cookieFiles['manager']);
    $stAudit = $httpCall("{$baseUrl}/api/admin.php?action=audit_logs", 'GET', null, $cookieFiles['staff']);
    $mgAudit = $httpCall("{$baseUrl}/api/admin.php?action=audit_logs", 'GET', null, $cookieFiles['manager']);
    check('RBAC: staff & manager gọi settings/audit_logs đều bị chặn HTTP 403',
        $stSet['http'] === 403 && $mgSet['http'] === 403 && $stAudit['http'] === 403 && $mgAudit['http'] === 403,
        "stSet={$stSet['http']}, mgSet={$mgSet['http']}, stAudit={$stAudit['http']}, mgAudit={$mgAudit['http']}"
    );
} catch (\Throwable $e) {
    check('Không có exception trong Vòng 2 HTTP', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    // Khôi phục telegram_notify_enabled và trạng thái sân P5-D
    if ($origTelegramRow !== false) {
        $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'telegram_notify_enabled'")->execute([(string)$origTelegramRow]);
    }
    if (!empty($origP5dStatus)) {
        $pdo->prepare("UPDATE pitches SET status = ? WHERE id = 'P5-D'")->execute([$origP5dStatus]);
    }
    if (!empty($origP7cStatus)) {
        $pdo->prepare("UPDATE pitches SET status = ? WHERE id = 'P7-C'")->execute([$origP7cStatus]);
    }
    foreach ($createdKeoCodes as $kc) {
        $pdo->prepare("DELETE FROM matchmaking_posts WHERE post_code = ?")->execute([$kc]);
    }
    $clearRateLimits($pdo, $root);
    foreach ($createdCodes as $c) {
        $pdo->prepare("DELETE FROM bank_transactions WHERE matched_booking_code = ?")->execute([$c]);
        $pdo->prepare("DELETE FROM bookings WHERE code = ?")->execute([$c]);
    }
    foreach ($createdTxIds as $tx) {
        $pdo->prepare("DELETE FROM bank_transactions WHERE transaction_content LIKE ?")->execute(["%{$tx}%"]);
    }
    foreach ($createdUserIds as $uid) {
        $pdo->prepare("DELETE FROM points_log WHERE user_id = ?")->execute([$uid]);
        $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$uid]);
    }
    foreach ($cookieFiles as $cf) {
        if (is_file($cf)) @unlink($cf);
    }
}

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
