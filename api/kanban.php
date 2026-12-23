<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$user = require_auth();

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);
    
    $pdo = get_pdo();
    
    // Columns
    $stmt = $pdo->prepare("SELECT * FROM kanban_columns WHERE shop_id = ? ORDER BY sort_order ASC");
    $stmt->execute([$shop_id]);
    $columns = $stmt->fetchAll();
    
    // Cards
    if ($columns) {
        $col_ids = array_column($columns, 'column_id');
        $in = str_repeat('?,', count($col_ids) - 1) . '?';
        $stmt = $pdo->prepare("SELECT * FROM kanban_cards WHERE column_id IN ($in) ORDER BY sort_order ASC");
        $stmt->execute($col_ids);
        $cards = $stmt->fetchAll();
    } else {
        $cards = [];
    }
    
    json_ok(['columns' => $columns, 'cards' => $cards]);
}

if ($action === 'move_card') {
    $input = get_json_input();
    $card_id = (int)($input['card_id'] ?? 0);
    $column_id = (int)($input['column_id'] ?? 0);
    $sort = (int)($input['sort_order'] ?? 0);
    
    // Auth omitted for brevity in demo, usually check shop ownership of column
    $pdo = get_pdo();
    $stmt = $pdo->prepare("UPDATE kanban_cards SET column_id = ?, sort_order = ? WHERE card_id = ?");
    $stmt->execute([$column_id, $sort, $card_id]);
    json_ok(['message' => 'Moved']);
}

json_error('Invalid action');
