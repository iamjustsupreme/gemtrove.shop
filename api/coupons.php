<?php
/**
 * Gemtrove - Unified Coupons API (Consolidated on `coupons` table)
 * Fixes the split between `coupons` (dashboard) and `promotions_coupons` (checkout).
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? '';

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);
    $stmt = $pdo->prepare("SELECT * FROM coupons WHERE shop_id = ? ORDER BY coupon_id DESC");
    $stmt->execute([$shop_id]);
    json_ok($stmt->fetchAll());
}

if ($action === 'create') {
    $input   = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $code    = strtoupper(trim($input['code'] ?? ''));
    $type    = (($input['discount_type'] ?? 'percent') === 'fixed' || ($input['discount_type'] ?? '') === 'flat') ? 'fixed' : 'percent';
    $val     = (float)($input['discount_value'] ?? 0.00);
    $min     = !empty($input['min_order_amount']) ? (float)$input['min_order_amount'] : null;
    $limit   = !empty($input['usage_limit']) ? (int)$input['usage_limit'] : (!empty($input['max_uses']) ? (int)$input['max_uses'] : null);
    $expires = !empty($input['expires_at']) ? $input['expires_at'] : null;

    if (!$code || $val <= 0) json_error('Code and valid discount value are required.');

    $pdo->prepare("
        INSERT INTO coupons (shop_id, code, discount_type, discount_value, min_order_amount, usage_limit, expires_at, is_active)
        VALUES (?, ?, ?, ?, ?, ?, ?, 1)
    ")->execute([$shop_id, $code, $type, $val, $min, $limit, $expires]);

    json_created([], 'Coupon created.');
}

if ($action === 'delete') {
    $input     = get_json_input();
    $shop_id   = (int)($input['shop_id'] ?? 0);
    $coupon_id = (int)($input['coupon_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo->prepare("DELETE FROM coupons WHERE coupon_id = ? AND shop_id = ?")->execute([$coupon_id, $shop_id]);
    json_ok([], 'Coupon deleted.');
}

if ($action === 'validate') {
    $code    = strtoupper(trim($_GET['code'] ?? ''));
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    $amount  = (float)($_GET['amount'] ?? 0.00);

    if (!$code || !$shop_id) json_error('Code and shop_id are required.');

    $stmt = $pdo->prepare("SELECT * FROM coupons WHERE shop_id = ? AND code = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$shop_id, $code]);
    $c = $stmt->fetch();

    if (!$c) json_error('Invalid coupon code.');
    if (!empty($c['expires_at']) && strtotime($c['expires_at']) < time()) json_error('This coupon has expired.');
    if ($c['usage_limit'] !== null && (int)$c['used_count'] >= (int)$c['usage_limit']) json_error('This coupon has reached its usage limit.');
    if ($c['min_order_amount'] !== null && $amount < (float)$c['min_order_amount']) {
        json_error('Minimum order amount for this coupon is $' . number_format((float)$c['min_order_amount'], 2));
    }

    $discount = ($c['discount_type'] === 'percent')
        ? round($amount * ((float)$c['discount_value'] / 100), 2)
        : min($amount, (float)$c['discount_value']);

    json_ok([
        'code'            => $c['code'],
        'discount_type'   => $c['discount_type'],
        'discount_value'  => (float)$c['discount_value'],
        'discount_amount' => $discount,
        'final_amount'    => max(0, round($amount - $discount, 2)),
    ]);
}

json_error('Unknown coupon action.', 400);
