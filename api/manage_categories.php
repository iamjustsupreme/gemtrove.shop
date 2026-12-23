<?php
/**
 * categories.php — Merchant API to list, create, and delete categories
 */

// 1. Prevent silent HTML errors, catch everything as JSON
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
header('Content-Type: application/json');

try {
    // Get DB connection
    $pdo = get_pdo();
    
    $action = $_GET['action'] ?? 'list';
    $method = $_SERVER['REQUEST_METHOD'];

    // ─── GET: LIST CATEGORIES ──────────────────────────────────────────
    if ($method === 'GET' && $action === 'list') {
        $shopId = $_GET['shop_id'] ?? null;
        if (!$shopId) { json_error('shop_id is required', 400); }

        // SECURITY FIX: Ensure the user actually owns/has staff access to this shop
        require_shop_access((int)$shopId);

        $stmt = $pdo->prepare("SELECT * FROM categories WHERE shop_id = ? ORDER BY sort_order ASC, name ASC");
        $stmt->execute([$shopId]);
        
        json_ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    } 
    
    // ─── POST: CREATE OR DELETE ────────────────────────────────────────
    elseif ($method === 'POST') {
        $input = get_json_input(); // Uses helper from db.php
        $shopId = $input['shop_id'] ?? null;
        
        if (!$shopId) { json_error('shop_id is required', 400); }

        // SECURITY FIX: Ensure the user actually owns/has staff access to this shop
        require_shop_access((int)$shopId);

        // CREATE
        if ($action === 'create') {
            $name = trim($input['name'] ?? '');
            if (!$name) { json_error('Category name is required', 400); }

            $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $name), '-'));
            if (!$slug) { $slug = 'cat-' . time(); }

            $stmt = $pdo->prepare("INSERT INTO categories (shop_id, name, slug) VALUES (?, ?, ?)");
            $stmt->execute([$shopId, $name, $slug]);
            
            json_ok(['category_id' => $pdo->lastInsertId()], 'Category created');
        } 
        
        // DELETE
        elseif ($action === 'delete') {
            $categoryId = $input['category_id'] ?? null;
            if (!$categoryId) { json_error('category_id is required', 400); }

            $stmt = $pdo->prepare("DELETE FROM categories WHERE category_id = ? AND shop_id = ?");
            $stmt->execute([$categoryId, $shopId]);
            
            json_ok([], 'Category deleted');
        } else {
            json_error('Invalid action', 400);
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