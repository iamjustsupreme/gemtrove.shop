<?php
/**
 * admin_stats.php — Platform dashboard statistics
 */
require_once 'db.php';
require_admin();
$pdo = get_pdo();

$stats = [];

// Total sellers (users who have a shop)
$stmt = $pdo->query("SELECT COUNT(*) as c FROM users WHERE EXISTS (SELECT 1 FROM shops WHERE shops.user_id = users.user_id)");
$stats['total_sellers'] = (int)$stmt->fetchColumn();

// Total shops
$stmt = $pdo->query("SELECT COUNT(*) as c FROM shops");
$stats['total_shops'] = (int)$stmt->fetchColumn();

// Active shops
$stmt = $pdo->query("SELECT COUNT(*) as c FROM shops WHERE is_active = 1");
$stats['active_shops'] = (int)$stmt->fetchColumn();

// Total orders
$stmt = $pdo->query("SELECT COUNT(*) as c FROM orders");
$stats['total_orders'] = (int)$stmt->fetchColumn();

// Paid orders revenue
$stmt = $pdo->query("SELECT COALESCE(SUM(total_amount), 0) as r FROM orders WHERE payment_status = 'paid'");
$stats['total_revenue'] = number_format((float)$stmt->fetchColumn(), 2);

// Recent orders (last 20)
$stmt = $pdo->query("
    SELECT o.order_id, o.customer_name, o.customer_email, o.total_amount, o.payment_status,
           o.order_status, o.payment_gateway, o.created_at, s.name as shop_name, s.currency
    FROM orders o
    JOIN shops s ON s.shop_id = o.shop_id
    ORDER BY o.created_at DESC LIMIT 20
");
$stats['recent_orders'] = $stmt->fetchAll();

foreach ($stats['recent_orders'] as &$o) {
    $symbols = ['USD'=>'$','NGN'=>'₦','GBP'=>'£','EUR'=>'€','GHS'=>'GH₵'];
    $o['currency_symbol'] = $symbols[$o['currency'] ?? 'USD'] ?? '$';
}

echo json_encode(['status' => 'success', 'data' => $stats]);
