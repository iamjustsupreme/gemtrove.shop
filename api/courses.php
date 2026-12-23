<?php
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$action = $_GET['action'] ?? $_POST['action'] ?? 'list';
$user = require_auth();

if ($action === 'list') {
    $shop_id = (int)($_GET['shop_id'] ?? 0);
    require_shop_access($shop_id);
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("SELECT * FROM courses WHERE shop_id = ?");
    $stmt->execute([$shop_id]);
    $courses = $stmt->fetchAll();
    
    json_ok($courses);
}

if ($action === 'create_course') {
    $input = get_json_input();
    $shop_id = (int)($input['shop_id'] ?? 0);
    $title = trim($input['title'] ?? '');
    $desc = trim($input['description'] ?? '');
    
    require_shop_access($shop_id);
    if (!$title) json_error('Title required');
    
    $pdo = get_pdo();
    $stmt = $pdo->prepare("INSERT INTO courses (shop_id, title, description) VALUES (?, ?, ?)");
    $stmt->execute([$shop_id, $title, $desc]);
    json_ok(['message' => 'Course created', 'course_id' => $pdo->lastInsertId()]);
}

json_error('Invalid action');
