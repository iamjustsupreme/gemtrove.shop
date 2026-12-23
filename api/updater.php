<?php
/**
 * Gemtrove - GitHub Auto-Updater & Versioning API
 * Secured strictly by require_admin().
 *
 * Supports:
 *   • Checking latest version/commit on GitHub (public or private via token)
 *   • One-click update via `git pull` (when shell/git available)
 *     OR automatic ZipArchive fallback (for cPanel/shared hosts without git)
 *   • Strict preservation of server-specific files: api/db.php, uploads/, .env, error logs
 *   • Automatic backup snapshot before every update
 *   • Full update history log & version tracking
 *
 * Actions:
 *   GET  ?action=status         -> local version, remote version, commits behind, environment caps
 *   POST ?action=update         -> perform backup + one-click update from GitHub
 *   POST ?action=save_config    -> save repo (owner/repo), branch, optional GitHub PAT token
 *   GET  ?action=history        -> view past update logs
 *   POST ?action=run_migration  -> run migration_v3_complete.sql safely (idempotent)
 */
require_once __DIR__ . '/bootstrap.php';
set_cors_headers(['GET', 'POST', 'OPTIONS']);

$pdo    = get_pdo();
$action = $_GET['action'] ?? 'status';
$admin  = require_admin();

$ROOT_DIR    = dirname(__DIR__);
$VERSION_FILE = $ROOT_DIR . '/version.json';
$BACKUP_DIR   = $ROOT_DIR . '/update_backups';
$HISTORY_FILE = $ROOT_DIR . '/update_backups/history.json';

// Files & folders NEVER overwritten by updates
$PROTECTED_PATHS = [
    'api/db.php',
    'db.php',
    '.env',
    'api/error_log',
    'uploads',
    'update_backups',
    '.git',
];

function up_get_local_version(string $file): array {
    if (is_file($file)) {
        $data = json_decode((string)file_get_contents($file), true);
        if (is_array($data)) return $data;
    }
    return ['name' => 'Gemtrove', 'version' => '3.0.0', 'branch' => 'main', 'repo' => 'iamjustsupreme/gemtrove.shop', 'changelog' => []];
}

function up_get_config(array $local): array {
    $repo   = trim(get_platform_setting('github_repo', $local['repo'] ?? 'iamjustsupreme/gemtrove.shop'));
    $branch = trim(get_platform_setting('github_branch', $local['branch'] ?? 'main'));
    $token  = trim(get_platform_setting('github_token', ''));
    return ['repo' => $repo, 'branch' => $branch, 'token' => $token];
}

function up_exec_available(): bool {
    if (!function_exists('shell_exec')) return false;
    $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return !in_array('shell_exec', $disabled, true);
}

function up_git_available(string $root): array {
    $canExec   = up_exec_available();
    $isGitRepo = is_dir($root . '/.git');
    $gitBin    = '';
    $localSha  = '';
    if ($canExec) {
        $gitBin = trim((string)@shell_exec('command -v git 2>/dev/null'));
        if ($gitBin && $isGitRepo) {
            $localSha = trim((string)@shell_exec('cd ' . escapeshellarg($root) . ' && git rev-parse --short HEAD 2>/dev/null'));
        }
    }
    return [
        'exec_enabled' => $canExec,
        'git_installed' => !empty($gitBin),
        'is_git_repo' => $isGitRepo,
        'zip_available' => class_exists('ZipArchive'),
        'local_commit' => $localSha,
        'preferred_method' => ($canExec && $gitBin && $isGitRepo) ? 'git' : (class_exists('ZipArchive') ? 'zip' : 'none'),
    ];
}

function up_github_get(string $url, string $token = ''): array {
    $headers = [
        'User-Agent: Gemtrove-Updater/3.0',
        'Accept: application/vnd.github+json',
    ];
    if ($token) $headers[] = 'Authorization: Bearer ' . $token;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    return ['code' => $code, 'raw' => $raw, 'err' => $err, 'json' => json_decode((string)$raw, true)];
}

