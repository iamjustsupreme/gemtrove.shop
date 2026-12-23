<?php
/**
 * upload_media.php — Handles media uploads for products, shops, portfolio items, messages
 * Creates upload directory structure on first run
 * Accepts: POST with 'file' (or 'files[]'), 'type' (product|shop_logo|shop_cover|portfolio|message|inquiry)
 * Returns: JSON with media_url(s)
 */

// 1. Prevent native HTML errors from corrupting the JSON response
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
header('Content-Type: application/json');

try {
    // 2. Establish DB connection matching db.php
    $pdo = get_pdo();

    // 3. Authenticate standard user session optionally
    $user = optional_auth();

    // Some upload types require auth, others (like inquiry attachments) are public
    $type = $_POST['type'] ?? 'product';
    $requiresAuth = in_array($type, ['product', 'shop_logo', 'shop_cover', 'portfolio', 'banner', 'avatar', 'testimonial']);

    if ($requiresAuth && !$user) {
        json_error('Unauthorized', 401);
    }

    // ── Directory Setup ──────────────────────────────────────────
    $baseUploadDir = dirname(__DIR__) . '/uploads';
    $subdirs = ['products', 'shop_logos', 'shop_covers', 'portfolio', 'messages', 'inquiries', 'banners', 'avatars', 'testimonials'];

    // Create base dir and all subdirs if they don't exist
    if (!is_dir($baseUploadDir)) {
        if (!mkdir($baseUploadDir, 0755, true)) {
            throw new Exception("Failed to create base upload directory. Check server permissions.");
        }
        // Create .htaccess to prevent PHP execution in uploads
        file_put_contents($baseUploadDir . '/.htaccess', 
            "Options -Indexes\n" .
            "<FilesMatch '\\.(php|phtml|php3|php4|php5|pl|py|jsp|asp|sh|cgi)$'>\n" .
            "    Deny from all\n" .
            "</FilesMatch>\n"
        );
    }

    foreach ($subdirs as $sub) {
        $dir = $baseUploadDir . '/' . $sub;
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true)) {
                throw new Exception("Failed to create subdirectory: $sub. Check server permissions.");
            }
        }
    }

    // ── Config ───────────────────────────────────────────────────
    $typeToDir = [
        'product'     => 'products',
        'shop_logo'   => 'shop_logos',
        'shop_cover'  => 'shop_covers',
        'portfolio'   => 'portfolio',
        'message'     => 'messages',
        'inquiry'     => 'inquiries',
        'banner'      => 'banners',
        'avatar'      => 'avatars',
        'testimonial' => 'testimonials',
    ];

    $subdir = $typeToDir[$type] ?? 'products';
    $uploadDir = $baseUploadDir . '/' . $subdir . '/';
    $baseUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . '/uploads/' . $subdir . '/';

    $allowedImageTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/webp', 'image/avif'];
    $allowedVideoTypes = ['video/mp4', 'video/webm', 'video/ogg', 'video/quicktime', 'video/x-msvideo'];
    $allowedDocTypes   = ['application/pdf', 'application/zip', 'application/x-zip-compressed',
                          'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                          'text/plain'];
    $allowedTypes = array_merge($allowedImageTypes, $allowedVideoTypes, $allowedDocTypes);

    $maxSizeImage   = 10  * 1024 * 1024; // 10MB
    $maxSizeVideo   = 200 * 1024 * 1024; // 200MB
    $maxSizeDoc     = 50  * 1024 * 1024; // 50MB
    $maxFilesPerUpload = 15;

    // ── Handle Multiple Files ────────────────────────────────────
    $files = [];
    if (isset($_FILES['files'])) {
        // Multiple files
        $count = count($_FILES['files']['name']);
        if ($count > $maxFilesPerUpload) {
            json_error("Max $maxFilesPerUpload files allowed per upload batch", 400);
        }
        for ($i = 0; $i < $count; $i++) {
            if ($_FILES['files']['error'][$i] === UPLOAD_ERR_OK) {
                $files[] = [
                    'name'     => $_FILES['files']['name'][$i],
                    'type'     => $_FILES['files']['type'][$i],
                    'tmp_name' => $_FILES['files']['tmp_name'][$i],
                    'error'    => $_FILES['files']['error'][$i],
                    'size'     => $_FILES['files']['size'][$i],
                ];
            }
        }
    } elseif (isset($_FILES['file'])) {
        // Single file
        if ($_FILES['file']['error'] === UPLOAD_ERR_OK) {
            $files[] = $_FILES['file'];
        }
    } else {
        json_error('No files received for upload', 400);
    }

    if (empty($files)) {
        json_error('No valid files to upload', 400);
    }

    // ── Process Each File ────────────────────────────────────────
    $uploadedUrls = [];

    foreach ($files as $file) {
        // Validate MIME type by reading magic bytes (not just trusting $_FILES['type'])
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $realMime = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($realMime, $allowedTypes)) {
            continue; // Skip disallowed file types silently
        }

        // Size limit by type
        $isVideo = in_array($realMime, $allowedVideoTypes);
        $isDoc   = in_array($realMime, $allowedDocTypes);
        $maxSize = $isVideo ? $maxSizeVideo : ($isDoc ? $maxSizeDoc : $maxSizeImage);

        if ($file['size'] > $maxSize) {
            continue; // Skip files that are too large
        }

        // Generate safe unique filename
        $ext      = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $safeExt  = in_array($ext, ['jpg','jpeg','png','gif','webp','avif','mp4','webm','ogv','mov','avi','pdf','zip','doc','docx','txt']) ? $ext : 'bin';
        $filename = uniqid('gt_', true) . '_' . bin2hex(random_bytes(4)) . '.' . $safeExt;
        $destPath = $uploadDir . $filename;

        if (move_uploaded_file($file['tmp_name'], $destPath)) {
            $mediaType = $isVideo ? 'video' : ($isDoc ? 'document' : 'image');
            $uploadedUrls[] = [
                'url'  => $baseUrl . $filename,
                'type' => $mediaType,
                'name' => $file['name'],
                'size' => $file['size'],
            ];
        }
    }

    if (empty($uploadedUrls)) {
        json_error('Upload failed. Check file types, size limits, and system permissions.', 400);
    }

    // 4. Return successful array using standard db.php format
    json_ok([
        'files' => $uploadedUrls,
        'primary_url' => $uploadedUrls[0]['url'],
    ], 'Upload completed successfully');

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Database SQL Error during upload tracking',
        'details' => $e->getMessage() 
    ]);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Fatal PHP Error',
        'details' => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine()
    ]);
}