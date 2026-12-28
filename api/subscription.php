<?php
/**
 * Gemtrove - Subscription, Activation & Yearly Billing API
 * Store plan:     ₦15,000 NGN / $10 USD per year
 * Portfolio plan: ₦5,000 NGN  / $3  USD per year
 * No monthly billing — annual only.
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? $_POST['action'] ?? 'status';

// ─── Geo-Localized MRR Pricing Helper ───────────────────────────────────────
// Nigeria (NG): Free Forever + Enterprise (Custom)
// Rest of World: Hard $9.99 USD/mo equivalent with 7-Day Free Trial via Stripe
// Native Stripe currencies: ZAR (South Africa), INR (India), GBP, EUR, CAD, AUD, USD
function get_localized_pricing(string $country): array {
    $cc = strtoupper(trim($country ?: 'US'));
    $euroCountries = ['DE','FR','NL','ES','IT','IE','BE','AT','PT','FI','GR','LU','SK','SI','EE','LV','LT','CY','MT','HR'];

    if ($cc === 'NG') {
        return [
            'country'         => 'NG',
            'is_free_region'  => true,
            'trial_days'      => 0,
            'currency'        => 'NGN',
            'symbol'          => '₦',
            'monthly_amount'  => 0.00,
            'monthly_minor'   => 0,
            'monthly_display' => '₦0',
            'annual_amount'   => 0.00,
            'annual_minor'    => 0,
            'annual_display'  => '₦0',
            'due_today'       => '₦0',
            'gateway'         => 'free',
            'trial_end_date'  => null,
            'region_label'    => 'Nigeria · Free Forever Plan',
        ];
    }

    $map = [
        'ZA' => ['currency' => 'ZAR', 'symbol' => 'R',   'mo' => 179.00,  'mo_minor' => 17900, 'yr' => 1718.00, 'yr_minor' => 171800, 'label' => 'South Africa (ZAR)'],
        'IN' => ['currency' => 'INR', 'symbol' => '₹',   'mo' => 849.00,  'mo_minor' => 84900, 'yr' => 8150.00, 'yr_minor' => 815000, 'label' => 'India (INR)'],
        'GB' => ['currency' => 'GBP', 'symbol' => '£',   'mo' => 7.99,    'mo_minor' => 799,   'yr' => 76.70,   'yr_minor' => 7670,   'label' => 'United Kingdom (GBP)'],
        'CA' => ['currency' => 'CAD', 'symbol' => 'CA$', 'mo' => 13.99,   'mo_minor' => 1399,  'yr' => 134.30,  'yr_minor' => 13430,  'label' => 'Canada (CAD)'],
        'AU' => ['currency' => 'AUD', 'symbol' => 'A$',  'mo' => 14.99,   'mo_minor' => 1499,  'yr' => 143.90,  'yr_minor' => 14390,  'label' => 'Australia (AUD)'],
    ];
    if (in_array($cc, $euroCountries, true)) {
        $p = ['currency' => 'EUR', 'symbol' => '€', 'mo' => 9.49, 'mo_minor' => 949, 'yr' => 91.10, 'yr_minor' => 9110, 'label' => 'Europe (EUR)'];
    } else {
        $p = $map[$cc] ?? ['currency' => 'USD', 'symbol' => '$', 'mo' => 9.99, 'mo_minor' => 999, 'yr' => 95.90, 'yr_minor' => 9590, 'label' => 'Global (USD)'];
    }

    $fmt = function (float $amt, string $sym, string $cur): string {
        if (in_array($cur, ['ZAR', 'INR'], true)) return $sym . number_format($amt, 0);
        return $sym . number_format($amt, 2);
    };

    return [
        'country'         => $cc,
        'is_free_region'  => false,
        'trial_days'      => 7,
        'currency'        => $p['currency'],
        'symbol'          => $p['symbol'],
        'monthly_amount'  => $p['mo'],
        'monthly_minor'   => $p['mo_minor'],
        'monthly_display' => $fmt($p['mo'], $p['symbol'], $p['currency']),
        'annual_amount'   => $p['yr'],
        'annual_minor'    => $p['yr_minor'],
        'annual_display'  => $fmt($p['yr'], $p['symbol'], $p['currency']),
        'due_today'       => $p['symbol'] . '0',
        'gateway'         => 'stripe',
        'trial_end_date'  => date('M j, Y', strtotime('+7 days')),
        'region_label'    => $p['label'],
    ];
}

function get_plan_price(string $mode, string $country): array {
    $loc = get_localized_pricing($country);
    return [
        'amount'   => $loc['monthly_amount'],
        'display'  => $loc['is_free_region'] ? '₦0/month (Free)' : ($loc['monthly_display'] . '/mo · 7-day free trial'),
        'currency' => $loc['currency'],
        'gateway'  => $loc['gateway'],
        'plan'     => $mode === 'portfolio' ? 'portfolio' : 'store',
    ];
}

// ─── ACTION: PUBLIC PRICING LOOKUP ──────────────────────────────────────────
if ($action === 'pricing') {
    $country = strtoupper(trim($_GET['country'] ?? ''));
    if (!$country) $country = strtoupper($_SERVER['HTTP_CF_IPCOUNTRY'] ?? 'US');
    json_ok(get_localized_pricing($country));
}

// ─── ACTION: START 7-DAY FREE TRIAL (WORKS PRE-SIGNUP OR LOGGED IN!) ────────
if ($action === 'start_trial') {
    $input    = get_json_input();
    $country  = strtoupper(trim($input['country'] ?? 'US'));
    $interval = ($input['interval'] ?? 'month') === 'year' ? 'year' : 'month';
    $email    = strtolower(trim($input['email'] ?? ''));
    $shopId   = (int)($input['shop_id'] ?? 0);
    $mode     = trim($input['mode'] ?? 'storefront');
    $loc      = get_localized_pricing($country);

    if ($loc['is_free_region']) {
        json_ok(['is_free' => true, 'redirect_url' => $shopId ? '/studio' : '/login?next=/setup'], 'Gemtrove is 100% free in Nigeria!');
    }

    $pdo = get_pdo();
    $gwStmt = $pdo->query("SELECT * FROM payment_gateways WHERE gateway_name = 'stripe' LIMIT 1");
    $gw = $gwStmt->fetch();
    $stripeSecret = trim($gw['secret_key'] ?? '');
    if (!$stripeSecret) {
        json_error('Stripe is not configured yet in Network Admin -> Gateways.', 503);
    }

    $unitAmount  = $interval === 'year' ? $loc['annual_minor'] : $loc['monthly_minor'];
    $platformUrl = rtrim(get_platform_setting('platform_url', 'https://gemtrove.shop'), '/');
    $successUrl  = $shopId
        ? "$platformUrl/setup?sub_success=1&shop_id=$shopId&session_id={CHECKOUT_SESSION_ID}"
        : "$platformUrl/login?next=/setup&trial_session_id={CHECKOUT_SESSION_ID}&country=" . urlencode($country);
    $cancelUrl   = "$platformUrl/pricing?cancelled=1&country=" . urlencode($country);

    $postFields = [
        'mode'                                                     => 'subscription',
        'payment_method_collection'                                => 'always',
        'allow_promotion_codes'                                    => 'true',
        'success_url'                                              => $successUrl,
        'cancel_url'                                               => $cancelUrl,
        'subscription_data[trial_period_days]'                     => '7',
        'subscription_data[metadata][country]'                     => $country,
        'subscription_data[metadata][shop_id]'                     => (string)$shopId,
        'subscription_data[metadata][mode]'                        => $mode,
        'line_items[0][quantity]'                                  => '1',
        'line_items[0][price_data][currency]'                      => strtolower($loc['currency']),
        'line_items[0][price_data][unit_amount]'                   => (string)$unitAmount,
        'line_items[0][price_data][recurring][interval]'           => $interval,
        'line_items[0][price_data][product_data][name]'            => 'Gemtrove Pro — 7-Day Free Trial',
        'line_items[0][price_data][product_data][description]'     => 'Full access to storefront, freelancer portfolio, custom domains & analytics. $0 charged today; cancel anytime before ' . $loc['trial_end_date'] . '.',
    ];
    if ($email && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $postFields['customer_email'] = $email;
    }

    $ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($postFields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERPWD        => $stripeSecret . ':',
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = json_decode((string)$raw, true);

    if ($code >= 200 && $code < 300 && !empty($json['url'])) {
        try {
            $pdo->prepare("
                INSERT INTO payment_sessions (order_id, gateway, gateway_ref, amount, currency, status, metadata_json)
                VALUES (NULL, 'stripe', ?, ?, ?, 'pending', ?)
            ")->execute([$json['id'], $interval === 'year' ? $loc['annual_amount'] : $loc['monthly_amount'], $loc['currency'], json_encode(['type' => 'trial_subscription', 'shop_id' => $shopId, 'country' => $country, 'email' => $email])]);
        } catch (Throwable $e) {}

        json_ok([
            'checkout_url' => $json['url'],
            'session_id'   => $json['id'],
            'trial_days'   => 7,
            'currency'     => $loc['currency'],
        ], 'Redirecting to secure Stripe 7-day free trial…');
    }

    json_error($json['error']['message'] ?? 'Could not create Stripe trial session.', 502);
}

// ─── ACTION: ENTERPRISE LEAD CAPTURE (NG & GLOBAL) ──────────────────────────
if ($action === 'enterprise_lead') {
    $input   = get_json_input();
    $name    = trim($input['name'] ?? '');
    $email   = strtolower(trim($input['email'] ?? ''));
    $company = trim($input['company'] ?? '');
    $phone   = trim($input['phone'] ?? '');
    $notes   = trim($input['notes'] ?? '');
    if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('Please enter your name and a valid work email.', 422);
    }
    $pdo = get_pdo();
    try {
        $pdo->prepare("INSERT INTO notifications (shop_id, type, title, body, link) VALUES (1, 'enterprise', ?, ?, '/admin')")
            ->execute(["Enterprise Lead: $name ($company)", "Email: $email | Phone: $phone | Notes: $notes"]);
    } catch (Throwable $e) {}
    @mail(get_platform_setting('support_email', 'support@gemtrove.shop'), "Gemtrove Enterprise Inquiry — $name", "Name: $name\nEmail: $email\nCompany: $company\nPhone: $phone\n\n$notes");
    json_ok([], 'Thanks! Our Enterprise team will reach out within 24 hours.');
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