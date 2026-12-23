<?php
/**
 * Gemtrove - Subscription, Activation & Yearly Billing API
 * Store plan:     ₦15,000 NGN / $10 USD per year
 * Portfolio plan: ₦5,000 NGN  / $3  USD per year
 * No monthly billing — annual only.
 */

require_once __DIR__ . '/db.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? 'status';

// ─── Pricing Helper ─────────────────────────────────────────────
function get_plan_price(string $mode, string $country): array {
    $is_ng = ($country === 'NG');
    $is_portfolio = ($mode === 'portfolio');
    if ($is_ng) {
        $amount  = $is_portfolio ? 5000.00 : 15000.00;
        $display = $is_portfolio ? '₦5,000' : '₦15,000';
        $currency = 'NGN';
        $gateway  = 'paystack';
    } else {
        $amount  = $is_portfolio ? 3.00 : 10.00;
        $display = $is_portfolio ? '$3.00' : '$10.00';
        $currency = 'USD';
        $gateway  = 'stripe';
    }
    return [
        'amount'   => $amount,
        'display'  => $display . '/year',
        'currency' => $currency,
        'gateway'  => $gateway,
        'plan'     => $is_portfolio ? 'portfolio' : 'store',
    ];
}

// ─── ACTION: STATUS (Public or Auth) ───────────────────────────
if ($action === 'status') {
    $shop_id = isset($_GET['shop_id']) ? (int)$_GET['shop_id'] : 0;
    if (!$shop_id) {
        $user = require_auth();
        $pdo  = get_pdo();
        $stmt = $pdo->prepare("SELECT shop_id FROM shops WHERE user_id = ? ORDER BY shop_id DESC LIMIT 1");
        $stmt->execute([$user['user_id']]);
        $s = $stmt->fetch();
        $shop_id = $s ? (int)$s['shop_id'] : 0;
    }

    if (!$shop_id) {
        json_error('Shop ID required', 400);
    }

    $pdo = get_pdo();
    $stmt = $pdo->prepare("
        SELECT shop_id, name, is_active, subscription_status, subscription_expires_at, 
               user_country, billing_currency, currency, mode
        FROM shops WHERE shop_id = ?
    ");
    $stmt->execute([$shop_id]);
    $shop = $stmt->fetch();

    if (!$shop) {
        json_error('Shop not found', 404);
    }

    $country = strtoupper($shop['user_country'] ?? '');
    $mode    = $shop['mode'] ?? 'store';
    $pricing = get_plan_price($mode, $country);

    // Calculate days remaining
    $expires_at = $shop['subscription_expires_at'];
    $days_left  = 0;
    $is_expired = true;

    if ($expires_at) {
        $diff = strtotime($expires_at) - time();
        if ($diff > 0) {
            $days_left  = ceil($diff / 86400);
            $is_expired = false;
        }
    }

    json_ok([
        'shop_id'                 => (int)$shop['shop_id'],
        'name'                    => $shop['name'],
        'is_active'               => (int)$shop['is_active'],
        'subscription_status'     => $shop['subscription_status'] ?? 'none',
        'subscription_expires_at' => $shop['subscription_expires_at'],
        'days_left'               => (int)$days_left,
        'is_expired'              => $is_expired,
        'billing_currency'        => $pricing['currency'],
        'activation_price'        => $pricing['display'],
        'amount_numeric'          => $pricing['amount'],
        'recommended_gateway'     => $pricing['gateway'],
        'plan_type'               => $pricing['plan'],
        'mode'                    => $mode,
    ]);
}

// ─── ACTION: INITIALIZE (Auth Required) ────────────────────────
if ($action === 'initialize') {
    $user    = require_auth();
    $input   = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);

    if (!$shop_id) {
        $pdo = get_pdo();
        $stmt = $pdo->prepare("SELECT shop_id FROM shops WHERE user_id = ? ORDER BY shop_id DESC LIMIT 1");
        $stmt->execute([$user['user_id']]);
        $s = $stmt->fetch();
        $shop_id = $s ? (int)$s['shop_id'] : 0;
    }

    if (!$shop_id) {
        json_error('Shop ID required', 400);
    }

    require_shop_access($shop_id);

    $pdo  = get_pdo();
    $stmt = $pdo->prepare("SELECT shop_id, name, user_country, billing_currency, mode FROM shops WHERE shop_id = ?");
    $stmt->execute([$shop_id]);
    $shop = $stmt->fetch();

    $country = strtoupper($input['country'] ?? $shop['user_country'] ?? '');
    $mode    = $shop['mode'] ?? 'store';
    $pricing = get_plan_price($mode, $country);

    $amount   = $pricing['amount'];
    $currency = $pricing['currency'];
    $gateway  = $pricing['gateway'];
    $planName = ucfirst($mode) . ' Plan — 1 Year';
    $ref      = 'sub_' . bin2hex(random_bytes(12));

    // Log payment session
    $stmt = $pdo->prepare("
        INSERT INTO payment_sessions (order_id, gateway, gateway_ref, amount, currency, status, metadata_json)
        VALUES (NULL, ?, ?, ?, ?, 'pending', ?)
    ");
    $meta = json_encode(['shop_id' => $shop_id, 'type' => 'subscription_activation', 'user_id' => $user['user_id']]);
    $stmt->execute([$gateway, $ref, $amount, $currency, $meta]);
    
    // Callback URL — returns to setup for first activation, dashboard for renewals
    $return_page = $input['return_page'] ?? 'setup';
    $base_url    = (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'];
    if ($return_page === 'dashboard') {
        $callbackUrl = $base_url . '/dashboard.html?shop_id=' . $shop_id . '&sub_success=1&gateway=' . $gateway . '&ref=' . $ref;
    } else {
        $callbackUrl = $base_url . '/setup.html?shop_id=' . $shop_id . '&sub_success=1&gateway=' . $gateway . '&ref=' . $ref;
    }
    
    $gwStmt = $pdo->prepare("SELECT * FROM payment_gateways WHERE gateway_name = ? AND is_active = 1");
    $gwStmt->execute([$gateway]);
    $gw = $gwStmt->fetch();
    if (!$gw || !$gw['secret_key']) {
        // Fallback for demo if gateway is missing
        json_ok([
            'shop_id'     => $shop_id,
            'gateway'     => $gateway,
            'gateway_ref' => $ref,
            'amount'      => $amount,
            'currency'    => $currency,
            'user_email'  => $user['email'],
            'checkout_url'=> null,
            'message'     => 'Subscription payment initialized (Mock Mode - Gateway not setup)',
        ]);
    }

    if ($gateway === 'paystack') {
        $amountKobo = (int)($amount * 100);
        $payload = json_encode([
            'email'         => $user['email'],
            'amount'        => $amountKobo,
            'currency'      => 'NGN',
            'reference'     => $ref,
            'callback_url'  => $callbackUrl,
            'metadata'      => json_decode($meta, true),
        ]);
        $ch = curl_init('https://api.paystack.co/transaction/initialize');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $gw['secret_key']],
        ]);
        $response = json_decode(curl_exec($ch), true);
        curl_close($ch);
        
        json_ok([
            'shop_id'     => $shop_id,
            'gateway'     => $gateway,
            'gateway_ref' => $ref,
            'amount'      => $amount,
            'currency'    => $currency,
            'user_email'  => $user['email'],
            'checkout_url'=> $response['data']['authorization_url'] ?? null,
            'message'     => 'Subscription payment initialized',
        ]);
    } else {
        $amountCents = (int)($amount * 100);
        $sessionData = http_build_query([
            'mode' => 'payment',
            'success_url' => $callbackUrl,
            'cancel_url' => (isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/setup.html',
            'customer_email' => $user['email'],
            'client_reference_id' => $ref,
            'line_items[0][price_data][currency]' => strtolower($currency),
            'line_items[0][price_data][unit_amount]' => $amountCents,
            'line_items[0][price_data][product_data][name]' => 'Gemtrove ' . $planName,
            'line_items[0][quantity]' => 1,
        ]);
        $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $sessionData,
            CURLOPT_USERPWD => $gw['secret_key'] . ':',
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
        ]);
        $response = json_decode(curl_exec($ch), true);
        curl_close($ch);
        
        // Update ref with Stripe session ID
        $pdo->prepare("UPDATE payment_sessions SET gateway_ref = ? WHERE gateway_ref = ?")->execute([$response['id'], $ref]);
        
        json_ok([
            'shop_id'     => $shop_id,
            'gateway'     => $gateway,
            'gateway_ref' => $response['id'],
            'amount'      => $amount,
            'currency'    => $currency,
            'user_email'  => $user['email'],
            'checkout_url'=> $response['url'] ?? null,
            'message'     => 'Subscription payment initialized',
        ]);
    }
}

