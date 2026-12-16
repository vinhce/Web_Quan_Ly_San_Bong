<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../partials/breadcrumb.php';

function seo_get_app_base_path(): string {
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (preg_match('#^(.*?)/api/seo_helper\.php$#i', $script, $m)) {
        return rtrim($m[1], '/');
    }
    return '';
}

function seo_inject_base_and_rewrite_links(string $html, bool $useHtmlBase): string {
    $appBase = seo_get_app_base_path();
    if ($appBase !== '') {
        $safeBase = htmlspecialchars($appBase, ENT_QUOTES, 'UTF-8');
        $html = preg_replace('/href="\/(?!\/)/', 'href="' . $safeBase . '/', $html) ?: $html;
    }
    if ($useHtmlBase && !preg_match('/<base\s/i', $html)) {
        $baseHref = htmlspecialchars($appBase . '/html/', ENT_QUOTES, 'UTF-8');
        $html = preg_replace('/(<head\b[^>]*>)/i', "$1\n  <base href=\"{$baseHref}\">", $html, 1) ?: $html;
    }
    return $html;
}

/**
 * Chuẩn hóa base URL từ APP_URL trong .env (không có dấu / ở cuối).
 */
function seo_get_base_url(): string {
    loadEnv();
    $envUrl = trim((string)($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''));
    if ($envUrl !== '') {
        return rtrim($envUrl, '/');
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
        || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
    $scheme = $isHttps ? 'https' : 'http';
    $host = trim((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    if (stripos($host, 'www.') === 0) {
        $host = substr($host, 4);
    }
    return $scheme . '://' . $host;
}

/**
 * Tạo URL chính tắc (canonical) tuyệt đối, thống nhất không có "/" cuối (trừ trang chủ "/").
 */
function seo_canonical_url(string $path = '/'): string {
    $base = seo_get_base_url();
    $clean = '/' . ltrim(trim($path), '/');
    if ($clean !== '/') {
        $clean = rtrim($clean, '/');
    }
    return $base . $clean;
}

/**
 * Tạo thẻ xác minh Google Search Console, Bing Webmaster, Yandex Webmaster từ .env.
 */
function seo_get_verification_meta_tags(): string {
    loadEnv();
    $tags = [];
    $map = [
        'GOOGLE_SITE_VERIFICATION' => 'google-site-verification',
        'BING_SITE_VERIFICATION'   => 'msvalidate.01',
        'YANDEX_SITE_VERIFICATION' => 'yandex-verification',
    ];
    foreach ($map as $envKey => $metaName) {
        $val = trim((string)($_ENV[$envKey] ?? getenv($envKey) ?: ''));
        if ($val !== '') {
            $tags[] = '  <meta name="' . $metaName . '" content="' . htmlspecialchars($val, ENT_QUOTES, 'UTF-8') . '">';
        }
    }
    return implode("\n", $tags);
}

/**
 * Xây dựng khối thẻ SEO chèn vào <head> trước </head>.
 */
function seo_build_head_additions(array $meta): string {
    $parts = [];
    if (!empty($meta['noindex'])) {
        if (empty($meta['has_robots_meta'])) {
            $parts[] = '  <meta name="robots" content="noindex, nofollow">';
        }
        return implode("\n", $parts);
    }

    if (!empty($meta['canonical']) && empty($meta['has_canonical'])) {
        $parts[] = '  <link rel="canonical" href="' . htmlspecialchars((string)$meta['canonical'], ENT_QUOTES, 'UTF-8') . '">';
    }

    if (!empty($meta['json_ld'])) {
        $parts[] = '  ' . (string)$meta['json_ld'];
    }

    $verifyTags = seo_get_verification_meta_tags();
    if ($verifyTags !== '') {
        $parts[] = $verifyTags;
    }

    return implode("\n", $parts);
}

function seo_normalize_pitch_type($raw): string {
    $val = trim((string)$raw);
    return in_array($val, ['5', '7', '11'], true) ? $val : '';
}

function seo_fields_url_with_type(string $type = ''): string {
    return $type !== '' ? '/fields?type=' . rawurlencode($type) : '/fields';
}

function seo_build_breadcrumbs(string $pageKey, array $ctx = []): array {
    $pitch = isset($ctx['pitch']) && is_array($ctx['pitch']) ? $ctx['pitch'] : null;
    $queryType = seo_normalize_pitch_type($_GET['type'] ?? '');
    $pitchType = seo_normalize_pitch_type($pitch['type'] ?? '');
    $effectiveType = $queryType !== '' ? $queryType : $pitchType;

    switch ($pageKey) {
        case 'home':
            return [];

        case 'fields':
            if ($queryType !== '') {
                return [
                    ['label' => 'Trang chủ', 'url' => '/'],
                    ['label' => 'Danh sách sân', 'url' => '/fields'],
                    ['label' => "Sân {$queryType} người", 'url' => null],
                ];
            }
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Danh sách sân', 'url' => null],
            ];

        case 'field-detail':
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Danh sách sân', 'url' => seo_fields_url_with_type($effectiveType)],
                ['label' => (string)($pitch['name'] ?? 'Chi tiết sân'), 'url' => null, 'id' => 'breadcrumb-pitch-name'],
            ];

        case 'booking':
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Đặt sân', 'url' => null],
            ];

        case 'checkout':
            if ($pitch !== null && !empty($pitch['id'])) {
                $qType = $effectiveType !== '' ? '&type=' . rawurlencode($effectiveType) : '';
                return [
                    ['label' => 'Trang chủ', 'url' => '/'],
                    ['label' => 'Danh sách sân', 'url' => seo_fields_url_with_type($effectiveType)],
                    ['label' => (string)($pitch['name'] ?? 'Chi tiết sân'), 'url' => '/field-detail?id=' . rawurlencode((string)$pitch['id']) . $qType],
                    ['label' => 'Đặt sân', 'url' => '/booking?pitchId=' . rawurlencode((string)$pitch['id']) . $qType],
                    ['label' => 'Thanh toán', 'url' => null],
                ];
            }
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Danh sách sân', 'url' => seo_fields_url_with_type($effectiveType)],
                ['label' => 'Đặt sân', 'url' => '/booking'],
                ['label' => 'Thanh toán', 'url' => null],
            ];

        case 'matchmaking':
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Ghép kèo & Tìm đối', 'url' => null],
            ];

        case 'history':
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Lịch sử đặt sân', 'url' => null],
            ];

        case 'success':
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Lịch sử đặt sân', 'url' => '/history'],
                ['label' => 'Vé điện tử', 'url' => null],
            ];

        case 'login':
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Đăng nhập', 'url' => null],
            ];

        case 'forgot-password':
            return [
                ['label' => 'Trang chủ', 'url' => '/'],
                ['label' => 'Đăng nhập', 'url' => '/login'],
                ['label' => 'Quên mật khẩu', 'url' => null],
            ];

        default:
            return [];
    }
}

