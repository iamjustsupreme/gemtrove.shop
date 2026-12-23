<?php
/**
 * Gemtrove - Update Product API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['POST', 'OPTIONS']);

$input      = get_json_input();
$shop_id    = (int)($input['shop_id'] ?? 0);
$product_id = (int)($input['product_id'] ?? 0);

require_shop_access($shop_id);

$title         = trim($input['title'] ?? '');
$description   = trim($input['description'] ?? '');
$price         = (float)($input['price'] ?? 0.00);
$compare_price = !empty($input['compare_price']) ? (float)$input['compare_price'] : null;
$type          = in_array($input['product_type'] ?? '', ['physical', 'digital', 'service']) ? $input['product_type'] : 'physical';
$stock         = (int)($input['stock'] ?? 0);
$sku           = trim($input['sku'] ?? '');
$image_url     = trim($input['image_url'] ?? '');
$digital_url   = trim($input['digital_file_url'] ?? '');
$license_keys  = trim($input['digital_license_keys'] ?? '');
$tiers_json    = !empty($input['service_tiers']) ? (is_string($input['service_tiers']) ? $input['service_tiers'] : json_encode($input['service_tiers'])) : null;
$flash_sale    = trim($input['flash_sale_end'] ?? '');
$seo_title     = trim($input['seo_title'] ?? '');
$seo_desc      = trim($input['seo_description'] ?? '');
$seo_img       = trim($input['seo_image'] ?? '');
$upsell_id     = (int)($input['upsell_product_id'] ?? 0);
$sched_link    = trim($input['scheduling_link'] ?? '');
$discount_pct  = (float)($input['upsell_discount'] ?? 0);

if (!$product_id || !$title || $price < 0) {
    json_error('Product ID, title, and valid price are required.');
}

$pdo = get_pdo();

$stmt = $pdo->prepare("
    UPDATE products 
    SET title = ?, description = ?, price = ?, compare_price = ?, product_type = ?, stock = ?, sku = ?, digital_file_url = ?, digital_license_keys = ?, service_tiers_json = ?, flash_sale_end = ?, seo_title = ?, seo_description = ?, seo_image = ?, scheduling_link = ?
    WHERE product_id = ? AND shop_id = ?
");
$stmt->execute([$title, $description, $price, $compare_price, $type, $stock, $sku, $digital_url, $license_keys, $tiers_json, $flash_sale ?: null, $seo_title, $seo_desc, $seo_img, $sched_link, $product_id, $shop_id]);

if ($upsell_id > 0) {
    $pdo->prepare("DELETE FROM product_upsells WHERE parent_product_id = ?")->execute([$product_id]);
    $pdo->prepare("INSERT INTO product_upsells (parent_product_id, upsell_product_id, discount_percentage) VALUES (?, ?, ?)")->execute([$product_id, $upsell_id, $discount_pct]);
}

if ($image_url) {
    $pdo->prepare("DELETE FROM product_media WHERE product_id = ?")->execute([$product_id]);
    $pdo->prepare("INSERT INTO product_media (product_id, media_url) VALUES (?, ?)")->execute([$product_id, $image_url]);
}

json_ok([], 'Product updated successfully.');