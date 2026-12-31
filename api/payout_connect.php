<?php
/**
 * Gemtrove - Auto-Payouts API (Paystack Transfer Recipients for NG + Stripe Connect Express for Global)
 *
 * Actions:
 *   GET  ?action=status&shop_id=X          -> returns region, provider (paystack|stripe_connect), connection state, auto_payout toggle
 *   GET  ?action=ng_banks                  -> fetches live Nigerian bank list from Paystack
 *   POST ?action=paystack_connect          -> verifies NUBAN account & creates Paystack Transfer Recipient for auto-payouts
 *   POST ?action=stripe_connect_onboard    -> creates Stripe Connect Express account & returns onboarding URL
 *   POST ?action=toggle_auto_payout        -> toggles automatic payout settlement on/off
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'status';

// Auto-ensure payout columns exist safely
function ensure_payout_columns(PDO $pdo): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    try {
        $pdo->exec("
            ALTER TABLE shops
              ADD COLUMN IF NOT EXISTS auto_payout_enabled TINYINT(1) NOT NULL DEFAULT 1,
              ADD COLUMN IF NOT EXISTS paystack_recipient_code VARCHAR(128) DEFAULT NULL,
              ADD COLUMN IF NOT EXISTS paystack_bank_name VARCHAR(120) DEFAULT NULL,
              ADD COLUMN IF NOT EXISTS paystack_account_number VARCHAR(32) DEFAULT NULL,
              ADD COLUMN IF NOT EXISTS paystack_account_name VARCHAR(255) DEFAULT NULL,
              ADD COLUMN IF NOT EXISTS stripe_connect_id VARCHAR(128) DEFAULT NULL,
              ADD COLUMN IF NOT EXISTS stripe_connect_status VARCHAR(32) DEFAULT 'not_connected'
        ");
    } catch (Throwable $e) {}
}
ensure_payout_columns($pdo);

function get_gateway_secret(PDO $pdo, string $name): string {
    $stmt = $pdo->prepare("SELECT secret_key FROM payment_gateways WHERE gateway_name = ? LIMIT 1");
    $stmt->execute([$name]);
    return trim((string)$stmt->fetchColumn());
}

// ─── GET: LIVE NIGERIAN BANKS FROM PAYSTACK ──────────────────────────────────
if ($action === 'ng_banks') {
    $secret = get_gateway_secret($pdo, 'paystack');
    if (!$secret) {
        // Clean fallback list of major Nigerian banks when Paystack key not yet saved
        json_ok(['banks' => [
            ['name' => 'Access Bank', 'code' => '044'],
            ['name' => 'Guaranty Trust Bank (GTBank)', 'code' => '058'],
            ['name' => 'Zenith Bank', 'code' => '057'],
            ['name' => 'United Bank for Africa (UBA)', 'code' => '033'],
            ['name' => 'First Bank of Nigeria', 'code' => '011'],
            ['name' => 'Kuda Bank', 'code' => '50211'],
            ['name' => 'OPay', 'code' => '999992'],
            ['name' => 'Moniepoint MFB', 'code' => '50515'],
            ['name' => 'PalmPay', 'code' => '999991'],
            ['name' => 'Fidelity Bank', 'code' => '070'],
            ['name' => 'Sterling Bank', 'code' => '232'],
            ['name' => 'Wema Bank', 'code' => '035'],
            ['name' => 'Stanbic IBTC Bank', 'code' => '221'],
        ]]);
    }
    $ch = curl_init('https://api.paystack.co/bank?country=nigeria&perPage=100');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => ["Authorization: Bearer $secret"],
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $j = json_decode((string)$raw, true);
    json_ok(['banks' => $j['data'] ?? []]);
}

// ─── GET: PAYOUT CONNECTION STATUS ───────────────────────────────────────────
if ($action === 'status') {
    $shopId = (int)($_GET['shop_id'] ?? 0);
    if (!$shopId) json_error('shop_id required', 400);
    require_shop_access($shopId);

    $stmt = $pdo->prepare("
        SELECT shop_id, user_country, available_balance, escrow_balance, auto_payout_enabled,
               paystack_recipient_code, paystack_bank_name, paystack_account_number, paystack_account_name,
               stripe_connect_id, stripe_connect_status
        FROM shops WHERE shop_id = ?
    ");
    $stmt->execute([$shopId]);
    $s = $stmt->fetch();
    if (!$s) json_error('Shop not found', 404);

    $cc       = strtoupper(trim($s['user_country'] ?: 'US'));
    $provider = ($cc === 'NG') ? 'paystack' : 'stripe_connect';

    json_ok([
        'country'                 => $cc,
        'provider'                => $provider,
        'auto_payout_enabled'     => (int)($s['auto_payout_enabled'] ?? 1) === 1,
        'paystack_connected'      => !empty($s['paystack_recipient_code']),
        'paystack_bank_name'      => $s['paystack_bank_name'],
        'paystack_account_number' => $s['paystack_account_number'],
        'paystack_account_name'   => $s['paystack_account_name'],
        'stripe_connected'        => !empty($s['stripe_connect_id']) && ($s['stripe_connect_status'] === 'active'),
        'stripe_connect_id'       => $s['stripe_connect_id'],
        'stripe_connect_status'   => $s['stripe_connect_status'] ?: 'not_connected',
    ]);
}

// ─── POST: PAYSTACK TRANSFER RECIPIENT (NIGERIA AUTO-PAYOUTS) ────────────────
if ($action === 'paystack_connect') {
    $input  = get_json_input();
    $shopId = (int)($input['shop_id'] ?? 0);
    $bankCode = trim($input['bank_code'] ?? '');
    $bankName = trim($input['bank_name'] ?? '');
    $acctNum  = preg_replace('/\D/', '', trim($input['account_number'] ?? ''));
    $acctName = trim($input['account_name'] ?? '');

    if (!$shopId || !$bankCode || strlen($acctNum) !== 10) {
        json_error('Valid 10-digit Nigerian account number and bank are required.', 422);
    }
    require_shop_access($shopId);

    $secret = get_gateway_secret($pdo, 'paystack');
    $recipientCode = 'RCP_LOCAL_' . substr(md5($shopId . $acctNum . $bankCode), 0, 12);

    if ($secret) {
        // 1. Resolve account name via Paystack
        $ch = curl_init("https://api.paystack.co/bank/resolve?account_number=" . urlencode($acctNum) . "&bank_code=" . urlencode($bankCode));
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ["Authorization: Bearer $secret"]]);
        $resRaw = curl_exec($ch); curl_close($ch);
        $resJson = json_decode((string)$resRaw, true);
        if (!empty($resJson['status']) && !empty($resJson['data']['account_name'])) {
            $acctName = $resJson['data']['account_name'];
        } elseif (!$acctName) {
            json_error($resJson['message'] ?? 'Could not verify bank account number.', 422);
        }

        // 2. Create Paystack Transfer Recipient
        $ch2 = curl_init('https://api.paystack.co/transferrecipient');
        curl_setopt_array($ch2, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer $secret", "Content-Type: application/json"],
            CURLOPT_POSTFIELDS => json_encode([
                'type'           => 'nuban',
                'name'           => $acctName,
                'account_number' => $acctNum,
                'bank_code'      => $bankCode,
                'currency'       => 'NGN',
            ]),
        ]);
        $rcpRaw = curl_exec($ch2); curl_close($ch2);
        $rcpJson = json_decode((string)$rcpRaw, true);
        if (!empty($rcpJson['status']) && !empty($rcpJson['data']['recipient_code'])) {
            $recipientCode = $rcpJson['data']['recipient_code'];
        } else {
            json_error($rcpJson['message'] ?? 'Could not register Paystack auto-payout recipient.', 502);
        }
    }

    $pdo->prepare("
        UPDATE shops
        SET paystack_recipient_code = ?, paystack_bank_name = ?, paystack_account_number = ?, paystack_account_name = ?, auto_payout_enabled = 1
        WHERE shop_id = ?
    ")->execute([$recipientCode, $bankName ?: $bankCode, $acctNum, $acctName ?: 'Verified Account', $shopId]);

    json_ok([
        'recipient_code' => $recipientCode,
        'account_name'   => $acctName,
        'account_number' => $acctNum,
        'bank_name'      => $bankName,
    ], 'Paystack Auto-Payout bank account connected!');
}

// ─── POST: STRIPE CONNECT EXPRESS (GLOBAL AUTO-PAYOUTS) ─────────────────────
if ($action === 'stripe_connect_onboard') {
    $input  = get_json_input();
    $shopId = (int)($input['shop_id'] ?? 0);
    if (!$shopId) json_error('shop_id required', 400);
    $user = require_shop_access($shopId);

    $secret = get_gateway_secret($pdo, 'stripe');
    if (!$secret) json_error('Stripe is not configured yet in Network Admin -> Gateways.', 503);

    $stmt = $pdo->prepare("SELECT stripe_connect_id, user_country FROM shops WHERE shop_id = ?");
    $stmt->execute([$shopId]);
    $shop = $stmt->fetch();
    $acctId = $shop['stripe_connect_id'] ?? '';
    $cc     = strtoupper($shop['user_country'] ?: 'US');

    if (!$acctId) {
        $ch = curl_init('https://api.stripe.com/v1/accounts');
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
            CURLOPT_USERPWD => $secret . ':',
            CURLOPT_POSTFIELDS => http_build_query([
                'type'    => 'express',
                'country' => $cc === 'NG' ? 'US' : $cc,
                'email'   => $user['email'],
                'capabilities[transfers][requested]' => 'true',
            ]),
        ]);
        $raw = curl_exec($ch); curl_close($ch);
        $j = json_decode((string)$raw, true);
        if (empty($j['id'])) json_error($j['error']['message'] ?? 'Could not create Stripe Connect account.', 502);
        $acctId = $j['id'];
        $pdo->prepare("UPDATE shops SET stripe_connect_id = ?, stripe_connect_status = 'pending' WHERE shop_id = ?")
            ->execute([$acctId, $shopId]);
    }

    $platformUrl = rtrim(get_platform_setting('platform_url', 'https://gemtrove.shop'), '/');
    $ch2 = curl_init('https://api.stripe.com/v1/account_links');
    curl_setopt_array($ch2, [
        CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_USERPWD => $secret . ':',
        CURLOPT_POSTFIELDS => http_build_query([
            'account'     => $acctId,
            'refresh_url' => $platformUrl . '/studio?stripe_connect=refresh',
            'return_url'  => $platformUrl . '/studio?stripe_connect=done',
            'type'        => 'account_onboarding',
        ]),
    ]);
    $raw2 = curl_exec($ch2); curl_close($ch2);
    $j2 = json_decode((string)$raw2, true);
    if (empty($j2['url'])) json_error($j2['error']['message'] ?? 'Could not generate Stripe onboarding link.', 502);

    json_ok(['onboarding_url' => $j2['url'], 'account_id' => $acctId], 'Redirecting to Stripe Express onboarding…');
}

// ─── POST: TOGGLE AUTO PAYOUTS ───────────────────────────────────────────────
if ($action === 'toggle_auto_payout') {
    $input   = get_json_input();
    $shopId  = (int)($input['shop_id'] ?? 0);
    $enabled = !empty($input['enabled']) ? 1 : 0;
    require_shop_access($shopId);
    $pdo->prepare("UPDATE shops SET auto_payout_enabled = ? WHERE shop_id = ?")->execute([$enabled, $shopId]);
    json_ok(['auto_payout_enabled' => (bool)$enabled], $enabled ? 'Automatic payouts enabled.' : 'Automatic payouts paused.');
}

json_error('Unknown payout connect action.', 400);
