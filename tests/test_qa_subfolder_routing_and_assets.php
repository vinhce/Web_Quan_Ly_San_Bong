<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__);
chdir($root);

require_once $root . '/api/seo_helper.php';

$passed = 0;
$failed = 0;

function check(string $name, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  [PASS] {$name}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "  [FAIL] {$name}" . ($detail !== '' ? " - {$detail})" : '') . PHP_EOL;
    }
}

check('Hàm seo_get_app_base_path() tồn tại', function_exists('seo_get_app_base_path'));

if (function_exists('seo_get_app_base_path')) {
    $_SERVER['SCRIPT_NAME'] = '/Quan_Ly_San_Bong/api/seo_helper.php';
    check('seo_get_app_base_path() trả "/Quan_Ly_San_Bong" khi chạy ở subfolder',
        seo_get_app_base_path() === '/Quan_Ly_San_Bong',
        seo_get_app_base_path()
    );

    ob_start();
    seo_serve_page('booking');
    $bookingSubHtml = (string)ob_get_clean();
    $basePos = strpos($bookingSubHtml, '<base href="/Quan_Ly_San_Bong/html/">');
    $cssPos = strpos($bookingSubHtml, 'site.min.css');
    check('Subfolder /booking chèn tĩnh <base href="/Quan_Ly_San_Bong/html/"> TRƯỚC site.min.css',
        $basePos !== false && $cssPos !== false && $basePos < $cssPos
    );
    check('Subfolder /booking viết lại href="/fields" thành href="/Quan_Ly_San_Bong/fields"',
        strpos($bookingSubHtml, 'href="/Quan_Ly_San_Bong/fields"') !== false &&
        strpos($bookingSubHtml, 'href="/fields"') === false
    );

    $_SERVER['SCRIPT_NAME'] = '/api/seo_helper.php';
    check('seo_get_app_base_path() trả "" khi chạy ở root domain',
        seo_get_app_base_path() === '',
        seo_get_app_base_path()
    );

    ob_start();
    seo_serve_page('booking');
    $bookingRootHtml = (string)ob_get_clean();
    $rootBasePos = strpos($bookingRootHtml, '<base href="/html/">');
    $rootCssPos = strpos($bookingRootHtml, 'site.min.css');
    check('Root /booking chèn tĩnh <base href="/html/"> TRƯỚC site.min.css và giữ href="/fields"',
        $rootBasePos !== false && $rootCssPos !== false && $rootBasePos < $rootCssPos &&
        strpos($bookingRootHtml, 'href="/fields"') !== false
    );
}

echo "SUMMARY: passed={$passed} failed={$failed}\n";
exit($failed > 0 ? 1 : 0);
