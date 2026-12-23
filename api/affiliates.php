<?php
/**
 * Gemtrove - Full Affiliate Network API
 * Rules: $50.00 minimum payout threshold, Net 30 settlement window.
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'public_info';

function aff_min_payout(): float {
    return (float)get_platform_setting('affiliate_min_payout_usd', '50');
}
function aff_net_days(): int {
    return (int)get_platform_setting('affiliate_net_days', '30');
}
function aff_default_rate(): float {
    return (float)get_platform_setting('affiliate_default_commission', '10');
}

function get_my_affiliate(PDO $pdo, array $user): ?array {
    $stmt = $pdo->prepare("SELECT * FROM affiliates WHERE user_id = ? OR email = ? ORDER BY affiliate_id ASC LIMIT 1");
    $stmt->execute([$user['user_id'], $user['email']]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// Auto-mature pending referrals whose Net-30 date has passed
function mature_referrals(PDO $pdo): void {
    try {
        $pdo->exec("
            UPDATE referrals
            SET status = 'matured'
            WHERE status = 'pending' AND available_at IS NOT NULL AND available_at <= NOW()
        ");
    } catch (Throwable $e) {}
}

// ─── PUBLIC: PROGRAM INFO & STATS ────────────────────────────────────────────
if ($action === 'public_info') {
    $totalAffs = 0; $totalPaid = 0.0; $activeProducts = 0;
    try {
        $totalAffs      = (int)$pdo->query("SELECT COUNT(*) FROM affiliates WHERE status = 'active'")->fetchColumn();
        $totalPaid      = (float)$pdo->query("SELECT COALESCE(SUM(amount), 0) FROM affiliate_payouts WHERE status = 'paid'")->fetchColumn();
        $activeProducts = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE is_active = 1")->fetchColumn();
    } catch (Throwable $e) {}

    json_ok([
        'default_commission_rate' => aff_default_rate(),
        'min_payout_usd'          => aff_min_payout(),
        'net_terms_days'          => aff_net_days(),
        'cookie_days'             => (int)get_platform_setting('affiliate_cookie_days', '30'),
        'active_affiliates'       => $totalAffs,
        'total_paid_out'          => $totalPaid,
        'promotable_products'     => $activeProducts,
    ]);
}

// ─── PUBLIC: TRACK AFFILIATE CLICK ───────────────────────────────────────────
if ($action === 'track_click') {
    $code      = strtoupper(trim($_GET['ref'] ?? $_POST['ref'] ?? ''));
    $shopId    = (int)($_GET['shop_id'] ?? $_POST['shop_id'] ?? 0) ?: null;
    $productId = (int)($_GET['product_id'] ?? $_POST['product_id'] ?? 0) ?: null;
    if (!$code) json_error('ref code required.', 400);

    $stmt = $pdo->prepare("SELECT affiliate_id FROM affiliates WHERE affiliate_code = ? AND status = 'active' LIMIT 1");
    $stmt->execute([$code]);
    $aff = $stmt->fetch();
    if (!$aff) json_error('Invalid affiliate code.', 404);

    $ipHash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . date('Y-m-d'));
    $pdo->prepare("INSERT INTO affiliate_clicks (affiliate_id, shop_id, product_id, referrer, ip_hash, user_agent) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$aff['affiliate_id'], $shopId, $productId, substr($_SERVER['HTTP_REFERER'] ?? '', 0, 480), $ipHash, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 240)]);
    $pdo->prepare("UPDATE affiliates SET total_clicks = total_clicks + 1 WHERE affiliate_id = ?")
        ->execute([$aff['affiliate_id']]);

    json_ok(['tracked' => true, 'code' => $code]);
}

// ─── AUTH: JOIN AFFILIATE PROGRAM ────────────────────────────────────────────
if ($action === 'join') {
    $user  = require_auth();
    $input = get_json_input();

    $existing = get_my_affiliate($pdo, $user);
    if ($existing) {
        json_ok(['affiliate' => $existing], 'You are already enrolled in the affiliate program.');
    }

    $name     = trim($input['name'] ?? $user['name']);
    $bio      = trim($input['bio'] ?? '');
    $method   = in_array($input['payout_method'] ?? '', ['bank', 'paystack', 'crypto_usdt', 'paypal']) ? $input['payout_method'] : 'bank';
    $details  = trim($input['payout_details'] ?? '');
    $baseCode = strtoupper(preg_replace('/[^A-Z0-9]/', '', strtoupper($input['custom_code'] ?? $user['username'] ?? $name)));
    $code     = substr($baseCode ?: 'GEM', 0, 8) . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $rate     = aff_default_rate();

    $pdo->prepare("
        INSERT INTO affiliates (shop_id, user_id, name, email, affiliate_code, commission_rate, status, payout_method, payout_details, bio)
        VALUES (0, ?, ?, ?, ?, ?, 'active', ?, ?, ?)
    ")->execute([$user['user_id'], $name, $user['email'], $code, $rate, $method, $details, $bio]);

    $affId = (int)$pdo->lastInsertId();
    $stmt  = $pdo->prepare("SELECT * FROM affiliates WHERE affiliate_id = ?");
    $stmt->execute([$affId]);

    json_created(['affiliate' => $stmt->fetch()], 'Welcome to the Gemtrove Affiliate Network!');
}

// ─── AUTH: AFFILIATE DASHBOARD DATA ──────────────────────────────────────────
if ($action === 'dashboard') {
    $user = require_auth();
    mature_referrals($pdo);

    $aff = get_my_affiliate($pdo, $user);
    if (!$aff) {
        json_ok(['enrolled' => false, 'min_payout_usd' => aff_min_payout(), 'net_terms_days' => aff_net_days()]);
    }

    $affId = (int)$aff['affiliate_id'];

    // Balances
    $balStmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(CASE WHEN status = 'pending' THEN commission_amount ELSE 0 END), 0) AS pending_net30,
            COALESCE(SUM(CASE WHEN status = 'matured' AND payout_id IS NULL THEN commission_amount ELSE 0 END), 0) AS available_balance,
            COALESCE(SUM(CASE WHEN status = 'paid' THEN commission_amount ELSE 0 END), 0) AS lifetime_paid
        FROM referrals WHERE affiliate_id = ?
    ");
    $balStmt->execute([$affId]);
    $balances = $balStmt->fetch();

    // Recent referrals
    $refStmt = $pdo->prepare("
        SELECT r.*, o.created_at AS order_date, o.currency_code, s.name AS shop_name, s.slug AS shop_slug
        FROM referrals r
        LEFT JOIN orders o ON o.order_id = r.order_id
        LEFT JOIN shops s ON s.shop_id = o.shop_id
        WHERE r.affiliate_id = ?
        ORDER BY r.created_at DESC
        LIMIT 50
    ");
    $refStmt->execute([$affId]);
    $referrals = $refStmt->fetchAll();

    // Payout history
    $poStmt = $pdo->prepare("SELECT * FROM affiliate_payouts WHERE affiliate_id = ? ORDER BY requested_at DESC LIMIT 30");
    $poStmt->execute([$affId]);
    $payouts = $poStmt->fetchAll();

    // Daily clicks chart (last 30 days)
    $clickStmt = $pdo->prepare("
        SELECT DATE(created_at) AS d, COUNT(*) AS clicks
        FROM affiliate_clicks
        WHERE affiliate_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
        GROUP BY DATE(created_at) ORDER BY d ASC
    ");
    $clickStmt->execute([$affId]);
    $clickChart = $clickStmt->fetchAll();

    $reservedStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM affiliate_payouts WHERE affiliate_id = ? AND status IN ('pending','approved')");
    $reservedStmt->execute([$affId]);
    $reserved = (float)$reservedStmt->fetchColumn();

    $available = max(0, (float)$balances['available_balance'] - $reserved);

    json_ok([
        'enrolled'           => true,
        'affiliate'          => $aff,
        'min_payout_usd'     => aff_min_payout(),
        'net_terms_days'     => aff_net_days(),
        'balances'           => [
            'pending_net30'     => (float)$balances['pending_net30'],
            'available_balance' => round($available, 2),
            'reserved_payouts'  => round($reserved, 2),
            'lifetime_paid'     => (float)$balances['lifetime_paid'],
            'can_withdraw'      => $available >= aff_min_payout(),
        ],
        'referrals'          => $referrals,
        'payouts'            => $payouts,
        'click_chart'        => $clickChart,
    ]);
}

// ─── AUTH: MARKETPLACE PRODUCTS & SERVICES TO PROMOTE ────────────────────────
if ($action === 'marketplace') {
    $user = require_auth();
    $aff  = get_my_affiliate($pdo, $user);
    $rate = $aff ? (float)$aff['commission_rate'] : aff_default_rate();
    $code = $aff ? $aff['affiliate_code'] : '';

    $search = trim($_GET['q'] ?? '');
    $sql = "
        SELECT p.product_id, p.title, p.price, p.product_type, p.shop_id,
               s.name AS shop_name, s.slug AS shop_slug, s.currency_code, s.mode,
               (SELECT media_url FROM product_media pm WHERE pm.product_id = p.product_id ORDER BY sort_order ASC LIMIT 1) AS image_url
        FROM products p
        JOIN shops s ON s.shop_id = p.shop_id
        WHERE p.is_active = 1 AND s.is_active = 1
    ";
    $params = [];
    if ($search) {
        $sql .= " AND (p.title LIKE ? OR s.name LIKE ?)";
        $params[] = "%$search%";
        $params[] = "%$search%";
    }
    $sql .= " ORDER BY p.view_count DESC, p.created_at DESC LIMIT 60";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    foreach ($items as &$it) {
        $it['estimated_commission'] = round(((float)$it['price']) * ($rate / 100), 2);
        $it['promo_url'] = "https://gemtrove.shop/@" . ($it['shop_slug'] ?: $it['shop_id']) . "?product=" . $it['product_id'] . ($code ? "&ref=" . $code : "");
    }

    json_ok(['items' => $items, 'commission_rate' => $rate, 'affiliate_code' => $code]);
}

// ─── AUTH: UPDATE PAYOUT SETTINGS ────────────────────────────────────────────
if ($action === 'update_settings') {
    $user  = require_auth();
    $aff   = get_my_affiliate($pdo, $user);
    if (!$aff) json_error('Not enrolled as an affiliate.', 404);
    $input = get_json_input();

    $method  = in_array($input['payout_method'] ?? '', ['bank', 'paystack', 'crypto_usdt', 'paypal']) ? $input['payout_method'] : $aff['payout_method'];
    $details = trim($input['payout_details'] ?? $aff['payout_details']);
    $bio     = trim($input['bio'] ?? ($aff['bio'] ?? ''));

    $pdo->prepare("UPDATE affiliates SET payout_method = ?, payout_details = ?, bio = ? WHERE affiliate_id = ?")
        ->execute([$method, $details, $bio, $aff['affiliate_id']]);
    json_ok([], 'Payout preferences updated.');
}

// ─── AUTH: REQUEST PAYOUT (ENFORCES $50 MIN & NET 30) ────────────────────────
if ($action === 'request_payout') {
    $user = require_auth();
    mature_referrals($pdo);
    $aff  = get_my_affiliate($pdo, $user);
    if (!$aff) json_error('Not enrolled as an affiliate.', 404);

    $input   = get_json_input();
    $amount  = (float)($input['amount'] ?? 0);
    $minPay  = aff_min_payout();
    $netDays = aff_net_days();
    $method  = trim($input['payout_method'] ?? $aff['payout_method']);
    $details = trim($input['payout_details'] ?? $aff['payout_details']);

    if (!$details) json_error('Please enter your payout account or wallet details.', 422);
    if ($amount < $minPay) json_error("Minimum payout threshold is $" . number_format($minPay, 2) . " USD.", 422);

    $affId = (int)$aff['affiliate_id'];
    $matured = (float)$pdo->prepare("SELECT COALESCE(SUM(commission_amount), 0) FROM referrals WHERE affiliate_id = ? AND status = 'matured' AND payout_id IS NULL")
        ->execute([$affId]) ? 0 : 0;
    $mStmt = $pdo->prepare("SELECT COALESCE(SUM(commission_amount), 0) FROM referrals WHERE affiliate_id = ? AND status = 'matured' AND payout_id IS NULL");
    $mStmt->execute([$affId]);
    $matured = (float)$mStmt->fetchColumn();

    $rStmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM affiliate_payouts WHERE affiliate_id = ? AND status IN ('pending','approved')");
    $rStmt->execute([$affId]);
    $reserved = (float)$rStmt->fetchColumn();

    $available = max(0, $matured - $reserved);
    if ($amount > $available) {
        json_error("Insufficient matured balance. Available for payout (after Net-$netDays clearing): $" . number_format($available, 2), 422);
    }

    $dueDate = date('Y-m-d', strtotime("+$netDays days"));
    $pdo->prepare("
        INSERT INTO affiliate_payouts (affiliate_id, amount, currency, payout_method, payout_details, status, net_due_date)
        VALUES (?, ?, 'USD', ?, ?, 'pending', ?)
    ")->execute([$affId, round($amount, 2), $method, $details, $dueDate]);

    json_created(['net_due_date' => $dueDate, 'amount' => round($amount, 2)], "Payout request submitted. Scheduled under Net $netDays terms (due $dueDate).");
}

// ─── ADMIN: LEGACY LIST ──────────────────────────────────────────────────────
if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    if ($shop_id) {
        require_shop_access($shop_id);
        $stmt = $pdo->prepare("SELECT * FROM affiliates WHERE shop_id = ? ORDER BY created_at DESC");
        $stmt->execute([$shop_id]);
        json_ok($stmt->fetchAll());
    }
    require_admin();
    json_ok($pdo->query("SELECT * FROM affiliates ORDER BY created_at DESC")->fetchAll());
}

json_error('Unknown affiliate action.', 400);
