<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$user = require_auth();

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM creator_tiers WHERE shop_id = ? ORDER BY price ASC");
    $stmt->execute([$shop_id]);
    $tiers = $stmt->fetchAll();
    
    $stmt = $pdo->prepare("
        SELECT cs.*, t.name as tier_name 
        FROM creator_subscribers cs 
        JOIN creator_tiers t ON cs.tier_id = t.tier_id 
        WHERE t.shop_id = ?
    ");
    $stmt->execute([$shop_id]);
    $subscribers = $stmt->fetchAll();
    
    json_ok(['tiers' => $tiers, 'subscribers' => $subscribers]);
}

if ($action === 'create_tier') {
    $input = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    $name = trim($input['name'] ?? '');
    $price = (float)($input['price'] ?? 0);
    $benefits = trim($input['benefits'] ?? '');
    
    require_shop_access($shop_id);
    if (!$name || $price <= 0) json_error('Invalid tier data');
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("INSERT INTO creator_tiers (shop_id, name, price, benefits) VALUES (?, ?, ?, ?)");
    $stmt->execute([$shop_id, $name, $price, $benefits]);
    json_ok(['message' => 'Tier created']);
}

json_error('Invalid action');
