<?php
/**
 * Gemtrove - Multi-User Staff & Team Permissions API
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';

if ($action === 'list') {
    $user = require_auth();
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo  = get_pdo();
    $stmt = $pdo->prepare("
        SELECT s.staff_id, s.role, s.permissions_json, s.status, s.created_at, u.email, u.name
        FROM staff_accounts s
        JOIN users u ON s.user_id = u.user_id
        WHERE s.shop_id = ?
        ORDER BY s.staff_id DESC
    ");
    $stmt->execute([$shop_id]);
    $staff = $stmt->fetchAll();

    json_ok(['staff' => $staff]);
}

if ($action === 'invite') {
    $user    = require_auth();
    $input   = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    $email   = sanitize($input['email'] ?? '');
    $role    = in_array($input['role'] ?? '', ['manager', 'fulfillment', 'support']) ? $input['role'] : 'manager';

    if (!$shop_id || !$email) {
        json_error('shop_id and user email are required', 400);
    }

    require_shop_access($shop_id);

    $pdo  = get_pdo();
    // Check if target user exists
    $stmt = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $target = $stmt->fetch();

    if (!$target) {
        json_error('User with this email does not have a Gemtrove account yet.', 404);
    }

    // Insert staff record
    $stmt = $pdo->prepare("
        INSERT INTO staff_accounts (shop_id, user_id, role, permissions_json, status)
        VALUES (?, ?, ?, ?, 'active')
        ON DUPLICATE KEY UPDATE role = VALUES(role), status = 'active'
    ");
    $perms = json_encode(['role' => $role, 'granted_by' => $user['user_id']]);
    $stmt->execute([$shop_id, $target['user_id'], $role, $perms]);

    json_ok(['message' => "Staff member {$email} assigned as {$role} successfully!"]);
}

if ($action === 'remove') {
    $user     = require_auth();
    $input    = get_json_input();
    $staff_id = (int)($input['staff_id'] ?? 0);
    $shop_id  = (int)($input['shop_id'] ?? 0);

    require_shop_access($shop_id);

    $pdo  = get_pdo();
    $stmt = $pdo->prepare("DELETE FROM staff_accounts WHERE staff_id = ? AND shop_id = ?");
    $stmt->execute([$staff_id, $shop_id]);

    json_ok(['message' => 'Staff member removed successfully']);
}

json_error('Invalid action', 400);
