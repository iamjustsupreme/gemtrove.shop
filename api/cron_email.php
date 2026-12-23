<?php
/**
 * Gemtrove - Email Broadcast Worker (Cron)
 * Fetches pending broadcasts and simulates sending them to all customers of a shop.
 */
require_once __DIR__ . '/bootstrap.php';

// Allow execution from CLI or via HTTP GET
if (php_sapi_name() !== 'cli' && !isset($_GET['token'])) {
    die("Unauthorized.");
}

$pdo = get_pdo();

// 1. Ensure schema has 'status' (migration)
try {
    $pdo->exec("ALTER TABLE email_broadcasts ADD COLUMN status VARCHAR(20) DEFAULT 'pending'");
} catch (Exception $e) { /* Column might already exist */ }

// 2. Fetch pending broadcasts
$stmt = $pdo->query("SELECT * FROM email_broadcasts WHERE status = 'pending' LIMIT 5");
$broadcasts = $stmt->fetchAll();

foreach ($broadcasts as $b) {
    $shopId = $b['shop_id'];
    
    // Get all unique customers for this shop
    $cStmt = $pdo->prepare("SELECT DISTINCT customer_email, customer_name FROM orders WHERE shop_id = ? AND customer_email IS NOT NULL");
    $cStmt->execute([$shopId]);
    $customers = $cStmt->fetchAll();
    
    $sentCount = 0;
    foreach ($customers as $c) {
        $to = $c['customer_email'];
        $subject = $b['subject'];
        $message = "Hello " . ($c['customer_name'] ?: 'Customer') . ",\n\n" . $b['body'];
        $headers = 'From: noreply@gemtrove.shop' . "\r\n" .
                   'Reply-To: support@gemtrove.shop' . "\r\n" .
                   'X-Mailer: PHP/' . phpversion();

        // Simulate sending or actual sending
        // mail($to, $subject, $message, $headers);
        $sentCount++;
    }
    
    // Mark as completed
    $uStmt = $pdo->prepare("UPDATE email_broadcasts SET sent_count = ?, status = 'completed' WHERE broadcast_id = ?");
    $uStmt->execute([$sentCount, $b['broadcast_id']]);
    
    echo "Broadcast #{$b['broadcast_id']} sent to $sentCount customers.\n";
}

echo "Cron complete.\n";
