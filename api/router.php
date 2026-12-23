<?php
/**
 * Gemtrove - Smart URL Router
 * Routes:
 *   gemtrove.shop/@shopname  -> shop.html (storefront) OR portfolio.html (freelancer)
 *   customdomain.com         -> shop.html / portfolio.html matched via shops.custom_domain
 */
require_once __DIR__ . '/bootstrap.php';

$slug   = strtolower(trim($_GET['slug'] ?? ''));
$domain = strtolower(trim($_GET['domain'] ?? ''));
if ($domain) {
    $domain = preg_replace('/:\d+$/', '', $domain);
    $domain = preg_replace('/^www\./', '', $domain);
}

$shop = null;
try {
    $pdo = get_pdo();
    if ($slug) {
        $stmt = $pdo->prepare("SELECT shop_id, slug, mode, is_active FROM shops WHERE slug = ? LIMIT 1");
        $stmt->execute([$slug]);
        $shop = $stmt->fetch();
    } elseif ($domain) {
        $stmt = $pdo->prepare("SELECT shop_id, slug, mode, is_active FROM shops WHERE custom_domain = ? OR custom_domain = ? LIMIT 1");
        $stmt->execute([$domain, 'www.' . $domain]);
        $shop = $stmt->fetch();
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo 'Service temporarily unavailable.';
    exit;
}

if (!$shop) {
    http_response_code(404);
    header('Content-Type: text/html; charset=UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0"><title>Not Found — Gemtrove</title><style>body{margin:0;background:#000;color:#fff;font-family:Inter,system-ui,sans-serif;display:grid;place-items:center;min-height:100vh;text-align:center;padding:24px}h1{font-size:48px;font-weight:200;margin:0 0 12px}p{color:#a1a1aa;margin:0 0 28px}a{display:inline-block;padding:12px 24px;border-radius:999px;background:#fff;color:#000;text-decoration:none;font-weight:600;font-size:14px}</style></head><body><div><h1>404</h1><p>This Gemtrove storefront or portfolio does not exist.</p><a href="/">Back to Gemtrove</a></div></body></html>';
    exit;
}

$targetFile = ($shop['mode'] === 'portfolio')
    ? dirname(__DIR__) . '/portfolio.html'
    : dirname(__DIR__) . '/shop.html';

// Respect active custom uploaded HTML theme if present
try {
    $ctStmt = $pdo->prepare("SELECT file_path FROM custom_themes WHERE shop_id = ? AND is_active = 1 ORDER BY theme_id DESC LIMIT 1");
    $ctStmt->execute([$shop['shop_id']]);
    $ctPath = $ctStmt->fetchColumn();
    if ($ctPath) {
        $candidate = dirname(__DIR__) . '/' . ltrim($ctPath, '/');
        if (is_file($candidate)) {
            $targetFile = $candidate;
        }
    }
} catch (Throwable $e) {}

if (!is_file($targetFile)) {
    http_response_code(500);
    echo 'Template missing.';
    exit;
}

// Serve the HTML directly with injected slug context so URL stays cleanly at /@shopname
$html = file_get_contents($targetFile);
$inject = '<script>window.__GEMTROVE_SLUG__ = ' . json_encode($shop['slug']) . '; window.__GEMTROVE_SHOP_ID__ = ' . (int)$shop['shop_id'] . '; window.__GEMTROVE_MODE__ = ' . json_encode($shop['mode']) . ';</script>';
if (stripos($html, '</head>') !== false) {
    $html = preg_replace('/<\/head>/i', $inject . "\n</head>", $html, 1);
} else {
    $html = $inject . $html;
}

header('Content-Type: text/html; charset=UTF-8');
echo $html;
