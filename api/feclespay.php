<?php
/**
 * Gemtrove - FeclesPay Crypto Gateway API
 * Base URL: https://pay.fecleshost.com.ng/api/v1
 * Strictly gated to Nigerian (NG) sellers & freelancers who opt in!
 *
 * Actions:
 *   GET  ?action=methods        -> public list of 86+ supported coins/networks
 *   GET  ?action=rates&coin=BTC -> public USD rates
 *   GET  ?action=shop_status&shop_id=X -> whether crypto is available/enabled for a shop
 *   POST ?action=create_payment -> create FeclesPay checkout payment for an order
 *   GET  ?action=lookup&id=pay_ -> check payment status
 *   POST ?action=cancel         -> cancel unpaid payment
 *   GET  ?action=balance        -> (admin) FeclesPay account balance
 *   GET  ?action=payments       -> (admin) list FeclesPay payments
 *   GET  ?action=payout_estimate -> (admin) preview payout fee
 *   POST ?action=payout_create  -> (admin) create crypto payout with withdrawal key
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'methods';
$cfg    = get_feclespay_config();

function fp_request(string $method, string $path, array $cfg, ?array $body = null, bool $useWithdrawKey = false, ?string $idempotencyKey = null): array {
    $url = $cfg['base_url'] . '/' . ltrim($path, '/');
    $key = $useWithdrawKey ? $cfg['withdrawal_key'] : $cfg['api_key'];
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
    ];
    if ($key) $headers[] = 'Authorization: Bearer ' . $key;
    if ($idempotencyKey) $headers[] = 'Idempotency-Key: ' . $idempotencyKey;

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body ?? []));
    }
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    return [
        'http_code' => $code,
        'error'     => $err,
        'json'      => json_decode((string)$raw, true),
        'raw'       => $raw,
    ];
}

// ─── PUBLIC: SUPPORTED COINS & NETWORKS ──────────────────────────────────────
if ($action === 'methods') {
    $res = fp_request('GET', '/methods', $cfg);
    if ($res['http_code'] === 200 && isset($res['json']['data'])) {
        json_ok($res['json']['data']);
    }
    json_error('Could not fetch FeclesPay payment methods.', 502);
}

// ─── PUBLIC: CRYPTO RATES ────────────────────────────────────────────────────
if ($action === 'rates') {
    $coin = strtoupper(trim($_GET['coin'] ?? ''));
    $path = $coin ? '/rates?coin=' . urlencode($coin) : '/rates';
    $res  = fp_request('GET', $path, $cfg);
    if ($res['http_code'] === 200 && isset($res['json']['data'])) {
        json_ok($res['json']['data']);
    }
    json_error('Could not fetch crypto rates.', 502);
}

// ─── PUBLIC: CHECK IF SHOP CAN & HAS ENABLED FECLESPAY ───────────────────────
if ($action === 'shop_status') {
    $shopId = (int)($_GET['shop_id'] ?? 0);
    if (!$shopId) json_error('shop_id required.', 400);
    $stmt = $pdo->prepare("SELECT shop_id, user_country, feclespay_enabled FROM shops WHERE shop_id = ?");
    $stmt->execute([$shopId]);
    $shop = $stmt->fetch();
    if (!$shop) json_error('Shop not found.', 404);

    $country  = strtoupper(trim($shop['user_country'] ?? ''));
    $eligible = !$cfg['ng_only'] || $country === 'NG';
    $enabled  = $eligible && ((int)$shop['feclespay_enabled'] === 1) && $cfg['configured'];

    json_ok([
        'shop_id'    => $shopId,
        'country'    => $country,
        'ng_only'    => $cfg['ng_only'],
        'eligible'   => $eligible,
        'enabled'    => $enabled,
        'configured' => $cfg['configured'],
        'mode'       => $cfg['mode'],
    ]);
}

// ─── PUBLIC: CREATE FECLESPAY PAYMENT FOR ORDER ──────────────────────────────
if ($action === 'create_payment') {
    if (!$cfg['configured']) json_error('FeclesPay crypto gateway is not configured yet.', 503);

    $input      = get_json_input();
    $orderId    = (int)($input['order_id'] ?? 0);
    $amount     = (float)($input['amount'] ?? 0);
    $currency   = strtoupper(trim($input['currency'] ?? 'USD'));
    $shopId     = (int)($input['shop_id'] ?? 0);
    $email      = trim($input['customer_email'] ?? '');
    $desc       = trim($input['description'] ?? "Gemtrove Order #$orderId");

    if (!$orderId && !$shopId) json_error('order_id or shop_id required.', 400);

    // Load order & enforce NG-only + opt-in
    if ($orderId) {
        $stmt = $pdo->prepare("
            SELECT o.*, s.user_country, s.feclespay_enabled, s.name AS shop_name
            FROM orders o
            JOIN shops s ON s.shop_id = o.shop_id
            WHERE o.order_id = ? LIMIT 1
        ");
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order) json_error('Order not found.', 404);

        $shopId   = (int)$order['shop_id'];
        $country  = strtoupper(trim($order['user_country'] ?? ''));
        if ($cfg['ng_only'] && $country !== 'NG') {
            json_error('FeclesPay crypto payments are only available for Nigerian (NG) sellers and freelancers.', 403);
        }
        if ((int)$order['feclespay_enabled'] !== 1) {
            json_error('This seller has not enabled FeclesPay crypto payments.', 403);
        }
        $amount   = (float)$order['total_amount'];
        $currency = strtoupper($order['currency_code'] ?: 'USD');
        $email    = $order['customer_email'];
        $desc     = ($order['shop_name'] ?? 'Gemtrove') . ' · Order #' . $orderId;
    }

    if ($amount <= 0) json_error('Invalid payment amount.', 422);

    $platformUrl = rtrim(get_platform_setting('platform_url', 'https://gemtrove.shop'), '/');
    $payload = [
        'amount'         => round($amount, 2),
        'currency'       => $currency,
        'order_id'       => (string)$orderId,
        'description'    => $desc,
        'customer_email' => $email,
        'success_url'    => $platformUrl . '/order_success.html?order_id=' . $orderId . '&gateway=feclespay',
        'cancel_url'     => $platformUrl . '/checkout.html?cancelled=1&order_id=' . $orderId,
        'webhook_url'    => $platformUrl . '/api/payment_webhook.php?gateway=feclespay',
        'metadata'       => 'shop:' . $shopId,
    ];

    $idemKey = 'gt_order_' . $orderId . '_' . md5($amount . $currency);
    $res = fp_request('POST', '/payment/create', $cfg, $payload, false, $idemKey);

    if ($res['http_code'] >= 200 && $res['http_code'] < 300 && ($res['json']['status'] ?? '') === 'success') {
        $d = $res['json']['data'];
        if ($orderId) {
            $pdo->prepare("UPDATE orders SET payment_gateway = 'feclespay', payment_ref = ?, feclespay_payment_id = ? WHERE order_id = ?")
                ->execute([$d['id'], $d['id'], $orderId]);
            $pdo->prepare("
                INSERT INTO payment_sessions (order_id, gateway, gateway_ref, amount, currency, status, metadata_json)
                VALUES (?, 'feclespay', ?, ?, ?, 'pending', ?)
                ON DUPLICATE KEY UPDATE status = 'pending'
            ")->execute([$orderId, $d['id'], $amount, $currency, json_encode($d)]);
        }
        json_ok($d, 'Crypto checkout created.');
    }

    json_error($res['json']['error'] ?? 'Failed to create FeclesPay payment.', 502);
}

// ─── LOOKUP PAYMENT ──────────────────────────────────────────────────────────
if ($action === 'lookup') {
    $id = trim($_GET['id'] ?? '');
    if (!$id) json_error('Payment id required.', 400);
    $res = fp_request('GET', '/payment/lookup?id=' . urlencode($id), $cfg);
    if ($res['http_code'] === 200 && isset($res['json']['data'])) {
        json_ok($res['json']['data']);
    }
    json_error($res['json']['error'] ?? 'Lookup failed.', 502);
}

// ─── CANCEL PAYMENT ──────────────────────────────────────────────────────────
if ($action === 'cancel') {
    $input = get_json_input();
    $id    = trim($input['id'] ?? '');
    if (!$id) json_error('Payment id required.', 400);
    $res = fp_request('POST', '/payment/cancel', $cfg, ['id' => $id]);
    if ($res['http_code'] === 200 && ($res['json']['status'] ?? '') === 'success') {
        json_ok($res['json']['data'] ?? [], 'Payment cancelled.');
    }
    json_error($res['json']['error'] ?? 'Could not cancel payment.', 409);
}

// ─── ADMIN ONLY ENDPOINTS ────────────────────────────────────────────────────
if ($action === 'balance') {
    require_admin();
    $res = fp_request('GET', '/balance', $cfg);
    if ($res['http_code'] === 200 && isset($res['json']['data'])) json_ok($res['json']['data']);
    json_error($res['json']['error'] ?? 'Could not fetch FeclesPay balance.', 502);
}

if ($action === 'payments') {
    require_admin();
    $limit  = (int)($_GET['limit'] ?? 25);
    $offset = (int)($_GET['offset'] ?? 0);
    $status = trim($_GET['status'] ?? '');
    $qs = http_build_query(array_filter(['status' => $status, 'limit' => $limit, 'offset' => $offset]));
    $res = fp_request('GET', '/payments?' . $qs, $cfg);
    if ($res['http_code'] === 200 && isset($res['json']['data'])) json_ok($res['json']['data']);
    json_error($res['json']['error'] ?? 'Could not list FeclesPay payments.', 502);
}

if ($action === 'payout_estimate') {
    require_admin();
    $amount   = (float)($_GET['amount'] ?? 0);
    $currency = strtoupper(trim($_GET['currency'] ?? 'USDT'));
    $network  = strtoupper(trim($_GET['network'] ?? 'TRON'));
    $res = fp_request('GET', '/payout/estimate?' . http_build_query(['amount' => $amount, 'currency' => $currency, 'network' => $network]), $cfg);
    if ($res['http_code'] === 200 && isset($res['json']['data'])) json_ok($res['json']['data']);
    json_error($res['json']['error'] ?? 'Could not estimate payout fee.', 502);
}

if ($action === 'payout_create') {
    require_admin();
    if (!$cfg['withdrawal_key']) json_error('FeclesPay withdrawal key (wl_wk_...) not configured.', 400);
    $input    = get_json_input();
    $amount   = (float)($input['amount'] ?? 0);
    $currency = strtoupper(trim($input['currency'] ?? 'USDT'));
    $network  = strtoupper(trim($input['network'] ?? 'TRON'));
    $address  = trim($input['address'] ?? '');
    if ($amount <= 0 || !$address) json_error('Amount and wallet address required.', 422);

    $idem = 'gt_po_' . md5($amount . $currency . $network . $address . date('Y-m-d-H'));
    $res = fp_request('POST', '/payout/create', $cfg, [
        'amount'   => round($amount, 2),
        'currency' => $currency,
        'network'  => $network,
        'address'  => $address,
    ], true, $idem);

    if ($res['http_code'] >= 200 && $res['http_code'] < 300 && ($res['json']['status'] ?? '') === 'success') {
        json_ok($res['json']['data'], 'Crypto payout initiated.');
    }
    json_error($res['json']['error'] ?? 'Payout creation failed.', 502);
}

json_error('Unknown FeclesPay action.', 400);
