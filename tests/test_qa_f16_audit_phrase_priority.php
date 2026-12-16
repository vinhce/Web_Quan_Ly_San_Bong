<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/config/database.php';
require_once $root . '/api/services/AdminLogService.php';
require_once $root . '/api/services/AdminLogRepository.php';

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

$pdo = getDBConnection(false);
check('Kết nối MySQL local sẵn sàng', $pdo instanceof PDO);

if ($pdo instanceof PDO) {
    $idPhrase = 0;
    $idScattered = 0;
    try {
        $idPhrase = AdminLogService::record(
            $pdo,
            1,
            'UPDATE_PRICING',
            'pricing',
            'PRICING-F16-A',
            ['note' => 'trước'],
            ['note' => 'Thực hiện khôi phục giá sân cụm P5 theo chuẩn']
        );
        // Lùi created_at của bản ghi khớp cụm từ về 2 phút trước
        $pdo->prepare("UPDATE audit_logs SET created_at = DATE_SUB(NOW(), INTERVAL 120 SECOND) WHERE id = ?")->execute([$idPhrase]);

        $idScattered = AdminLogService::record(
            $pdo,
            1,
            'UPDATE_PRICING',
            'pricing',
            'PRICING-F16-B',
            ['note' => 'trước'],
            ['note' => 'Thực hiện khôi phục cấu hình cho sân bóng theo giá niêm yết của cụm']
        );

        $res = AdminLogRepository::fetchPaginated($pdo, ['search' => 'khôi phục giá sân'], 1, 50);
        $ids = array_map(static fn(array $r): int => (int)$r['id'], $res['rows'] ?? []);
        $posPhrase = array_search($idPhrase, $ids, true);
        $posScattered = array_search($idScattered, $ids, true);

        check('Cả 2 bản ghi đều xuất hiện trong kết quả tìm kiếm', $posPhrase !== false && $posScattered !== false, json_encode(['posPhrase' => $posPhrase, 'posScattered' => $posScattered]));
        check('Bản ghi khớp đúng cụm từ "khôi phục giá sân" xếp TRƯỚC bản ghi khớp rời', $posPhrase !== false && $posScattered !== false && $posPhrase < $posScattered, "posPhrase={$posPhrase}, posScattered={$posScattered}");
    } finally {
        $delIds = array_values(array_filter([$idPhrase, $idScattered], static fn(int $v): bool => $v > 0));
        if ($delIds !== []) {
            $ph = implode(',', array_fill(0, count($delIds), '?'));
            $pdo->prepare("DELETE FROM audit_search_tokens WHERE log_id IN ({$ph})")->execute($delIds);
            $pdo->prepare("DELETE FROM audit_logs WHERE id IN ({$ph})")->execute($delIds);
        }
    }
}

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
