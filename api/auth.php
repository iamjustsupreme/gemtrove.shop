<?php
/**
 * Gemtrove - Unified SocialGem Authentication API
 * Proxies authentication to SocialGem so CORS never blocks browsers and
 * syncs verified SocialGem accounts into Gemtrove's local `users` + `auth_tokens`.
 *
 * Endpoints:
 *   GET  /api/auth.php?action=check_identifier&identifier=...
 *   GET  /api/auth.php?action=check_username&username=...
 *   POST /api/auth.php?action=login            (SocialGem appsignin.php + local fallback)
 *   POST /api/auth.php?action=register         (SocialGem create_account.php)
 *   POST /api/auth.php?action=admin_login      (Local platform_admins / users.role='admin')
 *   POST /api/auth.php?action=logout
 *   GET  /api/auth.php?action=me
 *   POST /api/auth.php?action=forgot_password  (returns SocialGem reset URL)
 */

require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

const SG_LOGIN_API    = 'https://socialgem.net/appsignin.php';
const SG_SIGNUP_API   = 'https://socialgem.net/core/auth/create_account.php';
const SG_USER_CHECK   = 'https://socialgem.net/myjourney/api/username_signup.php';
const SG_EMAIL_CHECK  = 'https://socialgem.net/myjourney/api/check_email.php';
const SG_RESET_URL    = 'https://socialgem.net/appconnect/forgotpassword.php';
const TOKEN_TTL       = '+30 days';

$action = $_GET['action'] ?? '';
$pdo    = get_pdo();

function sg_generate_token(): string {
    return bin2hex(random_bytes(48));
}

function sg_create_session(PDO $pdo, int $user_id): string {
    $token = sg_generate_token();
    $pdo->prepare("INSERT INTO auth_tokens (user_id, token, expires_at) VALUES (?, ?, ?)")
        ->execute([$user_id, $token, date('Y-m-d H:i:s', strtotime(TOKEN_TTL))]);
    return $token;
}

function sg_http_post_form(string $url, array $fields): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ],
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'raw' => $raw, 'error' => $err, 'json' => json_decode((string)$raw, true)];
}

function sg_http_get_json(string $url): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'raw' => $raw, 'error' => $err, 'json' => json_decode((string)$raw, true)];
}

function sg_sync_local_user(PDO $pdo, string $identifier, ?string $sgUserId, ?string $email = null, ?string $username = null, ?string $name = null): array {
    $cleanEmail = strtolower(trim($email ?? (filter_var($identifier, FILTER_VALIDATE_EMAIL) ? $identifier : '')));
    $cleanUser  = trim($username ?? (!$cleanEmail ? ltrim($identifier, '@') : ''));

    $user = null;
    if ($sgUserId) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE socialgem_user_id = ? LIMIT 1");
        $stmt->execute([$sgUserId]);
        $user = $stmt->fetch();
    }
    if (!$user && $cleanEmail) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$cleanEmail]);
        $user = $stmt->fetch();
    }
    if (!$user && $cleanUser) {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? LIMIT 1");
        $stmt->execute([$cleanUser]);
        $user = $stmt->fetch();
    }

    if ($user) {
        $updates = [];
        $params  = [];
        if ($sgUserId && empty($user['socialgem_user_id'])) {
            $updates[] = "socialgem_user_id = ?";
            $params[]  = $sgUserId;
        }
        if ($cleanUser && empty($user['username'])) {
            $updates[] = "username = ?";
            $params[]  = $cleanUser;
        }
        if ($updates) {
            $params[] = $user['user_id'];
            $pdo->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE user_id = ?")->execute($params);
        }
        return [
            'user_id'           => (int)$user['user_id'],
            'email'             => $user['email'],
            'name'              => $user['name'],
            'username'          => $cleanUser ?: ($user['username'] ?? ''),
            'role'              => $user['role'],
            'socialgem_user_id' => $sgUserId ?: ($user['socialgem_user_id'] ?? null),
        ];
    }

    // Create synced local user row
    $finalEmail = $cleanEmail ?: ($cleanUser . '@socialgem.user');
    $finalName  = $name ?: ($cleanUser ?: explode('@', $finalEmail)[0]);
    $dummyHash  = password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT);

    $pdo->prepare("
        INSERT INTO users (email, password_hash, name, username, socialgem_user_id, role, is_verified)
        VALUES (?, ?, ?, ?, ?, 'merchant', 1)
    ")->execute([$finalEmail, $dummyHash, $finalName, $cleanUser ?: null, $sgUserId]);

    $uid = (int)$pdo->lastInsertId();
    return [
        'user_id'           => $uid,
        'email'             => $finalEmail,
        'name'              => $finalName,
        'username'          => $cleanUser,
        'role'              => 'merchant',
        'socialgem_user_id' => $sgUserId,
    ];
}

