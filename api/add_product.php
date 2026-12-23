<?php
/**
 * Gemtrove - Add Product API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['POST', 'OPTIONS']);

$input   = get_json_input();
$shop_id = (int)($input['shop_id'] ?? 0);
require_shop_access($shop_id);

$title         = trim($input['title'] ?? '');
$description   = trim($input['description'] ?? '');
$price         = (float)($input['price'] ?? 0.00);
$compare_price = !empty($input['compare_price']) ? (float)$input['compare_price'] : null;
$stock         = isset($input['stock_quantity']) ? (int)$input['stock_quantity'] : null;
$is_digital    = !empty($input['is_digital']) ? 1 : 0;
$digital_url   = trim($input['digital_file_url'] ?? '');
$variants_json = !empty($input['variants_json']) ? (is_string($input['variants_json']) ? $input['variants_json'] : json_encode($input['variants_json'])) : null;
$tags          = trim($input['tags'] ?? '');
$image_url     = trim($input['image_url'] ?? '');
$cat_id        = !empty($input['category_id']) ? (int)$input['category_id'] : null;

if (!$title || $price < 0) {
    json_error('Title and a valid price are required.');
}

$pdo = get_pdo();

try {
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("
        INSERT INTO products (shop_id, title, description, price, compare_price, stock_quantity, is_digital, digital_file_url, variants_json, tags, category_id)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$shop_id, $title, $description, $price, $compare_price, $stock, $is_digital, $digital_url, $variants_json, $tags, $cat_id]);
    $product_id = (int)$pdo->lastInsertId();

    if ($image_url) {
        $pdo->prepare("INSERT INTO product_media (product_id, media_url, is_primary, sort_order) VALUES (?, ?, 1, 0)")
            ->execute([$product_id, $image_url]);
    }
    
    if (!empty($input['additional_media']) && is_array($input['additional_media'])) {
        $st = $pdo->prepare("INSERT INTO product_media (product_id, media_url, is_primary, sort_order) VALUES (?, ?, 0, ?)");
        $order = 1;
        foreach ($input['additional_media'] as $media) {
            $st->execute([$product_id, $media, $order++]);
        }
    }
    
    $pdo->commit();
    json_created(['product_id' => $product_id], 'Product added successfully.');
} catch (Exception $e) {
    $pdo->rollBack();
    json_error('Failed to save product: ' . $e->getMessage());
}