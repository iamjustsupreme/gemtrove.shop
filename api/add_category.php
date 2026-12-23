<?php
// api/add_category.php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");
header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With");

require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

// --- Authentication ---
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
    echo json_encode(["message" => "Authentication Failed."]);
    exit();
}

// --- Get Input ---
$data = json_decode(file_get_contents("php://input"));

if (!isset($data->shop_id) || !filter_var($data->shop_id, FILTER_VALIDATE_INT) || !isset($data->name) || empty(trim($data->name))) {
    http_response_code(400);
    echo json_encode(["message" => "Shop ID and category name are required."]);
    exit();
}
$shopId = (int)$data->shop_id;
$name = htmlspecialchars(strip_tags(trim($data->name)));
$description = isset($data->description) ? htmlspecialchars(strip_tags($data->description)) : null;

// --- Database Interaction ---
try {
    $ownerCheckQuery = "SELECT user_id FROM shops WHERE shop_id = :shop_id";
    $ownerStmt = $pdo->prepare($ownerCheckQuery);
    $ownerStmt->execute(['shop_id' => $shopId]);
    $shop = $ownerStmt->fetch(PDO::FETCH_ASSOC);

    if (!$shop) {
        http_response_code(404);
        echo json_encode(["message" => "Shop not found."]);
        exit();
    }
    if ($shop['user_id'] != $userId) {
        http_response_code(403);
        echo json_encode(["message" => "Permission denied to add categories to this shop."]);
        exit();
    }

    $query = "INSERT INTO categories (shop_id, name, description) VALUES (?, ?, ?)";
    $stmt = $pdo->prepare($query);
    
    if ($stmt->execute([$shopId, $name, $description])) {
        http_response_code(201);
        echo json_encode([
            "message" => "Category created successfully.",
            "category_id" => $pdo->lastInsertId()
        ]);
    } else {
        throw new PDOException("Category creation failed.");
    }

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["message" => "An error occurred: " . $e->getMessage()]);
}
?>