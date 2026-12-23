<?php
/**
 * admin_gateways.php — Payment gateway key management (admin only)
 */
require_once 'db.php';
require_admin();
$pdo = get_pdo();

$action = $_GET['action'] ?? 'list';

if ($action === 'list') {
    $stmt = $pdo->query("SELECT gateway_name, public_key, is_active, created_at, updated_at FROM payment_gateways");
    $gateways = $stmt->fetchAll();
    // Mask secret keys — never expose them via API
    foreach ($gateways as &$gw) {
        $gw['secret_key']     = null; // never returned
        $gw['webhook_secret'] = null;
        // Show if a key is set (boolean)
        $kStmt = $pdo->prepare("SELECT (secret_key IS NOT NULL AND secret_key != '') as has_secret, (webhook_secret IS NOT NULL AND webhook_secret != '') as has_webhook FROM payment_gateways WHERE gateway_name = ?");
        $kStmt->execute([$gw['gateway_name']]);
        $keys = $kStmt->fetch();
        $gw['has_secret_key']      = (bool)($keys['has_secret'] ?? false);
        $gw['has_webhook_secret']  = (bool)($keys['has_webhook'] ?? false);
    }
    unset($gw);
    echo json_encode(['status' => 'success', 'data' => $gateways]);

} elseif ($action === 'save') {
    $body = json_decode(file_get_contents('php://input'), true);
    $gatewayName = $body['gateway_name'] ?? '';
    $publicKey   = $body['public_key']   ?? null;
    $secretKey   = $body['secret_key']   ?? null;
    $webhookSec  = $body['webhook_secret'] ?? null;
    $isActive    = isset($body['is_active']) ? (int)$body['is_active'] : null;

    if (!in_array($gatewayName, ['paystack', 'stripe'])) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid gateway name']); exit;
    }

    // Build update query dynamically
    $updates = [];
    $params  = [];

    if ($publicKey !== null) { $updates[] = 'public_key = ?'; $params[] = $publicKey; }
    if ($secretKey !== null) { $updates[] = 'secret_key = ?'; $params[] = $secretKey; }
    if ($webhookSec !== null) { $updates[] = 'webhook_secret = ?'; $params[] = $webhookSec; }
    if ($isActive !== null) { $updates[] = 'is_active = ?'; $params[] = $isActive; }

    if (empty($updates)) { echo json_encode(['status' => 'success', 'message' => 'Nothing to update']); exit; }

    $updates[] = 'updated_at = NOW()';
    $params[] = $gatewayName;

    // Upsert — insert if not exists
    $checkStmt = $pdo->prepare("SELECT gateway_id FROM payment_gateways WHERE gateway_name = ?");
    $checkStmt->execute([$gatewayName]);
    $exists = $checkStmt->fetch();

    if ($exists) {
        $sql = "UPDATE payment_gateways SET " . implode(', ', $updates) . " WHERE gateway_name = ?";
        $pdo->prepare($sql)->execute($params);
    } else {
        // Insert with all fields
        $insertParams = ['gateway_name' => $gatewayName, 'is_active' => $isActive ?? 0];
        if ($publicKey) $insertParams['public_key'] = $publicKey;
        if ($secretKey) $insertParams['secret_key'] = $secretKey;
        if ($webhookSec) $insertParams['webhook_secret'] = $webhookSec;
        
        $cols = implode(', ', array_keys($insertParams));
        $phs  = implode(', ', array_fill(0, count($insertParams), '?'));
        $pdo->prepare("INSERT INTO payment_gateways ($cols) VALUES ($phs)")->execute(array_values($insertParams));
    }

    echo json_encode(['status' => 'success', 'message' => ucfirst($gatewayName) . ' settings saved successfully']);
}
