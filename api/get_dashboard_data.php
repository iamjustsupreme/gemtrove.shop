<?php
/**
 * Gemtrove - Dashboard Aggregation API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'OPTIONS']);

$shop_id = (int)($_GET['shop_id'] ?? 0);
if (!$shop_id) {
    json_error('Shop ID is required.');
}

$user = require_shop_access($shop_id);
$pdo  = get_pdo();

// 1. Total revenue
$rev_stmt = $pdo->prepare("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE shop_id = ? AND order_status != 'cancelled'");
$rev_stmt->execute([$shop_id]);
$total_revenue = (float)$rev_stmt->fetchColumn();

// 2. Orders today
$ord_stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE shop_id = ? AND DATE(created_at) = CURDATE()");
$ord_stmt->execute([$shop_id]);
$orders_today = (int)$ord_stmt->fetchColumn();

// 3. Pending orders
$pend_stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE shop_id = ? AND order_status = 'pending'");
$pend_stmt->execute([$shop_id]);
$pending_orders = (int)$pend_stmt->fetchColumn();

// 4. Shop balances
$bal_stmt = $pdo->prepare("SELECT available_balance, escrow_balance FROM shops WHERE shop_id = ?");
$bal_stmt->execute([$shop_id]);
$balances = $bal_stmt->fetch() ?: ['available_balance' => 0.00, 'escrow_balance' => 0.00];

// 5. Recent orders
$rec_stmt = $pdo->prepare("SELECT order_id, customer_name, total_amount, order_status, created_at FROM orders WHERE shop_id = ? ORDER BY order_id DESC LIMIT 5");
$rec_stmt->execute([$shop_id]);
$recent_orders = $rec_stmt->fetchAll();

// 6. Revenue 30-day chart
$chart_stmt = $pdo->prepare("
    SELECT DATE(created_at) as date, SUM(total_amount) as revenue, COUNT(*) as order_count
    FROM orders
    WHERE shop_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND order_status != 'cancelled'
    GROUP BY DATE(created_at) ORDER BY date ASC
");
$chart_stmt->execute([$shop_id]);
$revenue_chart = $chart_stmt->fetchAll();

// 7. Status counts
$sc_stmt = $pdo->prepare("SELECT order_status, COUNT(*) as count FROM orders WHERE shop_id = ? GROUP BY order_status");
$sc_stmt->execute([$shop_id]);
$status_rows = $sc_stmt->fetchAll();
$status_counts = [];
foreach ($status_rows as $row) {
    $status_counts[$row['order_status']] = (int)$row['count'];
}

json_ok([
    'total_revenue'     => $total_revenue,
    'orders_today'      => $orders_today,
    'pending_orders'    => $pending_orders,
    'available_balance' => (float)$balances['available_balance'],
    'escrow_balance'    => (float)$balances['escrow_balance'],
    'recent_orders'     => $recent_orders,
    'revenue_chart'     => $revenue_chart,
    'status_counts'     => $status_counts,
]);