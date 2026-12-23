<?php
// api/bundles.php - Product Bundles & Upsells

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, DELETE");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$method = $_SERVER['REQUEST_METHOD'];
$shopId = (int)($_GET['shop_id'] ?? $_POST['shop_id'] ?? 0);

$input = json_decode(file_get_contents("php://input"), true) ?? $_POST;
if (!$shopId && isset($input['shop_id'])) {
    $shopId = (int)$input['shop_id'];
}

try {
    if ($method === 'GET') {
        $stmt = $pdo->prepare("SELECT * FROM product_bundles WHERE shop_id = ? ORDER BY created_at DESC");
        $stmt->execute([$shopId]);
        $bundles = $stmt->fetchAll();
        foreach ($bundles as &$b) {
            $productIds = json_decode($b['product_ids_json'] ?? '[]', true);
            if (!empty($productIds)) {
                $placeholders = implode(',', array_fill(0, count($productIds), '?'));
                $pStmt = $pdo->prepare("SELECT product_id, title, price, (SELECT media_url FROM product_media WHERE product_id = p.product_id LIMIT 1) as image_url FROM products p WHERE product_id IN ($placeholders)");
                $pStmt->execute($productIds);
                $b['products'] = $pStmt->fetchAll();
            } else {
                $b['products'] = [];
            }
        }
        echo json_encode(["status" => "success", "bundles" => $bundles]);
        exit();
    }

    if ($method === 'POST') {
        $stmt = $pdo->prepare("INSERT INTO product_bundles (shop_id, title, bundle_price, product_ids_json) VALUES (?, ?, ?, ?)");
        $stmt->execute([
            $shopId,
            trim($input['title']),
            (float)$input['bundle_price'],
            json_encode($input['product_ids'] ?? [])
        ]);
        echo json_encode(["status" => "success", "message" => "Product bundle created."]);
        exit();
    }

    if ($method === 'DELETE') {
        $bundleId = (int)($input['bundle_id'] ?? $_GET['bundle_id'] ?? 0);
        $stmt = $pdo->prepare("DELETE FROM product_bundles WHERE bundle_id = ? AND shop_id = ?");
        $stmt->execute([$bundleId, $shopId]);
        echo json_encode(["status" => "success", "message" => "Bundle deleted."]);
        exit();
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
}
?>