function up_log_history(string $backupDir, string $historyFile, array $entry): void {
    if (!is_dir($backupDir)) @mkdir($backupDir, 0755, true);
    $list = [];
    if (is_file($historyFile)) {
        $list = json_decode((string)file_get_contents($historyFile), true) ?: [];
    }
    array_unshift($list, $entry);
    $list = array_slice($list, 0, 50);
    @file_put_contents($historyFile, json_encode($list, JSON_PRETTY_PRINT));
}

function up_is_protected(string $relPath, array $protected): bool {
    $relPath = ltrim(str_replace('\\', '/', $relPath), '/');
    foreach ($protected as $p) {
        if ($relPath === $p || str_starts_with($relPath, $p . '/')) return true;
    }
    return false;
}

function up_copy_tree(string $src, string $dst, string $baseSrc, array $protected, int &$copied): void {
    $items = scandir($src);
    if (!$items) return;
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        $srcPath = $src . '/' . $item;
        $rel     = ltrim(str_replace('\\', '/', substr($srcPath, strlen($baseSrc))), '/');
        if (up_is_protected($rel, $protected)) continue;

        $dstPath = $dst . '/' . $item;
        if (is_dir($srcPath)) {
            if (!is_dir($dstPath)) @mkdir($dstPath, 0755, true);
            up_copy_tree($srcPath, $dstPath, $baseSrc, $protected, $copied);
        } else {
            $parent = dirname($dstPath);
            if (!is_dir($parent)) @mkdir($parent, 0755, true);
            if (@copy($srcPath, $dstPath)) $copied++;
        }
    }
}

function up_rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $items = scandir($dir);
    if ($items) {
        foreach ($items as $it) {
            if ($it === '.' || $it === '..') continue;
            $p = $dir . '/' . $it;
            is_dir($p) ? up_rrmdir($p) : @unlink($p);
        }
    }
    @rmdir($dir);
}

// ─── ACTION: STATUS ──────────────────────────────────────────────────────────
if ($action === 'status') {
    $local = up_get_local_version($VERSION_FILE);
    $cfg   = up_get_config($local);
    $env   = up_git_available($ROOT_DIR);

    $remote = [
        'reachable'     => false,
        'version'       => null,
        'latest_commit' => null,
        'commit_msg'    => null,
        'commit_date'   => null,
        'commit_author' => null,
        'changelog'     => [],
        'error'         => null,
    ];
    $recentCommits = [];

    if ($cfg['repo'] && str_contains($cfg['repo'], '/')) {
        // 1. Fetch latest commits from GitHub API
        $cRes = up_github_get(
            "https://api.github.com/repos/{$cfg['repo']}/commits?sha=" . urlencode($cfg['branch']) . "&per_page=8",
            $cfg['token']
        );
        if ($cRes['code'] === 200 && is_array($cRes['json']) && !empty($cRes['json'][0])) {
            $top = $cRes['json'][0];
            $remote['reachable']     = true;
            $remote['latest_commit'] = substr($top['sha'] ?? '', 0, 7);
            $remote['commit_msg']    = explode("\n", $top['commit']['message'] ?? '')[0];
            $remote['commit_date']   = $top['commit']['author']['date'] ?? '';
            $remote['commit_author'] = $top['commit']['author']['name'] ?? '';
            foreach ($cRes['json'] as $c) {
                $recentCommits[] = [
                    'sha'     => substr($c['sha'] ?? '', 0, 7),
                    'message' => explode("\n", $c['commit']['message'] ?? '')[0],
                    'author'  => $c['commit']['author']['name'] ?? '',
                    'date'    => $c['commit']['author']['date'] ?? '',
                    'url'     => $c['html_url'] ?? '',
                ];
            }
        } else {
            $remote['error'] = $cRes['json']['message'] ?? ($cRes['err'] ?: 'GitHub returned HTTP ' . $cRes['code']);
        }

        // 2. Fetch remote version.json
        $vRes = up_github_get(
            "https://api.github.com/repos/{$cfg['repo']}/contents/version.json?ref=" . urlencode($cfg['branch']),
            $cfg['token']
        );
        if ($vRes['code'] === 200 && !empty($vRes['json']['content'])) {
            $decoded = json_decode((string)base64_decode($vRes['json']['content']), true);
            if (is_array($decoded)) {
                $remote['version']   = $decoded['version'] ?? null;
                $remote['changelog'] = $decoded['changelog'] ?? [];
            }
        }
    }

    $localVer  = $local['version'] ?? '0.0.0';
    $remoteVer = $remote['version'] ?? $localVer;
    $verNewer  = $remote['version'] ? version_compare($remoteVer, $localVer, '>') : false;
    $shaDiff   = ($env['local_commit'] && $remote['latest_commit'] && $env['local_commit'] !== $remote['latest_commit']);
    $updateAvailable = $verNewer || $shaDiff;

    json_ok([
        'local'            => $local,
        'remote'           => $remote,
        'config'           => ['repo' => $cfg['repo'], 'branch' => $cfg['branch'], 'has_token' => !empty($cfg['token'])],
        'environment'      => $env,
        'update_available' => $updateAvailable,
        'recent_commits'   => $recentCommits,
    ]);
}