/**
 * Kiểm tra sân công khai cho trang chi tiết sân: trả về 200 (hợp lệ), 410 (sân ẩn) hoặc 404 (không tồn tại).
 */
function seo_resolve_pitch_for_detail(?PDO $pdo, string $pitchId): array {
    $pitchId = strtoupper(trim($pitchId));
    if ($pitchId === '' || !preg_match('/^[A-Z0-9][A-Z0-9\-_]{1,19}$/', $pitchId)) {
        return ['http_status' => 404, 'pitch' => null];
    }

    if ($pdo !== null) {
        try {
            $stmt = $pdo->prepare('SELECT id, name, type, type_name, status, description, base_price, created_at FROM pitches WHERE id = ? LIMIT 1');
            $stmt->execute([$pitchId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return ['http_status' => 404, 'pitch' => null];
            }
            if (($row['status'] ?? '') === 'Ẩn') {
                return ['http_status' => 410, 'pitch' => null];
            }
            return ['http_status' => 200, 'pitch' => $row];
        } catch (Throwable $e) {
            error_log('[SEO PITCH LOOKUP WARN] ' . $e->getMessage());
        }
    }

    // Fallback khi chạy không có MySQL: kiểm tra theo data/data.json
    $jsonFile = dirname(__DIR__) . '/data/data.json';
    if (is_file($jsonFile)) {
        $decoded = json_decode((string)file_get_contents($jsonFile), true);
        if (is_array($decoded) && !empty($decoded['pitches']) && is_array($decoded['pitches'])) {
            foreach ($decoded['pitches'] as $p) {
                if (strtoupper((string)($p['id'] ?? '')) === $pitchId) {
                    if (($p['status'] ?? '') === 'Ẩn') {
                        return ['http_status' => 410, 'pitch' => null];
                    }
                    return ['http_status' => 200, 'pitch' => $p];
                }
            }
        }
    }

    return ['http_status' => 404, 'pitch' => null];
}

/**
 * Phục vụ HTML sạch kèm header X-Robots-Tag, canonical động, thẻ xác minh và 404/410 thật.
 */
function seo_serve_page(string $pageKey): void {
    $rootDir = dirname(__DIR__);
    $publicRoutes = [
        'home'         => ['file' => $rootDir . '/index.html', 'path' => '/'],
        'fields'       => ['file' => $rootDir . '/html/fields.html', 'path' => '/fields'],
        'booking'      => ['file' => $rootDir . '/html/booking.html', 'path' => '/booking'],
        'matchmaking'  => ['file' => $rootDir . '/html/matchmaking.html', 'path' => '/matchmaking'],
        'field-detail' => ['file' => $rootDir . '/html/field-detail.html', 'path' => '/field-detail'],
    ];
    $privateRoutes = [
        'login'           => $rootDir . '/html/login.html',
        'forgot-password' => $rootDir . '/html/forgot-password.html',
        'checkout'        => $rootDir . '/html/checkout.html',
        'success'         => $rootDir . '/html/success.html',
        'history'         => $rootDir . '/html/history.html',
    ];

    if (!headers_sent()) {
        @header_remove('X-Powered-By');
        header('Content-Type: text/html; charset=UTF-8');
        // Tự động xóa LiteSpeed Cache khi index.html vừa được cập nhật sau đợt deploy mới
        $idxMtime = @filemtime($rootDir . '/index.html') ?: 0;
        $lsPurgeMarker = $rootDir . '/logs/.lscache_purged_mtime';
        if ($idxMtime > 0 && trim((string)@file_get_contents($lsPurgeMarker)) !== (string)$idxMtime) {
            header('X-LiteSpeed-Purge: *');
            @file_put_contents($lsPurgeMarker, (string)$idxMtime);
        }
        if (isset($publicRoutes[$pageKey])) {
            header('Cache-Control: public, max-age=60, s-maxage=60, stale-while-revalidate=120');
            header('X-LiteSpeed-Cache-Control: public, max-age=60');
        } else {
            header('Cache-Control: private, no-cache, no-store, must-revalidate, max-age=0');
            header('X-LiteSpeed-Cache-Control: no-cache');
            header('Pragma: no-cache');
            header('Expires: 0');
        }
    }

    $sendNotFound = static function (int $status = 404) use ($rootDir): void {
        http_response_code($status);
        if (!headers_sent()) {
            header('Cache-Control: private, no-cache, no-store, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('Expires: 0');
            header('X-Robots-Tag: noindex, nofollow');
        }
        $file404 = $rootDir . '/html/404.html';
        if (is_file($file404)) {
            $html404 = (string)file_get_contents($file404);
            echo seo_inject_base_and_rewrite_links($html404, true);
        } else {
            echo '<!DOCTYPE html><html lang="vi"><head><meta charset="UTF-8"><meta name="robots" content="noindex, nofollow"><title>404 Không tìm thấy trang</title></head><body><h1>404 Không tìm thấy trang</h1></body></html>';
        }
    };

    if (isset($privateRoutes[$pageKey])) {
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
        }
        $filePath = $privateRoutes[$pageKey];
        if (!is_file($filePath)) {
            $sendNotFound(404);
            return;
        }
        $pitchCtx = null;
        if ($pageKey === 'checkout') {
            $reqPitchId = trim((string)($_GET['pitchId'] ?? $_GET['pitch'] ?? $_GET['id'] ?? ''));
            if ($reqPitchId !== '') {
                $resolved = seo_resolve_pitch_for_detail(getDBConnection(false), $reqPitchId);
                if ((int)$resolved['http_status'] === 200 && !empty($resolved['pitch'])) {
                    $pitchCtx = $resolved['pitch'];
                }
            }
        }
        $crumbs = seo_build_breadcrumbs($pageKey, ['pitch' => $pitchCtx]);
        $breadcrumbHtml = render_breadcrumb_html($crumbs);
        $html = (string)file_get_contents($filePath);
        if (strpos($html, '<!-- SEO_BREADCRUMB -->') !== false) {
            $html = str_replace('<!-- SEO_BREADCRUMB -->', $breadcrumbHtml, $html);
        }
        $add = seo_build_head_additions([
            'noindex'         => true,
            'has_robots_meta' => (stripos($html, 'name="robots"') !== false),
        ]);
        if ($add !== '') {
            $html = preg_replace('/<\/head>/i', $add . "\n</head>", $html, 1) ?: $html;
        }
        $html = seo_inject_base_and_rewrite_links($html, true);
        echo $html;
        return;
    }

    if (!isset($publicRoutes[$pageKey])) {
        $sendNotFound(404);
        return;
    }

    $route = $publicRoutes[$pageKey];
    $canonical = seo_canonical_url($route['path']);
    $pitchCtx = null;

    if ($pageKey === 'field-detail') {
        $pdo = getDBConnection(false);
        $pitchId = trim((string)($_GET['id'] ?? $_GET['pitchId'] ?? ''));
        $resolved = seo_resolve_pitch_for_detail($pdo, $pitchId);
        if ((int)$resolved['http_status'] !== 200 || empty($resolved['pitch'])) {
            $sendNotFound((int)$resolved['http_status']);
            return;
        }
        $pitchCtx = $resolved['pitch'];
        $canonical .= '?id=' . rawurlencode((string)$pitchCtx['id']);
    } elseif ($pageKey === 'booking') {
        $reqPitchId = trim((string)($_GET['pitchId'] ?? $_GET['pitch'] ?? $_GET['id'] ?? ''));
        if ($reqPitchId !== '') {
            $resolved = seo_resolve_pitch_for_detail(getDBConnection(false), $reqPitchId);
            if ((int)$resolved['http_status'] === 200 && !empty($resolved['pitch'])) {
                $pitchCtx = $resolved['pitch'];
            }
        }
    }

    if (!is_file($route['file'])) {
        $sendNotFound(404);
        return;
    }

    $crumbs = seo_build_breadcrumbs($pageKey, ['pitch' => $pitchCtx]);
    $breadcrumbHtml = render_breadcrumb_html($crumbs);
    $jsonLd = ($pageKey === 'field-detail')
        ? render_breadcrumb_jsonld($crumbs, seo_get_base_url(), $canonical)
        : '';

    $html = (string)file_get_contents($route['file']);
    if ($pageKey !== 'home' && strpos($html, '<!-- SEO_BREADCRUMB -->') !== false) {
        $html = str_replace('<!-- SEO_BREADCRUMB -->', $breadcrumbHtml, $html);
    }
    $add = seo_build_head_additions([
        'noindex'       => false,
        'canonical'     => $canonical,
        'has_canonical' => (stripos($html, 'rel="canonical"') !== false),
        'json_ld'       => $jsonLd,
    ]);
    if ($add !== '') {
        $html = preg_replace('/<\/head>/i', $add . "\n</head>", $html, 1) ?: $html;
    }
    $html = seo_inject_base_and_rewrite_links($html, $pageKey !== 'home');
    echo $html;
}

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath(__FILE__) === realpath((string)$_SERVER['SCRIPT_FILENAME'])) {
    if (isset($_GET['seo_page'])) {
        seo_serve_page((string)$_GET['seo_page']);
    } else {
        http_response_code(404);
        header('X-Robots-Tag: noindex, nofollow');
    }
    exit;
}
