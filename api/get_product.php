<?php
/**
 * Gemtrove - Get Product Details API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'OPTIONS']);

$id  = (int)($_GET['id'] ?? 0);
$pdo = get_pdo();

if (!$id) {
    json_error('Product ID is required.');
}

$stmt = $pdo->prepare("
    SELECT p.*, s.name as shop_name, s.mode as shop_mode, s.whatsapp_number, s.currency
    FROM products p
    JOIN shops s ON p.shop_id = s.shop_id
    WHERE p.product_id = ? AND p.is_active = 1
");
$stmt->execute([$id]);
$product = $stmt->fetch();

if (!$product) {
    json_error('Product not found.', 404);
}

// Media
$stmt = $pdo->prepare("SELECT media_url, is_primary FROM product_media WHERE product_id = ? ORDER BY sort_order ASC, is_primary DESC");
$stmt->execute([$id]);
$product['media'] = $stmt->fetchAll();

// Extras
$stmt = $pdo->prepare("SELECT * FROM service_extras WHERE product_id = ? ORDER BY extra_id ASC");
$stmt->execute([$id]);
$product['extras'] = $stmt->fetchAll();

// Requirements
$stmt = $pdo->prepare("SELECT * FROM service_requirements WHERE product_id = ? ORDER BY sort_order ASC");
$stmt->execute([$id]);
$product['requirements'] = $stmt->fetchAll();

// Upsell
$stmt = $pdo->prepare("
    SELECT u.discount_percentage, p.* 
    FROM product_upsells u 
    JOIN products p ON u.upsell_product_id = p.product_id 
    WHERE u.parent_product_id = ? 
    LIMIT 1
");
$stmt->execute([$id]);
$product['upsell'] = $stmt->fetch();

json_ok($product);