<?php
/**
 * Gemtrove - Custom Domains & Domain Reseller API (Porkbun API v3)
 * Docs: https://api.porkbun.com/api/json/v3
 * Keys configured in Network Admin Panel (platform_settings).
 *
 * Actions:
 *   GET  ?action=search&domain=example.com   -> check availability & retail price (with markup)
 *   GET  ?action=list&shop_id=X              -> list shop's registered/connected domains
 *   POST ?action=register                    -> register domain via Porkbun & attach to shop
 *   POST ?action=connect                     -> connect an existing external domain
 *   POST ?action=verify_dns                  -> check A/CNAME DNS propagation
 *   GET  ?action=admin_list                  -> (admin) all domain orders
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'list';

function pb_config(): array {
    $apiKey    = get_platform_setting('porkbun_api_key', '');
    $secretKey = get_platform_setting('porkbun_secret_key', '');
    $sandbox   = get_platform_setting('porkbun_sandbox', '1') === '1';
    $markupPct = (float)get_platform_setting('domain_markup_pct', '20');
    $targetIp  = get_platform_setting('domain_target_ip', '76.76.21.21');
    $cnameTgt  = get_platform_setting('domain_cname_target', 'cname.gemtrove.shop');

    return [
        'api_key'    => $apiKey,
        'secret_key' => $secretKey,
        'sandbox'    => $sandbox,
        'base_url'   => 'https://api.porkbun.com/api/json/v3',
        'markup_pct' => $markupPct,
        'target_ip'  => $targetIp,
        'cname'      => $cnameTgt,
        'configured' => !empty($apiKey) && !empty($secretKey),
    ];
}

function pb_post(string $path, array $payload, array $cfg): array {
    $body = array_merge([
        'apikey'       => $cfg['api_key'],
        'secretapikey' => $cfg['secret_key'],
    ], $payload);

    $ch = curl_init($cfg['base_url'] . '/' . ltrim($path, '/'));
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'Accept: application/json'],
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'json' => json_decode((string)$raw, true), 'raw' => $raw];
}

function clean_domain_name(string $d): string {
    $d = strtolower(trim($d));
    $d = preg_replace('#^https?://#', '', $d);
    $d = explode('/', $d)[0];
    $d = preg_replace('/^www\./', '', $d);
    return preg_replace('/[^a-z0-9.-]/', '', $d);
}

// ─── SEARCH DOMAIN AVAILABILITY & RETAIL PRICING ─────────────────────────────
if ($action === 'search') {
    $domain = clean_domain_name($_GET['domain'] ?? '');
    if (!$domain || !str_contains($domain, '.')) {
        json_error('Enter a full domain name (e.g. mybrand.com).', 422);
    }

    $cfg = pb_config();
    if (!$cfg['configured']) {
        // Return fallback estimate so UI clearly explains admin config needed
        $tld = substr(strrchr($domain, '.'), 1);
        $basePrices = ['com' => 11.06, 'net' => 11.86, 'org' => 10.98, 'shop' => 3.50, 'co' => 24.00, 'io' => 42.00, 'store' => 4.99, 'ng' => 28.00];
        $wholesale = $basePrices[$tld] ?? 15.00;
        $retail    = round($wholesale * (1 + $cfg['markup_pct'] / 100), 2);
        json_ok([
            'domain'          => $domain,
            'available'       => null,
            'configured'      => false,
            'wholesale_price' => $wholesale,
            'retail_price'    => $retail,
            'currency'        => 'USD',
            'message'         => 'Live registrar lookup is pending Porkbun API configuration in Network Admin.',
        ]);
    }

    $res = pb_post('/domain/checkDomain/' . $domain, [], $cfg);
    if ($res['code'] === 200 && ($res['json']['status'] ?? '') === 'SUCCESS') {
        $info      = $res['json']['response'] ?? [];
        $avail     = ($info['avail'] ?? '') === 'yes';
        $wholesale = (float)($info['price'] ?? 12.00);
        $retail    = round($wholesale * (1 + $cfg['markup_pct'] / 100), 2);

        json_ok([
            'domain'          => $domain,
            'available'       => $avail,
            'configured'      => true,
            'sandbox'         => $cfg['sandbox'],
            'wholesale_price' => $wholesale,
            'retail_price'    => $retail,
            'renewal_price'   => round((float)($info['additional']['renewal']['price'] ?? $wholesale) * (1 + $cfg['markup_pct'] / 100), 2),
            'currency'        => 'USD',
        ]);
    }

    json_error($res['json']['message'] ?? 'Domain lookup failed.', 502);
}

// ─── LIST SHOP DOMAINS ───────────────────────────────────────────────────────
if ($action === 'list') {
    $shopId = (int)($_GET['shop_id'] ?? 0);
    if (!$shopId) json_error('shop_id required.', 400);
    require_shop_access($shopId);
    $cfg = pb_config();

    $stmt = $pdo->prepare("SELECT * FROM domain_orders WHERE shop_id = ? ORDER BY created_at DESC");
    $stmt->execute([$shopId]);
    $domains = $stmt->fetchAll();

    $sStmt = $pdo->prepare("SELECT custom_domain, custom_domain_status FROM shops WHERE shop_id = ?");
    $sStmt->execute([$shopId]);
    $shop = $sStmt->fetch();

    json_ok([
        'active_domain' => $shop['custom_domain'] ?? null,
        'domain_status' => $shop['custom_domain_status'] ?? 'none',
        'domains'       => $domains,
        'dns_records'   => [
            ['type' => 'A',     'host' => '@',   'value' => $cfg['target_ip']],
            ['type' => 'CNAME', 'host' => 'www', 'value' => $cfg['cname']],
        ],
        'reseller_ready' => $cfg['configured'],
    ]);
}

// ─── CONNECT EXISTING EXTERNAL DOMAIN ────────────────────────────────────────
if ($action === 'connect') {
    $input  = get_json_input();
    $shopId = (int)($input['shop_id'] ?? 0);
    $domain = clean_domain_name($input['domain'] ?? '');
    if (!$shopId || !$domain || !str_contains($domain, '.')) {
        json_error('Valid shop_id and domain are required.', 422);
    }
    $user = require_shop_access($shopId);
    $cfg  = pb_config();

    $pdo->prepare("
        INSERT INTO domain_orders (shop_id, user_id, domain_name, action_type, provider, retail_price, payment_status, registration_status)
        VALUES (?, ?, ?, 'connect', 'external', 0.00, 'paid', 'dns_pending')
        ON DUPLICATE KEY UPDATE shop_id = VALUES(shop_id), registration_status = 'dns_pending'
    ")->execute([$shopId, $user['user_id'], $domain]);

    $pdo->prepare("UPDATE shops SET custom_domain = ?, custom_domain_status = 'pending' WHERE shop_id = ?")
        ->execute([$domain, $shopId]);

    json_ok([
        'domain' => $domain,
        'status' => 'pending',
        'dns_records' => [
            ['type' => 'A',     'host' => '@',   'value' => $cfg['target_ip']],
            ['type' => 'CNAME', 'host' => 'www', 'value' => $cfg['cname']],
        ],
    ], 'Domain connected! Point your DNS records to activate.');
}

// ─── REGISTER (BUY) DOMAIN DIRECTLY VIA PORKBUN RESELLER API ─────────────────
if ($action === 'register') {
    $input  = get_json_input();
    $shopId = (int)($input['shop_id'] ?? 0);
    $domain = clean_domain_name($input['domain'] ?? '');
    if (!$shopId || !$domain || !str_contains($domain, '.')) {
        json_error('Valid shop_id and domain are required.', 422);
    }
    $user = require_shop_access($shopId);
    $cfg  = pb_config();
    if (!$cfg['configured']) {
        json_error('Domain reseller API is not configured yet. Please contact support or configure Porkbun keys in Network Admin.', 503);
    }

    // Check price & availability
    $check = pb_post('/domain/checkDomain/' . $domain, [], $cfg);
    if ($check['code'] !== 200 || ($check['json']['status'] ?? '') !== 'SUCCESS') {
        json_error($check['json']['message'] ?? 'Could not verify domain availability.', 502);
    }
    $info = $check['json']['response'] ?? [];
    if (($info['avail'] ?? '') !== 'yes') {
        json_error("$domain is no longer available.", 409);
    }

    $wholesale = (float)($info['price'] ?? 12.00);
    $costCents = (int)round($wholesale * 100);
    $retail    = round($wholesale * (1 + $cfg['markup_pct'] / 100), 2);

    // Check shop available balance
    $balStmt = $pdo->prepare("SELECT available_balance FROM shops WHERE shop_id = ?");
    $balStmt->execute([$shopId]);
    $balance = (float)$balStmt->fetchColumn();

    if ($balance < $retail) {
        json_error("Insufficient shop balance (\$$balance). This domain costs \$$retail/yr. Top up or pay via checkout.", 402);
    }

    // Register via Porkbun API v3
    $reg = pb_post('/domain/create/' . $domain, [
        'cost'           => $costCents,
        'agreeToTerms'   => 'yes',
    ], $cfg);

    if ($reg['code'] === 200 && ($reg['json']['status'] ?? '') === 'SUCCESS') {
        // Deduct from shop balance
        $pdo->prepare("UPDATE shops SET available_balance = available_balance - ?, custom_domain = ?, custom_domain_status = 'active', custom_domain_verified_at = NOW() WHERE shop_id = ?")
            ->execute([$retail, $domain, $shopId]);

        // Auto-configure A record pointing to Gemtrove target IP
        pb_post('/dns/create/' . $domain, [
            'name'    => '',
            'type'    => 'A',
            'content' => $cfg['target_ip'],
            'ttl'     => '600',
        ], $cfg);

        $pdo->prepare("
            INSERT INTO domain_orders (shop_id, user_id, domain_name, action_type, provider, wholesale_price, retail_price, payment_gateway, payment_status, registration_status, provider_response, expires_at)
            VALUES (?, ?, ?, 'register', 'porkbun', ?, ?, 'wallet', 'paid', 'active', ?, DATE_ADD(NOW(), INTERVAL 1 YEAR))
        ")->execute([$shopId, $user['user_id'], $domain, $wholesale, $retail, $reg['raw']]);

        json_created([
            'domain'       => $domain,
            'retail_price' => $retail,
            'status'       => 'active',
        ], "$domain registered and connected automatically!");
    }

    json_error($reg['json']['message'] ?? 'Domain registration failed at registrar.', 502);
}

// ─── VERIFY DNS ──────────────────────────────────────────────────────────────
if ($action === 'verify_dns') {
    $input  = get_json_input();
    $shopId = (int)($input['shop_id'] ?? 0);
    $domain = clean_domain_name($input['domain'] ?? '');
    require_shop_access($shopId);
    $cfg = pb_config();

    $aRecords = @dns_get_record($domain, DNS_A) ?: [];
    $ips = array_column($aRecords, 'ip');
    $verified = in_array($cfg['target_ip'], $ips, true);

    if ($verified) {
        $pdo->prepare("UPDATE shops SET custom_domain = ?, custom_domain_status = 'active', custom_domain_verified_at = NOW() WHERE shop_id = ?")
            ->execute([$domain, $shopId]);
        $pdo->prepare("UPDATE domain_orders SET registration_status = 'active' WHERE shop_id = ? AND domain_name = ?")
            ->execute([$shopId, $domain]);
    }

    json_ok([
        'domain'    => $domain,
        'verified'  => $verified,
        'found_ips' => $ips,
        'expected'  => $cfg['target_ip'],
    ], $verified ? 'DNS verified! Your custom domain is live.' : 'DNS not propagated yet. Check your A record.');
}

// ─── ADMIN LIST ──────────────────────────────────────────────────────────────
if ($action === 'admin_list') {
    require_admin();
    $rows = $pdo->query("
        SELECT d.*, s.name AS shop_name, s.slug AS shop_slug
        FROM domain_orders d
        LEFT JOIN shops s ON s.shop_id = d.shop_id
        ORDER BY d.created_at DESC
        LIMIT 200
    ")->fetchAll();
    json_ok(['domains' => $rows, 'config' => [
        'configured' => pb_config()['configured'],
        'sandbox'    => pb_config()['sandbox'],
        'markup_pct' => pb_config()['markup_pct'],
        'target_ip'  => pb_config()['target_ip'],
        'cname'      => pb_config()['cname'],
    ]]);
}

json_error('Unknown domains action.', 400);
