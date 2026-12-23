<?php
/**
 * themes.php — Merchant custom theme management and activation API
 * Actions: list, upload, activate, delete
 */

// 1. Prevent native HTML errors from corrupting the JSON response
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

require_once 'db.php';
header('Content-Type: application/json');

try {
    $pdo = get_pdo();

    // 2. Unify action and shop ID resolution (supports both GET and POST)
    $action = $_GET['action'] ?? $_POST['action'] ?? 'list';
    $input  = get_json_input();
    $shopId = (int)($_REQUEST['shop_id'] ?? $input['shop_id'] ?? 0);

    if (!$shopId) {
        json_error('Shop ID required', 400);
    }

    // 3. SECURITY: Verify that the user owns or has staff access to this shop
    require_shop_access($shopId);

    // ─── ACTION: LIST CUSTOM THEMES ──────────────────────────────────────────
    if ($action === 'list') {
        // Query adjusted to match correct table column "name"
        $stmt = $pdo->prepare("SELECT theme_id, name, is_active, created_at, file_path FROM custom_themes WHERE shop_id = ? ORDER BY created_at DESC");
        $stmt->execute([$shopId]);
        $themes = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Fetch active built-in theme
        $stmt2 = $pdo->prepare("SELECT theme FROM shops WHERE shop_id = ?");
        $stmt2->execute([$shopId]);
        $shop = $stmt2->fetch(PDO::FETCH_ASSOC);
        
        json_ok([
            'custom_themes'  => $themes,
            'active_builtin' => $shop['theme'] ?? 'cream'
        ], 'Themes loaded successfully');
    }

    // ─── ACTION: UPLOAD CUSTOM THEME ─────────────────────────────────────────
    elseif ($action === 'upload') {
        if (!isset($_FILES['theme_file'])) {
            json_error('No file uploaded', 400);
        }
        
        $file = $_FILES['theme_file'];
        $name = trim($_POST['theme_name'] ?? 'Custom Theme');
        
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if ($ext !== 'html') {
            json_error('Only .html files are allowed', 400);
        }
        
        if ($file['size'] > 2 * 1024 * 1024) {
            json_error('File size exceeds 2MB limit', 400);
        }
        
        $html_content = file_get_contents($file['tmp_name']);
        
        // Security check: Reject PHP tags to prevent code execution
        if (strpos($html_content, '<?php') !== false || strpos($html_content, '<?') !== false || strpos($html_content, '<script language="php">') !== false) {
            json_error('PHP code is not allowed in themes for security reasons', 400);
        }

        // Setup safe destination folder
        $themeDir = dirname(__DIR__) . '/uploads/themes';
        if (!is_dir($themeDir)) {
            if (!mkdir($themeDir, 0755, true)) {
                throw new Exception("Failed to create theme directory. Check permissions.");
            }
        }

        // Generate safe unique filename
        $filename = 'theme_' . uniqid() . '_' . bin2hex(random_bytes(4)) . '.html';
        $destPath = $themeDir . '/' . $filename;

        if (move_uploaded_file($file['tmp_name'], $destPath)) {
            $filePath = '/uploads/themes/' . $filename;

            // Database columns corrected to "name" and "file_path"
            $stmt = $pdo->prepare("INSERT INTO custom_themes (shop_id, name, file_path, is_active) VALUES (?, ?, ?, 0)");
            $stmt->execute([$shopId, $name, $filePath]);
            
            json_ok(['theme_id' => $pdo->lastInsertId()], 'Theme uploaded successfully');
        } else {
            json_error('Failed to move uploaded file to safe storage', 500);
        }
    }

    // ─── ACTION: ACTIVATE THEME ──────────────────────────────────────────────
    elseif ($action === 'activate') {
        $theme_id = $_POST['theme_id'] ?? $input['theme_id'] ?? null;
        $type     = $_POST['type'] ?? $input['type'] ?? 'custom'; // 'builtin' or 'custom'
        
        if (!$theme_id) {
            json_error('Theme ID/Name required for activation', 400);
        }

        if ($type === 'custom') {
            // Deactivate other custom themes
            $pdo->prepare("UPDATE custom_themes SET is_active = 0 WHERE shop_id = ?")->execute([$shopId]);
            // Activate selected custom theme
            $stmt = $pdo->prepare("UPDATE custom_themes SET is_active = 1 WHERE theme_id = ? AND shop_id = ?");
            $stmt->execute([$theme_id, $shopId]);
            
            // Set shop active theme setting to "custom"
            $pdo->prepare("UPDATE shops SET theme = 'custom' WHERE shop_id = ?")->execute([$shopId]);
        } elseif ($type === 'builtin') {
            // Deactivate custom themes
            $pdo->prepare("UPDATE custom_themes SET is_active = 0 WHERE shop_id = ?")->execute([$shopId]);
            // Set shop active theme setting to the builtin name
            $stmt = $pdo->prepare("UPDATE shops SET theme = ? WHERE shop_id = ?");
            $stmt->execute([$theme_id, $shopId]);
        } else {
            json_error('Invalid theme type requested', 400);
        }
        
        json_ok([], 'Theme activated successfully');
    }

    // ─── ACTION: DELETE THEME ────────────────────────────────────────────────
    elseif ($action === 'delete') {
        $theme_id = $_POST['theme_id'] ?? $input['theme_id'] ?? null;
        
        if (!$theme_id) {
            json_error('Theme ID required', 400);
        }

        // Get file path before deleting record to safely clean up physical disk space
        $stmt = $pdo->prepare("SELECT file_path FROM custom_themes WHERE theme_id = ? AND shop_id = ?");
        $stmt->execute([$theme_id, $shopId]);
        $theme = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($theme) {
            $fullPath = dirname(__DIR__) . $theme['file_path'];
            if (file_exists($fullPath)) {
                @unlink($fullPath); // Delete the actual file to prevent disk bloat
            }
            
            $pdo->prepare("DELETE FROM custom_themes WHERE theme_id = ? AND shop_id = ?")->execute([$theme_id, $shopId]);
            json_ok([], 'Theme deleted successfully');
        } else {
            json_error('Theme not found', 404);
        }
    }

    else {
        json_error('Invalid action specified', 400);
    }

} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'status'  => 'error',
        'message' => 'Database SQL Error',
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