function sg_get_user_shops(PDO $pdo, int $user_id): array {
    $stmt = $pdo->prepare("SELECT shop_id, name, slug, mode, user_country, theme, is_active FROM shops WHERE user_id = ? ORDER BY shop_id ASC");
    $stmt->execute([$user_id]);
    return $stmt->fetchAll();
}

// ─── CHECK IDENTIFIER (email or username) ────────────────────────────────────
if ($action === 'check_identifier') {
    $identifier = trim($_GET['identifier'] ?? '');
    if (str_starts_with($identifier, '@') && substr_count($identifier, '@') === 1 && !str_contains($identifier, '.')) {
        $identifier = ltrim($identifier, '@');
    }
    if (!$identifier) json_error('Identifier required.');

    $isEmail = str_contains($identifier, '@');
    $exists  = null;

    if (!$isEmail) {
        $res = sg_http_get_json(SG_USER_CHECK . '?username=' . urlencode($identifier));
        if ($res['code'] === 200 && is_array($res['json'])) {
            if (isset($res['json']['available'])) $exists = !$res['json']['available'];
            elseif (isset($res['json']['exists'])) $exists = (bool)$res['json']['exists'];
        }
    }
    if ($exists === null) {
        $res = sg_http_get_json(SG_EMAIL_CHECK . '?identifier=' . urlencode($identifier));
        if ($res['code'] === 200 && is_array($res['json'])) {
            if (isset($res['json']['exists'])) $exists = (bool)$res['json']['exists'];
            elseif (isset($res['json']['registered'])) $exists = (bool)$res['json']['registered'];
            elseif (isset($res['json']['taken'])) $exists = (bool)$res['json']['taken'];
            elseif (isset($res['json']['available'])) $exists = !$res['json']['available'];
        }
    }
    // Local fallback check
    if ($exists === null) {
        $stmt = $pdo->prepare("SELECT user_id FROM users WHERE email = ? OR username = ? LIMIT 1");
        $stmt->execute([strtolower($identifier), $identifier]);
        $exists = (bool)$stmt->fetch();
    }

    json_ok(['exists' => $exists, 'is_email' => $isEmail, 'identifier' => $identifier]);
}

// ─── CHECK USERNAME AVAILABILITY ─────────────────────────────────────────────
if ($action === 'check_username') {
    $username = trim($_GET['username'] ?? '');
    if (!$username || strlen($username) < 3 || !preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
        json_ok(['available' => false, 'message' => 'Use 3-30 letters, numbers, or _ only.']);
    }
    $res = sg_http_get_json(SG_USER_CHECK . '?username=' . urlencode($username));
    if ($res['code'] === 200 && is_array($res['json']) && isset($res['json']['available'])) {
        json_ok(['available' => (bool)$res['json']['available'], 'username' => $username]);
    }
    // Fallback to local
    $stmt = $pdo->prepare("SELECT user_id FROM users WHERE username = ? LIMIT 1");
    $stmt->execute([$username]);
    json_ok(['available' => !$stmt->fetch(), 'username' => $username]);
}

// ─── LOGIN (SocialGem Unified Auth + Local fallback) ─────────────────────────
if ($action === 'login') {
    $input      = get_json_input();
    $identifier = trim($input['username'] ?? $input['identifier'] ?? $input['email'] ?? '');
    $password   = $input['password'] ?? '';

    if (str_starts_with($identifier, '@') && substr_count($identifier, '@') === 1 && !str_contains($identifier, '.')) {
        $identifier = ltrim($identifier, '@');
    }
    if (!$identifier || !$password) {
        json_error('Email/username and password are required.');
    }

    // 1. Authenticate against SocialGem
    $sg = sg_http_post_form(SG_LOGIN_API, [
        'username' => $identifier,
        'password' => $password,
    ]);

    if ($sg['code'] === 200 && !empty($sg['json']['api_status']) && (int)$sg['json']['api_status'] === 200 && !empty($sg['json']['access_token'])) {
        $sgUserId = isset($sg['json']['user_id']) ? (string)$sg['json']['user_id'] : null;
        $userData = sg_sync_local_user($pdo, $identifier, $sgUserId);
        $token    = sg_create_session($pdo, $userData['user_id']);
        $shops    = sg_get_user_shops($pdo, $userData['user_id']);

        json_ok([
            'token'                  => $token,
            'socialgem_access_token' => $sg['json']['access_token'],
            'socialgem_user_id'      => $sgUserId,
            'user'                   => $userData,
            'shops'                  => $shops,
        ], 'Signed in with SocialGem.');
    }

    // 2. Fallback: local Gemtrove account (e.g. legacy merchants / admins)
    $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? OR username = ? LIMIT 1");
    $stmt->execute([strtolower($identifier), $identifier]);
    $localUser = $stmt->fetch();
    if ($localUser && password_verify($password, $localUser['password_hash'])) {
        $token = sg_create_session($pdo, (int)$localUser['user_id']);
        $shops = sg_get_user_shops($pdo, (int)$localUser['user_id']);
        json_ok([
            'token' => $token,
            'user'  => [
                'user_id'  => (int)$localUser['user_id'],
                'email'    => $localUser['email'],
                'name'     => $localUser['name'],
                'username' => $localUser['username'] ?? '',
                'role'     => $localUser['role'],
            ],
            'shops' => $shops,
        ], 'Logged in successfully.');
    }

    json_error('Incorrect password or account not found. Use your SocialGem credentials.', 401);
}

