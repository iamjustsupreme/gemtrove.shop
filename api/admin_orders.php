<?php
/**
 * admin_orders.php — Platform-wide order management
 */
header('Content-Type: application/json');
require_once 'db.php';

require_admin();
$pdo = get_pdo();

$stmt = $pdo->query("
    SELECT o.order_id, o.customer_name, o.customer_email, o.total_amount,
           o.payment_status, o.order_status, o.payment_gateway,
           o.payment_ref, o.created_at, o.shop_id,
           s.name as shop_name, s.currency
    FROM orders o
    LEFT JOIN shops s ON s.shop_id = o.shop_id
    ORDER BY o.created_at DESC
    LIMIT 500
");
$orders = $stmt->fetchAll();

echo json_encode(['status' => 'success', 'data' => $orders]);
