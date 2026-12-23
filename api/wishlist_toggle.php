<?php
// api/wishlist_toggle.php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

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
    echo json_encode(["message" => "Authentication Required: Please log in to manage your wishlist."]);
    exit();
}

// --- Get and Validate Input ---
$data = json_decode(file_get_contents("php://input"));
$productId = isset($data->product_id) ? (int)$data->product_id : 0;

if ($productId === 0) {
    http_response_code(400);
    echo json_encode(["message" => "A valid product_id is required."]);
    exit();
}

try {
    // Check if the item already exists in the user's wishlist
    $checkQuery = "SELECT wishlist_id FROM wishlists WHERE user_id = ? AND product_id = ?";
    $checkStmt = $pdo->prepare($checkQuery);
    $checkStmt->execute([$userId, $productId]);
    $existingItem = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if ($existingItem) {
        // Item exists, so remove it
        $deleteStmt = $pdo->prepare("DELETE FROM wishlists WHERE wishlist_id = ?");
        $deleteStmt->execute([$existingItem['wishlist_id']]);
        http_response_code(200);
        echo json_encode(["message" => "Product removed from your wishlist.", "action" => "removed"]);
    } else {
        // Item does not exist, so add it
        $insertStmt = $pdo->prepare("INSERT INTO wishlists (user_id, product_id) VALUES (?, ?)");
        $insertStmt->execute([$userId, $productId]);
        http_response_code(201);
        echo json_encode(["message" => "Product added to your wishlist.", "action" => "added"]);
    }

} catch (PDOException $e) {
    if ($e->getCode() == '23000') {
        http_response_code(404);
        echo json_encode(["message" => "The product you are trying to wishlist does not exist."]);
        exit();
    }
    http_response_code(500);
    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
}
?>