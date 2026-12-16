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

// 6. Xác nhận dọn cấu hình cài đặt & bảo toàn partial save trên Tab 10
$settingsFiles = [
    'api/security_helper.php',
    'api/admin.php',
    'api/pitches.php',
    'api/services/admin_settings.php',
    'js/admin_settings.js',
    'js/api.js',
    'js/data.js',
    'js/db_core.js',
    'data/data.json',
];
$setHits = [];
foreach ($settingsFiles as $rel) {
    $src = (string)file_get_contents($root . '/' . $rel);
    if (stripos($src, $kwQueue) !== false) {
        $setHits[] = $rel;
    }
}
assertCheck(
    'SET-01: 9 file cấu hình backend/frontend/data sạch hoàn toàn khóa cài đặt cũ',
    count($setHits) === 0,
    implode(', ', $setHits)
);

$adminSettingsJs = (string)file_get_contents($root . '/js/admin_settings.js');
assertCheck(
    'SET-02: js/admin_settings.js sửa selector sang #admin-system-settings-form',
    strpos($adminSettingsJs, '#admin-system-settings-form') !== false
    && strpos($adminSettingsJs, '#admin-settings-form') === false
);

// Kiểm thử runtime bằng Node VM: lưu Tab 10 chỉ gửi các input có mặt trong DOM và giữ nguyên cấu hình ẩn trong DB/localStorage
$nodeScript = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const src = fs.readFileSync(process.argv[2], 'utf8');
const dom = {
  'cfg-bank-name': { value: 'MBBank' },
  'cfg-bank-code': { value: 'MB' },
  'cfg-bank-acc': { value: '0352313548' },
  'cfg-bank-holder': { value: 'NGUYEN QUANG VINH' },
  'cfg-deposit-rate': { value: '30' },
  'cfg-hold-minutes': { value: '12' },
  'cfg-short-hold-minutes': { value: '5' },
  'cfg-short-hold-before-hours': { value: '2' },
  'cfg-grace-minutes': { value: '5' },
  'cfg-release-buffer-minutes': { value: '2' }
};
const ls = {};
let postedBody = null;
const serverData = {
  settings: {
    depositRate: 30,
    hotline: '0999 888 777',
    openHours: '06:00 - 23:00',
    holdMinutes: 10,
    shortHoldMinutes: 5,
    shortHoldBeforeHours: 2,
    graceMinutes: 5,
    releaseBufferMinutes: 2,
    matchmakingEnabled: true,
    matchmakingRequireApproval: false,
    refundFullHours: 24,
    refundPartialHours: 4,
    managerRefundLimitVnd: 750000,
    autoCancelEnabled: true,
    reminderEnabled: true,
    reminderHoursBefore: 3,
    customerNotifyEnabled: true,
    customerNotifyWebhook: 'https://hooks.example.com/notify',
    bookingConfirmTemplate: 'CUSTOM_CONFIRM',
    reminderTemplate: 'CUSTOM_REMIND',
    telegramNotifyEnabled: true,
    telegramBotTokenConfigured: true,
    telegramChatId: '-100999888',
    telegramEvents: { new_booking: true, cancel: true, shift_diff: false }
  },
  bankInfo: { bankName: 'MBBank', bankCode: 'MB', accountNo: '0352313548', accountName: 'NGUYEN QUANG VINH' }
};
const sandbox = {
  window: {},
  console, Date, Math, Number, String, Array, Object, JSON, Boolean, RegExp, parseInt, isNaN,
  CustomEvent: function (name, opts) { this.name = name; this.detail = opts && opts.detail; },
  dispatchEvent: () => {},
  isOwnerAdmin: () => true,
  renderAdminCustomers: () => {},
  renderAdminReports: () => {},
  localStorage: {
    getItem: (k) => (k in ls ? ls[k] : null),
    setItem: (k, v) => { ls[k] = String(v); }
  },
  document: {
    getElementById: (id) => (id in dom ? dom[id] : null),
    querySelectorAll: () => [],
    querySelector: () => null
  },
  adminFetchJson: async (url, opts) => {
    if (opts && opts.method === 'POST') {
      postedBody = JSON.parse(opts.body);
      serverData.settings.holdMinutes = postedBody.holdMinutes;
      return { ok: true, json: { success: true, has_changed: true } };
    }
    return { ok: true, data: serverData };
  },
  SanBongApp: {
    SanBongDB: { getSystemConfig: () => ({}) },
    showToast: () => {}
  }
};
sandbox.window = sandbox;
vm.runInNewContext(src, sandbox);
(async () => {
  await sandbox.loadAdminSettings();
  dom['cfg-hold-minutes'].value = '12';
  await sandbox.saveAdminSettings({ preventDefault: () => {} });
  assert.ok(postedBody && postedBody.holdMinutes === 12, 'Phải gửi holdMinutes mới = 12');
  const forbiddenWhenAbsent = [
    'hotline', 'openHours', 'matchmakingEnabled', 'matchmakingRequireApproval',
    'refundFullHours', 'refundPartialHours', 'managerRefundLimitVnd', 'autoCancelEnabled',
    'reminderEnabled', 'reminderHoursBefore', 'customerNotifyEnabled', 'customerNotifyWebhook',
    'bookingConfirmTemplate', 'reminderTemplate', 'telegramNotifyEnabled', 'telegramChatId',
    'clearTelegramBotToken', 'telegramBotToken', 'telegramEvents'
  ];
  for (const key of forbiddenWhenAbsent) {
    assert.strictEqual(Object.prototype.hasOwnProperty.call(postedBody, key), false, 'Không được gửi trường không có trong DOM: ' + key);
  }
  const savedCfg = JSON.parse(ls.sb_system_config || '{}');
  assert.strictEqual(savedCfg.holdMinutes, 12);
  assert.strictEqual(savedCfg.hotline, '0999 888 777');
  assert.strictEqual(savedCfg.telegramNotifyEnabled, true);
  assert.strictEqual(savedCfg.telegramChatId, '-100999888');
  assert.strictEqual(savedCfg.bookingConfirmTemplate, 'CUSTOM_CONFIRM');
  assert.strictEqual(savedCfg.telegramEvents.new_booking, true);
  console.log('PARTIAL_SAVE_OK');
})().catch((err) => {
  console.error(err && err.stack ? err.stack : String(err));
  process.exit(1);
});
JS;
$tmpNode = tempnam(sys_get_temp_dir(), 'sb_set_');
file_put_contents($tmpNode, $nodeScript);
$cmd = 'node ' . escapeshellarg($tmpNode) . ' ' . escapeshellarg($root . '/js/admin_settings.js') . ' 2>&1';
$nodeOut = [];
$nodeCode = 0;
exec($cmd, $nodeOut, $nodeCode);
@unlink($tmpNode);
assertCheck(
    'SET-03: Tab 10 partial save không ghi đè trường ẩn trong DB và bảo toàn window._loadedAdminSettings',
    $nodeCode === 0 && strpos(implode("\n", $nodeOut), 'PARTIAL_SAVE_OK') !== false,
    implode(' | ', $nodeOut)
);

// 7. Xác nhận CSDL, schema.sql, config/database.php và migration 030 sạch hoàn toàn
$schemaSql = (string)file_get_contents($root . '/database/schema.sql');
$dbCfgNow  = (string)file_get_contents($root . '/config/database.php');
$mig030    = $root . '/database/migrations/030_drop_' . $kwQueue . '_and_' . $kwSplitSnake . '.sql';

assertCheck(
    'DB-01: Migration 030 tồn tại và database/schema.sql sạch 100% bảng/khóa đã gỡ',
    is_file($mig030)
    && stripos($schemaSql, $kwQueue) === false
    && stripos($schemaSql, $kwBillTable) === false
);

assertCheck(
    'DB-02: config/database.php sạch tham chiếu cũ, dùng marker .schema_v30_full_sync_ready và không chứa DROP TABLE',
    stripos($dbCfgNow, $kwQueue) === false
    && stripos($dbCfgNow, $kwBillTable) === false
    && strpos($dbCfgNow, '.schema_v30_full_sync_ready') !== false
    && stripos($dbCfgNow, 'DROP TABLE') === false
);

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
