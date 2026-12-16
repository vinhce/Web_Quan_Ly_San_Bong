<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/config/database.php';
require_once $root . '/api/services/matchmaking_time_helper.php';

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

check(
    'Có hàm sanitize_matchmaking_public_name()',
    function_exists('sanitize_matchmaking_public_name')
);
check(
    'Có hàm mask_matchmaking_public_note()',
    function_exists('mask_matchmaking_public_note')
);

if (function_exists('sanitize_matchmaking_public_name')) {
    $clean1 = sanitize_matchmaking_public_name('Quản Trị Viên (vxyen0801)');
    check('Xóa hậu tố (vxyen0801) khỏi author_fullname', $clean1 === 'Quản Trị Viên', $clean1);
    $clean2 = sanitize_matchmaking_public_name('Nguyễn Văn A (user_123)');
    check('Xóa hậu tố (user_123) khỏi tên', $clean2 === 'Nguyễn Văn A', $clean2);
}

if (function_exists('mask_matchmaking_public_note')) {
    $masked = mask_matchmaking_public_note('Liên hệ 0987654321 hoặc 0912 345 678 hoặc +84 987.654.321');
    check(
        'mask_matchmaking_public_note che SĐT trong ghi chú',
        strpos($masked, '0987654321') === false
            && strpos($masked, '0912 345 678') === false
            && strpos($masked, '987.654.321') === false
            && strpos($masked, '***') !== false,
        $masked
    );
}

// Kiểm tra phản hồi thực tế từ api/matchmaking.php (GET)
$pdo = getDBConnection(false);
check('Kết nối MySQL local sẵn sàng', $pdo instanceof PDO);

if ($pdo instanceof PDO) {
    $uRow = $pdo->query("SELECT id, full_name FROM users WHERE full_name LIKE '%(%' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $uid = $uRow ? (int)$uRow['id'] : 1;
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $postCode = 'KEO-TEST-F06-' . substr(bin2hex(random_bytes(3)), 0, 6);
    $insertedId = 0;

    try {
        $ins = $pdo->prepare("
            INSERT INTO matchmaking_posts (post_code, user_id, team_name, captain_name, phone, pitch_type, match_date, slot_time, skill_level, fee_mode, note, status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open')
        ");
        $ins->execute([
            $postCode,
            $uid,
            'FC Test F06',
            'Đội trưởng (test_user_99)',
            '0987654321',
            7,
            $tomorrow,
            '18:30 - 20:30',
            'all',
            'split_50_50',
            'Gọi gấp 0987654321 hoặc 0912 345 678',
        ]);
        $insertedId = (int)$pdo->lastInsertId();

        $phpBin = 'C:\\laragon\\bin\\php\\php-8.1.10-Win32-vs16-x64\\php.exe';
        $sub = <<<'PHP'
<?php
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_GET['status'] = 'open';
$_GET['limit'] = '50';
chdir(__ROOT__);
require __ROOT__ . '/api/matchmaking.php';
PHP;
        $sub = str_replace('__ROOT__', var_export($root, true), $sub);
        $tmp = tempnam(sys_get_temp_dir(), 'f06_');
        file_put_contents($tmp, $sub);
        $out = [];
        exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out);
        @unlink($tmp);

        $json = json_decode(implode("\n", $out), true);
        $found = null;
        if (is_array($json['data'] ?? null)) {
            foreach ($json['data'] as $row) {
                if (($row['post_code'] ?? '') === $postCode) {
                    $found = $row;
                    break;
                }
            }
        }
        check('API matchmaking GET trả về tin test', is_array($found));
        if (is_array($found)) {
            check('API không trả user_id ra công khai', !array_key_exists('user_id', $found), json_encode(array_keys($found)));
            check('author_fullname không chứa (username)', !preg_match('/\([a-zA-Z0-9_.-]{3,30}\)/', (string)($found['author_fullname'] ?? '')), (string)($found['author_fullname'] ?? ''));
            check('captain_name không chứa (username)', !preg_match('/\([a-zA-Z0-9_.-]{3,30}\)/', (string)($found['captain_name'] ?? '')), (string)($found['captain_name'] ?? ''));
            $noteOut = (string)($found['note'] ?? '');
            check('note công khai đã che SĐT', strpos($noteOut, '0987654321') === false && strpos($noteOut, '0912 345 678') === false && strpos($noteOut, '***') !== false, $noteOut);
        }
    } finally {
        if ($insertedId > 0) {
            $pdo->prepare("DELETE FROM matchmaking_posts WHERE id = ?")->execute([$insertedId]);
        }
    }
}

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
