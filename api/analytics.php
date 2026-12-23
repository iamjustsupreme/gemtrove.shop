<?php
/**
 * Gemtrove - Real Storefront & Revenue Analytics API
 * Queries real `orders`, `analytics_events`, `order_items`, and `coupons`.
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'OPTIONS']);

$shopId = (int)($_GET['shop_id'] ?? 0);
if (!$shopId) json_error('shop_id is required.', 400);

require_shop_access($shopId);
$pdo = get_pdo();

$from     = $_GET['from'] ?? date('Y-m-d', strtotime('-30 days'));
$to       = $_GET['to']   ?? date('Y-m-d');
$fromTime = $from . ' 00:00:00';
$toTime   = $to . ' 23:59:59';

// Summary totals
$sumStmt = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN payment_status = 'paid' OR order_status IN ('completed','processing') THEN total_amount ELSE 0 END), 0) AS total_sales,
        COUNT(*) AS total_orders,
        COUNT(CASE WHEN coupon_code IS NOT NULL AND coupon_code != '' THEN 1 END) AS coupons_used
    FROM orders
    WHERE shop_id = ? AND created_at BETWEEN ? AND ?
");
$sumStmt->execute([$shopId, $fromTime, $toTime]);
$summary = $sumStmt->fetch();

// Views from analytics_events
$viewStmt = $pdo->prepare("
    SELECT COUNT(*) AS store_views
    FROM analytics_events
    WHERE shop_id = ? AND created_at BETWEEN ? AND ?
");
$viewStmt->execute([$shopId, $fromTime, $toTime]);
$views = (int)$viewStmt->fetchColumn();

// Daily revenue chart data
$chartStmt = $pdo->prepare("
    SELECT DATE(created_at) AS d,
           COALESCE(SUM(CASE WHEN payment_status = 'paid' OR order_status IN ('completed','processing') THEN total_amount ELSE 0 END), 0) AS revenue,
           COUNT(*) AS orders
    FROM orders
    WHERE shop_id = ? AND created_at BETWEEN ? AND ?
    GROUP BY DATE(created_at)
    ORDER BY d ASC
");
$chartStmt->execute([$shopId, $fromTime, $toTime]);
$rawChart = [];
foreach ($chartStmt->fetchAll() as $r) {
    $rawChart[$r['d']] = ['revenue' => (float)$r['revenue'], 'orders' => (int)$r['orders']];
}

$chartData = [];
$d1 = new DateTime($from);
$d2 = new DateTime($to);
$days = min(90, max(0, (int)$d1->diff($d2)->days));
for ($i = 0; $i <= $days; $i++) {
    $key = (clone $d1)->modify("+$i days")->format('Y-m-d');
    $chartData[] = [
        'date'    => $key,
        'revenue' => $rawChart[$key]['revenue'] ?? 0,
        'orders'  => $rawChart[$key]['orders']  ?? 0,
    ];
}

// Top products
$topStmt = $pdo->prepare("
    SELECT oi.title, SUM(oi.quantity) AS units, SUM(oi.price * oi.quantity) AS revenue
    FROM order_items oi
    JOIN orders o ON o.order_id = oi.order_id
    WHERE o.shop_id = ? AND o.created_at BETWEEN ? AND ?
    GROUP BY oi.product_id, oi.title
    ORDER BY revenue DESC
    LIMIT 10
");
$topStmt->execute([$shopId, $fromTime, $toTime]);
$topProducts = $topStmt->fetchAll();

// Top coupons
$cpnStmt = $pdo->prepare("
    SELECT code, discount_type, discount_value, used_count AS used
    FROM coupons
    WHERE shop_id = ? AND used_count > 0
    ORDER BY used_count DESC
    LIMIT 10
");
$cpnStmt->execute([$shopId]);
$topCoupons = $cpnStmt->fetchAll();

json_ok([
    'total_sales'  => (float)$summary['total_sales'],
    'total_orders' => (int)$summary['total_orders'],
    'coupons_used' => (int)$summary['coupons_used'],
    'store_views'  => $views,
    'chart_data'   => $chartData,
    'top_products' => $topProducts,
    'top_coupons'  => $topCoupons,
]);
