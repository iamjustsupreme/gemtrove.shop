<?php
/**
 * bundles.php — Merchant bundle management API
 * Actions: list, create, delete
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
    $action = $_GET['action'] ?? 'list';
    $method = $_SERVER['REQUEST_METHOD'];

    // 3. Authenticate standard user session
    $user = require_auth();

    // 4. Resolve shop ID safely (falls back to merchant's first shop if not passed)
    $input = get_json_input();
    $shopId = (int)($_REQUEST['shop_id'] ?? $input['shop_id'] ?? 0);
    
    if (!$shopId) {
        $stmt = $pdo->prepare("SELECT shop_id FROM shops WHERE user_id = ? LIMIT 1");
        $stmt->execute([$user['user_id']]);
        $shopId = (int)$stmt->fetchColumn();
    }
    
    if (!$shopId) {
        json_error('No shop associated with this account', 400);
    }

    // 5. SECURITY: Ensure logged-in user owns or has staff access to the requested shop
    require_shop_access($shopId);

    // ─── GET: LIST BUNDLES ──────────────────────────────────────────────────
    if ($method === 'GET' && $action === 'list') {
        $stmt = $pdo->prepare("SELECT * FROM bundles WHERE shop_id = ? ORDER BY created_at DESC");
        $stmt->execute([$shopId]);
        $bundles = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch bundle products safely
        foreach ($bundles as &$bundle) {
            $st2 = $pdo->prepare("
                SELECT bp.quantity, p.product_id, p.title, p.price, p.image_url 
                FROM bundle_products bp 
                JOIN products p ON bp.product_id = p.product_id 
                WHERE bp.bundle_id = ?
            ");
            $st2->execute([$bundle['bundle_id']]);
            $bundle['products'] = $st2->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($bundle); // Unset reference
        
        json_ok($bundles);
    }

    // ─── POST: WRITE OPERATIONS ─────────────────────────────────────────────
    elseif ($method === 'POST') {

        // ACTION: CREATE
        if ($action === 'create') {
            $name        = trim($input['name'] ?? '');
            $price       = (float)($input['price'] ?? 0);
            $origPrice   = !empty($input['original_price']) ? (float)$input['original_price'] : null;
            $discountPct = !empty($input['discount_pct']) ? (int)$input['discount_pct'] : null;
            $description = !empty($input['description']) ? trim($input['description']) : null;
            $products    = $input['products'] ?? [];

            if (!$name) {
                json_error('Bundle name is required', 400);
            }
            if ($price <= 0) {
                json_error('Valid bundle price is required', 400);
            }

            try {
                $pdo->beginTransaction();
                
                // Insert the bundle
                $stmt = $pdo->prepare("
                    INSERT INTO bundles (shop_id, name, description, price, original_price, discount_pct, share_token) 
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $shareToken = bin2hex(random_bytes(8));
                $stmt->execute([
                    $shopId, 
                    $name, 
                    $description, 
                    $price, 
                    $origPrice, 
                    $discountPct,
                    $shareToken
                ]);
                $bundleId = (int)$pdo->lastInsertId();

                // Add products to the bundle
                if (!empty($products) && is_array($products)) {
                    $st2 = $pdo->prepare("INSERT INTO bundle_products (bundle_id, product_id, quantity) VALUES (?, ?, ?)");
                    foreach ($products as $prod) {
                        $productId = (int)($prod['product_id'] ?? 0);
                        $quantity  = (int)($prod['quantity'] ?? 1);
                        
                        if ($productId > 0) {
                            $st2->execute([$bundleId, $productId, $quantity]);
                        }
                    }
                }
                
                $pdo->commit();
                json_created(['bundle_id' => $bundleId], 'Bundle created successfully');

            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e; // Re-throw to be cleanly captured by global catch blocks
            }
        }

        // ACTION: DELETE
        elseif ($action === 'delete') {
            $bundleId = (int)($input['bundle_id'] ?? 0);

            if (!$bundleId) {
                json_error('Bundle ID is required', 400);
            }

            // DELETE query handles cascading delete for bundle_products natively in MySQL
            $stmt = $pdo->prepare("DELETE FROM bundles WHERE bundle_id = ? AND shop_id = ?");
            $stmt->execute([$bundleId, $shopId]);

            if ($stmt->rowCount() === 0) {
                json_error('Bundle not found or already deleted', 404);
            }

            json_ok([], 'Bundle deleted successfully');
        }

        else {
            json_error('Action not recognized', 400);
        }
    } else {
        json_error('Method Not Allowed', 405);
    }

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