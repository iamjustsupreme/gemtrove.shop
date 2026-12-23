<?php
// api/update_category.php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: PUT, POST");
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

if (!isset($data->category_id) || !filter_var($data->category_id, FILTER_VALIDATE_INT)) {
    http_response_code(400);
    echo json_encode(["message" => "Category ID is required."]);
    exit();
}
$categoryId = $data->category_id;

// --- Database Interaction ---
try {
    $ownerCheckQuery = "SELECT s.user_id FROM categories c JOIN shops s ON c.shop_id = s.shop_id WHERE c.category_id = :category_id";
    $ownerStmt = $pdo->prepare($ownerCheckQuery);
    $ownerStmt->execute(['category_id' => $categoryId]);
    $category = $ownerStmt->fetch(PDO::FETCH_ASSOC);

    if (!$category) {
        http_response_code(404);
        echo json_encode(["message" => "Category not found."]);
        exit();
    }
    if ($category['user_id'] != $userId) {
        http_response_code(403);
        echo json_encode(["message" => "Permission denied: You cannot modify this category."]);
        exit();
    }

    $fields = [];
    $params = ['category_id' => $categoryId];
    if (isset($data->name)) {
        $fields[] = "name = :name";
        $params['name'] = htmlspecialchars(strip_tags(trim($data->name)));
    }
    if (isset($data->description)) {
        $fields[] = "description = :description";
        $params['description'] = htmlspecialchars(strip_tags($data->description));
    }

    if (empty($fields)) {
        http_response_code(400);
        echo json_encode(["message" => "No fields provided to update."]);
        exit();
    }

    $query = "UPDATE categories SET " . implode(', ', $fields) . " WHERE category_id = :category_id";
    $stmt = $pdo->prepare($query);
    
    if ($stmt->execute($params)) {
        http_response_code(200);
        echo json_encode(["message" => "Category updated successfully."]);
    } else {
        throw new PDOException("Category update failed.");
    }

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(["message" => "An error occurred: " . $e->getMessage()]);
}
?>