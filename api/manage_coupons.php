<?php
/**
 * coupons.php — Merchant coupon management API
 * Actions: list, create, toggle, delete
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

    // ─── GET: LIST COUPONS ──────────────────────────────────────────────────
    if ($method === 'GET' && $action === 'list') {
        $stmt = $pdo->prepare("SELECT * FROM coupons WHERE shop_id = ? ORDER BY created_at DESC");
        $stmt->execute([$shopId]);
        json_ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ─── POST: WRITE OPERATIONS ─────────────────────────────────────────────
    elseif ($method === 'POST') {
        
        // ACTION: CREATE
        if ($action === 'create') {
            $code    = strtoupper(trim($input['code'] ?? ''));
            $type    = $input['discount_type'] ?? 'percent';
            $val     = (float)($input['discount_value'] ?? 0);
            $min     = !empty($input['min_order_amount']) ? (float)$input['min_order_amount'] : null;
            $limit   = !empty($input['usage_limit']) ? (int)$input['usage_limit'] : null;
            $expires = !empty($input['expires_at']) ? $input['expires_at'] : null;

            if (!$code) {
                json_error('Coupon code is required', 400);
            }
            if ($val <= 0) {
                json_error('Valid discount value is required', 400);
            }
            if (!in_array($type, ['percent', 'fixed'])) {
                json_error('Invalid discount type (must be percent or fixed)', 400);
            }

            try {
                $stmt = $pdo->prepare("
                    INSERT INTO coupons (shop_id, code, discount_type, discount_value, min_order_amount, usage_limit, expires_at) 
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->execute([$shopId, $code, $type, $val, $min, $limit, $expires]);
                
                json_created(['coupon_id' => $pdo->lastInsertId()], 'Coupon created successfully');
            } catch (PDOException $e) {
                // Intercept unique constraint violation for (shop_id, code)
                if ($e->getCode() == 23000 || strpos($e->getMessage(), '1062') !== false) {
                    json_error('This coupon code already exists for your shop', 400);
                }
                throw $e; // Re-throw other unforeseen SQL database errors
            }
        }

        // ACTION: TOGGLE ACTIVE STATUS
        elseif ($action === 'toggle') {
            $couponId = (int)($input['coupon_id'] ?? 0);
            $isActive = !empty($input['is_active']) ? 1 : 0;

            if (!$couponId) {
                json_error('Coupon ID is required', 400);
            }

            $stmt = $pdo->prepare("UPDATE coupons SET is_active = ? WHERE coupon_id = ? AND shop_id = ?");
            $stmt->execute([$isActive, $couponId, $shopId]);

            if ($stmt->rowCount() === 0) {
                json_error('Coupon not found or status unchanged', 404);
            }

            json_ok([], 'Coupon status updated');
        }

        // ACTION: DELETE
        elseif ($action === 'delete') {
            $couponId = (int)($input['coupon_id'] ?? 0);

            if (!$couponId) {
                json_error('Coupon ID is required', 400);
            }

            $stmt = $pdo->prepare("DELETE FROM coupons WHERE coupon_id = ? AND shop_id = ?");
            $stmt->execute([$couponId, $shopId]);

            if ($stmt->rowCount() === 0) {
                json_error('Coupon not found or already deleted', 404);
            }

            json_ok([], 'Coupon deleted successfully');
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