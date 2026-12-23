<?php
/**
 * Gemtrove - Update Order Status API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['POST', 'OPTIONS']);

$input    = get_json_input();
$shop_id  = (int)($input['shop_id'] ?? 0);
$order_id = (int)($input['order_id'] ?? 0);

require_shop_access($shop_id);
$pdo = get_pdo();

$status = $input['status'] ?? null;
$fulfillment_status = $input['fulfillment_status'] ?? null;

if ($status && in_array($status, ['pending', 'processing', 'completed', 'cancelled', 'refunded'])) {
    $pdo->prepare("UPDATE orders SET order_status = ? WHERE order_id = ? AND shop_id = ?")
        ->execute([$status, $order_id, $shop_id]);
}

if ($fulfillment_status && in_array($fulfillment_status, ['unfulfilled', 'fulfilled', 'partial'])) {
    $pdo->prepare("UPDATE orders SET fulfillment_status = ? WHERE order_id = ? AND shop_id = ?")
        ->execute([$fulfillment_status, $order_id, $shop_id]);
}

json_ok([], 'Order status updated successfully.');