<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    $pdo = get_pdo();

    $stmt = $pdo->prepare("SELECT * FROM portfolio_items WHERE shop_id = ? ORDER BY created_at DESC");
    $stmt->execute([$shop_id]);
    $portfolio = $stmt->fetchAll();

    $stmt = $pdo->prepare("SELECT * FROM testimonials WHERE shop_id = ? ORDER BY created_at DESC");
    $stmt->execute([$shop_id]);
    $testimonials = $stmt->fetchAll();

    json_ok(['portfolio' => $portfolio, 'testimonials' => $testimonials]);
}

if ($action === 'add_portfolio') {
    $user = require_auth();
    $input = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $title = trim($input['title'] ?? '');
    $desc = trim($input['description'] ?? '');
    $img = trim($input['image_url'] ?? '');
    $link = trim($input['project_link'] ?? '');

    $pdo = get_pdo();
    $stmt = $pdo->prepare("INSERT INTO portfolio_items (shop_id, title, description, image_url, project_link) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$shop_id, $title, $desc, $img, $link]);
    json_ok(['message' => 'Portfolio item added']);
}

if ($action === 'delete_portfolio') {
    $user = require_auth();
    $input = get_json_input();
    $id = (int)($input['item_id'] ?? 0);
    $shop_id = (int)($input['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo = get_pdo();
    $pdo->prepare("DELETE FROM portfolio_items WHERE item_id = ? AND shop_id = ?")->execute([$id, $shop_id]);
    json_ok(['message' => 'Portfolio item deleted']);
}

if ($action === 'add_testimonial') {
    $user = require_auth();
    $input = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $client = trim($input['client_name'] ?? '');
    $rating = (int)($input['rating'] ?? 5);
    $review = trim($input['review_text'] ?? '');

    $pdo = get_pdo();
    $stmt = $pdo->prepare("INSERT INTO testimonials (shop_id, client_name, rating, review_text) VALUES (?, ?, ?, ?)");
    $stmt->execute([$shop_id, $client, $rating, $review]);
    json_ok(['message' => 'Testimonial added']);
}

if ($action === 'delete_testimonial') {
    $user = require_auth();
    $input = get_json_input();
    $id = (int)($input['testimonial_id'] ?? 0);
    $shop_id = (int)($input['shop_id'] ?? 0);
    require_shop_access($shop_id);

    $pdo = get_pdo();
    $pdo->prepare("DELETE FROM testimonials WHERE testimonial_id = ? AND shop_id = ?")->execute([$id, $shop_id]);
    json_ok(['message' => 'Testimonial deleted']);
}

json_error('Invalid action');
