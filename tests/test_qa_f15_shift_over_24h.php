<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

define('SANBONG_ADMIN_ROUTER', true);
require_once $root . '/api/security_helper.php';
require_once $root . '/api/services/admin_shifts.php';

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

$w10 = shift_compute_warn_level(date('Y-m-d H:i:s', time() - 10 * 3600));
$w13 = shift_compute_warn_level(date('Y-m-d H:i:s', time() - 13 * 3600));
$w18 = shift_compute_warn_level(date('Y-m-d H:i:s', time() - 18 * 3600));
$w25 = shift_compute_warn_level(date('Y-m-d H:i:s', time() - 25 * 3600));

check('warn_level giữ tương thích 12h=warning, 16h=danger', $w13['warn_level'] === 'warning' && $w18['warn_level'] === 'danger' && $w25['warn_level'] === 'danger');
check('10h có is_over_24h === false', array_key_exists('is_over_24h', $w10) && $w10['is_over_24h'] === false, json_encode($w10));
check('25h có is_over_24h === true', array_key_exists('is_over_24h', $w25) && $w25['is_over_24h'] === true, json_encode($w25));

$shiftsPhp = (string)file_get_contents($root . '/api/services/admin_shifts.php');
check('open_shift kiểm tra quá 24 giờ và nhắc chốt ca trước khi mở ca mới', strpos($shiftsPhp, 'quá 24 giờ') !== false);

$shiftsJs = (string)file_get_contents($root . '/js/admin_shifts.js');
check('admin_shifts.js hiển thị cảnh báo quá 24 giờ chưa chốt', strpos($shiftsJs, 'is_over_24h') !== false && strpos($shiftsJs, '24 giờ') !== false);
check('admin_shifts.js đổi màu đỏ #shift-nav-status-dot khi quá 24 giờ', strpos($shiftsJs, 'bg-rose-600') !== false);

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
