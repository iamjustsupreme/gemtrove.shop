<?php
/**
 * checkout_session.php — Creates real payment sessions
 * Paystack for NGN, Stripe for all other currencies
 * POST body: { product_id, cart_id?, bundle_id?, customer_name, customer_email, customer_phone,
 *              shipping_address?, requirements_text?, service_tier?, variants?, coupon_code?, total_amount }
 */
require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405); echo json_encode(['status'=>'error','message'=>'Method not allowed']); exit;
}

$body = json_decode(file_get_contents('php://input'), true);

// ── Validate Inputs ──────────────────────────────────────────
$productId   = (int)($body['product_id'] ?? 0);
$cartId      = (int)($body['cart_id'] ?? 0);
$bundleId    = (int)($body['bundle_id'] ?? 0);
$custName    = trim($body['customer_name'] ?? '');
$custEmail   = trim($body['customer_email'] ?? '');
$custPhone   = trim($body['customer_phone'] ?? '');
$shipAddress = trim($body['shipping_address'] ?? '');
$requirements = trim($body['requirements_text'] ?? '');
$serviceTier = $body['service_tier'] ?? 'basic';
$variantsJson = $body['variants'] ?? null;
$couponCode  = trim($body['coupon_code'] ?? '');
$totalAmount = (float)($body['total_amount'] ?? 0);
$tipAmount   = (float)($body['tip_amount'] ?? 0);
$affiliateCode = trim($body['affiliate_code'] ?? '');
$callbackUrl = $body['callback_url'] ?? (
    (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/order_success.html'
);

if (!$custName || !$custEmail || !filter_var($custEmail, FILTER_VALIDATE_EMAIL)) {
    echo json_encode(['status'=>'error','message'=>'Valid name and email are required']); exit;
}

// ── Resolve shop & currency ──────────────────────────────────
$shop = null;
if ($productId) {
    $stmt = $pdo->prepare("SELECT s.*, p.product_id, p.title, p.price, p.product_type, p.service_tiers_json FROM products p JOIN shops s ON s.shop_id = p.shop_id WHERE p.product_id = ?");
    $stmt->execute([$productId]);
    $shop = $stmt->fetch();
} elseif ($bundleId) {
    $stmt = $pdo->prepare("SELECT s.* FROM bundles b JOIN shops s ON s.shop_id = b.shop_id WHERE b.bundle_id = ?");
    $stmt->execute([$bundleId]);
    $shop = $stmt->fetch();
} elseif ($cartId) {
    $stmt = $pdo->prepare("SELECT s.* FROM carts c JOIN shops s ON s.shop_id = c.shop_id WHERE c.cart_id = ?");
    $stmt->execute([$cartId]);
    $shop = $stmt->fetch();
}

if (!$shop) { echo json_encode(['status'=>'error','message'=>'Could not resolve shop']); exit; }

$currency = strtoupper($shop['currency'] ?? 'USD');
$shopId   = $shop['shop_id'];

// Coupon discount
$discountAmount = 0;
if ($couponCode) {
    $cpStmt = $pdo->prepare("SELECT * FROM coupons WHERE code = ? AND shop_id = ? AND is_active = 1 AND (expires_at IS NULL OR expires_at > NOW()) AND (usage_limit IS NULL OR used_count < usage_limit)");
    $cpStmt->execute([$couponCode, $shopId]);
    $coupon = $cpStmt->fetch();
    if ($coupon) {
        $discountAmount = $coupon['discount_type'] === 'percent' 
            ? $totalAmount * ($coupon['discount_value'] / 100) 
            : (float)$coupon['discount_value'];
        $discountAmount = min($discountAmount, $totalAmount);
    }
}

$finalAmount = max(0, $totalAmount - $discountAmount + $tipAmount);

// ── Create Order Record (pending payment) ────────────────────
$reviewToken = bin2hex(random_bytes(16));
$orderStmt = $pdo->prepare("
    INSERT INTO orders (shop_id, product_id, bundle_id, cart_id, customer_name, customer_email, customer_phone,
                        shipping_address, requirements_text, service_tier, variant_json, coupon_code,
                        total_amount, discount_amount, tip_amount, order_status, payment_status, review_token)
    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,'pending','unpaid',?)
");
$orderStmt->execute([
    $shopId, $productId ?: null, $bundleId ?: null, $cartId ?: null,
    $custName, $custEmail, $custPhone,
    $shipAddress, $requirements, $serviceTier,
    $variantsJson ? json_encode($variantsJson) : null,
    $couponCode ?: null,
    $finalAmount, $discountAmount, $tipAmount,
    $reviewToken
]);
$orderId = $pdo->lastInsertId();

// ── Handle Booking / Appointments ────────────────────────────
$apptDate = trim($body['appointment_date'] ?? '');
$apptTime = trim($body['appointment_time'] ?? '');
$apptTz   = trim($body['timezone'] ?? '');

if ($apptDate && $apptTime) {
    // Check conflict
    $cStmt = $pdo->prepare("SELECT appointment_id FROM appointments WHERE shop_id = ? AND service_id = ? AND appointment_date = ? AND appointment_time = ? AND status = 'scheduled'");
    $cStmt->execute([$shopId, $productId, $apptDate, $apptTime]);
    if ($cStmt->fetch()) {
        echo json_encode(['status'=>'error','message'=>'This time slot was just booked. Please select another.']); exit;
    }
    
    $pdo->prepare("INSERT INTO appointments (shop_id, order_id, service_id, buyer_email, buyer_name, appointment_date, appointment_time, timezone, status) VALUES (?,?,?,?,?,?,?,?,'scheduled')")
        ->execute([$shopId, $orderId, $productId, $custEmail, $custName, $apptDate, $apptTime, $apptTz]);
}

// ── Handle A/B Testing ───────────────────────────────────────
$abTestId  = (int)($body['ab_test_id'] ?? 0);
$abVariant = trim($body['ab_variant'] ?? '');
if ($abTestId && ($abVariant === 'a' || $abVariant === 'b')) {
    $col = $abVariant === 'a' ? 'variant_a_conversions' : 'variant_b_conversions';
    $pdo->prepare("UPDATE ab_tests SET $col = $col + 1 WHERE test_id = ?")->execute([$abTestId]);
}

if ($affiliateCode) {
    $stmt = $pdo->prepare("SELECT affiliate_id, commission_rate FROM affiliates WHERE affiliate_code = ? AND shop_id = ?");
    $stmt->execute([$affiliateCode, $shopId]);
    $aff = $stmt->fetch();
    if ($aff) {
        $comm = ($totalAmount - $discountAmount) * ($aff['commission_rate'] / 100);
        $pdo->prepare("INSERT INTO referrals (affiliate_id, order_id, commission_amount, status) VALUES (?, ?, ?, 'pending')")
            ->execute([$aff['affiliate_id'], $orderId, $comm]);
    }
}

// ── Get Gateway Keys (server-side only) ─────────────────────
$gwStmt = $pdo->prepare("SELECT * FROM payment_gateways WHERE gateway_name = ? AND is_active = 1");

if ($currency === 'NGN') {
    // ── Paystack ─────────────────────────────────────────────
    $gwStmt->execute(['paystack']);
    $gw = $gwStmt->fetch();
    if (!$gw || !$gw['secret_key']) {
        echo json_encode(['status'=>'error','message'=>'Paystack not configured. Contact site admin.']); exit;
    }
    
    $paystackRef = 'GT_' . $orderId . '_' . time();
    $amountKobo  = (int)($finalAmount * 100); // Paystack uses kobo
    
    $payload = json_encode([
        'email'         => $custEmail,
        'amount'        => $amountKobo,
        'currency'      => 'NGN',
        'reference'     => $paystackRef,
        'callback_url'  => $callbackUrl . '?order_id=' . $orderId . '&gateway=paystack&ref=' . $paystackRef,
        'metadata'      => ['order_id' => $orderId, 'customer_name' => $custName],
    ]);
    
    $ch = curl_init('https://api.paystack.co/transaction/initialize');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Authorization: Bearer ' . $gw['secret_key']],
    ]);
    $response = json_decode(curl_exec($ch), true);
    curl_close($ch);
    
    if (!($response['status'] ?? false)) {
        echo json_encode(['status'=>'error','message'=>$response['message'] ?? 'Paystack initialization failed']); exit;
    }
    
    // Log payment session
    $pdo->prepare("INSERT INTO payment_sessions (order_id, gateway, gateway_ref, amount, currency) VALUES (?,?,?,?,?)")
        ->execute([$orderId, 'paystack', $paystackRef, $finalAmount, 'NGN']);
    
    // Update order with gateway info
    $pdo->prepare("UPDATE orders SET payment_gateway = 'paystack', payment_ref = ? WHERE order_id = ?")
        ->execute([$paystackRef, $orderId]);
    
    echo json_encode([
        'status' => 'success',
        'data'   => [
            'gateway'       => 'paystack',
            'order_id'      => $orderId,
            'authorization_url' => $response['data']['authorization_url'],
            'reference'     => $paystackRef,
            'public_key'    => $gw['public_key'],
        ]
    ]);

} else {
    // ── Stripe ───────────────────────────────────────────────
    $gwStmt->execute(['stripe']);
    $gw = $gwStmt->fetch();
    if (!$gw || !$gw['secret_key']) {
        echo json_encode(['status'=>'error','message'=>'Stripe not configured. Contact site admin.']); exit;
    }
    
    $stripeRef = 'GT_' . $orderId . '_' . time();
    $amountCents = (int)($finalAmount * 100);
    
    // Build Stripe Checkout Session via API
    $lineItems = [[
        'price_data' => [
            'currency'     => strtolower($currency),
            'unit_amount'  => $amountCents,
            'product_data' => [
                'name' => $shop['title'] ?? ('Order #' . $orderId),
            ],
        ],
        'quantity' => 1,
    ]];
    
    $sessionData = http_build_query([
        'mode'                   => 'payment',
        'success_url'            => $callbackUrl . '?order_id=' . $orderId . '&gateway=stripe&ref=' . $stripeRef,
        'cancel_url'             => $callbackUrl . '?cancelled=1&order_id=' . $orderId,
        'customer_email'         => $custEmail,
        'client_reference_id'   => (string)$orderId,
        'payment_intent_data[metadata][order_id]' => $orderId,
        'line_items[0][price_data][currency]'    => strtolower($currency),
        'line_items[0][price_data][unit_amount]' => $amountCents,
        'line_items[0][price_data][product_data][name]' => $shop['title'] ?? 'Order #' . $orderId,
        'line_items[0][quantity]' => 1,
    ]);
    
    $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $sessionData,
        CURLOPT_USERPWD        => $gw['secret_key'] . ':',
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $response = json_decode(curl_exec($ch), true);
    curl_close($ch);
    
    if (isset($response['error'])) {
        echo json_encode(['status'=>'error','message'=>$response['error']['message'] ?? 'Stripe error']); exit;
    }
    
    // Log payment session
    $pdo->prepare("INSERT INTO payment_sessions (order_id, gateway, gateway_ref, amount, currency) VALUES (?,?,?,?,?)")
        ->execute([$orderId, 'stripe', $response['id'], $finalAmount, $currency]);
    
    $pdo->prepare("UPDATE orders SET payment_gateway = 'stripe', payment_ref = ? WHERE order_id = ?")
        ->execute([$response['id'], $orderId]);
    
    echo json_encode([
        'status' => 'success',
        'data'   => [
            'gateway'     => 'stripe',
            'order_id'    => $orderId,
            'checkout_url'=> $response['url'],
            'session_id'  => $response['id'],
            'public_key'  => $gw['public_key'],
        ]
    ]);
}
