<?php
/**
 * promotion_banners.php — Merchant promotion banner management API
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

    // ─── GET: LIST BANNERS ──────────────────────────────────────────────────
    if ($method === 'GET' && $action === 'list') {
        $stmt = $pdo->prepare("SELECT * FROM promotion_banners WHERE shop_id = ? ORDER BY sort_order ASC, created_at DESC");
        $stmt->execute([$shopId]);
        json_ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ─── POST: WRITE OPERATIONS ─────────────────────────────────────────────
    elseif ($method === 'POST') {
        
        // ACTION: CREATE
        if ($action === 'create') {
            $title       = trim($input['title'] ?? '');
            $subtitle    = trim($input['subtitle'] ?? '');
            $imageUrl    = trim($input['image_url'] ?? '');
            $bgColor     = trim($input['bg_color'] ?? '#0D0D0D');
            $textColor   = trim($input['text_color'] ?? '#ffffff');
            $ctaText     = trim($input['cta_text'] ?? '');
            $ctaUrl      = trim($input['cta_url'] ?? '');
            $sortOrder   = (int)($input['sort_order'] ?? 0);
            $startsAt    = !empty($input['starts_at']) ? $input['starts_at'] : null;
            $endsAt      = !empty($input['ends_at']) ? $input['ends_at'] : null;

            $stmt = $pdo->prepare("
                INSERT INTO promotion_banners 
                (shop_id, title, subtitle, image_url, bg_color, text_color, cta_text, cta_url, sort_order, starts_at, ends_at) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $shopId,
                $title ?: null,
                $subtitle ?: null,
                $imageUrl ?: null,
                $bgColor,
                $textColor,
                $ctaText ?: null,
                $ctaUrl ?: null,
                $sortOrder,
                $startsAt,
                $endsAt
            ]);

            json_created(['banner_id' => $pdo->lastInsertId()], 'Banner created successfully');
        }

        // ACTION: DELETE
        elseif ($action === 'delete') {
            $bannerId = (int)($input['banner_id'] ?? 0);

            if (!$bannerId) {
                json_error('Banner ID is required', 400);
            }

            $stmt = $pdo->prepare("DELETE FROM promotion_banners WHERE banner_id = ? AND shop_id = ?");
            $stmt->execute([$bannerId, $shopId]);

            if ($stmt->rowCount() === 0) {
                json_error('Banner not found or already deleted', 404);
            }

            json_ok([], 'Banner deleted successfully');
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