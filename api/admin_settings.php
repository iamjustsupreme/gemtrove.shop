<?php
/**
 * admin_settings.php — Platform settings (commission rates, etc.)
 */
header('Content-Type: application/json');
require_once 'db.php';

require_admin();
$pdo = get_pdo();

// Ensure settings table exists
$pdo->exec("CREATE TABLE IF NOT EXISTS `platform_settings` (
    `setting_key`   VARCHAR(100) NOT NULL PRIMARY KEY,
    `setting_value` TEXT NOT NULL DEFAULT '',
    `updated_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM platform_settings");
    $settings = [];
    foreach ($stmt->fetchAll() as $row) {
        $settings[$row['setting_key']] = $row['setting_value'];
    }
    echo json_encode(['status' => 'success', 'data' => $settings]);

} elseif ($method === 'POST') {
    $body = json_decode(file_get_contents('php://input'), true);
    $insertStmt = $pdo->prepare("INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

    foreach ($body as $key => $value) {
        if (is_scalar($value)) {
            $insertStmt->execute([preg_replace('/[^a-z0-9_]/', '', $key), (string)$value]);
        }
    }
    echo json_encode(['status' => 'success', 'message' => 'Settings saved']);
}
