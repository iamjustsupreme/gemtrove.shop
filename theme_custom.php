<?php
require_once 'api/db.php';

$shop_id = $_GET['shop'] ?? $_GET['shop_id'] ?? null;
if (!$shop_id) {
    die("Shop ID required");
}

// Fetch active custom theme for the shop
$stmt = $pdo->prepare("SELECT html_content FROM custom_themes WHERE shop_id = ? AND is_active = 1 LIMIT 1");
$stmt->execute([$shop_id]);
$theme = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$theme) {
    die("No active custom theme found for this shop.");
}

// Security: output as HTML, without executing PHP
// The user uploaded raw HTML, we just print it.
header('Content-Type: text/html; charset=utf-8');
echo $theme['html_content'];
