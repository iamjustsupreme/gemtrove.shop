<?php
/**
 * reviews.php — Product reviews (verified buyers only)
 * Actions: list (public), submit (requires review_token), reply (seller), delete (seller)
 */
require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? 'list';

if ($action === 'list') {
    $productId = (int)($_GET['product_id'] ?? 0);
    if (!$productId) { echo json_encode(['status'=>'error','message'=>'product_id required']); exit; }
    
    $stmt = $pdo->prepare("
        SELECT pr.*, 
               ROUND(AVG(pr2.rating),1) AS avg_rating,
               COUNT(pr2.review_id) AS total_reviews
        FROM product_reviews pr
        JOIN product_reviews pr2 ON pr2.product_id = pr.product_id
        WHERE pr.product_id = ?
        GROUP BY pr.review_id
        ORDER BY pr.created_at DESC
        LIMIT 50
    ");
    $stmt->execute([$productId]);
    $reviews = $stmt->fetchAll();
    
    // Get summary stats separately
    $statStmt = $pdo->prepare("
        SELECT ROUND(AVG(rating),1) as avg, COUNT(*) as total,
               SUM(rating=5) as r5, SUM(rating=4) as r4, SUM(rating=3) as r3, SUM(rating=2) as r2, SUM(rating=1) as r1
        FROM product_reviews WHERE product_id = ?
    ");
    $statStmt->execute([$productId]);
    $stats = $statStmt->fetch();
    
    echo json_encode(['status'=>'success','data'=>['reviews'=>$reviews,'stats'=>$stats]]);

} elseif ($action === 'submit') {
    $body = json_decode(file_get_contents('php://input'), true);
    $reviewToken = $body['review_token'] ?? '';
    $rating      = (int)($body['rating'] ?? 0);
    $reviewText  = trim($body['review_text'] ?? '');
    
    if (!$reviewToken || $rating < 1 || $rating > 5) {
        echo json_encode(['status'=>'error','message'=>'Valid review token and rating (1-5) required']); exit;
    }
    
    // Validate token ties to an actual order
    $stmt = $pdo->prepare("SELECT o.*, p.product_id FROM orders o JOIN products p ON p.product_id = o.product_id WHERE o.review_token = ? AND o.order_status = 'delivered'");
    $stmt->execute([$reviewToken]);
    $order = $stmt->fetch();
    
    if (!$order) {
        echo json_encode(['status'=>'error','message'=>'Invalid token or order not yet delivered']); exit;
    }
    
    // Check not already reviewed
    $checkStmt = $pdo->prepare("SELECT review_id FROM product_reviews WHERE order_id = ?");
    $checkStmt->execute([$order['order_id']]);
    if ($checkStmt->fetch()) {
        echo json_encode(['status'=>'error','message'=>'You have already reviewed this order']); exit;
    }
    
    $mediaUrl    = trim($body['media_url'] ?? '');

    $stmt = $pdo->prepare("INSERT INTO product_reviews (product_id, order_id, customer_name, customer_email, rating, review_text, media_url, is_verified) VALUES (?,?,?,?,?,?,?,1)");
    $stmt->execute([$order['product_id'], $order['order_id'], $order['customer_name'], $order['customer_email'], $rating, $reviewText ?: null, $mediaUrl ?: null]);
    
    // Invalidate the token so it can't be reused
    $pdo->prepare("UPDATE orders SET review_token = NULL WHERE order_id = ?")->execute([$order['order_id']]);
    
    echo json_encode(['status'=>'success','message'=>'Review submitted successfully']);

} elseif ($action === 'reply') {
    // Seller replies to a review
    $headers = getallheaders();
    $token = str_replace('Bearer ', '', $headers['Authorization'] ?? $headers['authorization'] ?? '');
    $userStmt = $pdo->prepare("SELECT u.user_id FROM users u JOIN shops s ON s.user_id = u.user_id JOIN products p ON p.shop_id = s.shop_id JOIN product_reviews pr ON pr.product_id = p.product_id WHERE u.session_token = ? AND u.token_expires_at > NOW() AND pr.review_id = ?");
    
    $body = json_decode(file_get_contents('php://input'), true);
    $reviewId = (int)($body['review_id'] ?? 0);
    $reply    = trim($body['reply'] ?? '');
    
    $userStmt->execute([$token, $reviewId]);
    if (!$userStmt->fetch()) { http_response_code(403); echo json_encode(['status'=>'error','message'=>'Forbidden']); exit; }
    
    $pdo->prepare("UPDATE product_reviews SET seller_reply = ? WHERE review_id = ?")->execute([$reply, $reviewId]);
    echo json_encode(['status'=>'success','message'=>'Reply saved']);

} elseif ($action === 'can_review') {
    // Check if email has a verified purchase that hasn't been reviewed
    $productId = (int)($_GET['product_id'] ?? 0);
    $email     = $_GET['email'] ?? '';
    
    $stmt = $pdo->prepare("SELECT o.review_token FROM orders o WHERE o.product_id = ? AND o.customer_email = ? AND o.order_status = 'delivered' AND o.review_token IS NOT NULL LIMIT 1");
    $stmt->execute([$productId, $email]);
    $row = $stmt->fetch();
    
    echo json_encode(['status'=>'success','data'=>['can_review' => !!$row, 'token' => $row['review_token'] ?? null]]);
}
