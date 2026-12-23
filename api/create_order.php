<?php
/**
 * Gemtrove - Create Order API (Hardened)
 * Recalculates prices server-side, stores affiliate attribution, does NOT credit
 * merchant balances until payment webhook verifies (for online/crypto gateways).
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['POST', 'OPTIONS']);

$pdo   = get_pdo();
$input = get_json_input();

$shop_id          = (int)($input['shop_id'] ?? 0);
$product_id       = (int)($input['product_id'] ?? 0);
$customer_name    = trim($input['customer_name'] ?? '');
$customer_email   = strtolower(trim($input['customer_email'] ?? ''));
$customer_phone   = trim($input['customer_phone'] ?? '');
$shipping_address = trim($input['shipping_address'] ?? '');
$requirements     = trim($input['requirements_text'] ?? '');
$service_tier     = trim($input['service_tier'] ?? 'basic');
$quantity         = max(1, (int)($input['quantity'] ?? 1));
$coupon_code      = strtoupper(trim($input['coupon_code'] ?? ''));
$affiliate_code   = strtoupper(trim($input['affiliate_code'] ?? ''));
$tip_amount       = max(0.0, (float)($input['tip_amount'] ?? 0.00));
$payment_gateway  = strtolower(trim($input['payment_gateway'] ?? 'manual'));

if (!$shop_id || !$product_id || !$customer_name || !filter_var($customer_email, FILTER_VALIDATE_EMAIL)) {
    json_error('Shop, product, name, and valid email are required.', 422);
}

$stmt = $pdo->prepare("SELECT p.*, s.currency_code, s.user_country, s.feclespay_enabled FROM products p JOIN shops s ON s.shop_id = p.shop_id WHERE p.product_id = ? AND p.shop_id = ?");
$stmt->execute([$product_id, $shop_id]);
$product = $stmt->fetch();
if (!$product) json_error('Product not found.', 404);

// Server-side base price calculation
$unitPrice = (float)$product['price'];
if ($product['product_type'] === 'service' && !empty($product['service_tiers_json'])) {
    $tiers = json_decode($product['service_tiers_json'], true);
    if (is_array($tiers) && isset($tiers[$service_tier]['price'])) {
        $unitPrice = (float)$tiers[$service_tier]['price'];
    }
}
$subtotal = round($unitPrice * $quantity, 2);

// Validate coupon on unified `coupons` table
$discount = 0.00;
$appliedCoupon = null;
if ($coupon_code) {
    $cStmt = $pdo->prepare("SELECT * FROM coupons WHERE shop_id = ? AND code = ? AND is_active = 1 LIMIT 1");
    $cStmt->execute([$shop_id, $coupon_code]);
    $cpn = $cStmt->fetch();
    if ($cpn && (empty($cpn['expires_at']) || strtotime($cpn['expires_at']) >= time()) && ($cpn['usage_limit'] === null || (int)$cpn['used_count'] < (int)$cpn['usage_limit'])) {
        if ($cpn['min_order_amount'] === null || $subtotal >= (float)$cpn['min_order_amount']) {
            $discount = ($cpn['discount_type'] === 'percent')
                ? round($subtotal * ((float)$cpn['discount_value'] / 100), 2)
                : min($subtotal, (float)$cpn['discount_value']);
            $appliedCoupon = $cpn['code'];
        }
    }
}

$totalAmount = max(0.00, round($subtotal - $discount + $tip_amount, 2));
$currency    = strtoupper($product['currency_code'] ?: 'USD');

// Validate FeclesPay eligibility if chosen
if ($payment_gateway === 'feclespay') {
    $ngOnly = get_platform_setting('feclespay_ng_only', '1') === '1';
    if ($ngOnly && strtoupper($product['user_country'] ?? '') !== 'NG') {
        json_error('FeclesPay crypto checkout is only available for Nigerian sellers & freelancers.', 403);
    }
    if ((int)$product['feclespay_enabled'] !== 1) {
        json_error('This seller has not enabled crypto payments.', 403);
    }
}

$pdo->beginTransaction();
try {
    $reviewToken = bin2hex(random_bytes(16));
    $pdo->prepare("
        INSERT INTO orders (
            shop_id, customer_name, customer_email, customer_phone, shipping_address,
            total_amount, discount_amount, tip_amount, currency_code,
            order_status, fulfillment_status, payment_status, payment_gateway,
            coupon_code, affiliate_code, service_tier, review_token
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'unfulfilled', 'unpaid', ?, ?, ?, ?, ?)
    ")->execute([
        $shop_id, $customer_name, $customer_email, $customer_phone, $shipping_address,
        $totalAmount, $discount, $tip_amount, $currency,
        $payment_gateway, $appliedCoupon, $affiliate_code ?: null, $service_tier, $reviewToken
    ]);
    $order_id = (int)$pdo->lastInsertId();

    $pdo->prepare("INSERT INTO order_items (order_id, product_id, title, quantity, price) VALUES (?, ?, ?, ?, ?)")
        ->execute([$order_id, $product_id, $product['title'], $quantity, $unitPrice]);

    if ($product['product_type'] === 'digital') {
        $issuedKey = null;
        $kStmt = $pdo->prepare("SELECT key_id, license_key FROM license_keys WHERE product_id = ? AND status = 'available' LIMIT 1");
        $kStmt->execute([$product_id]);
        $keyRow = $kStmt->fetch();
        if ($keyRow) {
            $issuedKey = $keyRow['license_key'];
            $pdo->prepare("UPDATE license_keys SET status = 'issued', order_id = ? WHERE key_id = ?")->execute([$order_id, $keyRow['key_id']]);
        }
        $pdo->prepare("INSERT INTO order_deliverables (order_id, file_url, license_key) VALUES (?, ?, ?)")
            ->execute([$order_id, $product['digital_file_url'] ?? '', $issuedKey]);
    } elseif ($product['product_type'] === 'service') {
        $pdo->prepare("
            INSERT INTO freelancer_orders (order_id, shop_id, service_tier, requirements_text, status, escrow_amount)
            VALUES (?, ?, ?, ?, ?, ?)
        ")->execute([$order_id, $shop_id, $service_tier, $requirements, $requirements ? 'in_progress' : 'pending_requirements', $totalAmount]);
    } else {
        if ((int)$product['stock'] > 0) {
            $pdo->prepare("UPDATE products SET stock = GREATEST(0, stock - ?) WHERE product_id = ?")->execute([$quantity, $product_id]);
        }
    }

    // Notify seller of new order
    try {
        $pdo->prepare("INSERT INTO notifications (shop_id, type, title, body, link) VALUES (?, 'order', ?, ?, ?)")
            ->execute([$shop_id, "New Order #$order_id", "$customer_name ordered {$product['title']} (\$$totalAmount $currency).", "/dashboard.html"]);
    } catch (Throwable $e) {}

    $pdo->commit();

    json_created([
        'order_id'        => $order_id,
        'total_amount'    => $totalAmount,
        'discount_amount' => $discount,
        'currency'        => $currency,
        'payment_gateway' => $payment_gateway,
        'payment_status'  => 'unpaid',
    ], 'Order created. Complete payment to confirm.');
} catch (Throwable $e) {
    $pdo->rollBack();
    json_error('Failed to create order: ' . $e->getMessage(), 500);
}