// ─── ACTION: VERIFY (Auth Required) ────────────────────────────
if ($action === 'verify') {
    $user    = require_auth();
    $input   = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    $ref     = trim($input['gateway_ref'] ?? '');

    if (!$shop_id || !$ref) {
        json_error('shop_id and gateway_ref are required', 400);
    }

    require_shop_access($shop_id);

    $pdo  = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM payment_sessions WHERE gateway_ref = ?");
    $stmt->execute([$ref]);
    $session = $stmt->fetch();

    if (!$session) {
        json_error('Payment session not found. Verification failed.', 404);
    }

    // Prevent double-activation
    if ($session['status'] === 'success') {
        // Already verified, just return current shop status
        $shopRow = $pdo->prepare("SELECT subscription_expires_at FROM shops WHERE shop_id = ?");
        $shopRow->execute([$shop_id]);
        $sh = $shopRow->fetch();
        json_ok([
            'shop_id'                 => $shop_id,
            'is_active'               => 1,
            'subscription_status'     => 'active',
            'subscription_expires_at' => $sh['subscription_expires_at'],
            'message'                 => 'Shop already active.',
        ]);
    }

    $gateway  = $session['gateway'];
    $amount   = (float)$session['amount'];
    $currency = $session['currency'];

    // ── Real Gateway Verification ──
    $gwStmt = $pdo->prepare("SELECT * FROM payment_gateways WHERE gateway_name = ? AND is_active = 1");
    $gwStmt->execute([$gateway]);
    $gw = $gwStmt->fetch();

    $verified = false;

    if ($gw && $gw['secret_key']) {
        if ($gateway === 'paystack') {
            $ch = curl_init("https://api.paystack.co/transaction/verify/" . urlencode($ref));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $gw['secret_key']],
            ]);
            $resp = json_decode(curl_exec($ch), true);
            curl_close($ch);
            if (
                isset($resp['data']['status']) &&
                $resp['data']['status'] === 'success' &&
                (int)$resp['data']['amount'] >= (int)($amount * 100)
            ) {
                $verified = true;
            }
        } elseif ($gateway === 'stripe') {
            $ch = curl_init("https://api.stripe.com/v1/checkout/sessions/" . urlencode($ref));
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_USERPWD => $gw['secret_key'] . ':',
            ]);
            $resp = json_decode(curl_exec($ch), true);
            curl_close($ch);
            if (
                isset($resp['payment_status']) &&
                $resp['payment_status'] === 'paid'
            ) {
                $verified = true;
            }
        }
    } else {
        // Gateway keys not configured in DB
        json_error('Payment gateway not configured. Please add your ' . strtoupper($gateway) . ' secret key in Settings → Payments.', 503);
    }

    if (!$verified) {
        json_error('Payment could not be verified with ' . ucfirst($gateway) . '. Please contact support if you were charged.', 402);
    }

    // Mark session complete
    $pdo->prepare("UPDATE payment_sessions SET status = 'success', completed_at = NOW() WHERE session_id = ?")
        ->execute([$session['session_id']]);

    // Activate / Renew Shop (extend from existing expiry if still active)
    $shopRow = $pdo->prepare("SELECT subscription_expires_at FROM shops WHERE shop_id = ?");
    $shopRow->execute([$shop_id]);
    $sh = $shopRow->fetch();
    $base = ($sh['subscription_expires_at'] && strtotime($sh['subscription_expires_at']) > time())
        ? $sh['subscription_expires_at'] : 'now';
    $expires_at = date('Y-m-d H:i:s', strtotime('+365 days', strtotime($base)));

    $pdo->prepare("
        UPDATE shops
        SET is_active = 1, subscription_status = 'active', subscription_expires_at = ?, updated_at = NOW()
        WHERE shop_id = ?
    ")->execute([$expires_at, $shop_id]);

    // Record subscription row
    $pdo->prepare("
        INSERT INTO shop_subscriptions (shop_id, plan_id, status, starts_at, expires_at)
        VALUES (?, 2, 'active', NOW(), ?)
        ON DUPLICATE KEY UPDATE status = 'active', expires_at = ?
    ")->execute([$shop_id, $expires_at, $expires_at]);

    // Log payment record
    $pdo->prepare("
        INSERT INTO installment_payments (shop_id, amount_paid, payment_date, gateway_ref, month_year)
        VALUES (?, ?, NOW(), ?, ?)
        ON DUPLICATE KEY UPDATE amount_paid = ?
    ")->execute([$shop_id, $amount, $ref, date('Y'), $amount]);

    // Create Notification
    $pdo->prepare("
        INSERT INTO notifications (shop_id, type, title, body, link)
        VALUES (?, 'subscription', 'Subscription Activated!', 'Your annual subscription is now active for 1 year.', ?)
    ")->execute([$shop_id, '/dashboard.html?shop_id=' . $shop_id]);

    json_ok([
        'shop_id'                 => $shop_id,
        'is_active'               => 1,
        'subscription_status'     => 'active',
        'subscription_expires_at' => $expires_at,
        'message'                 => 'Shop successfully activated!',
    ]);
}

// ─── ACTION: INSTALLMENTS (list payment history) ─────────────
if ($action === 'installments') {
    $user    = require_auth();
    $shop_id = (int)($_GET['shop_id'] ?? 0);

    if (!$shop_id) {
        $pdo  = get_pdo();
        $stmt = $pdo->prepare("SELECT shop_id FROM shops WHERE user_id = ? ORDER BY shop_id DESC LIMIT 1");
        $stmt->execute([$user['user_id']]);
        $s = $stmt->fetch();
        $shop_id = $s ? (int)$s['shop_id'] : 0;
    }

    if (!$shop_id) json_error('Shop ID required', 400);
    require_shop_access($shop_id);

    $pdo  = get_pdo();
    $stmt = $pdo->prepare("
        SELECT ip.*, ps.gateway
        FROM installment_payments ip
        LEFT JOIN payment_sessions ps ON ps.gateway_ref = ip.gateway_ref
        WHERE ip.shop_id = ?
        ORDER BY ip.payment_date DESC
        LIMIT 24
    ");
    $stmt->execute([$shop_id]);
    $rows = $stmt->fetchAll();

    json_ok(['payments' => $rows]);
}

json_error('Invalid action', 400);