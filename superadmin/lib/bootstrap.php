<?php

/**
 * ARA SUPER-ADMIN — BOOTSTRAP, SESIONES, SEGURIDAD Y PUENTE PRIVILEGIADO
 */

date_default_timezone_set('America/Caracas');

if (!defined('SA_BASE_DIR'))       define('SA_BASE_DIR', '/home/ara-core');
if (!defined('SA_AUTH_FILE'))      define('SA_AUTH_FILE', SA_BASE_DIR . '/superadmin_auth.php');
if (!defined('SA_CRM_CONFIG_FILE')) define('SA_CRM_CONFIG_FILE', SA_BASE_DIR . '/crm_config.php');
if (!defined('SA_META_DB'))        define('SA_META_DB', SA_BASE_DIR . '/superadmin.sqlite');
if (!defined('SA_CORE_DIR'))       define('SA_CORE_DIR', SA_BASE_DIR . '/core');
if (!defined('SA_TENANTS_DIR'))    define('SA_TENANTS_DIR', SA_BASE_DIR . '/tenants');
if (!defined('SA_LOGS_DIR'))       define('SA_LOGS_DIR', SA_BASE_DIR . '/logs');
if (!defined('SA_PHP_BIN'))        define('SA_PHP_BIN', '/usr/bin/php8.3');
if (!defined('SA_PRIVILEGED_BIN')) define('SA_PRIVILEGED_BIN', '/opt/ara-scripts/sa-privileged.sh');

function saSendSecurityHeaders($isJson = false)
{
    // X-Robots-Tag, X-Frame-Options y X-Content-Type-Options los envía Nginx para evitar duplicados
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    if ($isJson) {
        header('Content-Type: application/json; charset=UTF-8');
    }
}

function saStartSession()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        || (($_SERVER['SERVER_PORT'] ?? '') == '443');

    session_name('ARA_SA_SESS');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    session_start();
}

function saJson($data, $code = 200)
{
    if (ob_get_length()) ob_clean();
    http_response_code($code);
    saSendSecurityHeaders(true);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function saLoadAuthConfig()
{
    if (!is_file(SA_AUTH_FILE) || !is_readable(SA_AUTH_FILE)) {
        return null;
    }
    $cfg = require SA_AUTH_FILE;
    return is_array($cfg) ? $cfg : null;
}

function saSaveAuthConfig($cfg)
{
    $export = "<?php\n\nreturn " . var_export($cfg, true) . ";\n";
    $ok = @file_put_contents(SA_AUTH_FILE, $export, LOCK_EX);
    if ($ok !== false) {
        @chmod(SA_AUTH_FILE, 0600);
        return true;
    }
    return false;
}

function saGetClientIp()
{
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) return trim((string)$_SERVER['HTTP_CF_CONNECTING_IP']);
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
        return trim($parts[0]);
    }
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function saCheckRateLimit($ip)
{
    $file = rtrim(sys_get_temp_dir(), '/\\') . '/ara_sa_rl_' . md5($ip) . '.json';
    if (!is_file($file)) return [true, 0];
    $data = @json_decode(@file_get_contents($file), true);
    if (!is_array($data)) return [true, 0];

    $now = time();
    $window = 900;
    if (($now - ($data['first_fail'] ?? 0)) >= $window) {
        @unlink($file);
        return [true, 0];
    }
    if (($data['fails'] ?? 0) >= 5) {
        return [false, $window - ($now - $data['first_fail'])];
    }
    return [true, 0];
}

function saRecordLoginFail($ip)
{
    $file = rtrim(sys_get_temp_dir(), '/\\') . '/ara_sa_rl_' . md5($ip) . '.json';
    $now = time();
    $data = is_file($file) ? @json_decode(@file_get_contents($file), true) : null;
    if (!is_array($data) || ($now - ($data['first_fail'] ?? 0)) >= 900) {
        $data = ['fails' => 1, 'first_fail' => $now];
    } else {
        $data['fails'] = intval($data['fails'] ?? 0) + 1;
    }
    @file_put_contents($file, json_encode($data), LOCK_EX);
}

function saClearLoginFails($ip)
{
    $file = rtrim(sys_get_temp_dir(), '/\\') . '/ara_sa_rl_' . md5($ip) . '.json';
    if (is_file($file)) @unlink($file);
}

function saIsAuthenticated()
{
    saStartSession();
    if (empty($_SESSION['sa_auth']) || empty($_SESSION['sa_user'])) {
        return false;
    }
    // Invalidar sesión si cambió session_secret (ej. tras cambio de contraseña)
    $cfg = saLoadAuthConfig();
    if (!$cfg || !hash_equals((string)($cfg['session_secret'] ?? ''), (string)($_SESSION['sa_secret_sig'] ?? ''))) {
        $_SESSION = [];
        @session_destroy();
        return false;
    }
    if (!empty($_SESSION['sa_last_seen']) && (time() - intval($_SESSION['sa_last_seen'])) > 28800) {
        $_SESSION = [];
        @session_destroy();
        return false;
    }
    $_SESSION['sa_last_seen'] = time();
    return true;
}

function saRequireAuth()
{
    if (!saIsAuthenticated()) {
        saJson(['error' => 'Sesión no iniciada o expirada.'], 401);
    }
}

function saGetCsrfToken()
{
    saStartSession();
    if (empty($_SESSION['sa_csrf'])) {
        $_SESSION['sa_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['sa_csrf'];
}

function saVerifyCsrf()
{
    saStartSession();
    $provided = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $expected = $_SESSION['sa_csrf'] ?? '';
    if ($expected === '' || !hash_equals($expected, (string)$provided)) {
        saJson(['error' => 'Token CSRF inválido. Recarga la página.'], 403);
    }
}

function saRunPrivileged($subcommand, $args = [])
{
    if (!is_string($subcommand) || !preg_match('/^[a-z0-9-]+$/', $subcommand)) {
        return [false, 'Subcomando inválido', null];
    }
    $cmd = 'sudo -n ' . escapeshellarg(SA_PRIVILEGED_BIN) . ' ' . escapeshellarg($subcommand);
    foreach ($args as $arg) {
        $cmd .= ' ' . escapeshellarg((string)$arg);
    }
    $out = [];
    $code = 0;
    @exec($cmd . ' 2>&1', $out, $code);
    $raw = trim(implode("\n", $out));
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        // Intentar decodificar la última línea JSON si hubo warnings previos
        $lines = array_reverse($out);
        foreach ($lines as $line) {
            $try = json_decode(trim($line), true);
            if (is_array($try)) {
                $decoded = $try;
                break;
            }
        }
    }
    $ok = ($code === 0) && (!is_array($decoded) || !isset($decoded['ok']) || !empty($decoded['ok']));
    return [$ok, $raw, is_array($decoded) ? $decoded : null];
}
