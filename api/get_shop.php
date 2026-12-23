<?php
// api/get_shop.php - Public Storefront & Portfolio Data Fetcher v2

ini_set('display_errors', 0);
error_reporting(0);

try {
    require_once __DIR__ . '/bootstrap.php';
    set_cors_headers(['GET', 'OPTIONS']);
    $pdo = get_pdo();

    // --- Input Validation (shop_id, slug, or custom_domain) ---
    $shopId = 0;

    if (isset($_GET['shop_id']) && filter_var($_GET['shop_id'], FILTER_VALIDATE_INT) && (int) $_GET['shop_id'] > 0) {
        $shopId = (int) $_GET['shop_id'];
    } elseif (!empty($_GET['slug'])) {
        $slug = strtolower(trim($_GET['slug']));
        $stmt = $pdo->prepare("SELECT shop_id FROM shops WHERE slug = ? LIMIT 1");
        $stmt->execute([$slug]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($found) {
            $shopId = (int) $found['shop_id'];
        } else {
            json_error("Shop not found for this subdomain.", 404);
        }
    } elseif (!empty($_GET['domain'])) {
        $domain = strtolower(trim($_GET['domain']));
        $stmt = $pdo->prepare("SELECT shop_id FROM shops WHERE custom_domain = ? LIMIT 1");
        $stmt->execute([$domain]);
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($found) {
            $shopId = (int) $found['shop_id'];
        } else {
            json_error("Shop not found for this domain.", 404);
        }
    } else {
        json_error("A valid shop_id, slug, or domain is required.", 400);
    }

    $authUser = optional_auth();
    $userId = $authUser ? (int) $authUser['user_id'] : 0;

    // Track analytics view (Safeguarded)
    if (!empty($_SERVER['HTTP_REFERER']) || true) {
        try {
            $pdo->prepare("INSERT INTO analytics_events (shop_id, event_type, session_key) VALUES (?,?,?)")
                ->execute([$shopId, 'view', session_id() ?: 'anon_' . substr(md5($_SERVER['REMOTE_ADDR'] ?? ''), 0, 8)]);
        } catch (Throwable $e) {
        }
    }

    // Auto-check subscription expiration
    if (function_exists('check_shop_subscription_status')) {
        check_shop_subscription_status($shopId);
    }

    // --- Fetch Shop Details ---
    $shopStmt = $pdo->prepare("
        SELECT user_id, name, slug, description, logo_url, banner_url, mode, whatsapp_phone, currency_code,
               tax_rate, shipping_fee, google_analytics_id, fb_pixel_id, tiktok_pixel_id, gtm_id,
               custom_domain, custom_domain_status, bio, showcase_images_json, social_links_json, simple_portfolio,
               theme, portfolio_theme, portfolio_layout_json, currency, primary_color, font_family, tagline, seo_title, seo_description,
               whatsapp_number, is_active, is_verified, user_country, feclespay_enabled,
               crypto_payout_coin, crypto_payout_network, crypto_payout_address,
               available_balance, escrow_balance,
               avg_response_time_hours, completion_rate, avg_rating,
               subscription_status, subscription_expires_at
        FROM shops WHERE shop_id = ?
    ");
    $shopStmt->execute([$shopId]);
    $shopDetails = $shopStmt->fetch(PDO::FETCH_ASSOC);

    if (!$shopDetails) {
        json_error("Shop not found.", 404);
    }
    if (!$shopDetails['is_active']) {
        json_error("This shop is currently unavailable.", 403);
    }

    // --- Subscription Enforcement (Fixed: Sorted by subscription_id DESC) ---
    $subStmt = $pdo->prepare("SELECT status FROM shop_subscriptions WHERE shop_id = ? ORDER BY subscription_id DESC LIMIT 1");
    $subStmt->execute([$shopId]);
    $sub = $subStmt->fetch(PDO::FETCH_ASSOC);
    if ($sub && in_array($sub['status'], ['expired', 'past_due', 'canceled'])) {
        json_error("This shop is temporarily suspended due to billing issues.", 403);
    }

    $ownerUserId = (int)($shopDetails['user_id'] ?? 0);
    $isOwner = ($userId > 0 && $userId === $ownerUserId);
    if (!$isOwner) {
        unset($shopDetails['available_balance'], $shopDetails['escrow_balance'], $shopDetails['crypto_payout_address'], $shopDetails['user_id']);
    } else {
        unset($shopDetails['user_id']);
    }
    $shopDetails['showcase_images'] = json_decode($shopDetails['showcase_images_json'] ?? '[]', true);
    $shopDetails['social_links'] = json_decode($shopDetails['social_links_json'] ?? '{}', true);
    $shopDetails['shop_id'] = $shopId;

    // --- Fetch Promotion Banners ---
    $bannerStmt = $pdo->prepare("
        SELECT * FROM promotion_banners 
        WHERE shop_id = ? AND is_active = 1 
          AND (starts_at IS NULL OR starts_at <= NOW()) 
          AND (ends_at IS NULL OR ends_at >= NOW())
        ORDER BY sort_order ASC
    ");
    $bannerStmt->execute([$shopId]);
    $banners = $bannerStmt->fetchAll(PDO::FETCH_ASSOC);

    // --- Fetch Categories ---
    $catStmt = $pdo->prepare("SELECT category_id, name, icon FROM categories WHERE shop_id = ? ORDER BY sort_order ASC, name ASC");
    $catStmt->execute([$shopId]);
    $categories = $catStmt->fetchAll(PDO::FETCH_ASSOC);

    // --- Fetch Products ---
    $params = ['shop_id' => $shopId];
    $sql = "
        SELECT p.product_id, p.title, p.description, p.price, p.compare_price, p.stock_quantity,
               p.product_type, p.service_tiers_json, p.is_featured, p.is_digital, p.category_id,
               p.tags, p.variants_json, p.view_count,
               (SELECT media_url FROM product_media pm WHERE pm.product_id = p.product_id ORDER BY pm.sort_order ASC LIMIT 1) as image_url,
               (SELECT JSON_ARRAYAGG(JSON_OBJECT('url', pm2.media_url, 'type', pm2.media_type)) 
                FROM product_media pm2 WHERE pm2.product_id = p.product_id ORDER BY pm2.sort_order ASC LIMIT 15) as media_json,
               COALESCE(AVG(pr.rating), 0) as avg_rating,
               COUNT(pr.review_id) as review_count
        FROM products p
        LEFT JOIN product_reviews pr ON pr.product_id = p.product_id
        WHERE p.shop_id = :shop_id AND p.is_active = 1
    ";

    if (!empty($_GET['q'])) {
        $sql .= " AND (p.title LIKE :query OR p.description LIKE :query2 OR p.tags LIKE :query3)";
        $params['query'] = '%' . htmlspecialchars(strip_tags($_GET['q'])) . '%';
        $params['query2'] = $params['query'];
        $params['query3'] = $params['query'];
    }
    if (!empty($_GET['category_id']) && filter_var($_GET['category_id'], FILTER_VALIDATE_INT)) {
        $sql .= " AND p.category_id = :category_id";
        $params['category_id'] = (int) $_GET['category_id'];
    }
    if (!empty($_GET['product_type'])) {
        $sql .= " AND p.product_type = :product_type";
        $params['product_type'] = $_GET['product_type'];
    }
    if (!empty($_GET['featured'])) {
        $sql .= " AND p.is_featured = 1";
    }
    if (!empty($_GET['min_price'])) {
        $sql .= " AND p.price >= :min_price";
        $params['min_price'] = (float) $_GET['min_price'];
    }
    if (!empty($_GET['max_price'])) {
        $sql .= " AND p.price <= :max_price";
        $params['max_price'] = (float) $_GET['max_price'];
    }

    $sql .= " GROUP BY p.product_id";

    // Sorted by newest first securely
    $orderBy = " ORDER BY p.is_featured DESC, p.product_id DESC";
    if (!empty($_GET['sort_by'])) {
        switch ($_GET['sort_by']) {
            case 'price_asc':
                $orderBy = " ORDER BY p.price ASC";
                break;
            case 'price_desc':
                $orderBy = " ORDER BY p.price DESC";
                break;
            case 'rating':
                $orderBy = " ORDER BY avg_rating DESC, review_count DESC";
                break;
            case 'popular':
                $orderBy = " ORDER BY p.view_count DESC";
                break;
            case 'newest':
                $orderBy = " ORDER BY p.product_id DESC";
                break;
        }
    }
    $sql .= $orderBy;

    $limit = min((int) ($_GET['limit'] ?? 50), 100);
    $offset = (int) ($_GET['offset'] ?? 0);
    $sql .= " LIMIT $limit OFFSET $offset";

    $productStmt = $pdo->prepare($sql);
    $productStmt->execute($params);
    $products = $productStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($products as &$p) {
        $p['service_tiers'] = json_decode($p['service_tiers_json'] ?? '{}', true);
        $p['variants'] = json_decode($p['variants_json'] ?? 'null', true);
        $p['media'] = json_decode($p['media_json'] ?? '[]', true);
        $p['avg_rating'] = round((float) $p['avg_rating'], 1);
        $p['review_count'] = (int) $p['review_count'];
    }
    unset($p);

    // --- Fetch Bundles ---
    $bundleStmt = $pdo->prepare("
        SELECT b.*, GROUP_CONCAT(p.title SEPARATOR ', ') as product_names
        FROM bundles b
        LEFT JOIN bundle_products bp ON bp.bundle_id = b.bundle_id
        LEFT JOIN products p ON p.product_id = bp.product_id
        WHERE b.shop_id = ? AND b.is_active = 1
        GROUP BY b.bundle_id
        ORDER BY b.created_at DESC
    ");
    $bundleStmt->execute([$shopId]);
    $bundles = $bundleStmt->fetchAll(PDO::FETCH_ASSOC);

    // --- Fetch Portfolio Items (if portfolio mode) ---
    $portfolioItems = [];
    if ($shopDetails['mode'] === 'portfolio') {
        $portStmt = $pdo->prepare("SELECT * FROM portfolio_items WHERE shop_id = ? AND is_active = 1 ORDER BY sort_order ASC, created_at DESC");
        $portStmt->execute([$shopId]);
        $portfolioItems = $portStmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // --- Fetch Testimonials ---
    $testStmt = $pdo->prepare("SELECT * FROM testimonials WHERE shop_id = ? AND is_active = 1 ORDER BY sort_order ASC LIMIT 10");
    $testStmt->execute([$shopId]);
    $testimonials = $testStmt->fetchAll(PDO::FETCH_ASSOC);

    // --- Wishlist (Safeguarded against schema errors) ---
    $wishlistProductIds = [];
    try {
        $sessionKey = session_id() ?: 'anon';
        $wishStmt = $pdo->prepare("SELECT product_id FROM wishlists WHERE session_key = ?");
        $wishStmt->execute([$sessionKey]);
        $wishlistProductIds = $wishStmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        // Silently ignore wishlist fetching if the table schema hasn't been updated yet
    }

    // --- SEO ---
    $canonicalUrl = !empty($shopDetails['custom_domain'])
        ? 'https://' . $shopDetails['custom_domain']
        : (!empty($shopDetails['slug'])
            ? 'https://gemtrove.shop/@' . $shopDetails['slug']
            : (($shopDetails['mode'] === 'portfolio' ? '/portfolio.html' : '/shop.html') . '?shop=' . $shopId));

    $seo = [
        'title' => $shopDetails['seo_title'] ?: ($shopDetails['name'] . ($shopDetails['mode'] === 'portfolio' ? ' — Portfolio' : ' — Shop')),
        'description' => $shopDetails['seo_description'] ?: substr($shopDetails['description'] ?? '', 0, 160),
        'image' => $shopDetails['logo_url'] ?? '',
        'url' => $canonicalUrl,
    ];

    json_ok([
        'shop_details' => $shopDetails,
        'banners' => $banners,
        'categories' => $categories,
        'products' => $products,
        'bundles' => $bundles,
        'portfolio_items' => $portfolioItems,
        'testimonials' => $testimonials,
        'user_wishlist' => $wishlistProductIds,
        'seo' => $seo,
    ], 'Shop loaded successfully');

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Server error', 'debug' => $e->getMessage()]);
}