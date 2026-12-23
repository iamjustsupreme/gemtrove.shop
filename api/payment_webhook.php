<?php
/**
 * payment_webhook.php — Unified signed webhooks for Paystack, Stripe, and FeclesPay
 * Fulfils orders strictly from verified server-to-server webhooks.
 */
require_once __DIR__ . '/bootstrap.php';

$pdo     = get_pdo();
$gateway = strtolower(trim($_GET['gateway'] ?? ''));
$rawBody = file_get_contents('php://input');

// ─── PAYSTACK WEBHOOK ────────────────────────────────────────────────────────
if ($gateway === 'paystack') {
    $gwStmt = $pdo->prepare("SELECT * FROM payment_gateways WHERE gateway_name = 'paystack' LIMIT 1");
    $gwStmt->execute();
    $gw = $gwStmt->fetch();
    $secret = $gw['secret_key'] ?? '';
    if (!$secret) { http_response_code(503); echo 'Gateway not configured'; exit; }

    $hash = hash_hmac('sha512', $rawBody, $secret);
    if (!hash_equals($hash, $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '')) {
        http_response_code(401); echo 'Unauthorized'; exit;
    }

    $event = json_decode($rawBody, true) ?? [];
    if (($event['event'] ?? '') === 'charge.success' && ($event['data']['status'] ?? '') === 'success') {
        $ref = $event['data']['reference'] ?? '';
        if ($ref) mark_order_paid($pdo, 'paystack', $ref, null, false);
    }
    http_response_code(200);
    echo 'OK';
    exit;
}

// ─── STRIPE WEBHOOK ──────────────────────────────────────────────────────────
if ($gateway === 'stripe') {
    $gwStmt = $pdo->prepare("SELECT * FROM payment_gateways WHERE gateway_name = 'stripe' LIMIT 1");
    $gwStmt->execute();
    $gw = $gwStmt->fetch();
    $webhookSecret = $gw['webhook_secret'] ?? '';
    if (!$webhookSecret) { http_response_code(401); echo 'Webhook secret required'; exit; }

    $sig   = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
    $parts = explode(',', $sig);
    $ts = null; $v1 = null;
    foreach ($parts as $part) {
        if (str_contains($part, '=')) {
            [$k, $v] = explode('=', $part, 2);
            if ($k === 't') $ts = $v;
            if ($k === 'v1') $v1 = $v;
        }
    }
    if (!$ts || !$v1 || !hash_equals(hash_hmac('sha256', $ts . '.' . $rawBody, $webhookSecret), $v1)) {
        http_response_code(401); echo 'Unauthorized'; exit;
    }

    $event = json_decode($rawBody, true) ?? [];
    if (($event['type'] ?? '') === 'checkout.session.completed') {
        $sessionId = $event['data']['object']['id'] ?? '';
        if ($sessionId) mark_order_paid($pdo, 'stripe', $sessionId, null, false);
    }
    http_response_code(200);
    echo 'OK';
    exit;
}

