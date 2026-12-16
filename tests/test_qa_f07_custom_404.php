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

$htaccess = (string)file_get_contents($root . '/.htaccess');

check(
    '.htaccess có RewriteCond !-f và !-d trỏ về api/seo_helper.php?seo_page=404 [L]',
    preg_match('/RewriteCond\s+%\{REQUEST_FILENAME\}\s+!-f\s+RewriteCond\s+%\{REQUEST_FILENAME\}\s+!-d\s+RewriteRule\s+\.\s+api\/seo_helper\.php\?seo_page=404\s+\[L\]/s', $htaccess) === 1
);

$phpBin = 'C:\\laragon\\bin\\php\\php-8.1.10-Win32-vs16-x64\\php.exe';
$sub = <<<'PHP'
<?php
$_GET['seo_page'] = '404';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'fxzioyr.id.vn';
chdir(__ROOT__);
require_once __ROOT__ . '/api/seo_helper.php';
register_shutdown_function(static function (): void {
    echo "\n__HTTP_STATUS__:" . (int)http_response_code() . "\n";
});
seo_serve_page('404');
PHP;
$sub = str_replace('__ROOT__', var_export($root, true), $sub);
$tmp = tempnam(sys_get_temp_dir(), 'f07_');
file_put_contents($tmp, $sub);
$out = [];
exec(escapeshellarg($phpBin) . ' ' . escapeshellarg($tmp) . ' 2>&1', $out);
@unlink($tmp);
$raw = implode("\n", $out);

$httpStatus = 0;
if (preg_match('/__HTTP_STATUS__:(\d+)/', $raw, $m)) {
    $httpStatus = (int)$m[1];
}

check('seo_serve_page("404") trả HTTP status 404', $httpStatus === 404, "HTTP={$httpStatus}");
check('seo_serve_page("404") xuất nội dung html/404.html', strpos($raw, '<title>Không tìm thấy trang – Sân Bóng Pro</title>') !== false);

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
