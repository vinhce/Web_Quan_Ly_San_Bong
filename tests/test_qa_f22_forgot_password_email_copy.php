<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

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

$html = (string)file_get_contents($root . '/html/forgot-password.html');
$js = (string)file_get_contents($root . '/js/forgot_password.js');

$forbidden = [
    'Khôi phục qua SMS',
    'Đã gửi SMS',
    'Gửi lại SMS',
    'Gửi mã SMS',
    'qua tin nhắn SMS',
    'tin nhắn <strong>SMS</strong>',
    'qua SMS tới',
    'qua SMS.',
];

foreach ($forbidden as $phrase) {
    check("html/forgot-password.html không chứa '{$phrase}'", stripos($html, $phrase) === false);
    check("js/forgot_password.js không chứa '{$phrase}'", stripos($js, $phrase) === false);
}

check('html/forgot-password.html có thông báo gửi qua Email', stripos($html, 'Email') !== false);
check('js/forgot_password.js có thông báo gửi qua Email', stripos($js, 'Email') !== false);

// Kiểm tra phản hồi JSON từ handle_forgot_password
$phpBin = 'C:\\laragon\\bin\\php\\php-8.1.10-Win32-vs16-x64\\php.exe';
$subScript = <<<'PHP'
<?php
declare(strict_types=1);
$_ENV['TURNSTILE_ENABLED'] = 'false';
putenv('TURNSTILE_ENABLED=false');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '198.51.100.222';
$root = __ROOT__;
require_once $root . '/api/security_helper.php';
require_once $root . '/api/services/forgot_password_service.php';
forgot_password_success_response();
PHP;
$subScript = str_replace('__ROOT__', var_export($root, true), $subScript);
$tmpFile = tempnam(sys_get_temp_dir(), 'f22_');
file_put_contents($tmpFile, $subScript);
$out = [];
$code = 0;
exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($tmpFile) . ' 2>&1', $out, $code);
@unlink($tmpFile);
$raw = implode("\n", $out);
$json = json_decode($raw, true);
$msg = (string)($json['message'] ?? '');

check('API forgot_password_success_response() trả JSON hợp lệ', is_array($json) && !empty($json['success']), $raw);
check('API message nêu gửi qua Email và không nói gửi qua SMS', stripos($msg, 'Email') !== false && stripos($msg, 'qua SMS') === false, $msg);

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
