<?php
/**
 * Gemtrove - Freelancer Escrow & Order Delivery Pipeline API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? '';

// Merchant view: get freelancer orders for shop
if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $stmt = $pdo->prepare("
        SELECT fo.*, o.customer_name, o.customer_email, o.total_amount
        FROM freelancer_orders fo
        JOIN orders o ON fo.order_id = o.order_id
        WHERE fo.shop_id = ? ORDER BY fo.service_order_id DESC
    ");
    $stmt->execute([$shop_id]);
    json_ok($stmt->fetchAll());
}

// Merchant action: deliver work
if ($action === 'deliver') {
    $input = get_json_input();
    $service_order_id = (int)($input['service_order_id'] ?? 0);
    $deliverables_url = trim($input['deliverables_url'] ?? '');
    $delivery_notes   = trim($input['delivery_notes'] ?? '');

    $stmt = $pdo->prepare("SELECT shop_id FROM freelancer_orders WHERE service_order_id = ?");
    $stmt->execute([$service_order_id]);
    $fo = $stmt->fetch();

    if (!$fo) json_error('Service order not found.');
    require_shop_access((int)$fo['shop_id']);

    $stmt = $pdo->prepare("
        UPDATE freelancer_orders 
        SET status = 'delivered', deliverables_url = ?, delivery_notes = ? 
        WHERE service_order_id = ?
    ");
    $stmt->execute([$deliverables_url, $delivery_notes, $service_order_id]);

    json_ok([], 'Deliverables submitted for buyer approval.');
}

// Buyer action: approve work & release escrow
if ($action === 'approve') {
    $input = get_json_input();
    $service_order_id = (int)($input['service_order_id'] ?? 0);

    $stmt = $pdo->prepare("SELECT * FROM freelancer_orders WHERE service_order_id = ?");
    $stmt->execute([$service_order_id]);
    $fo = $stmt->fetch();

    if (!$fo) json_error('Service order not found.');

    $pdo->beginTransaction();
    try {
        // Mark approved
        $pdo->prepare("UPDATE freelancer_orders SET status = 'approved' WHERE service_order_id = ?")
            ->execute([$service_order_id]);

        // Move funds from escrow to available balance
        $amount = (float)$fo['escrow_amount'];
        $shop_id = (int)$fo['shop_id'];

        $pdo->prepare("
            UPDATE shops 
            SET escrow_balance = GREATEST(0, escrow_balance - ?),
                available_balance = available_balance + ?
            WHERE shop_id = ?
        ")->execute([$amount, $amount, $shop_id]);

        // Mark order complete
        $pdo->prepare("UPDATE orders SET order_status = 'completed', fulfillment_status = 'fulfilled' WHERE order_id = ?")
            ->execute([$fo['order_id']]);

        $pdo->commit();
        json_ok([], 'Work approved and escrow released to seller.');
    } catch (Throwable $e) {
        $pdo->rollBack();
        json_error('Failed to approve: ' . $e->getMessage(), 500);
    }
}

// Buyer action: request revision
if ($action === 'revision') {
    $input = get_json_input();
    $service_order_id = (int)($input['service_order_id'] ?? 0);
    $notes            = trim($input['delivery_notes'] ?? '');

    $stmt = $pdo->prepare("SELECT revisions_used, revisions_allowed FROM freelancer_orders WHERE service_order_id = ?");
    $stmt->execute([$service_order_id]);
    $fo = $stmt->fetch();
    
    if (!$fo) json_error('Service order not found.');
    if ($fo['revisions_used'] >= $fo['revisions_allowed']) {
        json_error('You have exhausted your allowed revisions for this order.');
    }

    $pdo->prepare("
        UPDATE freelancer_orders 
        SET status = 'revision_requested', revisions_used = revisions_used + 1, revision_count = revision_count + 1, delivery_notes = ?
        WHERE service_order_id = ?
    ")->execute([$notes, $service_order_id]);

    json_ok([], 'Revision request sent to seller.');
}

// Buyer action: escalate to admin dispute
if ($action === 'escalate') {
    $input = get_json_input();
    $service_order_id = (int)($input['service_order_id'] ?? 0);
    $reason           = trim($input['reason'] ?? '');

    $stmt = $pdo->prepare("SELECT shop_id FROM freelancer_orders WHERE service_order_id = ?");
    $stmt->execute([$service_order_id]);
    $fo = $stmt->fetch();

    if (!$fo) json_error('Service order not found.');

    $pdo->prepare("UPDATE freelancer_orders SET status = 'escalated' WHERE service_order_id = ?")
        ->execute([$service_order_id]);

    $pdo->prepare("INSERT INTO freelancer_disputes (service_order_id, shop_id, reason, status) VALUES (?, ?, ?, 'open')")
        ->execute([$service_order_id, $fo['shop_id'], $reason]);

    json_ok([], 'Dispute escalated to Gemtrove Admin.');
}

json_error('Invalid action.', 400);
