<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'join';

if ($action === 'join') {
    $input = get_json_input();
    $product_id = (int)($input['product_id'] ?? 0);
    $email = trim($input['email'] ?? '');
    
    if (!$product_id || !$email) json_error('Product ID and email required');
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("INSERT INTO waitlists (product_id, email) VALUES (?, ?)");
    try {
        $stmt->execute([$product_id, $email]);
    } catch (Exception $e) {} // Ignore dupes
    
    json_ok(['message' => 'Joined waitlist successfully']);
}

json_error('Invalid action');
