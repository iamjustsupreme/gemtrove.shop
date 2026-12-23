<?php
// api/add_review.php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

// --- Optional Authentication ---
$userId = null; // Default to null for guest users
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

// --- Get and Validate Input ---
$data = json_decode(file_get_contents("php://input"));
$productId = isset($data->product_id) ? (int)$data->product_id : 0;
$rating = isset($data->rating) ? (int)$data->rating : 0;
$reviewText = isset($data->review_text) ? trim($data->review_text) : '';
$mediaUrl = isset($data->media_url) ? trim($data->media_url) : null;

if ($productId === 0 || $rating < 1 || $rating > 5 || empty($reviewText)) {
    http_response_code(400);
    echo json_encode(["message" => "A valid product_id, a rating (1-5), and review text are required."]);
    exit();
}

try {
    $query = "INSERT INTO reviews (product_id, user_id, rating, review_text, media_url) VALUES (?, ?, ?, ?, ?)";
    $stmt = $pdo->prepare($query);
    
    if ($stmt->execute([$productId, $userId, $rating, htmlspecialchars($reviewText), $mediaUrl])) {
        http_response_code(201);
        echo json_encode(["message" => "Thank you! Your review has been submitted."]);
    } else {
        throw new PDOException("Failed to insert review.");
    }

} catch (PDOException $e) {
    // Catch foreign key constraint violation if product_id is invalid
    if ($e->getCode() == '23000') {
        http_response_code(404);
        echo json_encode(["message" => "The product you are trying to review does not exist."]);
        exit();
    }
    http_response_code(500);
    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
}
?>