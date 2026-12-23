<?php
/**
 * Gemtrove - Admin Dashboard API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$user = require_admin();
$pdo  = get_pdo();
$action = $_GET['action'] ?? '';

if ($action === 'stats') {
    $total_merchants = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'merchant'")->fetchColumn();
    $total_shops     = (int)$pdo->query("SELECT COUNT(*) FROM shops WHERE is_active = 1")->fetchColumn();
    $total_gmv       = (float)$pdo->query("SELECT COALESCE(SUM(total_amount), 0) FROM orders WHERE order_status != 'cancelled'")->fetchColumn();
    $pending_wd      = (int)$pdo->query("SELECT COUNT(*) FROM withdrawals WHERE status = 'pending'")->fetchColumn();

    // 30 day charts
    $rev_stmt = $pdo->query("
        SELECT DATE(created_at) as date, SUM(total_amount) as revenue
        FROM orders
        WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) AND order_status != 'cancelled'
        GROUP BY DATE(created_at) ORDER BY date ASC
    ");
    $revenue_chart = $rev_stmt->fetchAll();

    $merch_stmt = $pdo->query("
        SELECT DATE(created_at) as date, COUNT(*) as count
        FROM users
        WHERE role = 'merchant' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY DATE(created_at) ORDER BY date ASC
    ");
    $merchant_chart = $merch_stmt->fetchAll();

    json_ok([
        'total_merchants' => $total_merchants,
        'total_shops'     => $total_shops,
        'total_gmv'       => $total_gmv,
        'pending_withdrawals' => $pending_wd,
        'revenue_chart'   => $revenue_chart,
        'merchant_chart'  => $merchant_chart,
    ]);
}

if ($action === 'shops') {
    $stmt = $pdo->query("
        SELECT s.*, u.name as owner_name, u.email as owner_email, p.name as plan_name
        FROM shops s
        JOIN users u ON s.user_id = u.user_id
        LEFT JOIN shop_subscriptions ss ON s.shop_id = ss.shop_id AND ss.status = 'active'
        LEFT JOIN plans p ON ss.plan_id = p.plan_id
        ORDER BY s.shop_id DESC
    ");
    json_ok($stmt->fetchAll());
}

if ($action === 'toggle_shop') {
    $input   = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    $active  = (int)($input['is_active'] ?? 1);

    $pdo->prepare("UPDATE shops SET is_active = ? WHERE shop_id = ?")->execute([$active, $shop_id]);
    json_ok([], 'Shop status updated.');
}

if ($action === 'users') {
    $stmt = $pdo->query("SELECT user_id, name, email, role, is_verified, created_at FROM users ORDER BY user_id DESC");
    json_ok($stmt->fetchAll());
}

if ($action === 'orders') {
    $stmt = $pdo->query("
        SELECT o.*, s.name as shop_name 
        FROM orders o 
        JOIN shops s ON o.shop_id = s.shop_id 
        ORDER BY o.order_id DESC LIMIT 100
    ");
    json_ok($stmt->fetchAll());
}

if ($action === 'withdrawals') {
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 100;
    $stmt  = $pdo->prepare("
        SELECT w.*, s.name as shop_name 
        FROM withdrawals w 
        JOIN shops s ON w.shop_id = s.shop_id 
        ORDER BY w.withdrawal_id DESC LIMIT ?
    ");
    $stmt->execute([$limit]);
    json_ok($stmt->fetchAll());
}

if ($action === 'approve_withdrawal') {
    $input = get_json_input();
    $id    = (int)($input['withdrawal_id'] ?? 0);

    $stmt = $pdo->prepare("SELECT * FROM withdrawals WHERE withdrawal_id = ?");
    $stmt->execute([$id]);
    $wd = $stmt->fetch();

    if ($wd && $wd['status'] === 'pending') {
        $pdo->prepare("UPDATE withdrawals SET status = 'approved', processed_at = NOW() WHERE withdrawal_id = ?")->execute([$id]);
        $pdo->prepare("UPDATE shops SET available_balance = GREATEST(0, available_balance - ?) WHERE shop_id = ?")->execute([$wd['amount'], $wd['shop_id']]);
    }
    json_ok([], 'Withdrawal approved.');
}

if ($action === 'reject_withdrawal') {
    $input = get_json_input();
    $id    = (int)($input['withdrawal_id'] ?? 0);
    $pdo->prepare("UPDATE withdrawals SET status = 'rejected', processed_at = NOW() WHERE withdrawal_id = ?")->execute([$id]);
    json_ok([], 'Withdrawal rejected.');
}

if ($action === 'disputes') {
    $stmt = $pdo->query("
        SELECT d.*, s.name as shop_name 
        FROM freelancer_disputes d 
        JOIN shops s ON d.shop_id = s.shop_id 
        ORDER BY d.dispute_id DESC
    ");
    json_ok($stmt->fetchAll());
}

if ($action === 'resolve_dispute') {
    $input      = get_json_input();
    $id         = (int)($input['dispute_id'] ?? 0);
    $resolution = $input['resolution'] ?? 'resolved_seller'; // resolved_seller or resolved_buyer
    $note       = $input['admin_resolution'] ?? '';

    $stmt = $pdo->prepare("SELECT * FROM freelancer_disputes WHERE dispute_id = ?");
    $stmt->execute([$id]);
    $disp = $stmt->fetch();

    if ($disp) {
        $pdo->prepare("UPDATE freelancer_disputes SET status = ?, admin_resolution = ? WHERE dispute_id = ?")
            ->execute([$resolution, $note, $id]);
        
        $pdo->prepare("UPDATE freelancer_orders SET status = ? WHERE service_order_id = ?")
            ->execute([$resolution === 'resolved_seller' ? 'approved' : 'refunded', $disp['service_order_id']]);
    }
    json_ok([], 'Dispute resolved.');
}

json_error('Invalid action.', 400);