// ─── ACTION: SAVE CONFIG ─────────────────────────────────────────────────────
if ($action === 'save_config') {
    $input  = get_json_input();
    $repo   = trim($input['repo'] ?? '');
    $branch = trim($input['branch'] ?? 'main') ?: 'main';
    $token  = trim($input['token'] ?? '');

    if ($repo && !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo)) {
        json_error('Repo must be in format owner/repository.', 422);
    }
    set_platform_setting('github_repo', $repo);
    set_platform_setting('github_branch', $branch);
    if (array_key_exists('token', $input) && $input['token'] !== 'KEEP') {
        set_platform_setting('github_token', $token);
    }
    json_ok(['repo' => $repo, 'branch' => $branch], 'GitHub update settings saved.');
}

// ─── ACTION: HISTORY ─────────────────────────────────────────────────────────
if ($action === 'history') {
    $list = [];
    if (is_file($HISTORY_FILE)) {
        $list = json_decode((string)file_get_contents($HISTORY_FILE), true) ?: [];
    }
    json_ok(['history' => $list]);
}

// ─── ACTION: ONE-CLICK UPDATE ────────────────────────────────────────────────
if ($action === 'update') {
    @set_time_limit(180);
    $local = up_get_local_version($VERSION_FILE);
    $cfg   = up_get_config($local);
    $env   = up_git_available($ROOT_DIR);

    if (!$cfg['repo']) json_error('GitHub repository not configured.', 400);

    // 1. Snapshot critical local files before update
    if (!is_dir($BACKUP_DIR)) @mkdir($BACKUP_DIR, 0755, true);
    $stamp = date('Ymd_His');
    $snapDir = $BACKUP_DIR . '/backup_' . $stamp;
    @mkdir($snapDir, 0755, true);
    if (is_file($ROOT_DIR . '/api/db.php')) @copy($ROOT_DIR . '/api/db.php', $snapDir . '/db.php.bak');
    if (is_file($VERSION_FILE)) @copy($VERSION_FILE, $snapDir . '/version.json.bak');

    $log    = "Backup created at update_backups/backup_$stamp\n";
    $method = $env['preferred_method'];
    $ok     = false;

    // 2A. Update via Git Pull
    if ($method === 'git') {
        $branchEsc = escapeshellarg($cfg['branch']);
        $dirEsc    = escapeshellarg($ROOT_DIR);
        $cmd       = "cd $dirEsc && git fetch origin $branchEsc 2>&1 && git pull --ff-only origin $branchEsc 2>&1";
        $out       = (string)@shell_exec($cmd);
        $log      .= "$out\n";
        $ok        = (stripos($out, 'fatal:') === false && stripos($out, 'error:') === false);
        if (!$ok && $env['zip_available']) {
            $log .= "Git pull reported an issue — falling back to ZipArchive download...\n";
            $method = 'zip';
        }
    }

    // 2B. Fallback: Update via GitHub Zipball Archive
    if (!$ok && $method === 'zip') {
        $zipUrl = "https://api.github.com/repos/{$cfg['repo']}/zipball/" . urlencode($cfg['branch']);
        $zRes   = up_github_get($zipUrl, $cfg['token']);
        if ($zRes['code'] !== 200 || empty($zRes['raw'])) {
            up_log_history($BACKUP_DIR, $HISTORY_FILE, [
                'timestamp' => date('c'), 'admin' => $admin['name'], 'method' => 'zip',
                'from_version' => $local['version'] ?? 'unknown', 'to_version' => 'failed',
                'status' => 'failed', 'log' => "Download failed (HTTP {$zRes['code']})",
            ]);
            json_error('Failed to download release archive from GitHub (HTTP ' . $zRes['code'] . ').', 502);
        }

        $tmpZip = $BACKUP_DIR . '/tmp_' . $stamp . '.zip';
        $tmpExt = $BACKUP_DIR . '/ext_' . $stamp;
        file_put_contents($tmpZip, $zRes['raw']);

        $zip = new ZipArchive();
        if ($zip->open($tmpZip) === true) {
            @mkdir($tmpExt, 0755, true);
            $zip->extractTo($tmpExt);
            $zip->close();

            // GitHub zipballs contain a single top-level folder
            $entries = array_values(array_filter(scandir($tmpExt) ?: [], fn($e) => $e !== '.' && $e !== '..' && is_dir($tmpExt . '/' . $e)));
            if (!empty($entries[0])) {
                $srcRoot = $tmpExt . '/' . $entries[0];
                $copied  = 0;
                up_copy_tree($srcRoot, $ROOT_DIR, $srcRoot, $PROTECTED_PATHS, $copied);
                $log .= "Extracted & updated $copied files (preserved api/db.php, uploads/, .env).\n";
                $ok = true;
            } else {
                $log .= "Zip archive layout was unexpected.\n";
            }
            up_rrmdir($tmpExt);
        } else {
            $log .= "Could not open downloaded zip archive.\n";
        }
        @unlink($tmpZip);
    }

    if ($method === 'none') {
        json_error('Neither git shell_exec nor PHP ZipArchive is enabled on this server.', 500);
    }

    $afterLocal = up_get_local_version($VERSION_FILE);
    $afterEnv   = up_git_available($ROOT_DIR);

    up_log_history($BACKUP_DIR, $HISTORY_FILE, [
        'timestamp'    => date('c'),
        'admin'        => $admin['name'] ?? 'admin',
        'method'       => $method,
        'from_version' => $local['version'] ?? 'unknown',
        'to_version'   => $afterLocal['version'] ?? 'unknown',
        'from_commit'  => $env['local_commit'] ?: null,
        'to_commit'    => $afterEnv['local_commit'] ?: null,
        'status'       => $ok ? 'success' : 'failed',
        'log'          => trim($log),
    ]);

    if (!$ok) json_error('Update failed: ' . trim($log), 500);

    json_ok([
        'method'       => $method,
        'from_version' => $local['version'] ?? 'unknown',
        'to_version'   => $afterLocal['version'] ?? 'unknown',
        'to_commit'    => $afterEnv['local_commit'],
        'log'          => trim($log),
    ], 'Platform updated successfully to v' . ($afterLocal['version'] ?? 'latest') . '!');
}

// ─── ACTION: RUN IDEMPOTENT MIGRATION ────────────────────────────────────────
if ($action === 'run_migration') {
    $migFile = $ROOT_DIR . '/migration_v3_complete.sql';
    if (!is_file($migFile)) json_error('migration_v3_complete.sql not found.', 404);
    try {
        $sql = file_get_contents($migFile);
        $pdo->exec($sql);
        json_ok([], 'Database migration executed successfully.');
    } catch (Throwable $e) {
        json_error('Migration error: ' . $e->getMessage(), 500);
    }
}

json_error('Unknown updater action.', 400);
