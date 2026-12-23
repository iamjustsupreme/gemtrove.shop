<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$user = require_auth();

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM quick_responses WHERE shop_id = ? ORDER BY title ASC");
    $stmt->execute([$shop_id]);
    json_ok($stmt->fetchAll());
}

if ($action === 'add') {
    $input = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $title = trim($input['title'] ?? '');
    $message = trim($input['message'] ?? '');

    $pdo = get_pdo();
    $stmt = $pdo->prepare("INSERT INTO quick_responses (shop_id, title, message) VALUES (?, ?, ?)");
    $stmt->execute([$shop_id, $title, $message]);
    json_ok(['message' => 'Quick response added']);
}

if ($action === 'delete') {
    $input = get_json_input();
    $id = (int)($input['response_id'] ?? 0);
    $shop_id = (int)($input['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo = get_pdo();
    $pdo->prepare("DELETE FROM quick_responses WHERE response_id = ? AND shop_id = ?")->execute([$id, $shop_id]);
    json_ok(['message' => 'Quick response deleted']);
}

json_error('Invalid action');
