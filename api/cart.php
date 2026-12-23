<?php
/**
 * cart.php — Cart management and cart sharing
 * Actions: create, get, add_item, update_item, remove_item, clear, share, get_by_share
 */
require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$action = $_GET['action'] ?? 'get';
$method = $_SERVER['REQUEST_METHOD'];

function getOrCreateCart(PDO $pdo, int $shopId): array {
    $cartToken = $_COOKIE['cart_' . $shopId] ?? ($_GET['cart_token'] ?? '');
    
    if ($cartToken) {
        $stmt = $pdo->prepare("SELECT * FROM carts WHERE cart_token = ? AND shop_id = ?");
        $stmt->execute([$cartToken, $shopId]);
        $cart = $stmt->fetch();
        if ($cart) return $cart;
    }
    
    // Create new cart
    $cartToken = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO carts (cart_token, shop_id) VALUES (?,?)")->execute([$cartToken, $shopId]);
    $cartId = $pdo->lastInsertId();
    
    setcookie('cart_' . $shopId, $cartToken, time() + 86400 * 30, '/', '', false, true);
    
    return ['cart_id' => $cartId, 'cart_token' => $cartToken, 'shop_id' => $shopId];
}

function getCartWithItems(PDO $pdo, int $cartId): array {
    $itemStmt = $pdo->prepare("
        SELECT ci.*, p.title, p.price, p.description, p.product_type, p.service_tiers_json,
               (SELECT media_url FROM product_media WHERE product_id = p.product_id AND is_primary = 1 LIMIT 1) as image_url,
               p.stock_quantity, p.compare_price
        FROM cart_items ci
        JOIN products p ON p.product_id = ci.product_id
        WHERE ci.cart_id = ?
    ");
    $itemStmt->execute([$cartId]);
    return $itemStmt->fetchAll();
}

if ($action === 'get') {
    $shopId = (int)($_GET['shop_id'] ?? 0);
    $shareToken = $_GET['share_token'] ?? '';
    
    if ($shareToken) {
        // Get shared cart
        $stmt = $pdo->prepare("SELECT * FROM carts WHERE share_token = ?");
        $stmt->execute([$shareToken]);
        $cart = $stmt->fetch();
        if (!$cart) { http_response_code(404); echo json_encode(['status'=>'error','message'=>'Shared cart not found']); exit; }
        $items = getCartWithItems($pdo, $cart['cart_id']);
        $total = array_sum(array_map(fn($i) => $i['price'] * $i['quantity'], $items));
        echo json_encode(['status'=>'success','data'=>['cart'=>$cart,'items'=>$items,'total'=>$total,'is_shared'=>true]]);
        return;
    }
    
    if (!$shopId) { echo json_encode(['status'=>'error','message'=>'shop_id required']); exit; }
    
    $cartToken = $_GET['cart_token'] ?? ($_COOKIE['cart_' . $shopId] ?? '');
    if (!$cartToken) { echo json_encode(['status'=>'success','data'=>['cart'=>null,'items'=>[],'total'=>0]]); exit; }
    
    $stmt = $pdo->prepare("SELECT * FROM carts WHERE cart_token = ? AND shop_id = ?");
    $stmt->execute([$cartToken, $shopId]);
    $cart = $stmt->fetch();
    if (!$cart) { echo json_encode(['status'=>'success','data'=>['cart'=>null,'items'=>[],'total'=>0]]); exit; }
    
    $items = getCartWithItems($pdo, $cart['cart_id']);
    $total = array_sum(array_map(fn($i) => $i['price'] * $i['quantity'], $items));
    echo json_encode(['status'=>'success','data'=>['cart'=>$cart,'items'=>$items,'total'=>$total,'count'=>count($items)]]);

} elseif ($action === 'add_item' && $method === 'POST') {
    $body    = json_decode(file_get_contents('php://input'), true);
    $shopId  = (int)($body['shop_id'] ?? 0);
    $productId = (int)($body['product_id'] ?? 0);
    $qty     = max(1, (int)($body['quantity'] ?? 1));
    $variant = $body['variant'] ?? null;
    $tier    = $body['service_tier'] ?? null;
    $extras  = $body['service_extras'] ?? null;
    
    if (!$shopId || !$productId) { echo json_encode(['status'=>'error','message'=>'shop_id and product_id required']); exit; }
    
    $cart = getOrCreateCart($pdo, $shopId);
    
    // Check if same product+variant+extras already in cart
    $checkStmt = $pdo->prepare("SELECT * FROM cart_items WHERE cart_id = ? AND product_id = ? AND (variant_json = ? OR (variant_json IS NULL AND ? IS NULL)) AND (service_tier = ? OR (service_tier IS NULL AND ? IS NULL)) AND (service_extras_json = ? OR (service_extras_json IS NULL AND ? IS NULL))");
    $variantStr = $variant ? json_encode($variant) : null;
    $extrasStr  = $extras ? json_encode($extras) : null;
    $checkStmt->execute([$cart['cart_id'], $productId, $variantStr, $variantStr, $tier, $tier, $extrasStr, $extrasStr]);
    $existing = $checkStmt->fetch();
    
    if ($existing) {
        $pdo->prepare("UPDATE cart_items SET quantity = quantity + ? WHERE item_id = ?")->execute([$qty, $existing['item_id']]);
    } else {
        $pdo->prepare("INSERT INTO cart_items (cart_id, product_id, quantity, variant_json, service_tier, service_extras_json) VALUES (?,?,?,?,?,?)")
            ->execute([$cart['cart_id'], $productId, $qty, $variantStr, $tier, $extrasStr]);
    }
    
    $items = getCartWithItems($pdo, $cart['cart_id']);
    $total = array_sum(array_map(fn($i) => $i['price'] * $i['quantity'], $items));
    echo json_encode(['status'=>'success','data'=>['cart_token'=>$cart['cart_token'],'items'=>$items,'total'=>$total,'count'=>count($items)]]);

} elseif ($action === 'update_item' && $method === 'POST') {
    $body   = json_decode(file_get_contents('php://input'), true);
    $itemId = (int)($body['item_id'] ?? 0);
    $qty    = (int)($body['quantity'] ?? 0);
    $shopId = (int)($body['shop_id'] ?? 0);
    
    if ($qty <= 0) {
        $pdo->prepare("DELETE FROM cart_items WHERE item_id = ?")->execute([$itemId]);
    } else {
        $pdo->prepare("UPDATE cart_items SET quantity = ? WHERE item_id = ?")->execute([$qty, $itemId]);
    }
    
    $cartToken = $_GET['cart_token'] ?? '';
    $stmt = $pdo->prepare("SELECT c.cart_id FROM carts c JOIN cart_items ci ON ci.cart_id = c.cart_id WHERE ci.item_id = ? LIMIT 1");
    $stmt->execute([$itemId]);
    $row = $stmt->fetch();
    if (!$row) {
        $cartToken2 = $_COOKIE['cart_' . $shopId] ?? '';
        $stmt2 = $pdo->prepare("SELECT cart_id FROM carts WHERE cart_token = ?");
        $stmt2->execute([$cartToken2]);
        $row = $stmt2->fetch();
    }
    
    $items = $row ? getCartWithItems($pdo, $row['cart_id']) : [];
    $total = array_sum(array_map(fn($i) => $i['price'] * $i['quantity'], $items));
    echo json_encode(['status'=>'success','data'=>['items'=>$items,'total'=>$total,'count'=>count($items)]]);

} elseif ($action === 'share' && $method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $cartToken = $body['cart_token'] ?? '';
    
    $stmt = $pdo->prepare("SELECT * FROM carts WHERE cart_token = ?");
    $stmt->execute([$cartToken]);
    $cart = $stmt->fetch();
    if (!$cart) { http_response_code(404); echo json_encode(['status'=>'error','message'=>'Cart not found']); exit; }
    
    if (!$cart['share_token']) {
        $shareToken = bin2hex(random_bytes(12));
        $pdo->prepare("UPDATE carts SET is_shared = 1, share_token = ? WHERE cart_id = ?")->execute([$shareToken, $cart['cart_id']]);
    } else {
        $shareToken = $cart['share_token'];
    }
    
    $shareUrl = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/shop.html?share_cart=' . $shareToken . '&shop=' . $cart['shop_id'];
    echo json_encode(['status'=>'success','data'=>['share_token'=>$shareToken,'share_url'=>$shareUrl]]);

} elseif ($action === 'clear' && $method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $cartToken = $body['cart_token'] ?? '';
    
    $stmt = $pdo->prepare("SELECT cart_id FROM carts WHERE cart_token = ?");
    $stmt->execute([$cartToken]);
    $cart = $stmt->fetch();
    if ($cart) {
        $pdo->prepare("DELETE FROM cart_items WHERE cart_id = ?")->execute([$cart['cart_id']]);
    }
    echo json_encode(['status'=>'success','message'=>'Cart cleared']);
}
