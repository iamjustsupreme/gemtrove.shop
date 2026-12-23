<?php
/**
 * Gemtrove - Buyer Authentication API (Fixed: $pdo, password_hash, email OTP)
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'send_otp';
$input  = get_json_input();
if (!$input) $input = $_POST;

if ($action === 'send_otp') {
    $email = strtolower(trim($input['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('Valid email address required.', 400);
    }

    $stmt = $pdo->prepare("SELECT buyer_id FROM buyer_users WHERE email = ?");
    $stmt->execute([$email]);
    if (!$stmt->fetch()) {
        $dummyPass = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
        $pdo->prepare("INSERT INTO buyer_users (email, password_hash, name) VALUES (?, ?, ?)")
            ->execute([$email, $dummyPass, explode('@', $email)[0]]);
    }

    $otp = sprintf("%06d", random_int(0, 999999));
    $pdo->prepare("INSERT INTO buyer_otps (email, otp_code, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 15 MINUTE))")
        ->execute([$email, $otp]);

    // Send email via PHP mail()
    $subject = "Your Gemtrove Login Code: $otp";
    $body    = "Your one-time verification code is: $otp\n\nThis code expires in 15 minutes.";
    $headers = "From: noreply@gemtrove.shop\r\nContent-Type: text/plain; charset=UTF-8";
    @mail($email, $subject, $body, $headers);

    json_ok(['email' => $email], 'Verification code sent to your email.');
}

if ($action === 'verify_otp') {
    $email = strtolower(trim($input['email'] ?? ''));
    $otp   = trim($input['otp'] ?? '');

    if (!$email || !$otp) json_error('Email and code are required.', 400);

    $stmt = $pdo->prepare("
        SELECT * FROM buyer_otps
        WHERE email = ? AND otp_code = ? AND is_used = 0 AND expires_at > NOW()
        ORDER BY created_at DESC LIMIT 1
    ");
    $stmt->execute([$email, $otp]);
    $valid = $stmt->fetch();

    if (!$valid) json_error('Invalid or expired verification code.', 401);

    $pdo->prepare("UPDATE buyer_otps SET is_used = 1 WHERE otp_id = ?")->execute([$valid['otp_id']]);

    $bStmt = $pdo->prepare("SELECT buyer_id, email, name FROM buyer_users WHERE email = ? LIMIT 1");
    $bStmt->execute([$email]);
    $buyer = $bStmt->fetch();
    if (!$buyer) json_error('Buyer account not found.', 404);

    $token = bin2hex(random_bytes(48));
    $pdo->prepare("INSERT INTO buyer_auth_tokens (buyer_id, token, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 30 DAY))")
        ->execute([$buyer['buyer_id'], $token]);

    json_ok(['token' => $token, 'buyer' => $buyer], 'Signed in successfully.');
}

json_error('Unknown buyer auth action.', 400);
