<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

$passed = 0;
$failed = 0;

function t_assert(bool $cond, string $label): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$label}\n";
    } else {
        $failed++;
        echo "[FAIL] {$label}\n";
    }
}

$helperPath = __DIR__ . '/../api/services/matchmaking_time_helper.php';
t_assert(file_exists($helperPath), 'Tồn tại api/services/matchmaking_time_helper.php');

if (file_exists($helperPath)) {
    require_once $helperPath;
    $tz = new DateTimeZone('Asia/Ho_Chi_Minh');
    $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    $yesterday = (new DateTimeImmutable('yesterday', $tz))->format('Y-m-d');
    $tomorrow = (new DateTimeImmutable('tomorrow', $tz))->format('Y-m-d');
    $at10am = (new DateTimeImmutable($today . ' 10:00:00', $tz))->getTimestamp();

    t_assert(
        function_exists('is_matchmaking_slot_past') && is_matchmaking_slot_past($yesterday, '20:30 - 22:30', $at10am) === true,
        'Ngày hôm qua luôn tính là đã qua'
    );
    t_assert(
        function_exists('is_matchmaking_slot_past') && is_matchmaking_slot_past($tomorrow, '05:30 - 07:30', $at10am) === false,
        'Ngày mai luôn chưa qua'
    );
    t_assert(
        function_exists('is_matchmaking_slot_past') && is_matchmaking_slot_past($today, '05:30 - 07:30', $at10am) === true,
        'Hôm nay ca 05:30 lúc 10:00 phải tính là đã qua'
    );
    t_assert(
        function_exists('is_matchmaking_slot_past') && is_matchmaking_slot_past($today, '18:30 - 20:30', $at10am) === false,
        'Hôm nay ca 18:30 lúc 10:00 chưa qua'
    );

    $pdo = getDBConnection(false);
    t_assert($pdo instanceof PDO, 'Kết nối MySQL local để kiểm tra đóng kèo quá giờ');
    if ($pdo instanceof PDO && function_exists('close_expired_matchmaking_posts')) {
        $testCode = 'KEO-QAF19-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
        $ins = $pdo->prepare("
            INSERT INTO matchmaking_posts (post_code, team_name, captain_name, phone, match_date, slot_id, slot_time, pitch_type, skill_level, fee_mode, status, created_at)
            VALUES (?, '[TEST] QA F19', 'Tester', '0900000199', ?, 'S01', '05:30 - 07:30', 7, 'intermediate', 'split_50_50', 'open', NOW())
        ");
        try {
            $ins->execute([$testCode, $today]);
            $closedCount = close_expired_matchmaking_posts($pdo, $at10am);
            $chk = $pdo->prepare("SELECT status FROM matchmaking_posts WHERE post_code = ?");
            $chk->execute([$testCode]);
            $newStatus = (string)$chk->fetchColumn();
            t_assert($closedCount >= 1 && $newStatus === 'closed', 'close_expired_matchmaking_posts() tự động chuyển tin quá giờ sang closed');
        } finally {
            $pdo->prepare("DELETE FROM matchmaking_posts WHERE post_code = ?")->execute([$testCode]);
        }
    }
}

$mmApiSrc = file_get_contents(__DIR__ . '/../api/matchmaking.php') ?: '';
t_assert(strpos($mmApiSrc, 'ERR_PAST_SLOT') !== false, 'api/matchmaking.php từ chối đăng tin vào ca đã qua với ERR_PAST_SLOT');
t_assert(strpos($mmApiSrc, 'ERR_MATCH_EXPIRED') !== false, 'api/matchmaking.php từ chối bắt kèo đã qua với ERR_MATCH_EXPIRED');
t_assert(strpos($mmApiSrc, 'close_expired_matchmaking_posts') !== false, 'api/matchmaking.php GET tự đóng/ẩn tin quá giờ');

$cronSrc = file_get_contents(__DIR__ . '/../api/services/cron_ops_service.php') ?: '';
t_assert(strpos($cronSrc, 'close_expired_matchmaking_posts') !== false, 'cron_ops_service.php gọi close_expired_matchmaking_posts()');

$mmJsSrc = file_get_contents(__DIR__ . '/../js/matchmaking.js') ?: '';
t_assert(strpos($mmJsSrc, 'isSlotPast') !== false, 'js/matchmaking.js kiểm tra isSlotPast khi chọn ca và submit form');
t_assert(strpos($mmJsSrc, 'getDefaultBookingDateISO') !== false, 'js/matchmaking.js mặc định ngày mai khi đã hết ca hôm nay');

echo "\nSummary: {$passed} PASS, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
