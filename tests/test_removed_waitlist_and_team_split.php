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

$kwSplitSnake = 'team' . '_split';
$kwSplitDash  = 'team' . '-split';
$kwSplitCamel = 'team' . 'Split';
$kwBillTable  = 'team_bill' . '_splits';
$kwSbDash     = 'split' . '-bill';
$kwSbCamel    = 'split' . 'Bill';
$kwQueue      = 'wait' . 'list';

// 1. Xác nhận các file mã nguồn & kiểm thử cũ không còn tồn tại
$removedSplitFiles = [
    'api/' . $kwSplitSnake . '.php',
    'api/' . $kwSplitSnake . '_helper.php',
    'js/' . $kwSplitSnake . '.js',
    'tests/' . $kwSplitSnake . '_test.php',
];
foreach ($removedSplitFiles as $relPath) {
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
$splitPatterns = [
    $kwSplitSnake,
    $kwSplitDash,
    $kwSplitCamel,
    $kwBillTable,
    $kwSbDash,
    $kwSbCamel,
    'chia ' . 'tiền',
];
$linkHits = [];
foreach ($routingAndHtmlFiles as $absFile) {
    if (!is_file($absFile)) {
        continue;
    }
    $content = (string)file_get_contents($absFile);
    foreach ($splitPatterns as $pat) {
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
    stripos($dbConfigSrc, $kwBillTable) === false
);

// 4. Xác nhận đã gỡ hoàn toàn tầng backend Hàng đợi đặt sân và bảo toàn Lịch lặp cố định
assertCheck(
    'WL-BE-01: File helper cũ đã bị xóa và service lịch lặp đã đổi tên thành admin_recurring.php',
    !file_exists($root . '/api/services/' . $kwQueue . '_helper.php')
    && !file_exists($root . '/api/services/admin_recurring_' . $kwQueue . '.php')
    && is_file($root . '/api/services/admin_recurring.php')
);

$recurringSrc = (string)file_get_contents($root . '/api/services/admin_recurring.php');
assertCheck(
    'WL-BE-02: admin_recurring.php giữ đủ 4 hành động lịch lặp cố định và không còn tham chiếu cũ',
    strpos($recurringSrc, 'function handle_admin_recurring(') !== false
    && strpos($recurringSrc, "'get_recurring_schedules'") !== false
    && strpos($recurringSrc, "'create_recurring_schedule'") !== false
    && strpos($recurringSrc, "'cancel_recurring_schedule'") !== false
    && strpos($recurringSrc, "'skip_recurring_booking'") !== false
    && stripos($recurringSrc, $kwQueue) === false
);

$backendCleanFiles = [
    'api/admin_crm.php',
    'api/bookings.php',
    'api/check_payment.php',
    'api/notification_helper.php',
    'api/services/admin_bookings_manage.php',
    'api/services/booking_creator.php',
    'api/services/booking_operations.php',
    'api/services/cancellation_helper.php',
    'api/services/cron_ops_service.php',
];
$beHits = [];
foreach ($backendCleanFiles as $rel) {
    $src = (string)file_get_contents($root . '/' . $rel);
    if (stripos($src, $kwQueue) !== false) {
        $beHits[] = $rel;
    }
}
assertCheck(
    'WL-BE-03: 9 file backend nghiệp vụ đặt sân/CRM/cron/thông báo sạch hoàn toàn tham chiếu cũ',
    count($beHits) === 0,
    implode(', ', $beHits)
);

$secHelperSrc = (string)file_get_contents($root . '/api/security_helper.php');
assertCheck(
    'WL-BE-04: security_helper.php không còn require helper đã xóa',
    stripos($secHelperSrc, $kwQueue . '_helper.php') === false
);

$adminManageSrc = (string)file_get_contents($root . '/api/services/admin_bookings_manage.php');
assertCheck(
    'WL-BE-05: Bảo toàn thông báo Danh sách Chờ hoàn cọc (Tab 7) tại admin_bookings_manage.php',
    strpos($adminManageSrc, 'Danh sách Chờ hoàn cọc') !== false
);

// 5. Xác nhận UI/JS: đổi tên admin_matchmaking.js, dọn vn_datepicker.js và legend 8 trạng thái
assertCheck(
    'WL-UI-01: js/admin_matchmaking.js thay thế file cũ và được nạp trong build_admin_bundle.js',
    !file_exists($root . '/js/admin_' . $kwQueue . '_match.js')
    && is_file($root . '/js/admin_matchmaking.js')
    && strpos((string)file_get_contents($root . '/scripts/build_admin_bundle.js'), "'admin_matchmaking.js'") !== false
);

$dpSrc = (string)file_get_contents($root . '/js/vn_datepicker.js');
assertCheck(
    'WL-UI-02: js/vn_datepicker.js đã gỡ ID bộ lọc ngày hàng đợi cũ',
    stripos($dpSrc, $kwQueue) === false
);

$bookingHtml = (string)file_get_contents($root . '/html/booking.html');
$detailHtml  = (string)file_get_contents($root . '/html/field-detail.html');
assertCheck(
    'WL-UI-03: html/booking.html và html/field-detail.html có đủ 8 trạng thái legend với xl:grid-cols-8',
    strpos($bookingHtml, 'Giữ chỗ của bạn') !== false
    && strpos($bookingHtml, 'xl:grid-cols-8') !== false
    && strpos($detailHtml, 'Giữ chỗ của bạn') !== false
    && strpos($detailHtml, 'xl:grid-cols-8') !== false
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
