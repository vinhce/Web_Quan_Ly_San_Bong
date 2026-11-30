<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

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

    $verifyTags = seo_get_verification_meta_tags();
    if ($verifyTags !== '') {
        $parts[] = $verifyTags;
    }

    return implode("\n", $parts);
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
        header('Cache-Control: private, no-cache, no-store, must-revalidate, max-age=0');
    }

    $sendNotFound = static function (int $status = 404) use ($rootDir): void {
        http_response_code($status);
        if (!headers_sent()) {
            header('X-Robots-Tag: noindex, nofollow');
        }
        $file404 = $rootDir . '/html/404.html';
        if (is_file($file404)) {
            readfile($file404);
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
        $html = (string)file_get_contents($filePath);
        $add = seo_build_head_additions([
            'noindex'         => true,
            'has_robots_meta' => (stripos($html, 'name="robots"') !== false),
        ]);
        if ($add !== '') {
            $html = preg_replace('/<\/head>/i', $add . "\n</head>", $html, 1) ?: $html;
        }
        echo $html;
        return;
    }

    if (!isset($publicRoutes[$pageKey])) {
        $sendNotFound(404);
        return;
    }

    $route = $publicRoutes[$pageKey];
    $canonical = seo_canonical_url($route['path']);

    if ($pageKey === 'field-detail') {
        $pdo = getDBConnection(false);
        $pitchId = trim((string)($_GET['id'] ?? ''));
        $resolved = seo_resolve_pitch_for_detail($pdo, $pitchId);
        if ((int)$resolved['http_status'] !== 200 || empty($resolved['pitch'])) {
            $sendNotFound((int)$resolved['http_status']);
            return;
        }
        $canonical .= '?id=' . rawurlencode((string)$resolved['pitch']['id']);
    }

    if (!is_file($route['file'])) {
        $sendNotFound(404);
        return;
    }

    $html = (string)file_get_contents($route['file']);
    $add = seo_build_head_additions([
        'noindex'       => false,
        'canonical'     => $canonical,
        'has_canonical' => (stripos($html, 'rel="canonical"') !== false),
    ]);
    if ($add !== '') {
        $html = preg_replace('/<\/head>/i', $add . "\n</head>", $html, 1) ?: $html;
    }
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
