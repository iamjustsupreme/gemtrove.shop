<?php
/**
 * Gemtrove - Secure Course Video Auth
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'OPTIONS']);

$email = $_GET['email'] ?? '';
$course_id = (int)($_GET['course_id'] ?? 0);

if (!$email || !$course_id) {
    json_error('Email and Course ID required.');
}

$pdo = get_pdo();

// Check if user has access to this course
$stmt = $pdo->prepare("SELECT * FROM course_progress WHERE buyer_email = ? AND course_id = ?");
$stmt->execute([$email, $course_id]);
$access = $stmt->fetch();

if (!$access) {
    json_error('Unauthorized. You have not purchased this course.');
}

// Mock secure signed URLs for video modules
$modules = [
    [
        'id' => 1,
        'title' => 'Module 1: Introduction',
        'video_url' => 'https://www.w3schools.com/html/mov_bbb.mp4?token=secure_' . time(),
        'is_completed' => true
    ],
    [
        'id' => 2,
        'title' => 'Module 2: Advanced Techniques',
        'video_url' => 'https://www.w3schools.com/html/mov_bbb.mp4?token=secure_' . time(),
        'is_completed' => false
    ]
];

json_ok(['modules' => $modules]);
