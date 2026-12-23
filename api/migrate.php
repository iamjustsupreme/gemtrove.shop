<?php
require_once __DIR__ . '/bootstrap.php';
$pdo = get_pdo();

$sqls = [
    "ALTER TABLE products ADD COLUMN is_event TINYINT(1) DEFAULT 0",
    "ALTER TABLE products ADD COLUMN is_course TINYINT(1) DEFAULT 0",
    
    // Create event_tickets table
    "CREATE TABLE IF NOT EXISTS event_tickets (
        ticket_id INT AUTO_INCREMENT PRIMARY KEY,
        shop_id INT NOT NULL,
        order_id INT NOT NULL,
        product_id INT NOT NULL,
        buyer_email VARCHAR(255) NOT NULL,
        qr_code_url VARCHAR(500) NOT NULL,
        ticket_hash VARCHAR(255) UNIQUE NOT NULL,
        is_scanned TINYINT(1) DEFAULT 0,
        scanned_at TIMESTAMP NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )",

    // Create course_progress table
    "CREATE TABLE IF NOT EXISTS course_progress (
        progress_id INT AUTO_INCREMENT PRIMARY KEY,
        buyer_email VARCHAR(255) NOT NULL,
        course_id INT NOT NULL,
        module_id INT NOT NULL,
        is_completed TINYINT(1) DEFAULT 1,
        completed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )",

    // Create ab_tests table if it doesn't exist (it probably does but just to be sure)
    "CREATE TABLE IF NOT EXISTS ab_tests (
        test_id INT AUTO_INCREMENT PRIMARY KEY,
        shop_id INT NOT NULL,
        test_name VARCHAR(255) NOT NULL,
        variant_a_views INT DEFAULT 0,
        variant_b_views INT DEFAULT 0,
        variant_a_conversions INT DEFAULT 0,
        variant_b_conversions INT DEFAULT 0,
        is_active TINYINT(1) DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )",

    // Create appointments table for Booking
    "CREATE TABLE IF NOT EXISTS appointments (
        appointment_id INT AUTO_INCREMENT PRIMARY KEY,
        shop_id INT NOT NULL,
        order_id INT NOT NULL,
        service_id INT NOT NULL,
        buyer_email VARCHAR(255) NOT NULL,
        buyer_name VARCHAR(255) NOT NULL,
        appointment_date DATE NOT NULL,
        appointment_time VARCHAR(20) NOT NULL,
        timezone VARCHAR(100) NOT NULL,
        status VARCHAR(50) DEFAULT 'scheduled',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )"
];

foreach ($sqls as $sql) {
    try {
        $pdo->exec($sql);
        echo "OK: $sql<br>\n";
    } catch (Exception $e) {
        echo "ERR: " . $e->getMessage() . "<br>\n";
    }
}
echo "Migration complete.";
