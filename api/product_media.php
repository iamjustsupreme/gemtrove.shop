<?php
/**
 * product_media.php — CRUD for product media gallery
 * Actions: add, list, delete, reorder, set_primary
 */
require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$headers = getallheaders();
$token = str_replace('Bearer ', '', $headers['Authorization'] ?? $headers['authorization'] ?? '');
$stmt = $pdo->prepare("SELECT u.*, s.shop_id FROM users u JOIN shops s ON s.user_id = u.user_id WHERE u.session_token = ? AND u.token_expires_at > NOW()");
$stmt->execute([$token]);
$user = $stmt->fetch();
if (!$user) { http_response_code(401); echo json_encode(['status'=>'error','message'=>'Unauthorized']); exit; }

$action = $_GET['action'] ?? 'list';

if ($action === 'list') {
    $productId = (int)($_GET['product_id'] ?? 0);
    // Verify ownership
    $stmt = $pdo->prepare("SELECT p.product_id FROM products p JOIN shops s ON s.shop_id = p.shop_id WHERE p.product_id = ? AND s.user_id = ?");
    $stmt->execute([$productId, $user['user_id']]);
    if (!$stmt->fetch()) { http_response_code(403); echo json_encode(['status'=>'error','message'=>'Forbidden']); exit; }
    
    $stmt = $pdo->prepare("SELECT * FROM product_media WHERE product_id = ? ORDER BY is_primary DESC, sort_order ASC, media_id ASC");
    $stmt->execute([$productId]);
    echo json_encode(['status'=>'success','data'=>$stmt->fetchAll()]);

} elseif ($action === 'add') {
    $body = json_decode(file_get_contents('php://input'), true);
    $productId = (int)($body['product_id'] ?? 0);
    $mediaUrl  = $body['media_url'] ?? '';
    $mediaType = $body['media_type'] ?? 'image';
    $isPrimary = (int)($body['is_primary'] ?? 0);

    if (!$productId || !$mediaUrl) { echo json_encode(['status'=>'error','message'=>'Missing fields']); exit; }

    // Verify ownership & count
    $stmt = $pdo->prepare("SELECT p.product_id FROM products p JOIN shops s ON s.shop_id = p.shop_id WHERE p.product_id = ? AND s.user_id = ?");
    $stmt->execute([$productId, $user['user_id']]);
    if (!$stmt->fetch()) { http_response_code(403); echo json_encode(['status'=>'error','message'=>'Forbidden']); exit; }

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM product_media WHERE product_id = ?");
    $countStmt->execute([$productId]);
    if ($countStmt->fetchColumn() >= 15) { echo json_encode(['status'=>'error','message'=>'Max 15 media items per product']); exit; }

    if ($isPrimary) {
        $pdo->prepare("UPDATE product_media SET is_primary = 0 WHERE product_id = ?")->execute([$productId]);
    }

    $stmt = $pdo->prepare("SELECT COALESCE(MAX(sort_order),0)+1 FROM product_media WHERE product_id = ?");
    $stmt->execute([$productId]);
    $nextOrder = $stmt->fetchColumn();

    $insert = $pdo->prepare("INSERT INTO product_media (product_id, media_url, media_type, sort_order, is_primary) VALUES (?,?,?,?,?)");
    $insert->execute([$productId, $mediaUrl, $mediaType, $nextOrder, $isPrimary]);
    $newId = $pdo->lastInsertId();
    echo json_encode(['status'=>'success','data'=>['media_id'=>$newId]]);

} elseif ($action === 'delete') {
    $body = json_decode(file_get_contents('php://input'), true);
    $mediaId = (int)($body['media_id'] ?? 0);
    
    $stmt = $pdo->prepare("SELECT pm.*, s.user_id FROM product_media pm JOIN products p ON p.product_id = pm.product_id JOIN shops s ON s.shop_id = p.shop_id WHERE pm.media_id = ?");
    $stmt->execute([$mediaId]);
    $media = $stmt->fetch();
    
    if (!$media || $media['user_id'] != $user['user_id']) { http_response_code(403); echo json_encode(['status'=>'error','message'=>'Forbidden']); exit; }
    
    $pdo->prepare("DELETE FROM product_media WHERE media_id = ?")->execute([$mediaId]);
    // If deleted was primary, promote next
    if ($media['is_primary']) {
        $pdo->prepare("UPDATE product_media SET is_primary = 1 WHERE product_id = ? ORDER BY sort_order ASC LIMIT 1")->execute([$media['product_id']]);
    }
    echo json_encode(['status'=>'success','message'=>'Deleted']);

} elseif ($action === 'reorder') {
    $body = json_decode(file_get_contents('php://input'), true);
    $order = $body['order'] ?? []; // array of media_ids in new order
    foreach ($order as $idx => $mediaId) {
        $pdo->prepare("UPDATE product_media SET sort_order = ? WHERE media_id = ?")->execute([$idx, $mediaId]);
    }
    echo json_encode(['status'=>'success','message'=>'Reordered']);

} elseif ($action === 'set_primary') {
    $body = json_decode(file_get_contents('php://input'), true);
    $mediaId = (int)($body['media_id'] ?? 0);
    
    $stmt = $pdo->prepare("SELECT pm.product_id, s.user_id FROM product_media pm JOIN products p ON p.product_id = pm.product_id JOIN shops s ON s.shop_id = p.shop_id WHERE pm.media_id = ?");
    $stmt->execute([$mediaId]);
    $media = $stmt->fetch();
    if (!$media || $media['user_id'] != $user['user_id']) { http_response_code(403); echo json_encode(['status'=>'error','message'=>'Forbidden']); exit; }
    
    $pdo->prepare("UPDATE product_media SET is_primary = 0 WHERE product_id = ?")->execute([$media['product_id']]);
    $pdo->prepare("UPDATE product_media SET is_primary = 1 WHERE media_id = ?")->execute([$mediaId]);
    echo json_encode(['status'=>'success','message'=>'Primary updated']);
}
