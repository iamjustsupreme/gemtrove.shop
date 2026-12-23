<?php
/**
 * admin_sellers.php — Seller/shop management for platform admins
 */
header('Content-Type: application/json');
require_once 'db.php';

require_admin();
$pdo = get_pdo();

$action = $_GET['action'] ?? 'list';
$method = $_SERVER['REQUEST_METHOD'];

if ($action === 'list' || $method === 'GET') {
    $stmt = $pdo->query("
        SELECT s.shop_id, s.name, s.mode, s.currency, s.theme,
               s.is_active, s.available_balance, s.created_at,
               u.email as user_email, u.name as user_name
        FROM shops s
        LEFT JOIN users u ON u.user_id = s.user_id
        ORDER BY s.created_at DESC
    ");
    $shops = $stmt->fetchAll();
    echo json_encode(['status' => 'success', 'data' => $shops]);

} elseif ($action === 'toggle' && $method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $shopId   = (int)($body['shop_id'] ?? 0);
    $isActive = (int)($body['is_active'] ?? 0);
    if (!$shopId) { echo json_encode(['status'=>'error','message'=>'shop_id required']); exit; }
    $pdo->prepare("UPDATE shops SET is_active = ? WHERE shop_id = ?")->execute([$isActive, $shopId]);
    echo json_encode(['status'=>'success','message'=>'Shop status updated']);
}
