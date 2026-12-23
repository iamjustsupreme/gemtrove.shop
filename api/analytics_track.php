<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$input = get_json_input();
$shop_id = (int)($input['shop_id'] ?? 0);
$event = trim($input['event_type'] ?? '');
$page = trim($input['page_url'] ?? '');

if ($shop_id && $event) {
    $pdo = get_pdo();
    $stmt = $pdo->prepare("INSERT INTO analytics_events (shop_id, event_type, page_url) VALUES (?, ?, ?)");
    $stmt->execute([$shop_id, $event, $page]);
    json_ok(['status' => 'tracked']);
}

json_error('Invalid payload');
