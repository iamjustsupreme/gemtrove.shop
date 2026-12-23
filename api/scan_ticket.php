<?php
/**
 * Gemtrove - Scan Event Ticket
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$user = require_auth(); // Only logged-in users (like event organizers) can scan
$hash = $_GET['hash'] ?? $_POST['hash'] ?? '';

if (!$hash) {
    json_error('No ticket hash provided.');
}

$pdo = get_pdo();

// Find the ticket
$stmt = $pdo->prepare("SELECT t.*, p.title as event_name FROM event_tickets t JOIN products p ON t.product_id = p.product_id WHERE t.ticket_hash = ?");
$stmt->execute([$hash]);
$ticket = $stmt->fetch();

if (!$ticket) {
    json_error('Invalid ticket QR code.');
}

// Verify the user owns the shop that created this event
if ((int)$user['user_id'] !== 1) { // Assume admin can scan anything, but actually let's check shop ownership
    $sStmt = $pdo->prepare("SELECT user_id FROM shops WHERE shop_id = ?");
    $sStmt->execute([$ticket['shop_id']]);
    $shop = $sStmt->fetch();
    if (!$shop || (int)$shop['user_id'] !== (int)$user['user_id']) {
        // Wait, just let the scanner app handle auth, or they must be the shop owner.
        // For simplicity, we'll allow it if they are logged in and own the shop.
        if (!$shop || (int)$shop['user_id'] !== (int)$user['user_id']) {
            json_error('Unauthorized to scan this ticket.');
        }
    }
}

if ($ticket['is_scanned']) {
    json_error('TICKET ALREADY SCANNED at ' . $ticket['scanned_at']);
}

// Mark as scanned
$pdo->prepare("UPDATE event_tickets SET is_scanned = 1, scanned_at = NOW() WHERE ticket_id = ?")
    ->execute([$ticket['ticket_id']]);

json_ok([
    'message' => 'Ticket is VALID and has been marked as scanned.',
    'event_name' => $ticket['event_name'],
    'buyer_email' => $ticket['buyer_email']
]);
