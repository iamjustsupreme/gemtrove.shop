<?php
/**
 * hire_inquiries.php — Hire inquiry management
 * Public: submit  |  Seller: list, view, quote, update_status
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
header('Content-Type: application/json');

try {
    $pdo = get_pdo();
    $method = $_SERVER['REQUEST_METHOD'];
    $action = $_GET['action'] ?? 'list';

    // ─── ACTION: SUBMIT (PUBLIC) ──────────────────────────────────────────────
    if ($action === 'submit' && $method === 'POST') {
        
        $input = get_json_input();
        if (empty($input) && !empty($_POST)) {
            $input = $_POST; // Fallback for multipart form data
        }

        $shopId      = (int)($_GET['shop_id'] ?? $input['shop_id'] ?? 0);
        $name        = trim($input['client_name'] ?? '');
        $email       = trim($input['client_email'] ?? '');
        $phone       = trim($input['client_phone'] ?? '');
        $projectType = trim($input['project_type'] ?? '');
        $description = trim($input['description'] ?? '');
        $budgetMin   = (float)($input['budget_min'] ?? 0) ?: null;
        $budgetMax   = (float)($input['budget_max'] ?? 0) ?: null;
        $deadline    = !empty($input['deadline']) ? $input['deadline'] : null;
        
        if (!$shopId || !$name || !$email || !$description) {
            json_error('Missing required fields (shop_id, client_name, client_email, description)', 400);
        }
        
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('Invalid email address', 400);
        }
        
        // Handle attachments JSON
        $attachments = null;
        if (!empty($input['attachments'])) {
            $attachments = json_encode(is_array($input['attachments']) ? $input['attachments'] : [$input['attachments']]);
        }
        
        // 1. Insert Inquiry
        $stmt = $pdo->prepare("
            INSERT INTO hire_inquiries 
            (shop_id, client_name, client_email, client_phone, project_type, description, budget_min, budget_max, deadline, attachments_json) 
            VALUES (?,?,?,?,?,?,?,?,?,?)
        ");
        $stmt->execute([$shopId, $name, $email, $phone ?: null, $projectType ?: null, $description, $budgetMin, $budgetMax, $deadline, $attachments]);
        $inquiryId = (int)$pdo->lastInsertId();
        
        // 2. Notify Seller
        $pdo->prepare("INSERT INTO notifications (shop_id, type, title, body, link) VALUES (?,?,?,?,?)")
            ->execute([$shopId, 'new_inquiry', '📩 New Hire Inquiry!', "From $name — $projectType", '/dashboard.html#inquiries']);
        
        // 3. Create Message Thread
        $threadToken = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO message_threads (shop_id, inquiry_id, participant_email, participant_name, seller_unread, thread_token) VALUES (?,?,?,?,1,?)")
            ->execute([$shopId, $inquiryId, $email, $name, $threadToken]);
        
        json_created([
            'inquiry_id'   => $inquiryId,
            'thread_token' => $threadToken
        ], 'Inquiry sent successfully!');
    }


    // ─── SELLER ACTIONS (AUTH REQUIRED) ───────────────────────────────────────
    
    // Authenticate user
    $user = require_auth();
    
    // Resolve shop ID for the seller (from request, or grab their default shop)
    $input = get_json_input();
    $shopId = (int)($_REQUEST['shop_id'] ?? $input['shop_id'] ?? 0);
    
    if (!$shopId) {
        $stmt = $pdo->prepare("SELECT shop_id FROM shops WHERE user_id = ? LIMIT 1");
        $stmt->execute([$user['user_id']]);
        $shopId = (int)$stmt->fetchColumn();
    }
    
    if (!$shopId) { json_error('No shop associated with this account', 400); }
    
    // VERIFY OWNERSHIP/STAFF ACCESS
    require_shop_access($shopId);

    // ── LIST
    if ($action === 'list' && $method === 'GET') {
        $status = $_GET['status'] ?? null;
        $sql = "SELECT hi.*, mt.thread_token 
                FROM hire_inquiries hi 
                LEFT JOIN message_threads mt ON mt.inquiry_id = hi.inquiry_id 
                WHERE hi.shop_id = ?";
        
        $params = [$shopId];
        if ($status) { 
            $sql .= " AND hi.status = ?"; 
            $params[] = $status; 
        }
        $sql .= " ORDER BY hi.created_at DESC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        
        json_ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    } 
    
    // ── VIEW
    elseif ($action === 'view' && $method === 'GET') {
        $inquiryId = (int)($_GET['id'] ?? 0);
        if (!$inquiryId) { json_error('Inquiry ID required', 400); }
        
        $stmt = $pdo->prepare("
            SELECT hi.*, mt.thread_token, mt.thread_id 
            FROM hire_inquiries hi 
            LEFT JOIN message_threads mt ON mt.inquiry_id = hi.inquiry_id 
            WHERE hi.inquiry_id = ? AND hi.shop_id = ?
        ");
        $stmt->execute([$inquiryId, $shopId]);
        $inquiry = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$inquiry) { json_error('Inquiry not found', 404); }
        
        // Mark as viewed
        if ($inquiry['status'] === 'new') {
            $pdo->prepare("UPDATE hire_inquiries SET status = 'viewed' WHERE inquiry_id = ?")->execute([$inquiryId]);
            $inquiry['status'] = 'viewed';
        }
        
        json_ok($inquiry);
    } 
    
    // ── QUOTE
    elseif ($action === 'quote' && $method === 'POST') {
        $inquiryId   = (int)($input['inquiry_id'] ?? 0);
        $quotedPrice = (float)($input['quoted_price'] ?? 0);
        $sellerNote  = trim($input['seller_note'] ?? '');
        
        if (!$inquiryId || $quotedPrice <= 0) { json_error('Valid inquiry ID and quoted price are required', 400); }

        $stmt = $pdo->prepare("UPDATE hire_inquiries SET status = 'quoted', quoted_price = ?, seller_note = ? WHERE inquiry_id = ? AND shop_id = ?");
        $stmt->execute([$quotedPrice, $sellerNote ?: null, $inquiryId, $shopId]);
        
        if ($stmt->rowCount() === 0) { json_error('Inquiry not found or already quoted identically', 404); }
        
        json_ok([], 'Quote sent successfully');
    } 
    
    // ── UPDATE STATUS
    elseif ($action === 'update_status' && $method === 'POST') {
        $inquiryId = (int)($input['inquiry_id'] ?? 0);
        $newStatus = trim($input['status'] ?? '');
        $allowed   = ['viewed','quoted','accepted','declined','converted'];
        
        if (!$inquiryId) { json_error('Inquiry ID required', 400); }
        if (!in_array($newStatus, $allowed)) { json_error('Invalid status', 400); }
        
        $stmt = $pdo->prepare("UPDATE hire_inquiries SET status = ? WHERE inquiry_id = ? AND shop_id = ?");
        $stmt->execute([$newStatus, $inquiryId, $shopId]);
        
        if ($stmt->rowCount() === 0) { json_error('Inquiry not found or status unchanged', 404); }

        json_ok([], 'Status updated successfully');
    } 
    
    else {
        json_error('Invalid action or method', 400);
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