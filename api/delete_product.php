<?php
/**
 * Gemtrove - Delete Product API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['POST', 'OPTIONS']);

$input      = get_json_input();
$shop_id    = (int)($input['shop_id'] ?? 0);
$product_id = (int)($input['product_id'] ?? 0);

require_shop_access($shop_id);

$pdo = get_pdo();
$pdo->prepare("UPDATE products SET is_active = 0 WHERE product_id = ? AND shop_id = ?")->execute([$product_id, $shop_id]);

json_ok([], 'Product deleted successfully.');