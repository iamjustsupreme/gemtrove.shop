<?php
/**
 * notifications.php — Merchant notifications dashboard API
 * Dynamically compiles shop updates, low stock alerts, and pending services
 */

// 1. Prevent native HTML errors from corrupting the JSON response
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
header('Content-Type: application/json');

try {
    // 2. Establish DB connection matching db.php
    $pdo = get_pdo();

    // 3. Authenticate standard user session
    $user = require_auth();
    
    $shopId = (int)($_GET['shop_id'] ?? 0);
    if (!$shopId) {
        json_error('Shop ID required', 400);
    }

    // 4. SECURITY: Ensure logged-in user owns or has staff access to the requested shop
    require_shop_access($shopId);

    $action = $_GET['action'] ?? 'list';

    // ─── ACTION: LIST NOTIFICATIONS ─────────────────────────────────────────
    if ($action === 'list') {
        // 1. Check for recent orders (last 24 hours)
        $stmt = $pdo->prepare("
            SELECT order_id, customer_name, total_amount, created_at 
            FROM orders 
            WHERE shop_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)
            ORDER BY created_at DESC LIMIT 5
        ");
        $stmt->execute([$shopId]);
        $recent_orders = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // 2. Check for pending service orders (Fixed: Joined cart_items to retrieve product_id)
        $stmt = $pdo->prepare("
            SELECT DISTINCT o.order_id, o.customer_name 
            FROM orders o
            INNER JOIN cart_items ci ON ci.cart_id = o.cart_id
            INNER JOIN products p ON p.product_id = ci.product_id
            WHERE o.shop_id = ? 
              AND o.payment_status = 'unpaid' 
              AND p.product_type = 'service'
        ");
        $stmt->execute([$shopId]);
        $pending_services = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // 3. Check for low stock items
        $stmt = $pdo->prepare("
            SELECT title, stock_quantity 
            FROM products 
            WHERE shop_id = ? AND stock_quantity <= 5 AND is_digital = 0
        ");
        $stmt->execute([$shopId]);
        $low_stock = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $notifications = [];
        
        foreach ($recent_orders as $order) {
            $notifications[] = [
                'id'      => 'order_' . $order['order_id'],
                'title'   => 'New Order Received',
                'message' => $order['customer_name'] . ' placed an order for $' . number_format($order['total_amount'], 2),
                'type'    => 'success',
                'time'    => $order['created_at'],
                'is_read' => false
            ];
        }
        
        foreach ($pending_services as $srv) {
            $notifications[] = [
                'id'      => 'srv_' . $srv['order_id'],
                'title'   => 'Action Required',
                'message' => 'Pending service order from ' . $srv['customer_name'],
                'type'    => 'warning',
                'time'    => date('Y-m-d H:i:s'),
                'is_read' => false
            ];
        }
        
        foreach ($low_stock as $item) {
            $notifications[] = [
                'id'      => 'stock_' . md5($item['title']),
                'title'   => 'Low Stock Alert',
                'message' => $item['title'] . ' only has ' . $item['stock_quantity'] . ' left',
                'type'    => 'alert',
                'time'    => date('Y-m-d H:i:s'),
                'is_read' => false
            ];
        }
        
        if (empty($notifications)) {
            $notifications[] = [
                'id'      => 'welcome',
                'title'   => 'Welcome to Gemtrove',
                'message' => 'Your dashboard is ready. Share your store link to get started!',
                'type'    => 'info',
                'time'    => date('Y-m-d H:i:s'),
                'is_read' => false
            ];
        }

        // Sort by time descending
        usort($notifications, function($a, $b) {
            return strtotime($b['time']) - strtotime($a['time']);
        });

        json_ok([
            'unread_count'  => count($notifications),
            'notifications' => $notifications
        ], 'Notifications loaded successfully');
    } else {
        json_error('Invalid action specified', 400);
    }

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Database SQL Error',
        'details' => $e->getMessage() 
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Fatal PHP Error',
        'details' => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine()
    ]);
}