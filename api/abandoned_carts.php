<?php
// api/abandoned_carts.php - Cart Logging & Recovery Link Generation

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? 'list';

try {
    if ($action === 'log') {
        $input = json_decode(file_get_contents("php://input"), true) ?? $_POST;
        $shopId = (int)($input['shop_id'] ?? 0);
        $email = trim($input['email'] ?? '');
        $phone = trim($input['phone'] ?? '');
        $items = json_encode($input['items'] ?? []);

        if ($shopId <= 0 || (empty($email) && empty($phone))) {
            http_response_code(400);
            echo json_encode(["message" => "Invalid cart data."]);
            exit();
        }

        $token = bin2hex(random_bytes(16));
        $stmt = $pdo->prepare("INSERT INTO abandoned_carts (shop_id, customer_email, customer_phone, items_json, recovery_token) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$shopId, $email, $phone, $items, $token]);

        echo json_encode(["status" => "success", "recovery_token" => $token]);
        exit();
    }

    if ($action === 'recover') {
        $token = trim($_GET['token'] ?? '');
        $stmt = $pdo->prepare("SELECT * FROM abandoned_carts WHERE recovery_token = ?");
        $stmt->execute([$token]);
        $cart = $stmt->fetch();

        if ($cart) {
            $cart['items'] = json_decode($cart['items_json'], true);
            echo json_encode(["status" => "success", "cart" => $cart]);
        } else {
            http_response_code(404);
            echo json_encode(["message" => "Abandoned cart not found."]);
        }
        exit();
    }

    if ($method === 'GET') {
        $shopId = (int)($_GET['shop_id'] ?? 0);
        if (!$shopId) json_error('shop_id is required.', 400);
        require_shop_access($shopId);
        $stmt = $pdo->prepare("SELECT * FROM abandoned_carts WHERE shop_id = ? ORDER BY created_at DESC LIMIT 50");
        $stmt->execute([$shopId]);
        $carts = $stmt->fetchAll();
        foreach ($carts as &$c) {
            $c['items'] = json_decode($c['items_json'] ?? '[]', true);
        }
        echo json_encode(["status" => "success", "abandoned_carts" => $carts]);
        exit();
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
}
?>
