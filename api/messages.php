<?php
/**
 * messages.php — Buyer/Seller in-platform messaging
 * Actions: list_threads, get_thread, send, create_thread, unread_count
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
header('Content-Type: application/json');

try {
    $pdo = get_pdo();
    $action = $_GET['action'] ?? 'list_threads';
    $method = $_SERVER['REQUEST_METHOD'];

    // Helper: Resolve and authorize shop ID for seller routes
    $resolveShopId = function() use ($pdo) {
        $user = require_auth();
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
        
        require_shop_access($shopId);
        return [$shopId, $user];
    };

    // ─── ACTION: LIST THREADS (SELLER ONLY) ──────────────────────────────────
    if ($action === 'list_threads') {
        list($shopId, $user) = $resolveShopId();
        
        $stmt = $pdo->prepare("
            SELECT mt.*, 
                   (SELECT body FROM messages WHERE thread_id = mt.thread_id ORDER BY created_at DESC LIMIT 1) as last_message,
                   (SELECT created_at FROM messages WHERE thread_id = mt.thread_id ORDER BY created_at DESC LIMIT 1) as last_message_at,
                   o.order_id, hi.project_type as inquiry_type
            FROM message_threads mt
            LEFT JOIN orders o ON o.order_id = mt.order_id
            LEFT JOIN hire_inquiries hi ON hi.inquiry_id = mt.inquiry_id
            WHERE mt.shop_id = ?
            ORDER BY COALESCE(last_message_at, mt.created_at) DESC
        ");
        $stmt->execute([$shopId]);
        json_ok($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ─── ACTION: GET THREAD (BUYER OR SELLER) ────────────────────────────────
    elseif ($action === 'get_thread') {
        $threadToken = $_GET['token'] ?? '';
        $role        = $_GET['role'] ?? 'buyer'; // 'buyer' accesses via token, 'seller' via auth
        
        if (!$threadToken) { json_error('Thread token required', 400); }
        
        // Find thread
        $threadStmt = $pdo->prepare("SELECT * FROM message_threads WHERE thread_token = ?");
        $threadStmt->execute([$threadToken]);
        $thread = $threadStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$thread) { json_error('Thread not found', 404); }
        
        if ($role === 'seller') {
            // Seller authentication check
            $user = require_auth();
            require_shop_access((int)$thread['shop_id']);
            
            // Mark seller read
            $pdo->prepare("UPDATE message_threads SET seller_unread = 0 WHERE thread_id = ?")->execute([$thread['thread_id']]);
            $thread['seller_unread'] = 0;
        } else {
            // Mark buyer read
            $pdo->prepare("UPDATE message_threads SET buyer_unread = 0 WHERE thread_id = ?")->execute([$thread['thread_id']]);
            $thread['buyer_unread'] = 0;
        }
        
        // Fetch thread messages
        $msgStmt = $pdo->prepare("SELECT * FROM messages WHERE thread_id = ? ORDER BY created_at ASC");
        $msgStmt->execute([$thread['thread_id']]);
        $messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);
        
        json_ok([
            'thread'   => $thread,
            'messages' => $messages
        ]);
    }

    // ─── ACTION: SEND MESSAGE ────────────────────────────────────────────────
    elseif ($action === 'send' && $method === 'POST') {
        $input = get_json_input();
        $threadToken    = $input['thread_token'] ?? '';
        $senderRole     = $input['sender_role'] ?? 'buyer';
        $body           = trim($input['body'] ?? '');
        $attachmentUrl  = !empty($input['attachment_url']) ? $input['attachment_url'] : null;
        $attachmentName = !empty($input['attachment_name']) ? $input['attachment_name'] : null;
        $attachmentType = !empty($input['attachment_type']) ? $input['attachment_type'] : null;
        $isDelivery     = (bool)($input['is_delivery'] ?? false);
        
        if (!$threadToken || (!$body && !$attachmentUrl)) {
            json_error('Thread token and either message body or attachment are required', 400);
        }
        
        // Find thread
        $threadStmt = $pdo->prepare("SELECT * FROM message_threads WHERE thread_token = ?");
        $threadStmt->execute([$threadToken]);
        $thread = $threadStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$thread) { json_error('Thread not found', 404); }
        
        if ($senderRole === 'seller') {
            // Authenticate and verify access to this specific shop thread
            $user = require_auth();
            require_shop_access((int)$thread['shop_id']);
            $senderName = $user['name'] ?? 'Seller';
        } else {
            $senderName = $thread['participant_name'];
        }
        
        // Insert Message
        $msgStmt = $pdo->prepare("
            INSERT INTO messages (thread_id, sender_role, sender_name, body, attachment_url, attachment_name, attachment_type, is_delivery) 
            VALUES (?,?,?,?,?,?,?,?)
        ");
        $msgStmt->execute([
            $thread['thread_id'], $senderRole, $senderName,
            $body ?: null, $attachmentUrl, $attachmentName, $attachmentType,
            $isDelivery ? 1 : 0
        ]);
        $newMsgId = $pdo->lastInsertId();
        
        // Update unread counters
        if ($senderRole === 'seller') {
            $pdo->prepare("UPDATE message_threads SET buyer_unread = buyer_unread + 1, last_message_at = NOW() WHERE thread_id = ?")->execute([$thread['thread_id']]);
            
            if ($isDelivery) {
                $pdo->prepare("INSERT INTO notifications (shop_id, type, title, body, link) VALUES (?,?,?,?,?)")
                    ->execute([$thread['shop_id'], 'new_message', '📦 Delivery Uploaded', 'Your work delivery is ready for the client', '/dashboard.html#messages']);
            }
        } else {
            $pdo->prepare("UPDATE message_threads SET seller_unread = seller_unread + 1, last_message_at = NOW() WHERE thread_id = ?")->execute([$thread['thread_id']]);
            $pdo->prepare("INSERT INTO notifications (shop_id, type, title, body, link) VALUES (?,?,?,?,?)")
                ->execute([$thread['shop_id'], 'new_message', '💬 New Message', 'From ' . $senderName, '/dashboard.html#messages']);
        }
        
        json_ok(['message_id' => $newMsgId], 'Message sent');
    }

    // ─── ACTION: CREATE THREAD (ORDER LEVEL) ─────────────────────────────────
    elseif ($action === 'create_thread' && $method === 'POST') {
        $body = get_json_input();
        $orderId     = (int)($body['order_id'] ?? 0);
        $orderToken  = $body['order_token'] ?? ''; // Uses review_token as authorization
        
        if (!$orderId || !$orderToken) { json_error('Order ID and Token required', 400); }
        
        $orderStmt = $pdo->prepare("SELECT * FROM orders WHERE order_id = ? AND review_token = ?");
        $orderStmt->execute([$orderId, $orderToken]);
        $order = $orderStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$order) { json_error('Access Denied: Invalid Order credentials', 403); }
        
        // Return existing thread if present
        $existStmt = $pdo->prepare("SELECT thread_token FROM message_threads WHERE order_id = ?");
        $existStmt->execute([$orderId]);
        $existing = $existStmt->fetchColumn();
        
        if ($existing) {
            json_ok(['thread_token' => $existing]);
        }
        
        // Generate new thread
        $threadToken = bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO message_threads (shop_id, order_id, participant_email, participant_name, thread_token) VALUES (?,?,?,?,?)")
            ->execute([$order['shop_id'], $orderId, $order['customer_email'], $order['customer_name'], $threadToken]);
        
        json_ok(['thread_token' => $threadToken], 'Thread generated');
    }

    // ─── ACTION: UNREAD COUNT (SELLER ROUTE) ─────────────────────────────────
    elseif ($action === 'unread_count') {
        list($shopId, $user) = $resolveShopId();
        
        $stmt = $pdo->prepare("SELECT SUM(seller_unread) as total FROM message_threads WHERE shop_id = ?");
        $stmt->execute([$shopId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        
        json_ok(['count' => (int)($row['total'] ?? 0)]);
    }

    else {
        json_error('Action or method not recognized', 400);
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