// ─── FECLESPAY CRYPTO WEBHOOK ────────────────────────────────────────────────
if ($gateway === 'feclespay') {
    $cfg    = get_feclespay_config();
    $isTest = ($_SERVER['HTTP_X_WEBHOOK_TEST'] ?? '') === '1';
    $key    = $isTest && $cfg['test_key'] ? $cfg['test_key'] : $cfg['api_key'];
    $sig    = $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '';

    if (!$key || !$sig || !hash_equals(hash_hmac('sha256', $rawBody, $key), $sig)) {
        http_response_code(400);
        echo 'Invalid signature';
        exit;
    }

    $evt       = json_decode($rawBody, true) ?? [];
    $eventType = $evt['event'] ?? ($_SERVER['HTTP_X_WEBHOOK_EVENT'] ?? '');
    $fpId      = $evt['id'] ?? '';
    $orderId   = $evt['order_id'] ?? '';

    // Log event for audit trail in Network Admin Panel
    try {
        $pdo->prepare("
            INSERT INTO feclespay_events (feclespay_id, event_type, order_id, is_test, payload_json)
            VALUES (?, ?, ?, ?, ?)
        ")->execute([$fpId, $eventType, (string)$orderId, $isTest ? 1 : 0, $rawBody]);
    } catch (Throwable $e) {}

    if ($eventType === 'payment.completed') {
        $underpaid  = !empty($evt['underpaid']);
        $amountPaid = isset($evt['amount_paid']) ? (float)$evt['amount_paid'] : null;
        if ($fpId) {
            mark_order_paid($pdo, 'feclespay', $fpId, $amountPaid, $underpaid, (int)$orderId);
        }
    } elseif ($eventType === 'payment.expired' || $eventType === 'payment.cancelled') {
        if ($fpId) {
            $pdo->prepare("UPDATE payment_sessions SET status = 'failed' WHERE gateway = 'feclespay' AND gateway_ref = ?")
                ->execute([$fpId]);
        }
    } elseif ($eventType === 'payout.completed' || $eventType === 'payout.rejected') {
        // Optional sync with withdrawals if reference matches
        if ($fpId) {
            $newStatus = ($eventType === 'payout.completed') ? 'approved' : 'rejected';
            $pdo->prepare("UPDATE withdrawals SET status = ?, processed_at = NOW() WHERE payout_details LIKE ? AND status = 'pending'")
                ->execute([$newStatus, '%' . $fpId . '%']);
        }
    }

    http_response_code(200);
    echo 'OK';
    exit;
}

http_response_code(400);
echo 'Unknown gateway';

// ─── UNIFIED ORDER FULFILMENT HELPER ─────────────────────────────────────────
function mark_order_paid(PDO $pdo, string $gateway, string $ref, ?float $amountPaid, bool $underpaid, int $fallbackOrderId = 0): void
{
    $pdo->prepare("UPDATE payment_sessions SET status = 'success', completed_at = NOW() WHERE gateway = ? AND gateway_ref = ?")
        ->execute([$gateway, $ref]);

    $stmt = $pdo->prepare("SELECT * FROM orders WHERE payment_ref = ? OR feclespay_payment_id = ? LIMIT 1");
    $stmt->execute([$ref, $ref]);
    $order = $stmt->fetch();

    if (!$order && $fallbackOrderId > 0) {
        $s2 = $pdo->prepare("SELECT * FROM orders WHERE order_id = ? LIMIT 1");
        $s2->execute([$fallbackOrderId]);
        $order = $s2->fetch();
    }
    if (!$order || $order['payment_status'] === 'paid') {
        return; // Idempotent guard
    }

    $orderId  = (int)$order['order_id'];
    $shopId   = (int)$order['shop_id'];
    $credited = ($amountPaid !== null && $amountPaid > 0) ? $amountPaid : (float)$order['total_amount'];

    $commissionPct = (float)get_platform_setting('platform_commission_pct', '5');
    $netAmount     = max(0, $credited * (1 - ($commissionPct / 100)));

    if ($underpaid) {
        // Hold order for seller review, record actual arrived amount
        $pdo->prepare("UPDATE orders SET payment_status = 'paid', order_status = 'pending', amount_paid = ?, underpaid = 1 WHERE order_id = ?")
            ->execute([$credited, $orderId]);
        try {
            $pdo->prepare("INSERT INTO notifications (shop_id, type, title, body, link) VALUES (?, 'payment', ?, ?, ?)")
                ->execute([$shopId, "Underpaid Crypto Order #$orderId", "Received $credited (underpaid). Please review before fulfilling.", "/dashboard.html"]);
        } catch (Throwable $e) {}
        return;
    }

    $pdo->prepare("UPDATE orders SET payment_status = 'paid', order_status = 'processing', amount_paid = ?, underpaid = 0 WHERE order_id = ?")
        ->execute([$credited, $orderId]);

    // Check if service (escrow) or physical/digital
    $svcStmt = $pdo->prepare("SELECT service_order_id FROM freelancer_orders WHERE order_id = ? LIMIT 1");
    $svcStmt->execute([$orderId]);
    if ($svcStmt->fetch()) {
        $pdo->prepare("UPDATE shops SET escrow_balance = escrow_balance + ? WHERE shop_id = ?")
            ->execute([$netAmount, $shopId]);
    } else {
        $pdo->prepare("UPDATE shops SET available_balance = available_balance + ? WHERE shop_id = ?")
            ->execute([$netAmount, $shopId]);
    }

    // Increment coupon usage if applied
    if (!empty($order['coupon_code'])) {
        $pdo->prepare("UPDATE coupons SET used_count = used_count + 1 WHERE shop_id = ? AND code = ?")
            ->execute([$shopId, $order['coupon_code']]);
    }

    // Affiliate Net-30 referral creation
    if (!empty($order['affiliate_code'])) {
        $affStmt = $pdo->prepare("SELECT * FROM affiliates WHERE affiliate_code = ? AND status = 'active' LIMIT 1");
        $affStmt->execute([$order['affiliate_code']]);
        $aff = $affStmt->fetch();
        if ($aff) {
            $netDays = (int)get_platform_setting('affiliate_net_days', '30');
            $commAmt = round($credited * ((float)$aff['commission_rate'] / 100), 2);
            $pdo->prepare("
                INSERT INTO referrals (affiliate_id, order_id, order_amount, commission_amount, status, available_at)
                VALUES (?, ?, ?, ?, 'pending', DATE_ADD(NOW(), INTERVAL ? DAY))
            ")->execute([$aff['affiliate_id'], $orderId, $credited, $commAmt, $netDays]);
            $pdo->prepare("UPDATE affiliates SET total_conversions = total_conversions + 1, total_earned = total_earned + ? WHERE affiliate_id = ?")
                ->execute([$commAmt, $aff['affiliate_id']]);
        }
    }

    // Notify seller/freelancer
    try {
        $pdo->prepare("INSERT INTO notifications (shop_id, type, title, body, link) VALUES (?, 'order', ?, ?, ?)")
            ->execute([$shopId, "Payment Received — Order #$orderId", "Paid via " . ucfirst($gateway) . " (\$$credited).", "/dashboard.html"]);
    } catch (Throwable $e) {}
}
