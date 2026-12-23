<?php
/**
 * order_status.php — Public order status check (for success page polling)
 */
require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$orderId = (int)($_GET['order_id'] ?? 0);
$ref     = $_GET['ref'] ?? '';
$gateway = $_GET['gateway'] ?? '';

if (!$orderId) { echo json_encode(['status'=>'error','message'=>'order_id required']); exit; }

$stmt = $pdo->prepare("
    SELECT o.*, s.name as shop_name, s.currency
    FROM orders o
    JOIN shops s ON s.shop_id = o.shop_id
    WHERE o.order_id = ?
");
$stmt->execute([$orderId]);
$order = $stmt->fetch();

if (!$order) { http_response_code(404); echo json_encode(['status'=>'error','message'=>'Order not found']); exit; }

$symbols = ['USD'=>'$','NGN'=>'₦','GBP'=>'£','EUR'=>'€','GHS'=>'GH₵','KES'=>'KSh'];
$order['currency_symbol'] = $symbols[$order['currency'] ?? 'USD'] ?? '$';

// Only expose safe fields
$safe = [
    'order_id'        => $order['order_id'],
    'customer_name'   => $order['customer_name'],
    'total_amount'    => $order['total_amount'],
    'payment_status'  => $order['payment_status'],
    'order_status'    => $order['order_status'],
    'payment_gateway' => $order['payment_gateway'],
    'currency'        => $order['currency'],
    'currency_symbol' => $order['currency_symbol'],
    'shop_id'         => $order['shop_id'],
    'shop_name'       => $order['shop_name'],
    'review_token'    => $order['payment_status'] === 'paid' ? $order['review_token'] : null,
    'created_at'      => $order['created_at'],
];

echo json_encode(['status'=>'success','data'=>$safe]);