// ─── REGISTER (SocialGem create_account.php) ─────────────────────────────────
if ($action === 'register') {
    $input    = get_json_input();
    $email    = strtolower(trim($input['email'] ?? ''));
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';
    $name     = trim($input['name'] ?? $username);

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        json_error('Please enter a valid email address.');
    }
    if (!$username) {
        $username = preg_replace('/[^a-z0-9_]/', '_', strtolower(explode('@', $email)[0]));
        $username = trim(substr($username, 0, 24), '_');
        if (strlen($username) < 3) $username .= '_gt';
    }
    if (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
        json_error('Username must be 3-30 characters (letters, numbers, or _).');
    }
    if (strlen($password) < 6) {
        json_error('Password must be at least 6 characters.');
    }

    // Create account on SocialGem
    $sg = sg_http_post_form(SG_SIGNUP_API, [
        'email'            => $email,
        'username'         => $username,
        'password'         => $password,
        'confirm_password' => $password,
    ]);

    if ($sg['code'] === 200 && !empty($sg['json']['api_status']) && (int)$sg['json']['api_status'] === 200 && !empty($sg['json']['access_token'])) {
        $sgUserId = isset($sg['json']['user_id']) ? (string)$sg['json']['user_id'] : null;
        $userData = sg_sync_local_user($pdo, $email, $sgUserId, $email, $username, $name);
        $token    = sg_create_session($pdo, $userData['user_id']);

        json_created([
            'token'                  => $token,
            'socialgem_access_token' => $sg['json']['access_token'],
            'socialgem_user_id'      => $sgUserId,
            'user'                   => $userData,
            'shops'                  => [],
        ], 'SocialGem account created successfully.');
    }

    $errMsg = $sg['json']['errors']['error_text'] ?? $sg['json']['error_message'] ?? 'Could not create SocialGem account.';
    json_error((string)$errMsg, 400);
}

// ─── ADMIN LOGIN ──────────────────────────────────────────────────────────────
if ($action === 'admin_login') {
    $input    = get_json_input();
    $username = trim($input['username'] ?? '');
    $password = $input['password'] ?? '';

    if (!$password) json_error('Password required.', 400);

    // Check platform_admins first
    if ($username) {
        $stmt = $pdo->prepare("SELECT * FROM platform_admins WHERE username = ? OR email = ? LIMIT 1");
        $stmt->execute([$username, $username]);
        $pAdmin = $stmt->fetch();
        if ($pAdmin && password_verify($password, $pAdmin['password_hash'])) {
            $token = sg_generate_token();
            $exp   = date('Y-m-d H:i:s', strtotime('+7 days'));
            $pdo->prepare("UPDATE platform_admins SET session_token = ?, token_expires_at = ? WHERE admin_id = ?")
                ->execute([$token, $exp, $pAdmin['admin_id']]);
            json_ok([
                'token' => $token,
                'user'  => ['user_id' => (int)$pAdmin['admin_id'], 'email' => $pAdmin['email'], 'name' => $pAdmin['username'], 'role' => 'admin'],
            ], 'Admin login successful.');
        }
    }

    // Fallback: users table admin role
    $stmt = $pdo->prepare("SELECT * FROM users WHERE role = 'admin' ORDER BY user_id ASC LIMIT 1");
    $stmt->execute();
    $admin = $stmt->fetch();
    if ($admin && password_verify($password, $admin['password_hash'])) {
        $token = sg_create_session($pdo, (int)$admin['user_id']);
        json_ok([
            'token' => $token,
            'user'  => ['user_id' => (int)$admin['user_id'], 'email' => $admin['email'], 'name' => $admin['name'], 'role' => 'admin'],
        ], 'Admin login successful.');
    }

    json_error('Invalid administrator credentials.', 401);
}

// ─── ME ───────────────────────────────────────────────────────────────────────
if ($action === 'me') {
    $user  = require_auth();
    $shops = sg_get_user_shops($pdo, (int)$user['user_id']);
    json_ok(['user' => $user, 'shop' => $shops[0] ?? null, 'shops' => $shops]);
}

// ─── LOGOUT ───────────────────────────────────────────────────────────────────
if ($action === 'logout') {
    $token = extract_bearer_token();
    if ($token) {
        $pdo->prepare("DELETE FROM auth_tokens WHERE token = ?")->execute([$token]);
    }
    json_ok([], 'Logged out.');
}

// ─── FORGOT PASSWORD ──────────────────────────────────────────────────────────
if ($action === 'forgot_password') {
    json_ok(['reset_url' => SG_RESET_URL], 'Reset your password via SocialGem.');
}

json_error('Unknown auth action.', 400);
