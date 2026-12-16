<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../api/services/pitch_links.php';
require_once __DIR__ . '/../api/services/booking_conflict_helper.php';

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

// 1. Kiểm tra map khóa chéo PHP P11-B <-> P7-C, P7-D
t_assert(
    get_conflicting_pitch_ids('P11-B') === ['P11-B', 'P7-C', 'P7-D'],
    'get_conflicting_pitch_ids(P11-B) trả về [P11-B, P7-C, P7-D]'
);
t_assert(
    get_conflicting_pitch_ids('P7-C') === ['P7-C', 'P11-B'],
    'get_conflicting_pitch_ids(P7-C) trả về [P7-C, P11-B]'
);
t_assert(
    get_conflicting_pitch_ids('P7-D') === ['P7-D', 'P11-B'],
    'get_conflicting_pitch_ids(P7-D) trả về [P7-D, P11-B]'
);
t_assert(
    get_conflicting_pitch_ids('p7-c') === ['p7-c', 'P11-B'],
    'get_conflicting_pitch_ids(p7-c) hỗ trợ không phân biệt hoa thường'
);

// 2. Kiểm tra trực tiếp trên MySQL local trong transaction (rollback cuối test)
$pdo = getDBConnection(false);
t_assert($pdo instanceof PDO, 'Kết nối được MySQL local để kiểm tra khóa chéo');

if ($pdo instanceof PDO) {
    $futureDate = date('Y-m-d', strtotime('+14 days'));
    $pdo->beginTransaction();
    try {
        // 2a. Đảm bảo P7-C đang ở trạng thái Bảo trì sẽ khóa chéo P11-B
        $pdo->prepare("UPDATE pitches SET status = 'Bảo trì' WHERE id = 'P7-C'")->execute();
        t_assert(
            is_pitch_in_maintenance($pdo, 'P11-B', $futureDate, '18:30 - 20:30', 'S06') === true,
            'Khi P7-C có status Bảo trì thì P11-B cũng bị tính là Bảo trì'
        );

        // 2b. Tạm đặt P7-C, P7-D, P11-B về Hoạt động để kiểm tra trùng lịch đặt sân hai chiều
        $pdo->prepare("UPDATE pitches SET status = 'Hoạt động' WHERE id IN ('P7-C', 'P7-D', 'P11-B')")->execute();
        $code1 = 'QAF13_' . substr(bin2hex(random_bytes(3)), 0, 5);
        $code2 = 'QAF13_' . substr(bin2hex(random_bytes(3)), 0, 5);

        $insStmt = $pdo->prepare("
            INSERT INTO bookings
            (code, customer_name, phone, pitch_id, booking_date, slot_id, slot_time, original_price, discount_amount, total_price, deposit_amount, remaining_amount, status, payment_status, payment_method, created_at)
            VALUES (?, '[TEST] QA F13', '0900000111', ?, ?, ?, ?, 450000, 0, 450000, 135000, 315000, 'Đã xác nhận', 'Đã cọc 30%', 'VietQR', NOW())
        ");
        // Đặt P7-C ca S05 (16:30 - 18:30)
        $insStmt->execute([$code1, 'P7-C', $futureDate, 'S05', '16:30 - 18:30']);

        $cP11B = find_booking_conflict($pdo, 'P11-B', $futureDate, 'S05');
        $cP7D  = find_booking_conflict($pdo, 'P7-D', $futureDate, 'S05');
        $cAdj  = find_booking_conflict($pdo, 'P11-B', $futureDate, 'S06');
        t_assert($cP11B !== null && $cP11B['code'] === $code1, 'Đặt P7-C ca S05 phải khóa chéo P11-B cùng ca S05');
        t_assert($cP7D === null, 'Đặt P7-C ca S05 không khóa nhầm P7-D');
        t_assert($cAdj === null, 'Ca liền kề S06 trên P11-B vẫn đặt được');

        // Đặt P11-B ca S06 (18:30 - 20:30)
        $insStmt->execute([$code2, 'P11-B', $futureDate, 'S06', '18:30 - 20:30']);
        $cP7C_s6 = find_booking_conflict($pdo, 'P7-C', $futureDate, 'S06');
        $cP7D_s6 = find_booking_conflict($pdo, 'P7-D', $futureDate, 'S06');
        t_assert($cP7C_s6 !== null && $cP7C_s6['code'] === $code2, 'Đặt P11-B ca S06 phải khóa chéo P7-C cùng ca S06');
        t_assert($cP7D_s6 !== null && $cP7D_s6['code'] === $code2, 'Đặt P11-B ca S06 phải khóa chéo P7-D cùng ca S06');

        // 2c. Bảo trì theo khung giờ trên P11-B phải khóa chéo P7-D cùng giờ, không khóa ca sau
        $mStmt = $pdo->prepare("
            INSERT INTO pitch_maintenance (pitch_id, start_date, end_date, start_time, end_time, reason, status, created_at)
            VALUES ('P11-B', ?, ?, '16:30', '18:30', '[TEST] Bảo trì P11-B', 'scheduled', NOW())
        ");
        $mStmt->execute([$futureDate, $futureDate]);
        t_assert(
            is_pitch_in_maintenance($pdo, 'P7-D', $futureDate, '16:30 - 18:30', 'S05') === true,
            'Lịch bảo trì P11-B (16:30-18:30) phải khóa chéo P7-D ca S05'
        );
        t_assert(
            is_pitch_in_maintenance($pdo, 'P7-D', $futureDate, '18:30 - 20:30', 'S06') === false,
            'Lịch bảo trì P11-B (16:30-18:30) không khóa ca liền kề S06 trên P7-D'
        );
    } finally {
        $pdo->rollBack();
    }
}

// 3. Kiểm tra JS helper SanBongHelpers.getConflictingPitchIds
$nodeScript = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync('js/helpers.js', 'utf8');
const sandbox = { window: {}, document: { querySelector: () => null }, sessionStorage: { getItem: () => null, setItem: () => {}, removeItem: () => {} }, console };
sandbox.window = sandbox;
vm.runInNewContext(code, sandbox);
const fn = sandbox.SanBongHelpers && sandbox.SanBongHelpers.getConflictingPitchIds;
if (typeof fn !== 'function') {
  console.error('MISSING_HELPER');
  process.exit(2);
}
const res = fn('P11-B');
console.log(JSON.stringify(res));
JS;
$tmpJs = tempnam(sys_get_temp_dir(), 'f13_js_');
file_put_contents($tmpJs, $nodeScript);
$jsOut = [];
$jsExit = 0;
exec('node ' . escapeshellarg($tmpJs), $jsOut, $jsExit);
@unlink($tmpJs);
$jsParsed = ($jsExit === 0 && !empty($jsOut)) ? json_decode(implode("\n", $jsOut), true) : null;
t_assert(
    is_array($jsParsed) && $jsParsed === ['P11-B', 'P7-C', 'P7-D'],
    'JS SanBongHelpers.getConflictingPitchIds(P11-B) trả về [P11-B, P7-C, P7-D]'
);

echo "\nSummary: {$passed} PASS, {$failed} FAIL\n";
exit($failed > 0 ? 1 : 0);
