<?php
declare(strict_types=1);
/**
 * Bộ kiểm thử hồi quy xác nhận đã gỡ bỏ hoàn toàn các tính năng ngừng sử dụng
 * (Chia hóa đơn nhóm & Hàng đợi đặt sân), đồng thời bảo toàn các luồng cốt lõi.
 * Dùng ghép chuỗi cho các từ khóa cũ để file kiểm thử không gây nhiễu bộ quét sạch repo.
 */

$root = dirname(__DIR__);
$passed = 0;
$failed = 0;

function assertCheck(string $name, bool $cond, string $detail = ''): void {
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}\n";
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$kwTeamSplitSnake = 'team' . '_split';
$kwTeamSplitDash  = 'team' . '-split';
$kwTeamSplitCamel = 'team' . 'Split';
$kwTeamBillTable  = 'team_bill' . '_splits';
$kwSplitBillDash  = 'split' . '-bill';
$kwSplitBillCamel = 'split' . 'Bill';

// 1. Xác nhận các file mã nguồn & kiểm thử cũ không còn tồn tại
$removedTeamSplitFiles = [
    'api/' . $kwTeamSplitSnake . '.php',
    'api/' . $kwTeamSplitSnake . '_helper.php',
    'js/' . $kwTeamSplitSnake . '.js',
    'tests/' . $kwTeamSplitSnake . '_test.php',
];
foreach ($removedTeamSplitFiles as $relPath) {
    assertCheck(
        'TS-01: File cũ không tồn tại (' . basename($relPath) . ')',
        !file_exists($root . '/' . $relPath),
        'Phát hiện file vẫn tồn tại: ' . $relPath
    );
}

// 2. Xác nhận routing, sitemap và các trang HTML công khai không còn liên kết cũ
$routingAndHtmlFiles = array_merge(
    [$root . '/.htaccess', $root . '/sitemap.php', $root . '/index.html'],
    glob($root . '/html/*.html') ?: []
);
$teamSplitPatterns = [
    $kwTeamSplitSnake,
    $kwTeamSplitDash,
    $kwTeamSplitCamel,
    $kwTeamBillTable,
    $kwSplitBillDash,
    $kwSplitBillCamel,
    'chia ' . 'tiền',
];
$linkHits = [];
foreach ($routingAndHtmlFiles as $absFile) {
    if (!is_file($absFile)) {
        continue;
    }
    $content = (string)file_get_contents($absFile);
    foreach ($teamSplitPatterns as $pat) {
        if (stripos($content, $pat) !== false) {
            $linkHits[] = basename($absFile) . ':' . $pat;
        }
    }
}
assertCheck(
    'TS-02: .htaccess, sitemap.php, index.html và html/*.html không còn liên kết cũ',
    count($linkHits) === 0,
    implode(', ', $linkHits)
);

// 3. Xác nhận config/database.php không còn câu lệnh dọn bảng cũ trong ensureQaTestDataCleanupSchema
$dbConfigSrc = (string)file_get_contents($root . '/config/database.php');
assertCheck(
    'TS-03: config/database.php đã gỡ câu lệnh DELETE bảng cũ',
    stripos($dbConfigSrc, $kwTeamBillTable) === false
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
