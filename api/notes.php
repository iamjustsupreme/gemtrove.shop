<?php
/**
 * Gemtrove - Notes Blog CMS API
 * Public endpoints: list, get, categories
 * Admin endpoints: admin_list, create, update, delete, toggle_publish
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'list';

function slugify_note(string $title): string {
    $slug = strtolower(trim($title));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
    return trim($slug, '-') ?: ('note-' . time());
}

// ─── PUBLIC: LIST PUBLISHED NOTES ────────────────────────────────────────────
if ($action === 'list') {
    $limit    = max(1, min(50, (int)($_GET['limit'] ?? 20)));
    $category = trim($_GET['category'] ?? '');
    $sql = "SELECT post_id, slug, title, excerpt, cover_image, category, author_name, is_featured, read_time_mins, view_count, published_at, created_at
            FROM notes_posts WHERE status = 'published'";
    $params = [];
    if ($category && strtolower($category) !== 'all') {
        $sql .= " AND category = ?";
        $params[] = $category;
    }
    $sql .= " ORDER BY is_featured DESC, COALESCE(published_at, created_at) DESC LIMIT $limit";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    json_ok(['posts' => $stmt->fetchAll()]);
}

// ─── PUBLIC: GET SINGLE NOTE ─────────────────────────────────────────────────
if ($action === 'get') {
    $slug = trim($_GET['slug'] ?? '');
    $id   = (int)($_GET['post_id'] ?? 0);
    if (!$slug && !$id) json_error('slug or post_id required.', 400);

    if ($slug) {
        $stmt = $pdo->prepare("SELECT * FROM notes_posts WHERE slug = ? AND status = 'published' LIMIT 1");
        $stmt->execute([$slug]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM notes_posts WHERE post_id = ? AND status = 'published' LIMIT 1");
        $stmt->execute([$id]);
    }
    $post = $stmt->fetch();
    if (!$post) json_error('Note not found.', 404);

    $pdo->prepare("UPDATE notes_posts SET view_count = view_count + 1 WHERE post_id = ?")->execute([$post['post_id']]);
    $post['view_count'] = (int)$post['view_count'] + 1;
    json_ok(['post' => $post]);
}

// ─── ADMIN: LIST ALL NOTES (draft + published) ───────────────────────────────
if ($action === 'admin_list') {
    require_admin();
    $posts = $pdo->query("SELECT * FROM notes_posts ORDER BY created_at DESC")->fetchAll();
    json_ok(['posts' => $posts]);
}

// ─── ADMIN: CREATE NOTE ──────────────────────────────────────────────────────
if ($action === 'create') {
    require_admin();
    $input = get_json_input();
    $title = trim($input['title'] ?? '');
    $body  = $input['body_html'] ?? '';
    if (!$title || !$body) json_error('Title and body are required.', 422);

    $slug = !empty($input['slug']) ? slugify_note($input['slug']) : slugify_note($title);
    // Ensure unique slug
    $chk = $pdo->prepare("SELECT post_id FROM notes_posts WHERE slug = ?");
    $chk->execute([$slug]);
    if ($chk->fetch()) $slug .= '-' . substr(uniqid(), -4);

    $status   = (($input['status'] ?? 'draft') === 'published') ? 'published' : 'draft';
    $featured = !empty($input['is_featured']) ? 1 : 0;
    $excerpt  = trim($input['excerpt'] ?? substr(strip_tags($body), 0, 220));
    $category = trim($input['category'] ?? 'Updates');
    $author   = trim($input['author_name'] ?? 'SocialGem Editorial');
    $cover    = trim($input['cover_image'] ?? '') ?: null;
    $words    = str_word_count(strip_tags($body));
    $readTime = max(1, (int)ceil($words / 200));
    $pubAt    = ($status === 'published') ? date('Y-m-d H:i:s') : null;

    $pdo->prepare("
        INSERT INTO notes_posts (slug, title, excerpt, body_html, cover_image, category, author_name, status, is_featured, read_time_mins, published_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
    ")->execute([$slug, $title, $excerpt, $body, $cover, $category, $author, $status, $featured, $readTime, $pubAt]);

    json_created(['post_id' => (int)$pdo->lastInsertId(), 'slug' => $slug], 'Note saved.');
}

// ─── ADMIN: UPDATE NOTE ──────────────────────────────────────────────────────
if ($action === 'update') {
    require_admin();
    $input  = get_json_input();
    $postId = (int)($input['post_id'] ?? 0);
    if (!$postId) json_error('post_id required.', 400);

    $stmt = $pdo->prepare("SELECT * FROM notes_posts WHERE post_id = ?");
    $stmt->execute([$postId]);
    $existing = $stmt->fetch();
    if (!$existing) json_error('Note not found.', 404);

    $title    = trim($input['title'] ?? $existing['title']);
    $body     = $input['body_html'] ?? $existing['body_html'];
    $slug     = !empty($input['slug']) ? slugify_note($input['slug']) : $existing['slug'];
    $excerpt  = trim($input['excerpt'] ?? $existing['excerpt']);
    $category = trim($input['category'] ?? $existing['category']);
    $author   = trim($input['author_name'] ?? $existing['author_name']);
    $cover    = array_key_exists('cover_image', $input) ? (trim($input['cover_image']) ?: null) : $existing['cover_image'];
    $status   = (($input['status'] ?? $existing['status']) === 'published') ? 'published' : 'draft';
    $featured = isset($input['is_featured']) ? ($input['is_featured'] ? 1 : 0) : (int)$existing['is_featured'];
    $readTime = max(1, (int)ceil(str_word_count(strip_tags($body)) / 200));
    $pubAt    = ($status === 'published' && !$existing['published_at']) ? date('Y-m-d H:i:s') : $existing['published_at'];

    $pdo->prepare("
        UPDATE notes_posts
        SET slug=?, title=?, excerpt=?, body_html=?, cover_image=?, category=?, author_name=?, status=?, is_featured=?, read_time_mins=?, published_at=?
        WHERE post_id=?
    ")->execute([$slug, $title, $excerpt, $body, $cover, $category, $author, $status, $featured, $readTime, $pubAt, $postId]);

    json_ok(['post_id' => $postId, 'slug' => $slug], 'Note updated.');
}

// ─── ADMIN: DELETE NOTE ──────────────────────────────────────────────────────
if ($action === 'delete') {
    require_admin();
    $input  = get_json_input();
    $postId = (int)($input['post_id'] ?? $_GET['post_id'] ?? 0);
    if (!$postId) json_error('post_id required.', 400);
    $pdo->prepare("DELETE FROM notes_posts WHERE post_id = ?")->execute([$postId]);
    json_ok([], 'Note deleted.');
}

json_error('Unknown notes action.', 400);
