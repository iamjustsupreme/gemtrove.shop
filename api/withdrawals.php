<?php
/**
 * Gemtrove - Bank Withdrawal Requests & Merchant Payouts API
 */

require_once __DIR__ . '/db.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? 'list';

// ─── ACTION: LIST WITHDRAWALS ─────────────────────────────────
if ($action === 'list') {
    $pdo = get_pdo();
    $shop_id = (int)($_GET['shop_id'] ?? 0);

    // If shop_id === 0, fetch all platform withdrawals for Admin
    if ($shop_id === 0) {
        $user = require_admin();
        $stmt = $pdo->query("SELECT * FROM withdrawals ORDER BY withdrawal_id DESC");
        json_ok(['withdrawals' => $stmt->fetchAll()]);
    }

    // If specific shop_id, check if Admin or Merchant owner
    $token = extract_bearer_token();
    if (!$token) json_error('Authentication required.', 401);

    // Check platform admin
    $stmt = $pdo->prepare("SELECT admin_id FROM platform_admins WHERE session_token = ?");
    $stmt->execute([$token]);
    if ($stmt->fetch()) {
        $stmt = $pdo->prepare("SELECT * FROM withdrawals WHERE shop_id = ? ORDER BY withdrawal_id DESC");
        $stmt->execute([$shop_id]);
        json_ok(['withdrawals' => $stmt->fetchAll()]);
    }

    // Merchant user
    $user = require_auth();
    require_shop_access($shop_id);
    $stmt = $pdo->prepare("SELECT * FROM withdrawals WHERE shop_id = ? ORDER BY withdrawal_id DESC");
    $stmt->execute([$shop_id]);
    json_ok(['withdrawals' => $stmt->fetchAll()]);
}

// ─── ACTION: REQUEST WITHDRAWAL (Merchant) ─────────────────────
if ($action === 'request') {
    $user   = require_auth();
    $input  = get_json_input();
    $shop_id= (int)($input['shop_id'] ?? 0);
    $amount = (float)($input['amount'] ?? 0);
    $details= trim($input['payout_details'] ?? '');
    $method = trim($input['payout_method'] ?? 'bank_transfer');

    if (!$shop_id || $amount <= 0 || !$details) {
        json_error('Shop ID, positive amount, and bank details required', 400);
    }

    require_shop_access($shop_id);

    $pdo  = get_pdo();
    $stmt = $pdo->prepare("SELECT available_balance, currency FROM shops WHERE shop_id = ?");
    $stmt->execute([$shop_id]);
    $shop = $stmt->fetch();

    if (!$shop || (float)$shop['available_balance'] < $amount) {
        json_error('Insufficient available balance for this withdrawal', 400);
    }

    // Deduct available balance
    $stmt = $pdo->prepare("UPDATE shops SET available_balance = available_balance - ? WHERE shop_id = ?");
    $stmt->execute([$amount, $shop_id]);

    // Create withdrawal record
    $stmt = $pdo->prepare("
        INSERT INTO withdrawals (shop_id, amount, currency, payout_method, payout_details, status)
        VALUES (?, ?, ?, ?, ?, 'pending')
    ");
    $stmt->execute([$shop_id, $amount, $shop['currency'] ?? 'USD', $method, $details]);

    // Notification
    $stmt = $pdo->prepare("
        INSERT INTO notifications (shop_id, type, title, body, link)
        VALUES (?, 'withdrawal', 'Withdrawal Requested', 'Your withdrawal request has been submitted for approval.', '/dashboard.html?shop_id=' || ?)
    ");
    $stmt->execute([$shop_id, $shop_id]);

    json_ok(['message' => 'Withdrawal request submitted successfully!']);
}

// ─── ACTION: APPROVE / REJECT (Admin) ──────────────────────────
if ($action === 'update_status') {
    require_admin();
    $input  = get_json_input();
    $id     = (int)($input['withdrawal_id'] ?? 0);
    $status = in_array($input['status'] ?? '', ['approved', 'completed', 'rejected']) ? $input['status'] : '';

    if (!$id || !$status) {
        json_error('withdrawal_id and valid status required', 400);
    }

    $pdo  = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM withdrawals WHERE withdrawal_id = ?");
    $stmt->execute([$id]);
    $w = $stmt->fetch();

    if (!$w) json_error('Withdrawal record not found', 404);

    // If rejected, refund balance
    if ($status === 'rejected' && $w['status'] !== 'rejected') {
        $stmt = $pdo->prepare("UPDATE shops SET available_balance = available_balance + ? WHERE shop_id = ?");
        $stmt->execute([$w['amount'], $w['shop_id']]);
    }

    $stmt = $pdo->prepare("UPDATE withdrawals SET status = ? WHERE withdrawal_id = ?");
    $stmt->execute([$status, $id]);

    json_ok(['message' => "Withdrawal status updated to {$status}"]);
}

json_error('Invalid action', 400);
