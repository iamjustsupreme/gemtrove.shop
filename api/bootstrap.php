<?php
/**
 * Gemtrove - Resilient Bootstrap & Shared Helpers
 * Loaded by all v3 APIs instead of raw db.php so server-side updates NEVER
 * break if the server's gitignored `api/db.php` is missing helper functions.
 */

require_once __DIR__ . '/db.php';

if (!function_exists('get_pdo')) {
    function get_pdo(): PDO
    {
        static $cachedPdo = null;
        if ($cachedPdo instanceof PDO) {
            return $cachedPdo;
        }
        // 1. Reuse global $pdo / $conn / $db if server's api/db.php created one
        foreach (['pdo', 'conn', 'db'] as $varName) {
            if (isset($GLOBALS[$varName]) && $GLOBALS[$varName] instanceof PDO) {
                $cachedPdo = $GLOBALS[$varName];
                return $cachedPdo;
            }
        }
        // 2. Otherwise build PDO from DB_* constants defined in api/db.php
        if (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER') && defined('DB_PASS')) {
            $charset = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4';
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=%s', DB_HOST, DB_NAME, $charset);
            $cachedPdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
            return $cachedPdo;
        }
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['status' => 'error', 'message' => 'Database connection not configured in api/db.php.']);
        exit();
    }
}

if (!function_exists('set_cors_headers')) {
    function set_cors_headers(array $methods = ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS']): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Content-Type: application/json; charset=UTF-8');
        header('Access-Control-Allow-Methods: ' . implode(', ', $methods));
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(204);
            exit();
        }
    }
}

if (!function_exists('json_ok')) {
    function json_ok(array $data = [], string $message = 'OK'): void
    {
        http_response_code(200);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['status' => 'success', 'message' => $message, 'data' => $data]);
        exit();
    }
}

if (!function_exists('json_error')) {
    function json_error(string $message, int $code = 400): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['status' => 'error', 'message' => $message]);
        exit();
    }
}

if (!function_exists('json_created')) {
    function json_created(array $data = [], string $message = 'Created'): void
    {
        http_response_code(201);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['status' => 'success', 'message' => $message, 'data' => $data]);
        exit();
    }
}

if (!function_exists('get_json_input')) {
    function get_json_input(): array
    {
        $raw = file_get_contents('php://input');
        return json_decode((string)$raw, true) ?? [];
    }
}

if (!function_exists('sanitize')) {
    function sanitize(string $value): string
    {
        return htmlspecialchars(strip_tags(trim($value)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}

if (!function_exists('extract_bearer_token')) {
    function extract_bearer_token(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? '';
        if (!$header && function_exists('getallheaders')) {
            $hdrs = getallheaders();
            $header = $hdrs['Authorization'] ?? $hdrs['authorization'] ?? '';
        }
        if (preg_match('/Bearer\s+(.+)/i', $header, $m)) {
            return trim($m[1]);
        }
        return null;
    }
}

if (!function_exists('require_auth')) {
    function require_auth(): array
    {
        $token = extract_bearer_token();
        if (!$token) json_error('Authentication required. Please log in.', 401);
        $pdo = get_pdo();
        $stmt = $pdo->prepare("
            SELECT u.user_id, u.email, u.name, u.role
            FROM auth_tokens t JOIN users u ON t.user_id = u.user_id
            WHERE t.token = ? AND t.expires_at > NOW()
        ");
        $stmt->execute([$token]);
        $user = $stmt->fetch();
        if (!$user) json_error('Session expired. Please log in again.', 401);
        return $user;
    }
}

if (!function_exists('require_admin')) {
    function require_admin(): array
    {
        $token = extract_bearer_token();
        if ($token) {
            $pdo = get_pdo();
            try {
                $stmt = $pdo->prepare("SELECT admin_id, username, email FROM platform_admins WHERE session_token = ? LIMIT 1");
                $stmt->execute([$token]);
                $pAdmin = $stmt->fetch();
                if ($pAdmin) {
                    return [
                        'user_id' => (int)$pAdmin['admin_id'],
                        'email'   => $pAdmin['email'] ?? 'admin@gemtrove.shop',
                        'name'    => $pAdmin['username'],
                        'role'    => 'admin',
                    ];
                }
            } catch (Throwable $e) {}
            try {
                $stmt = $pdo->prepare("
                    SELECT u.user_id, u.email, u.name, u.role
                    FROM auth_tokens t JOIN users u ON t.user_id = u.user_id
                    WHERE t.token = ? AND t.expires_at > NOW()
                ");
                $stmt->execute([$token]);
                $uAdmin = $stmt->fetch();
                if ($uAdmin && $uAdmin['role'] === 'admin') return $uAdmin;
            } catch (Throwable $e) {}
        }
        json_error('Unauthorized. Admin session required.', 401);
    }
}

if (!function_exists('get_platform_setting')) {
    function get_platform_setting(string $key, string $default = ''): string
    {
        static $cache = null;
        try {
            if ($cache === null) {
                $cache = [];
                $pdo = get_pdo();
                $rows = $pdo->query("SELECT setting_key, setting_value FROM platform_settings")->fetchAll();
                foreach ($rows as $r) {
                    $cache[$r['setting_key']] = (string)$r['setting_value'];
                }
            }
            return array_key_exists($key, $cache) ? $cache[$key] : $default;
        } catch (Throwable $e) {
            return $default;
        }
    }
}

if (!function_exists('get_all_platform_settings')) {
    function get_all_platform_settings(): array
    {
        try {
            $pdo = get_pdo();
            $rows = $pdo->query("SELECT setting_key, setting_value FROM platform_settings")->fetchAll();
            $out = [];
            foreach ($rows as $r) {
                $out[$r['setting_key']] = (string)$r['setting_value'];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('set_platform_setting')) {
    function set_platform_setting(string $key, string $value): void
    {
        $pdo = get_pdo();
        $stmt = $pdo->prepare("
            INSERT INTO platform_settings (setting_key, setting_value)
            VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
        ");
        $stmt->execute([$key, $value]);
    }
}

if (!function_exists('get_feclespay_config')) {
    function get_feclespay_config(): array
    {
        $mode        = get_platform_setting('feclespay_mode', 'live');
        $baseUrl     = rtrim(get_platform_setting('feclespay_base_url', 'https://pay.fecleshost.com.ng/api/v1'), '/');
        $liveKey     = get_platform_setting('feclespay_api_key', '');
        $testKey     = get_platform_setting('feclespay_test_key', '');
        $withdrawKey = get_platform_setting('feclespay_withdrawal_key', '');
        $ngOnly      = get_platform_setting('feclespay_ng_only', '1') === '1';

        if (!$liveKey && !$testKey) {
            try {
                $pdo = get_pdo();
                $gw = $pdo->query("SELECT * FROM payment_gateways WHERE gateway_name = 'feclespay' LIMIT 1")->fetch();
                if ($gw) {
                    $mode        = ($gw['public_key'] === 'test') ? 'test' : 'live';
                    $liveKey     = $gw['secret_key'] ?? '';
                    $withdrawKey = $withdrawKey ?: ($gw['webhook_secret'] ?? '');
                }
            } catch (Throwable $e) {}
        }

        $activeKey = ($mode === 'test' && $testKey) ? $testKey : $liveKey;
        return [
            'base_url'       => $baseUrl,
            'mode'           => $mode,
            'api_key'        => $activeKey,
            'live_key'       => $liveKey,
            'test_key'       => $testKey,
            'withdrawal_key' => $withdrawKey,
            'ng_only'        => $ngOnly,
            'configured'     => !empty($activeKey),
        ];
    }
}
