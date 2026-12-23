<?php
// api/get_wishlist.php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");
header("Access-Control-Allow-Headers: Authorization, X-Requested-With");

require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

// --- Authentication (Required) ---
$userId = 0;
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? null;
if ($authHeader && preg_match('/Bearer\s(\S+)/', $authHeader, $matches)) {
    $accessToken = $matches[1];
    $socialGemResponse = @file_get_contents("https://socialgem.net/graph/userid.php?app=" . urlencode($accessToken));
    if ($socialGemResponse !== false) {
        $socialGemData = json_decode($socialGemResponse, true);
        if (isset($socialGemData['user_id'])) {
            $userId = (int)$socialGemData['user_id'];
        }
    }
}

if ($userId === 0) {
    http_response_code(401);
    echo json_encode(["message" => "Authentication Required: Please log in to view your wishlist."]);
    exit();
}

try {
    $query = "
        SELECT 
            p.product_id, 
            p.title, 
            p.price,
            s.shop_id,
            s.name as shop_name,
            (SELECT media_url FROM product_media WHERE product_id = p.product_id ORDER BY media_id ASC LIMIT 1) as image_url
        FROM products p
        JOIN wishlists w ON p.product_id = w.product_id
        JOIN shops s ON p.shop_id = s.shop_id
        WHERE w.user_id = ?
    ";
    $stmt = $pdo->prepare($query);
    $stmt->execute([$userId]);
    $wishlist = $stmt->fetchAll(PDO::FETCH_ASSOC);

    http_response_code(200);
    echo json_encode(["wishlist" => $wishlist]);

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
}
?>