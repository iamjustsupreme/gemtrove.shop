<?php
/**
 * Gemtrove - Unified Network Admin Control API
 * Powers the comprehensive admin.html Network Control Center.
 * Strictly secured by require_admin().
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'overview';
$admin  = require_admin();

// ─── OVERVIEW KPIs & CHARTS ──────────────────────────────────────────────────
if ($action === 'overview') {
    $safeScalar = function (string $sql) use ($pdo) {
        try { return $pdo->query($sql)->fetchColumn(); } catch (Throwable $e) { return 0; }
    };

    $gmv            = (float)$safeScalar("SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE payment_status='paid' OR order_status IN ('completed','processing')");
    $totalOrders    = (int)$safeScalar("SELECT COUNT(*) FROM orders");
    $paidOrders     = (int)$safeScalar("SELECT COUNT(*) FROM orders WHERE payment_status='paid'");
    $totalShops     = (int)$safeScalar("SELECT COUNT(*) FROM shops WHERE mode='storefront'");
    $totalFreelance = (int)$safeScalar("SELECT COUNT(*) FROM shops WHERE mode='portfolio'");
    $ngShops        = (int)$safeScalar("SELECT COUNT(*) FROM shops WHERE UPPER(user_country)='NG'");
    $cryptoShops    = (int)$safeScalar("SELECT COUNT(*) FROM shops WHERE feclespay_enabled=1");
    $totalUsers     = (int)$safeScalar("SELECT COUNT(*) FROM users");
    $escrowHeld     = (float)$safeScalar("SELECT COALESCE(SUM(escrow_balance),0) FROM shops");
    $pendingWd      = (float)$safeScalar("SELECT COALESCE(SUM(amount),0) FROM withdrawals WHERE status='pending'");
    $pendingWdCount = (int)$safeScalar("SELECT COUNT(*) FROM withdrawals WHERE status='pending'");
    $pendingAffPo   = (float)$safeScalar("SELECT COALESCE(SUM(amount),0) FROM affiliate_payouts WHERE status IN ('pending','approved')");
    $affCount       = (int)$safeScalar("SELECT COUNT(*) FROM affiliates");
    $openDisputes   = (int)$safeScalar("SELECT COUNT(*) FROM order_disputes WHERE status='open'") + (int)$safeScalar("SELECT COUNT(*) FROM freelancer_disputes WHERE status='open'");
    $domainCount    = (int)$safeScalar("SELECT COUNT(*) FROM domain_orders");
    $notesCount     = (int)$safeScalar("SELECT COUNT(*) FROM notes_posts WHERE status='published'");

    $recentOrders = [];
    try {
        $recentOrders = $pdo->query("
            SELECT o.order_id, o.customer_name, o.customer_email, o.total_amount, o.currency_code, o.payment_gateway, o.payment_status, o.order_status, o.underpaid, o.created_at, s.name AS shop_name, s.slug AS shop_slug
            FROM orders o LEFT JOIN shops s ON s.shop_id = o.shop_id
            ORDER BY o.created_at DESC LIMIT 15
        ")->fetchAll();
    } catch (Throwable $e) {}

    $revChart = [];
    try {
        $revChart = $pdo->query("
            SELECT DATE(created_at) AS d, COALESCE(SUM(total_amount),0) AS revenue, COUNT(*) AS orders
            FROM orders
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            GROUP BY DATE(created_at) ORDER BY d ASC
        ")->fetchAll();
    } catch (Throwable $e) {}

    json_ok([
        'kpis' => [
            'gmv'                 => round($gmv, 2),
            'total_orders'        => $totalOrders,
            'paid_orders'         => $paidOrders,
            'total_sellers'       => $totalShops,
            'total_freelancers'   => $totalFreelance,
            'ng_shops'            => $ngShops,
            'crypto_enabled'      => $cryptoShops,
            'total_users'         => $totalUsers,
            'escrow_held'         => round($escrowHeld, 2),
            'pending_withdrawals' => round($pendingWd, 2),
            'pending_wd_count'    => $pendingWdCount,
            'pending_aff_payouts' => round($pendingAffPo, 2),
            'total_affiliates'    => $affCount,
            'open_disputes'       => $openDisputes,
            'domain_orders'       => $domainCount,
            'published_notes'     => $notesCount,
        ],
        'recent_orders' => $recentOrders,
        'revenue_chart' => $revChart,
    ]);
}

// ─── SHOPS (SELLERS OR FREELANCERS) ──────────────────────────────────────────
if ($action === 'shops') {
    $mode   = trim($_GET['mode'] ?? '');
    $search = trim($_GET['q'] ?? '');
    $sql = "SELECT s.*, u.email AS owner_email, u.name AS owner_name, u.username AS owner_username,
                   (SELECT COUNT(*) FROM products p WHERE p.shop_id = s.shop_id) AS product_count,
                   (SELECT COUNT(*) FROM orders o WHERE o.shop_id = s.shop_id) AS order_count
            FROM shops s LEFT JOIN users u ON u.user_id = s.user_id WHERE 1=1";
    $params = [];
    if ($mode === 'storefront' || $mode === 'portfolio') {
        $sql .= " AND s.mode = ?";
        $params[] = $mode;
    }
    if ($search) {
        $sql .= " AND (s.name LIKE ? OR s.slug LIKE ? OR u.email LIKE ?)";
        $params[] = "%$search%"; $params[] = "%$search%"; $params[] = "%$search%";
    }
    $sql .= " ORDER BY s.created_at DESC LIMIT 200";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    json_ok(['shops' => $stmt->fetchAll()]);
}

if ($action === 'update_shop') {
    $input  = get_json_input();
    $shopId = (int)($input['shop_id'] ?? 0);
    if (!$shopId) json_error('shop_id required.', 400);

    $allowed = ['is_active', 'is_verified', 'is_featured', 'user_country', 'feclespay_enabled', 'mode'];
    $sets = []; $params = [];
    foreach ($allowed as $f) {
        if (array_key_exists($f, $input)) {
            $sets[] = "`$f` = ?";
            $params[] = $input[$f];
        }
    }
    if (!$sets) json_error('Nothing to update.', 400);
    $params[] = $shopId;
    $pdo->prepare("UPDATE shops SET " . implode(', ', $sets) . " WHERE shop_id = ?")->execute($params);
    json_ok([], 'Shop updated.');
}

// ─── ORDERS & PAYMENTS ───────────────────────────────────────────────────────
if ($action === 'orders') {
    $gateway = trim($_GET['gateway'] ?? '');
    $status  = trim($_GET['status'] ?? '');
    $sql = "SELECT o.*, s.name AS shop_name, s.slug AS shop_slug, s.mode AS shop_mode
            FROM orders o LEFT JOIN shops s ON s.shop_id = o.shop_id WHERE 1=1";
    $params = [];
    if ($gateway) { $sql .= " AND o.payment_gateway = ?"; $params[] = $gateway; }
    if ($status)  { $sql .= " AND o.payment_status = ?";  $params[] = $status; }
    $sql .= " ORDER BY o.created_at DESC LIMIT 200";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    json_ok(['orders' => $stmt->fetchAll()]);
}

if ($action === 'update_order') {
    $input   = get_json_input();
    $orderId = (int)($input['order_id'] ?? 0);
    if (!$orderId) json_error('order_id required.', 400);

    $sets = []; $params = [];
    foreach (['order_status', 'payment_status', 'fulfillment_status'] as $f) {
        if (!empty($input[$f])) { $sets[] = "`$f` = ?"; $params[] = $input[$f]; }
    }
    if (!$sets) json_error('No fields to update.', 400);
    $params[] = $orderId;
    $pdo->prepare("UPDATE orders SET " . implode(', ', $sets) . " WHERE order_id = ?")->execute($params);
    json_ok([], 'Order updated.');
}

// ─── UNIFIED DISPUTES ────────────────────────────────────────────────────────
if ($action === 'disputes') {
    $orderDisputes = []; $freelancerDisputes = [];
    try {
        $orderDisputes = $pdo->query("SELECT d.*, s.name AS shop_name, 'order' AS source FROM order_disputes d LEFT JOIN shops s ON s.shop_id = d.shop_id ORDER BY d.created_at DESC")->fetchAll();
    } catch (Throwable $e) {}
    try {
        $freelancerDisputes = $pdo->query("SELECT d.*, s.name AS shop_name, 'freelancer' AS source FROM freelancer_disputes d LEFT JOIN shops s ON s.shop_id = d.shop_id ORDER BY d.created_at DESC")->fetchAll();
    } catch (Throwable $e) {}
    json_ok(['disputes' => array_merge($orderDisputes, $freelancerDisputes)]);
}

if ($action === 'resolve_dispute') {
    $input  = get_json_input();
    $id     = (int)($input['dispute_id'] ?? 0);
    $source = $input['source'] ?? 'order';
    $status = in_array($input['status'] ?? '', ['resolved_buyer', 'resolved_seller', 'open']) ? $input['status'] : 'resolved_seller';
    $notes  = trim($input['notes'] ?? '');

    if ($source === 'freelancer') {
        $pdo->prepare("UPDATE freelancer_disputes SET status = ?, admin_resolution = ? WHERE dispute_id = ?")->execute([$status, $notes, $id]);
    } else {
        $pdo->prepare("UPDATE order_disputes SET status = ?, admin_notes = ? WHERE dispute_id = ?")->execute([$status, $notes, $id]);
    }
    json_ok([], 'Dispute resolved.');
}

// ─── MERCHANT & FREELANCER WITHDRAWALS ───────────────────────────────────────
if ($action === 'withdrawals') {
    $rows = $pdo->query("
        SELECT w.*, s.name AS shop_name, s.slug AS shop_slug, s.mode AS shop_mode, s.user_country
        FROM withdrawals w LEFT JOIN shops s ON s.shop_id = w.shop_id
        ORDER BY FIELD(w.status, 'pending', 'approved', 'rejected'), w.requested_at DESC
    ")->fetchAll();
    json_ok(['withdrawals' => $rows]);
}

if ($action === 'process_withdrawal') {
    $input  = get_json_input();
    $id     = (int)($input['withdrawal_id'] ?? 0);
    $actionType = $input['decision'] ?? ''; // approve | reject
    if (!$id || !in_array($actionType, ['approve', 'reject'])) json_error('Invalid request.', 400);

    $stmt = $pdo->prepare("SELECT * FROM withdrawals WHERE withdrawal_id = ?");
    $stmt->execute([$id]);
    $wd = $stmt->fetch();
    if (!$wd || $wd['status'] !== 'pending') json_error('Withdrawal not pending.', 409);

    if ($actionType === 'approve') {
        $pdo->prepare("UPDATE withdrawals SET status = 'approved', processed_at = NOW() WHERE withdrawal_id = ?")->execute([$id]);
        json_ok([], 'Withdrawal approved and settled.');
    } else {
        $pdo->prepare("UPDATE withdrawals SET status = 'rejected', processed_at = NOW() WHERE withdrawal_id = ?")->execute([$id]);
        $pdo->prepare("UPDATE shops SET available_balance = available_balance + ? WHERE shop_id = ?")->execute([$wd['amount'], $wd['shop_id']]);
        json_ok([], 'Withdrawal rejected; funds returned to shop balance.');
    }
}

// ─── AFFILIATES & NET-30 PAYOUTS ─────────────────────────────────────────────
if ($action === 'affiliates') {
    $affs = $pdo->query("SELECT * FROM affiliates ORDER BY total_earned DESC, created_at DESC")->fetchAll();
    $payouts = $pdo->query("
        SELECT p.*, a.name AS affiliate_name, a.email AS affiliate_email, a.affiliate_code
        FROM affiliate_payouts p LEFT JOIN affiliates a ON a.affiliate_id = p.affiliate_id
        ORDER BY FIELD(p.status, 'pending', 'approved', 'paid', 'rejected'), p.requested_at DESC
    ")->fetchAll();
    json_ok(['affiliates' => $affs, 'payouts' => $payouts]);
}

if ($action === 'update_affiliate') {
    $input = get_json_input();
    $id    = (int)($input['affiliate_id'] ?? 0);
    if (!$id) json_error('affiliate_id required.', 400);
    $sets = []; $params = [];
    if (isset($input['commission_rate'])) { $sets[] = "commission_rate = ?"; $params[] = (float)$input['commission_rate']; }
    if (!empty($input['status']))         { $sets[] = "status = ?";          $params[] = $input['status']; }
    if (!$sets) json_error('Nothing to update.', 400);
    $params[] = $id;
    $pdo->prepare("UPDATE affiliates SET " . implode(', ', $sets) . " WHERE affiliate_id = ?")->execute($params);
    json_ok([], 'Affiliate updated.');
}

if ($action === 'settle_affiliate_payout') {
    $input    = get_json_input();
    $payoutId = (int)($input['payout_id'] ?? 0);
    $decision = $input['decision'] ?? ''; // approve | paid | reject
    $ref      = trim($input['payment_ref'] ?? '');
    $note     = trim($input['admin_note'] ?? '');

    if (!$payoutId || !in_array($decision, ['approve', 'paid', 'reject'])) json_error('Invalid payout decision.', 400);

    $stmt = $pdo->prepare("SELECT * FROM affiliate_payouts WHERE payout_id = ?");
    $stmt->execute([$payoutId]);
    $po = $stmt->fetch();
    if (!$po) json_error('Payout not found.', 404);

    $newStatus = ($decision === 'approve') ? 'approved' : (($decision === 'paid') ? 'paid' : 'rejected');
    $pdo->prepare("UPDATE affiliate_payouts SET status = ?, payment_ref = ?, admin_note = ?, processed_at = NOW() WHERE payout_id = ?")
        ->execute([$newStatus, $ref, $note, $payoutId]);

    if ($newStatus === 'paid') {
        $pdo->prepare("UPDATE affiliates SET total_paid = total_paid + ? WHERE affiliate_id = ?")
            ->execute([$po['amount'], $po['affiliate_id']]);
        // Mark matured referrals as paid
        $pdo->prepare("UPDATE referrals SET status = 'paid', payout_id = ? WHERE affiliate_id = ? AND status = 'matured' AND payout_id IS NULL")
            ->execute([$payoutId, $po['affiliate_id']]);
    }
    json_ok([], "Affiliate payout marked as $newStatus.");
}

// ─── SETTINGS, GATEWAYS (Paystack/Stripe/FeclesPay) & PORKBUN ───────────────
if ($action === 'get_settings') {
    $settings = get_all_platform_settings();
    $gateways = $pdo->query("SELECT gateway_id, gateway_name, public_key, secret_key, webhook_secret, is_active FROM payment_gateways ORDER BY gateway_name ASC")->fetchAll();
    $fpEvents = [];
    try {
        $fpEvents = $pdo->query("SELECT event_id, feclespay_id, event_type, order_id, is_test, created_at FROM feclespay_events ORDER BY created_at DESC LIMIT 30")->fetchAll();
    } catch (Throwable $e) {}

    json_ok(['settings' => $settings, 'gateways' => $gateways, 'feclespay_events' => $fpEvents]);
}

if ($action === 'save_settings') {
    $input = get_json_input();
    foreach ($input as $k => $v) {
        if (is_scalar($v)) {
            $cleanKey = preg_replace('/[^a-z0-9_]/', '', (string)$k);
            if ($cleanKey) set_platform_setting($cleanKey, (string)$v);
        }
    }
    // Sync FeclesPay gateway row if keys provided
    if (isset($input['feclespay_api_key']) || isset($input['feclespay_mode'])) {
        $mode = $input['feclespay_mode'] ?? get_platform_setting('feclespay_mode', 'live');
        $key  = $input['feclespay_api_key'] ?? get_platform_setting('feclespay_api_key', '');
        $wk   = $input['feclespay_withdrawal_key'] ?? get_platform_setting('feclespay_withdrawal_key', '');
        $active = !empty($key) ? 1 : 0;
        $pdo->prepare("
            INSERT INTO payment_gateways (gateway_name, public_key, secret_key, webhook_secret, is_active)
            VALUES ('feclespay', ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE public_key = VALUES(public_key), secret_key = VALUES(secret_key), webhook_secret = VALUES(webhook_secret), is_active = VALUES(is_active)
        ")->execute([$mode, $key, $wk, $active]);
    }
    json_ok([], 'Platform settings saved.');
}

if ($action === 'save_gateway') {
    $input = get_json_input();
    $name  = strtolower(trim($input['gateway_name'] ?? ''));
    if (!in_array($name, ['paystack', 'stripe', 'feclespay'])) json_error('Invalid gateway.', 400);

    $pub    = trim($input['public_key'] ?? '');
    $sec    = trim($input['secret_key'] ?? '');
    $wh     = trim($input['webhook_secret'] ?? '');
    $active = !empty($input['is_active']) ? 1 : 0;

    $pdo->prepare("
        INSERT INTO payment_gateways (gateway_name, public_key, secret_key, webhook_secret, is_active)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE public_key = VALUES(public_key), secret_key = VALUES(secret_key), webhook_secret = VALUES(webhook_secret), is_active = VALUES(is_active)
    ")->execute([$name, $pub, $sec, $wh, $active]);

    if ($name === 'feclespay') {
        set_platform_setting('feclespay_mode', $pub === 'test' ? 'test' : 'live');
        if ($sec) set_platform_setting('feclespay_api_key', $sec);
        if ($wh)  set_platform_setting('feclespay_withdrawal_key', $wh);
    }

    json_ok([], ucfirst($name) . ' gateway saved.');
}

// ─── PLANS ───────────────────────────────────────────────────────────────────
if ($action === 'plans') {
    $plans = $pdo->query("SELECT * FROM plans ORDER BY price_monthly ASC")->fetchAll();
    json_ok(['plans' => $plans]);
}

json_error('Unknown admin action.', 400);
