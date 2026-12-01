<?php
declare(strict_types=1);

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/api/seo_helper.php';

if (!headers_sent()) {
    @header_remove('X-Powered-By');
    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: public, max-age=3600');
}

function sitemap_format_date(?string $rawDatetime, string $fallbackFile): string {
    if ($rawDatetime !== null && trim($rawDatetime) !== '') {
        $ts = strtotime($rawDatetime);
        if ($ts !== false && $ts > 0) {
            return date('Y-m-d', $ts);
        }
    }
    $mtime = is_file($fallbackFile) ? @filemtime($fallbackFile) : false;
    return ($mtime !== false && $mtime > 0) ? date('Y-m-d', $mtime) : '2026-11-24';
}

$pdo = getDBConnection(false);

$settingsUpdatedAt = null;
$pitchesUpdatedAt = null;
$matchmakingUpdatedAt = null;
$publicPitches = [];

if ($pdo !== null) {
    try {
        $sVal = $pdo->query('SELECT MAX(updated_at) FROM settings')->fetchColumn();
        if (is_string($sVal) && $sVal !== '') {
            $settingsUpdatedAt = $sVal;
        }
    } catch (Throwable $e) {}

    try {
        $pStmt = $pdo->query("SELECT id, created_at FROM pitches WHERE status != 'Ẩn' ORDER BY type ASC, id ASC");
        if ($pStmt) {
            $publicPitches = $pStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $pMax = $pdo->query("SELECT MAX(created_at) FROM pitches WHERE status != 'Ẩn'")->fetchColumn();
        if (is_string($pMax) && $pMax !== '') {
            $pitchesUpdatedAt = $pMax;
        }
    } catch (Throwable $e) {}

    try {
        $mVal = $pdo->query('SELECT MAX(created_at) FROM matchmaking_posts')->fetchColumn();
        if (is_string($mVal) && $mVal !== '') {
            $matchmakingUpdatedAt = $mVal;
        }
    } catch (Throwable $e) {}
}

$urls = [
    [
        'loc'        => seo_canonical_url('/'),
        'lastmod'    => sitemap_format_date($settingsUpdatedAt, __DIR__ . '/index.html'),
        'changefreq' => 'daily',
        'priority'   => '1.0',
    ],
    [
        'loc'        => seo_canonical_url('/fields'),
        'lastmod'    => sitemap_format_date($pitchesUpdatedAt, __DIR__ . '/html/fields.html'),
        'changefreq' => 'daily',
        'priority'   => '0.9',
    ],
    [
        'loc'        => seo_canonical_url('/booking'),
        'lastmod'    => sitemap_format_date($settingsUpdatedAt, __DIR__ . '/html/booking.html'),
        'changefreq' => 'daily',
        'priority'   => '0.9',
    ],
    [
        'loc'        => seo_canonical_url('/matchmaking'),
        'lastmod'    => sitemap_format_date($matchmakingUpdatedAt, __DIR__ . '/html/matchmaking.html'),
        'changefreq' => 'daily',
        'priority'   => '0.8',
    ],
];

if (!empty($publicPitches)) {
    foreach ($publicPitches as $pitch) {
        $pid = trim((string)($pitch['id'] ?? ''));
        if ($pid === '') {
            continue;
        }
        $urls[] = [
            'loc'        => seo_canonical_url('/field-detail') . '?id=' . rawurlencode($pid),
            'lastmod'    => sitemap_format_date((string)($pitch['created_at'] ?? ''), __DIR__ . '/html/field-detail.html'),
            'changefreq' => 'weekly',
            'priority'   => '0.8',
        ];
    }
} else {
    $jsonFile = __DIR__ . '/data/data.json';
    if (is_file($jsonFile)) {
        $decoded = json_decode((string)file_get_contents($jsonFile), true);
        if (is_array($decoded) && !empty($decoded['pitches']) && is_array($decoded['pitches'])) {
            foreach ($decoded['pitches'] as $pitch) {
                $pid = trim((string)($pitch['id'] ?? ''));
                $status = (string)($pitch['status'] ?? 'Hoạt động');
                if ($pid === '' || $status === 'Ẩn') {
                    continue;
                }
                $urls[] = [
                    'loc'        => seo_canonical_url('/field-detail') . '?id=' . rawurlencode($pid),
                    'lastmod'    => sitemap_format_date(null, $jsonFile),
                    'changefreq' => 'weekly',
                    'priority'   => '0.8',
                ];
            }
        }
    }
}

echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
foreach ($urls as $item) {
    echo "  <url>\n";
    echo '    <loc>' . htmlspecialchars((string)$item['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc>\n";
    echo '    <lastmod>' . htmlspecialchars((string)$item['lastmod'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</lastmod>\n";
    echo '    <changefreq>' . htmlspecialchars((string)$item['changefreq'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</changefreq>\n";
    echo '    <priority>' . htmlspecialchars((string)$item['priority'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</priority>\n";
    echo "  </url>\n";
}
echo "</urlset>\n";
