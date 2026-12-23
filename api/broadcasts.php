<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$user = require_auth();

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM email_broadcasts WHERE shop_id = ? ORDER BY created_at DESC");
    $stmt->execute([$shop_id]);
    json_ok($stmt->fetchAll());
}

if ($action === 'send') {
    $input = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    $subject = trim($input['subject'] ?? '');
    $body = trim($input['body'] ?? '');
    
    require_shop_access($shop_id);
    if (!$subject || !$body) json_error('Subject and body required');
    
    $pdo = get_pdo();
    
    // Create the broadcast in 'pending' state
    // We expect api/cron_email.php to have added the 'status' column.
    // If not, it will just insert successfully because we won't reference 'status' if we don't have to,
    // wait, we DO want to insert it as pending.
    try { $pdo->exec("ALTER TABLE email_broadcasts ADD COLUMN status VARCHAR(20) DEFAULT 'pending'"); } catch(Exception $e){}
    
    $stmt = $pdo->prepare("INSERT INTO email_broadcasts (shop_id, subject, body, sent_count, status) VALUES (?, ?, ?, 0, 'pending')");
    $stmt->execute([$shop_id, $subject, $body]);
    
    json_ok(['message' => "Broadcast queued for sending."]);
}

json_error('Invalid action');
