<?php
/**
 * Gemtrove - Booking Slots API
 * Returns booked slots so frontend can disable them.
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'OPTIONS']);

$shop_id = (int)($_GET['shop_id'] ?? 0);
$service_id = (int)($_GET['service_id'] ?? 0);

if (!$shop_id || !$service_id) {
    json_error('Shop ID and Service ID required.');
}

$pdo = get_pdo();

// Fetch all scheduled appointments for this service in the future
$stmt = $pdo->prepare("SELECT appointment_date, appointment_time FROM appointments WHERE shop_id = ? AND service_id = ? AND status = 'scheduled' AND appointment_date >= CURDATE()");
$stmt->execute([$shop_id, $service_id]);
$booked = $stmt->fetchAll();

json_ok(['booked_slots' => $booked]);
