<?php
/**
 * Gemtrove - Update Shop Settings API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['POST', 'OPTIONS']);

$input = get_json_input();
$shop_id = (int)($input['shop_id'] ?? 0);

if (!$shop_id) {
    json_error('Shop ID is required.');
}

$user = require_shop_access($shop_id);
$pdo  = get_pdo();

$fields = [];
$params = [];

$allowed_fields = [
    'name', 'description', 'mode', 'theme', 'currency', 'currency_code', 'primary_color', 'font_family',
    'tagline', 'bio', 'seo_title', 'seo_description', 'whatsapp_number', 'whatsapp_phone',
    'logo_url', 'banner_url', 'custom_domain', 'social_links_json', 'showcase_images_json',
    'tax_rate', 'shipping_fee', 'google_analytics_id', 'fb_pixel_id',
    'tiktok_pixel_id', 'gtm_id', 'featured_product_ids',
    'feclespay_enabled', 'crypto_payout_coin', 'crypto_payout_network', 'crypto_payout_address',
    'portfolio_theme', 'portfolio_layout_json', 'user_country', 'slug', 'simple_portfolio', 'support_enabled'
];

// Enforce NG-only gate for FeclesPay opt-in
if (array_key_exists('feclespay_enabled', $input) && (int)$input['feclespay_enabled'] === 1) {
    $ngOnly = get_platform_setting('feclespay_ng_only', '1') === '1';
    $cStmt = $pdo->prepare("SELECT user_country FROM shops WHERE shop_id = ?");
    $cStmt->execute([$shop_id]);
    $currentCountry = strtoupper(trim($input['user_country'] ?? ($cStmt->fetchColumn() ?: '')));
    if ($ngOnly && $currentCountry !== 'NG') {
        json_error('FeclesPay crypto checkout is currently available only to Nigerian (NG) sellers and freelancers.', 403);
    }
}

foreach ($allowed_fields as $field) {
    if (array_key_exists($field, $input)) {
        $fields[] = "`$field` = ?";
        // special handling for json fields
        if ($field === 'featured_product_ids' || $field === 'social_links_json') {
             $params[] = is_string($input[$field]) ? $input[$field] : json_encode($input[$field]);
        } else {
             $params[] = $input[$field];
        }
    }
}

if (empty($fields)) {
    json_error('No valid fields provided for update.');
}

$params[] = $shop_id;
$sql = "UPDATE shops SET " . implode(', ', $fields) . " WHERE shop_id = ?";
$pdo->prepare($sql)->execute($params);

json_ok([], 'Shop settings updated successfully.');
