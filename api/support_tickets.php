<?php
// api/support_tickets.php - Buyer Support Ticket Portal & Messaging System

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");

require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$action = $_GET['action'] ?? 'list';

try {
    if ($action === 'list') {
        $shopId = (int)($_GET['shop_id'] ?? 0);
        $buyerId = (int)($_GET['buyer_id'] ?? 0);

        if ($shopId > 0) {
            require_shop_access($shopId);
            $stmt = $pdo->prepare("
                SELECT st.*, bu.name as buyer_name, bu.email as buyer_email
                FROM buyer_support_tickets st
                JOIN buyer_users bu ON st.buyer_id = bu.buyer_id
                WHERE st.shop_id = ?
                ORDER BY st.updated_at DESC
            ");
            $stmt->execute([$shopId]);
            echo json_encode(["status" => "success", "tickets" => $stmt->fetchAll()]);
            exit();
        } elseif ($buyerId > 0) {
            $stmt = $pdo->prepare("
                SELECT st.*, s.name as shop_name
                FROM buyer_support_tickets st
                JOIN shops s ON st.shop_id = s.shop_id
                WHERE st.buyer_id = ?
                ORDER BY st.updated_at DESC
            ");
            $stmt->execute([$buyerId]);
            echo json_encode(["status" => "success", "tickets" => $stmt->fetchAll()]);
            exit();
        }
    }

    if ($action === 'get_messages') {
        $ticketId = (int)($_GET['ticket_id'] ?? 0);
        $stmt = $pdo->prepare("SELECT * FROM support_ticket_messages WHERE ticket_id = ? ORDER BY created_at ASC");
        $stmt->execute([$ticketId]);
        echo json_encode(["status" => "success", "messages" => $stmt->fetchAll()]);
        exit();
    }

    $input = json_decode(file_get_contents("php://input"), true) ?? $_POST;

    if ($action === 'create_ticket') {
        $shopId = (int)$input['shop_id'];
        $buyerId = (int)$input['buyer_id'];
        $subject = trim($input['subject'] ?? 'Support Request');
        $initialMessage = trim($input['message'] ?? '');

        $pdo->beginTransaction();
        $ins = $pdo->prepare("INSERT INTO buyer_support_tickets (shop_id, buyer_id, order_id, subject, status) VALUES (?, ?, ?, ?, 'open')");
        $ins->execute([$shopId, $buyerId, !empty($input['order_id']) ? (int)$input['order_id'] : null, $subject]);
        $ticketId = $pdo->lastInsertId();

        $insMsg = $pdo->prepare("INSERT INTO support_ticket_messages (ticket_id, sender_type, message) VALUES (?, 'buyer', ?)");
        $insMsg->execute([$ticketId, $initialMessage]);

        $pdo->commit();

        echo json_encode(["status" => "success", "message" => "Support ticket opened successfully.", "ticket_id" => $ticketId]);
        exit();
    }

    if ($action === 'send_reply') {
        $ticketId = (int)($input['ticket_id'] ?? 0);
        $senderType = ($input['sender_type'] ?? 'seller') === 'buyer' ? 'buyer' : 'seller';
        $message = trim($input['message'] ?? '');
        if ($senderType === 'seller') {
            $tStmt = $pdo->prepare("SELECT shop_id FROM buyer_support_tickets WHERE ticket_id = ? LIMIT 1");
            $tStmt->execute([$ticketId]);
            $tShopId = (int)$tStmt->fetchColumn();
            if ($tShopId) require_shop_access($tShopId);
        }

        $insMsg = $pdo->prepare("INSERT INTO support_ticket_messages (ticket_id, sender_type, message) VALUES (?, ?, ?)");
        $insMsg->execute([$ticketId, $senderType, $message]);

        $newStatus = ($senderType === 'seller') ? 'answered' : 'open';
        $pdo->prepare("UPDATE buyer_support_tickets SET status = ?, updated_at = NOW() WHERE ticket_id = ?")->execute([$newStatus, $ticketId]);

        echo json_encode(["status" => "success", "message" => "Reply sent."]);
        exit();
    }

} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    http_response_code(500);
    echo json_encode(["message" => "Database error: " . $e->getMessage()]);
}
?>
