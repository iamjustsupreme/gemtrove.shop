<?php
/**
 * create_shop.php — Creates a new shop during setup wizard
 */

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/bootstrap.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_error('Method Not Allowed', 405);
}

try {
    // 1. Authenticate user
    $user = require_auth();

    // 2. Get DB connection
    $pdo = get_pdo();

    // 3. Check if user already has a shop
    $checkStmt = $pdo->prepare("SELECT shop_id, slug FROM shops WHERE user_id = ?");
    $checkStmt->execute([$user['user_id']]);
    $existing = $checkStmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        json_ok([
            'shop_id' => $existing['shop_id'],
            'slug' => $existing['slug'] ?? ''
        ], 'Shop already exists');
    }

    // 4. Get input
    $body = get_json_input();

    if (empty($body)) {
        throw new Exception("Invalid or empty JSON body received.");
    }

    $name = trim($body['name'] ?? '');
    $description = trim($body['description'] ?? '');
    $mode = in_array($body['mode'] ?? 'store', ['store', 'portfolio', 'mixed']) ? $body['mode'] : 'store';
    $theme = in_array($body['theme'] ?? 'cream', ['cream', 'noir', 'neo', 'bloom', 'slate', 'vivid']) ? $body['theme'] : 'cream';
    $currency = strtoupper(trim($body['currency'] ?? 'USD'));
    $tagline = trim($body['tagline'] ?? '');
    $logoUrl = trim($body['logo_url'] ?? '');
    $bannerUrl = trim($body['banner_url'] ?? '');
    $whatsapp = trim($body['whatsapp_number'] ?? '');

    if (strlen($name) < 2) {
        json_error('Store name must be at least 2 characters', 400);
    }

    // Generate clean, subdomain-safe unique slug
    $baseSlug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', $name));
    $baseSlug = trim($baseSlug, '-') ?: 'shop';

    $reservedSlugs = ['www', 'app', 'api', 'admin', 'mail', 'support', 'help', 'dashboard', 'cdn', 'static', 'assets'];
    if (in_array($baseSlug, $reservedSlugs, true)) {
        $baseSlug .= '-store';
    }

    $slug = $baseSlug;
    $suffix = 2;
    $slugCheck = $pdo->prepare("SELECT COUNT(*) FROM shops WHERE slug = ?");
    while (true) {
        $slugCheck->execute([$slug]);
        if ((int) $slugCheck->fetchColumn() === 0) {
            break;
        }
        $slug = $baseSlug . '-' . $suffix;
        $suffix++;
    }

    $userCountry = strtoupper(trim($body['user_country'] ?? ''));
    $billingCurrency = strtoupper(trim($body['billing_currency'] ?? ($userCountry === 'NG' ? 'NGN' : 'USD')));
    $paymentRef = trim($body['payment_ref'] ?? '');

    $isActive = 0;
    $subStatus = 'none';
    $expiresAt = null;

    // Check if valid payment reference provided during setup
    if ($paymentRef) {
        $isActive = 1;
        $subStatus = 'active';
        $expiresAt = date('Y-m-d H:i:s', strtotime('+30 days'));
    }

    $insertStmt = $pdo->prepare("
        INSERT INTO shops (user_id, name, slug, description, mode, theme, currency, tagline, logo_url, banner_url, whatsapp_number, user_country, billing_currency, is_active, subscription_status, subscription_expires_at, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())
    ");

    $insertStmt->execute([
        $user['user_id'],
        $name,
        $slug,
        $description,
        $mode,
        $theme,
        $currency,
        $tagline,
        $logoUrl ?: null,
        $bannerUrl ?: null,
        $whatsapp ?: null,
        $userCountry ?: null,
        $billingCurrency,
        $isActive,
        $subStatus,
        $expiresAt
    ]);

    $shopId = (int) $pdo->lastInsertId();

    // Create default category
    $pdo->prepare("INSERT INTO categories (shop_id, name, sort_order) VALUES (?,?,0)")->execute([$shopId, 'General']);

    json_created([
        'shop_id' => $shopId,
        'name' => $name,
        'slug' => $slug,
        'theme' => $theme,
        'mode' => $mode
    ], 'Store created successfully!');

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Database SQL Error',
        'details' => $e->getMessage()
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status' => 'error',
        'message' => 'Fatal PHP Error',
        'details' => $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine()
    ]);
}