<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string)$_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(403);
    exit;
}

/**
 * Render semantic breadcrumb HTML from a controller-provided crumbs array.
 * Each item: ['label' => string, 'url' => ?string, 'id' => ?string].
 * Separator (›) is rendered exclusively via CSS ::before.
 */
function render_breadcrumb_html(array $crumbs, array $options = []): string {
    $count = count($crumbs);
    if ($count <= 1) {
        return '';
    }

    $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $itemsHtml = [];

    foreach (array_values($crumbs) as $idx => $crumb) {
        $label = trim((string)($crumb['label'] ?? ''));
        if ($label === '') {
            continue;
        }
        $isLast = ($idx === $count - 1);
        $isMid = ($idx > 0 && !$isLast);
        $url = isset($crumb['url']) && $crumb['url'] !== null && trim((string)$crumb['url']) !== ''
            ? trim((string)$crumb['url'])
            : null;
        $idAttr = !empty($crumb['id']) ? ' id="' . $esc((string)$crumb['id']) . '"' : '';
        $liClass = 'sb-breadcrumb-item' . ($isMid ? ' sb-breadcrumb-mid' : '');

        if ($url !== null && !$isLast) {
            $safeUrl = $esc($url);
            $safeLabel = $esc($label);
            $inner = '<a class="sb-breadcrumb-link" href="' . $safeUrl . '" title="' . $safeLabel . '" aria-label="' . $safeLabel . '">'
                . '<span class="sb-breadcrumb-text">' . $safeLabel . '</span>'
                . '</a>';
        } else {
            $safeLabel = $esc($label);
            $inner = '<span class="sb-breadcrumb-current"' . $idAttr . ' aria-current="page" title="' . $safeLabel . '">'
                . $safeLabel
                . '</span>';
        }

        $itemsHtml[] = '<li class="' . $liClass . '">' . $inner . '</li>';
    }

    if (count($itemsHtml) <= 1) {
        return '';
    }

    return '<nav class="sb-breadcrumb" aria-label="Breadcrumb" data-crumb-count="' . count($itemsHtml) . '">'
        . '<ol class="sb-breadcrumb-list">'
        . implode('', $itemsHtml)
        . '</ol>'
        . '</nav>';
}

/**
 * Render schema.org BreadcrumbList JSON-LD matching the rendered crumbs.
 */
function render_breadcrumb_jsonld(array $crumbs, string $baseUrl, string $currentAbsoluteUrl = ''): string {
    $count = count($crumbs);
    if ($count < 2) {
        return '';
    }

    $base = rtrim(trim($baseUrl), '/');
    $listItems = [];
    $pos = 1;

    foreach (array_values($crumbs) as $idx => $crumb) {
        $label = trim((string)($crumb['label'] ?? ''));
        if ($label === '') {
            continue;
        }
        $isLast = ($idx === $count - 1);
        $rawUrl = isset($crumb['url']) && $crumb['url'] !== null ? trim((string)$crumb['url']) : '';

        $entry = [
            '@type'    => 'ListItem',
            'position' => $pos++,
            'name'     => $label,
        ];

        if ($rawUrl !== '') {
            if (preg_match('/^https?:\/\//i', $rawUrl)) {
                $entry['item'] = $rawUrl;
            } elseif ($rawUrl === '/') {
                $entry['item'] = $base . '/';
            } else {
                $entry['item'] = $base . '/' . ltrim($rawUrl, '/');
            }
        } elseif ($isLast && $currentAbsoluteUrl !== '') {
            $entry['item'] = $currentAbsoluteUrl;
        }

        $listItems[] = $entry;
    }

    if (count($listItems) < 2) {
        return '';
    }

    $payload = [
        '@context'        => 'https://schema.org',
        '@type'           => 'BreadcrumbList',
        'itemListElement' => $listItems,
    ];

    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    if ($json === false) {
        return '';
    }

    return '<script type="application/ld+json">' . $json . '</script>';
}
