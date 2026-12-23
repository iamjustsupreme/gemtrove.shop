<?php
/**
 * Gemtrove - Admin Plans API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$user = require_admin();
$pdo  = get_pdo();
$action = $_GET['action'] ?? '';

if ($action === 'list') {
    $stmt = $pdo->query("SELECT * FROM plans ORDER BY price_monthly ASC");
    json_ok($stmt->fetchAll());
}

if ($action === 'get') {
    $plan_id = (int)($_GET['plan_id'] ?? 0);
    $stmt = $pdo->prepare("SELECT * FROM plans WHERE plan_id = ?");
    $stmt->execute([$plan_id]);
    json_ok($stmt->fetch() ?: null);
}

if ($action === 'create' || $action === 'update') {
    $input = get_json_input();
    $name  = trim($input['name'] ?? '');
    $slug  = trim($input['slug'] ?? '');
    $price = (float)($input['price_monthly'] ?? 0.00);
    $limit = (int)($input['product_limit'] ?? 0);
    $comm  = (float)($input['commission_rate'] ?? 0.00);
    $staff = (int)($input['staff_limit'] ?? 1);
    $feats = $input['features_json'] ?? '{}';

    if (!$name || !$slug) {
        json_error('Name and slug are required.');
    }

    if ($action === 'create') {
        $stmt = $pdo->prepare("
            INSERT INTO plans (name, slug, price_monthly, product_limit, commission_rate, staff_limit, features_json)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$name, $slug, $price, $limit, $comm, $staff, $feats]);
        json_created([], 'Plan created successfully.');
    } else {
        $plan_id = (int)($input['plan_id'] ?? 0);
        $stmt = $pdo->prepare("
            UPDATE plans SET name = ?, slug = ?, price_monthly = ?, product_limit = ?, commission_rate = ?, staff_limit = ?, features_json = ?
            WHERE plan_id = ?
        ");
        $stmt->execute([$name, $slug, $price, $limit, $comm, $staff, $feats, $plan_id]);
        json_ok([], 'Plan updated successfully.');
    }
}

if ($action === 'toggle') {
    $input   = get_json_input();
    $plan_id = (int)($input['plan_id'] ?? 0);
    $active  = (int)($input['is_active'] ?? 1);
    $pdo->prepare("UPDATE plans SET is_active = ? WHERE plan_id = ?")->execute([$active, $plan_id]);
    json_ok([], 'Plan status updated.');
}

json_error('Invalid action.', 400);
