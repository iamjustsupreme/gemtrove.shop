<?php
/**
 * Gemtrove - Merchant Milestones API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$user = require_auth();

if ($action === 'list') {
    $order_id = (int)($_GET['order_id'] ?? 0);
    $pdo = get_pdo();

    // Verify ownership
    $stmt = $pdo->prepare("SELECT shop_id FROM orders WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch();
    if (!$order) json_error('Order not found');
    require_shop_access($order['shop_id']);

    $stmt = $pdo->prepare("SELECT * FROM order_milestones WHERE order_id = ? ORDER BY milestone_id ASC");
    $stmt->execute([$order_id]);
    json_ok($stmt->fetchAll());
}

if ($action === 'create') {
    $input = get_json_input();
    $order_id = (int)($input['order_id'] ?? 0);
    $title = trim($input['title'] ?? '');
    $desc = trim($input['description'] ?? '');
    $amount = (float)($input['amount'] ?? 0);

    if (!$order_id || !$title || $amount <= 0) json_error('Invalid input data');

    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT shop_id, total_amount FROM orders WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $order = $stmt->fetch();
    if (!$order) json_error('Order not found');
    require_shop_access($order['shop_id']);

    // Check sum of existing milestones
    $stmt = $pdo->prepare("SELECT SUM(amount) as total_milestones FROM order_milestones WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $sum = (float)$stmt->fetch()['total_milestones'];
    if ($sum + $amount > $order['total_amount']) {
        json_error('Milestone amounts cannot exceed the total order amount of $' . number_format($order['total_amount'], 2));
    }

    $stmt = $pdo->prepare("INSERT INTO order_milestones (order_id, title, description, amount, status) VALUES (?, ?, ?, ?, 'pending')");
    $stmt->execute([$order_id, $title, $desc, $amount]);

    json_ok(['message' => 'Milestone created successfully']);
}

json_error('Invalid action');
