<?php
/**
 * Gemtrove - Buyer Portal API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

function require_buyer_auth() {
    $token = extract_bearer_token();
    if (!$token) json_error('Authentication required', 401);
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("
        SELECT b.* FROM buyer_auth_tokens t
        JOIN buyer_users b ON t.buyer_id = b.buyer_id
        WHERE t.token = ? AND t.expires_at > NOW()
    ");
    $stmt->execute([$token]);
    $buyer = $stmt->fetch();
    if (!$buyer) json_error('Invalid or expired session', 401);
    return $buyer;
}

$action = $_GET['action'] ?? $_POST['action'] ?? 'get_dashboard';
$buyer = require_buyer_auth();
$pdo = get_pdo();

if ($action === 'get_dashboard') {
    // Get Orders
    $stmt = $pdo->prepare("
        SELECT o.*, s.name as shop_name
        FROM orders o
        JOIN shops s ON o.shop_id = s.shop_id
        WHERE o.customer_email = ?
        ORDER BY o.created_at DESC
    ");
    $stmt->execute([$buyer['email']]);
    $orders = $stmt->fetchAll();

    // Get Tickets
    $stmt = $pdo->prepare("
        SELECT t.*, s.name as shop_name 
        FROM buyer_support_tickets t
        JOIN shops s ON t.shop_id = s.shop_id
        WHERE t.buyer_id = ?
        ORDER BY t.created_at DESC
    ");
    $stmt->execute([$buyer['buyer_id']]);
    $tickets = $stmt->fetchAll();

    json_ok(['orders' => $orders, 'tickets' => $tickets]);
}

if ($action === 'get_order') {
    $order_id = (int)($_GET['order_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_id = ? AND customer_email = ?");
    $stmt->execute([$order_id, $buyer['email']]);
    $order = $stmt->fetch();
    if (!$order) json_error('Order not found', 404);

    $stmt = $pdo->prepare("
        SELECT oi.*, p.product_type 
        FROM order_items oi
        JOIN products p ON oi.product_id = p.product_id
        WHERE oi.order_id = ?
    ");
    $stmt->execute([$order_id]);
    $order['items'] = $stmt->fetchAll();

    // Requirements
    $stmt = $pdo->prepare("SELECT * FROM service_requirement_answers WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $order['requirement_answers'] = $stmt->fetchAll();

    // Fetch requirements questions if gig
    foreach ($order['items'] as $item) {
        if ($item['product_type'] === 'service') {
            $stmt = $pdo->prepare("SELECT * FROM service_requirements WHERE product_id = ?");
            $stmt->execute([$item['product_id']]);
            $order['requirements_schema'] = $stmt->fetchAll();
            break; // assume one service per order for simplicity
        }
    }

    // Milestones
    $stmt = $pdo->prepare("SELECT * FROM order_milestones WHERE order_id = ? ORDER BY milestone_id ASC");
    $stmt->execute([$order_id]);
    $order['milestones'] = $stmt->fetchAll();

    // Disputes
    $stmt = $pdo->prepare("SELECT * FROM order_disputes WHERE order_id = ?");
    $stmt->execute([$order_id]);
    $order['dispute'] = $stmt->fetch();

    json_ok($order);
}

if ($action === 'submit_requirements') {
    $input = get_json_input();
    $order_id = (int)($input['order_id'] ?? 0);
    $answers = $input['answers'] ?? []; // array of {requirement_id, answer_text}
    
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_id = ? AND customer_email = ?");
    $stmt->execute([$order_id, $buyer['email']]);
    $order = $stmt->fetch();
    if (!$order) json_error('Order not found');

    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare("INSERT INTO service_requirement_answers (order_id, req_id, answer_text) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE answer_text = ?");
        foreach ($answers as $ans) {
            $reqId = $ans['req_id'] ?? $ans['requirement_id'] ?? 0;
            $ins->execute([$order_id, $reqId, $ans['answer_text'], $ans['answer_text']]);
        }
        // update order status if it was pending
        if ($order['order_status'] === 'pending') {
            $pdo->prepare("UPDATE orders SET order_status = 'processing' WHERE order_id = ?")->execute([$order_id]);
        }
        $pdo->commit();
        json_ok(['message' => 'Requirements submitted successfully']);
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('Failed to submit requirements: ' . $e->getMessage());
    }
}

if ($action === 'open_ticket') {
    $input = get_json_input();
    $order_id = !empty($input['order_id']) ? (int)$input['order_id'] : null;
    $subject = trim($input['subject'] ?? '');
    $message = trim($input['message'] ?? '');
    $shop_id = (int)($input['shop_id'] ?? 0);

    if (!$subject || !$message || !$shop_id) json_error('Subject, message, and shop_id are required');

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO buyer_support_tickets (shop_id, buyer_user_id, order_id, subject) VALUES (?, ?, ?, ?)");
        $stmt->execute([$shop_id, $buyer['buyer_id'], $order_id, $subject]);
        $ticket_id = $pdo->lastInsertId();

        $stmt = $pdo->prepare("INSERT INTO support_ticket_messages (ticket_id, sender_type, sender_id, message) VALUES (?, 'buyer', ?, ?)");
        $stmt->execute([$ticket_id, $buyer['buyer_id'], $message]);

        $pdo->commit();
        json_ok(['message' => 'Support ticket created', 'ticket_id' => $ticket_id]);
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('Failed to open ticket: ' . $e->getMessage());
    }
}

if ($action === 'get_ticket') {
    $ticket_id = (int)($_GET['ticket_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM buyer_support_tickets WHERE ticket_id = ? AND buyer_user_id = ?");
    $stmt->execute([$ticket_id, $buyer['buyer_id']]);
    $ticket = $stmt->fetch();
    if (!$ticket) json_error('Ticket not found');

    $stmt = $pdo->prepare("SELECT * FROM support_ticket_messages WHERE ticket_id = ? ORDER BY created_at ASC");
    $stmt->execute([$ticket_id]);
    $ticket['messages'] = $stmt->fetchAll();

    json_ok($ticket);
}

if ($action === 'reply_ticket') {
    $input = get_json_input();
    $ticket_id = (int)($input['ticket_id'] ?? 0);
    $message = trim($input['message'] ?? '');

    if (!$message) json_error('Message is required');

    $stmt = $pdo->prepare("SELECT * FROM buyer_support_tickets WHERE ticket_id = ? AND buyer_user_id = ?");
    $stmt->execute([$ticket_id, $buyer['buyer_id']]);
    if (!$stmt->fetch()) json_error('Ticket not found');

    $stmt = $pdo->prepare("INSERT INTO support_ticket_messages (ticket_id, sender_type, sender_id, message) VALUES (?, 'buyer', ?, ?)");
    $stmt->execute([$ticket_id, $buyer['buyer_id'], $message]);

    json_ok(['message' => 'Reply sent']);
}

if ($action === 'open_dispute') {
    $input = get_json_input();
    $order_id = (int)($input['order_id'] ?? 0);
    $reason = trim($input['reason'] ?? '');
    
    $stmt = $pdo->prepare("SELECT * FROM orders WHERE order_id = ? AND buyer_email = ?");
    $stmt->execute([$order_id, $buyer['email']]);
    $order = $stmt->fetch();
    if (!$order) json_error('Order not found');

    if ($order['status'] === 'completed' || $order['status'] === 'refunded' || $order['status'] === 'disputed') {
        json_error('Order cannot be disputed at this stage');
    }

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO order_disputes (order_id, shop_id, buyer_email, reason, status) VALUES (?, ?, ?, ?, 'open')");
        $stmt->execute([$order_id, $order['shop_id'], $buyer['email'], $reason]);

        $pdo->prepare("UPDATE orders SET status = 'disputed' WHERE order_id = ?")->execute([$order_id]);
        $pdo->commit();
        
        json_ok(['message' => 'Dispute opened. The admin will review it soon.']);
    } catch (Exception $e) {
        $pdo->rollBack();
        json_error('Failed to open dispute');
    }
}

if ($action === 'release_milestone') {
    $input = get_json_input();
    $milestone_id = (int)($input['milestone_id'] ?? 0);
    
    // verify ownership via order
    $stmt = $pdo->prepare("
        SELECT m.*, o.buyer_email 
        FROM order_milestones m 
        JOIN orders o ON m.order_id = o.order_id 
        WHERE m.milestone_id = ?
    ");
    $stmt->execute([$milestone_id]);
    $milestone = $stmt->fetch();

    if (!$milestone || $milestone['buyer_email'] !== $buyer['email']) json_error('Milestone not found');
    if ($milestone['status'] === 'released') json_error('Milestone already released');

    $pdo->prepare("UPDATE order_milestones SET status = 'released' WHERE milestone_id = ?")->execute([$milestone_id]);
    
    json_ok(['message' => 'Funds released to merchant.']);
}

json_error('Invalid action');
