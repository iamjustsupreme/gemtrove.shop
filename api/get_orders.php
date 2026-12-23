<?php
/**
 * Gemtrove - Get Orders API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'OPTIONS']);

$pdo = get_pdo();

// Option A: Merchant requesting shop orders
if (isset($_GET['shop_id'])) {
    $shop_id = (int)$_GET['shop_id'];
    require_shop_access($shop_id);

    $stmt = $pdo->prepare("
        SELECT o.*, 
            (SELECT COUNT(*) FROM order_items oi WHERE oi.order_id = o.order_id) as item_count
        FROM orders o
        WHERE o.shop_id = ?
        ORDER BY o.order_id DESC
    ");
    $stmt->execute([$shop_id]);
    json_ok($stmt->fetchAll());
}

// Option B: Buyer looking up orders by email
if (isset($_GET['customer_email'])) {
    $email = strtolower(trim($_GET['customer_email']));
    $stmt = $pdo->prepare("
        SELECT o.*, s.name as shop_name, p.digital_file_url, fo.service_order_id, fo.status as freelancer_status, fo.deliverables_url
        FROM orders o
        JOIN shops s ON o.shop_id = s.shop_id
        LEFT JOIN order_items oi ON o.order_id = oi.order_id
        LEFT JOIN products p ON oi.product_id = p.product_id
        LEFT JOIN freelancer_orders fo ON o.order_id = fo.order_id
        WHERE o.customer_email = ?
        ORDER BY o.order_id DESC
    ");
    $stmt->execute([$email]);
    $orders = $stmt->fetchAll();

    $result = [];
    foreach ($orders as $o) {
        $item = [
            'order_id'         => $o['order_id'],
            'shop_name'        => $o['shop_name'],
            'customer_name'    => $o['customer_name'],
            'customer_email'   => $o['customer_email'],
            'total_amount'     => $o['total_amount'],
            'order_status'     => $o['order_status'],
            'fulfillment_status' => $o['fulfillment_status'],
            'created_at'       => $o['created_at'],
            'digital_file_url' => $o['digital_file_url'],
            'freelancer_order' => $o['service_order_id'] ? [
                'service_order_id' => $o['service_order_id'],
                'status'           => $o['freelancer_status'],
                'deliverables_url' => $o['deliverables_url'],
            ] : null,
        ];
        $result[] = $item;
    }

    json_ok($result);
}

json_error('Specify shop_id or customer_email.', 400);