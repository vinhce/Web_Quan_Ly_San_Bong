<?php
declare(strict_types=1);

/**
 * Regression test for SePay dual / live / sandbox config & API polling.
 * Run: php tests/test_sepay_dual_config.php
 */

require_once __DIR__ . '/../api/sepay_helper.php';

$passCount = 0;
$failCount = 0;

function sepay_test_assert(bool $cond, string $label, string $detail = ''): void {
    global $passCount, $failCount;
    if ($cond) {
        $passCount++;
        echo "[PASS] {$label}\n";
    } else {
        $failCount++;
        echo "[FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
}

function set_sepay_env_map(array $vars): void {
    foreach ($vars as $k => $v) {
        if ($v === null) {
            putenv($k);
            unset($_ENV[$k], $_SERVER[$k]);
        } else {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }
    }
}

$envKeys = [
    'SEPAY_ENV', 'SEPAY_API_TOKEN', 'SEPAY_LIVE_API_TOKEN', 'SEPAY_SANDBOX_API_TOKEN',
    'SEPAY_BASE_URL', 'SEPAY_LIVE_BASE_URL', 'SEPAY_SANDBOX_BASE_URL'
];
$backupEnv = [];
foreach ($envKeys as $k) {
    $g = getenv($k);
    $backupEnv[$k] = $g === false ? null : $g;
}

try {
    // 1. Hosting dual shape: SEPAY_ENV=dual, SEPAY_BASE_URL=https://userapi.sepay.vn,
    //    SEPAY_LIVE_API_TOKEN="", SEPAY_SANDBOX_API_TOKEN="tok_sb"
    set_sepay_env_map([
        'SEPAY_ENV'               => 'dual',
        'SEPAY_API_TOKEN'         => 'tok_sb',
        'SEPAY_LIVE_API_TOKEN'    => '',
        'SEPAY_SANDBOX_API_TOKEN' => 'tok_sb',
        'SEPAY_BASE_URL'          => 'https://userapi.sepay.vn',
        'SEPAY_LIVE_BASE_URL'     => null,
        'SEPAY_SANDBOX_BASE_URL'  => 'https://userapi-sandbox.sepay.vn',
    ]);
    $cfg1 = get_sepay_config();
    sepay_test_assert(
        count($cfg1['targets']) === 1
        && $cfg1['targets'][0]['mode'] === 'sandbox'
        && $cfg1['targets'][0]['base_url'] === 'https://userapi-sandbox.sepay.vn',
        '1. Dual mode with empty live token resolves only sandbox target',
        json_encode($cfg1['targets'])
    );

    // 2. Dual mode with both live and sandbox tokens
    set_sepay_env_map([
        'SEPAY_ENV'               => 'dual',
        'SEPAY_API_TOKEN'         => 'tok_sb',
        'SEPAY_LIVE_API_TOKEN'    => 'tok_live',
        'SEPAY_SANDBOX_API_TOKEN' => 'tok_sb',
        'SEPAY_BASE_URL'          => 'https://userapi.sepay.vn',
        'SEPAY_SANDBOX_BASE_URL'  => 'https://userapi-sandbox.sepay.vn',
    ]);
    $cfg2 = get_sepay_config();
    sepay_test_assert(
        count($cfg2['targets']) === 2
        && $cfg2['targets'][0]['mode'] === 'live'
        && $cfg2['targets'][0]['base_url'] === 'https://userapi.sepay.vn'
        && $cfg2['targets'][1]['mode'] === 'sandbox'
        && $cfg2['targets'][1]['base_url'] === 'https://userapi-sandbox.sepay.vn',
        '2. Dual mode with both tokens resolves live first then sandbox',
        json_encode(array_map(static fn($t) => ['mode' => $t['mode'], 'base_url' => $t['base_url']], $cfg2['targets']))
    );

    // 3. Sandbox mode even if SEPAY_BASE_URL was left at production URL
    set_sepay_env_map([
        'SEPAY_ENV'               => 'sandbox',
        'SEPAY_API_TOKEN'         => 'tok_sb',
        'SEPAY_LIVE_API_TOKEN'    => '',
        'SEPAY_SANDBOX_API_TOKEN' => '',
        'SEPAY_BASE_URL'          => 'https://userapi.sepay.vn',
        'SEPAY_SANDBOX_BASE_URL'  => null,
    ]);
    $cfg3 = get_sepay_config();
    sepay_test_assert(
        count($cfg3['targets']) === 1
        && $cfg3['targets'][0]['mode'] === 'sandbox'
        && $cfg3['targets'][0]['base_url'] === 'https://userapi-sandbox.sepay.vn',
        '3. Sandbox mode ignores non-sandbox SEPAY_BASE_URL fallback',
        json_encode($cfg3['targets'])
    );

    // 4. Production mode with SEPAY_LIVE_API_TOKEN
    set_sepay_env_map([
        'SEPAY_ENV'               => 'production',
        'SEPAY_API_TOKEN'         => 'tok_legacy',
        'SEPAY_LIVE_API_TOKEN'    => 'tok_live',
        'SEPAY_SANDBOX_API_TOKEN' => 'tok_sb',
        'SEPAY_BASE_URL'          => 'https://userapi.sepay.vn',
        'SEPAY_SANDBOX_BASE_URL'  => 'https://userapi-sandbox.sepay.vn',
    ]);
    $cfg4 = get_sepay_config();
    sepay_test_assert(
        count($cfg4['targets']) === 1
        && $cfg4['targets'][0]['mode'] === 'live'
        && $cfg4['targets'][0]['base_url'] === 'https://userapi.sepay.vn'
        && $cfg4['targets'][0]['api_token'] === 'tok_live',
        '4. Production mode prefers SEPAY_LIVE_API_TOKEN and live URL',
        json_encode(array_map(static fn($t) => ['mode' => $t['mode'], 'base_url' => $t['base_url']], $cfg4['targets']))
    );

    // 4b. URL builder for v2 and legacy v1 userapi endpoints
    sepay_test_assert(
        _sepay_build_transactions_url('https://userapi.sepay.vn', 20) === 'https://userapi.sepay.vn/v2/transactions?per_page=20&limit=20'
        && _sepay_build_transactions_url('https://userapi-sandbox.sepay.vn/', 20) === 'https://userapi-sandbox.sepay.vn/v2/transactions?per_page=20&limit=20'
        && _sepay_build_transactions_url('https://my.sepay.vn/userapi', 20) === 'https://my.sepay.vn/userapi/transactions/list?limit=20'
        && _sepay_build_transactions_url('https://my.sepay.vn/userapi/transactions/list', 20) === 'https://my.sepay.vn/userapi/transactions/list?per_page=20&limit=20',
        '4b. URL builder handles v2, sandbox, and legacy v1 userapi URLs'
    );

    // 5. Live read-only smoke test against SePay Sandbox when local .env has a real token
    set_sepay_env_map($backupEnv);
    loadEnv();
    $realToken = trim((string)(getenv('SEPAY_SANDBOX_API_TOKEN') ?: getenv('SEPAY_API_TOKEN') ?: ''));
    if ($realToken !== '' && strpos($realToken, 'YOUR_') === false) {
        set_sepay_env_map([
            'SEPAY_ENV'               => 'dual',
            'SEPAY_API_TOKEN'         => $realToken,
            'SEPAY_LIVE_API_TOKEN'    => '',
            'SEPAY_SANDBOX_API_TOKEN' => $realToken,
            'SEPAY_BASE_URL'          => 'https://userapi.sepay.vn',
            'SEPAY_SANDBOX_BASE_URL'  => 'https://userapi-sandbox.sepay.vn',
        ]);
        $liveRes = fetch_sepay_transactions(5);
        if (empty($liveRes['success']) && (
            stripos((string)($liveRes['message'] ?? ''), 'SSL certificate problem') !== false
            || (int)($liveRes['http_code'] ?? 0) === 403
        )) {
            echo "[SKIP] 5. Live smoke skipped (" . $liveRes['message'] . ")\n";
        } else {
            sepay_test_assert(
                !empty($liveRes['success'])
                && isset($liveRes['transactions'])
                && is_array($liveRes['transactions'])
                && in_array('sandbox', $liveRes['sources'] ?? [], true),
                '5. Live smoke: dual mode fetches SePay Sandbox transactions successfully',
                json_encode(['success' => $liveRes['success'] ?? false, 'sources' => $liveRes['sources'] ?? [], 'count' => count($liveRes['transactions'] ?? []), 'message' => $liveRes['message'] ?? ''])
            );
        }
    } else {
        echo "[SKIP] 5. Live smoke skipped (no real SEPAY_API_TOKEN in local .env)\n";
    }
} finally {
    set_sepay_env_map($backupEnv);
}

echo "\nSummary: {$passCount} PASS, {$failCount} FAIL\n";
exit($failCount > 0 ? 1 : 0);
