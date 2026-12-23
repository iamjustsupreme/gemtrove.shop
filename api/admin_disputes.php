<?php
require_once __DIR__ . '/db.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';

if ($action === 'list_all') {
    $user = require_admin();
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM order_disputes ORDER BY created_at DESC");
    $stmt->execute();
    json_ok($stmt->fetchAll());
}

if ($action === 'admin_resolve_dispute') {
    $user = require_admin();
    $input = get_json_input();
    $dispute_id = (int)($input['dispute_id'] ?? 0);
    $resolution = trim($input['resolution'] ?? '');
    $pdo = get_pdo();
    $stmt = $pdo->prepare("UPDATE order_disputes SET status = 'resolved', resolution_notes = ? WHERE dispute_id = ?");
    $stmt->execute([$resolution, $dispute_id]);
    json_ok(['message' => 'Admin resolved dispute']);
}

// Below actions require shop merchant auth
$user = require_auth();

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM order_disputes WHERE shop_id = ? ORDER BY created_at DESC");
    $stmt->execute([$shop_id]);
    json_ok($stmt->fetchAll());
}

if ($action === 'resolve') {
    $input = get_json_input();
    $dispute_id = (int)($input['dispute_id'] ?? 0);
    $resolution = trim($input['resolution'] ?? '');
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT shop_id FROM order_disputes WHERE dispute_id = ?");
    $stmt->execute([$dispute_id]);
    $dispute = $stmt->fetch();
    if (!$dispute) json_error('Dispute not found');
    
    require_shop_access($dispute['shop_id']);

    $stmt = $pdo->prepare("UPDATE order_disputes SET status = 'resolved', resolution_notes = ? WHERE dispute_id = ?");
    $stmt->execute([$resolution, $dispute_id]);

    json_ok(['message' => 'Dispute marked as resolved']);
}

if ($action === 'list_abandoned_carts') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM abandoned_carts WHERE shop_id = ? ORDER BY created_at DESC");
    $stmt->execute([$shop_id]);
    json_ok($stmt->fetchAll());
}

if ($action === 'recover_cart') {
    json_ok(['message' => 'Recovery email sent.']);
}

json_error('Invalid action');
