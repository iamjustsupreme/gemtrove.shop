<?php
/**
 * shop_reviews.php — Merchant review management API
 * Lists all product reviews for a given shop
 */

// 1. Prevent native HTML errors from corrupting the JSON response
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
header('Content-Type: application/json');

try {
    // 2. Establish DB connection matching db.php
    $pdo = get_pdo();

    // 3. Authenticate standard user session
    $user = require_auth();
    
    $shopId = (int)($_GET['shop_id'] ?? 0);
    if (!$shopId) {
        json_error('Shop ID required', 400);
    }

    // 4. SECURITY: Ensure logged-in user owns or has staff access to the requested shop
    require_shop_access($shopId);

    // 5. Query corrected to use "customer_name" instead of "buyer_name"
    $stmt = $pdo->prepare("
        SELECT pr.review_id, pr.customer_name, pr.rating, pr.review_text, pr.seller_reply, pr.created_at, p.title as product_title, p.product_id
        FROM product_reviews pr
        JOIN products p ON pr.product_id = p.product_id
        WHERE p.shop_id = ?
        ORDER BY pr.created_at DESC
    ");
    $stmt->execute([$shopId]);
    $reviews = $stmt->fetchAll(PDO::FETCH_ASSOC);

    json_ok($reviews, 'Reviews loaded successfully');

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Database SQL Error',
        'details' => $e->getMessage() 
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Fatal PHP Error',
        'details' => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine()
    ]);
}