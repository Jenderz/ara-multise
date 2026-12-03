<?php

/**
 * ARA E-COMMERCE MULTISEDE — ORQUESTADOR CLI MULTI-TENANT (OPCIÓN A)
 *
 * Ejecuta tareas masivas de mantenimiento sobre todas las tiendas alojadas en
 * /home/ara-core/tenants/ usando subprocesos aislados por tienda.
 *
 * Uso:
 *   php run_all_tenants.php --task=status
 *   php run_all_tenants.php --task=migrate
 *   php run_all_tenants.php --task=cron
 *   php run_all_tenants.php --task=migrate --only=mitienda.com
 *   php run_all_tenants.php --task=status --tenants-dir=/home/ara-core/tenants
 */

if (php_sapi_name() !== 'cli' && !defined('STDIN')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['error' => 'Acceso denegado. Solo ejecutable vía CLI.']);
    exit(1);
}

$coreDir    = dirname(__DIR__);
$task       = 'status';
$tenantsDir = '/home/ara-core/tenants';
$onlyDomain = '';

foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--task=') === 0) {
        $task = strtolower(trim(substr($arg, 7)));
    } elseif (strpos($arg, '--tenants-dir=') === 0) {
        $tenantsDir = rtrim(trim(substr($arg, 14)), '/\\');
    } elseif (strpos($arg, '--only=') === 0) {
        $onlyDomain = strtolower(trim(substr($arg, 7)));
    }
}

if (!in_array($task, ['status', 'migrate', 'cron'], true)) {
    fwrite(STDERR, "[ERROR] Tarea no válida: {$task}. Usa: status | migrate | cron\n");
    exit(1);
}

if (!is_dir($tenantsDir)) {
    fwrite(STDERR, "[ERROR] No existe el directorio de tiendas: {$tenantsDir}\n");
    exit(1);
}

require_once $coreDir . '/lib/schema.php';
$targetSchemaVersion = defined('ARA_SCHEMA_VERSION') ? ARA_SCHEMA_VERSION : 15;

$entries = @scandir($tenantsDir);
if ($entries === false) {
    fwrite(STDERR, "[ERROR] No se pudo leer el directorio: {$tenantsDir}\n");
    exit(1);
}

$tenants = [];
foreach ($entries as $entry) {
    if ($entry === '.' || $entry === '..') continue;
    if ($onlyDomain !== '' && strtolower($entry) !== $onlyDomain) continue;

    $dirPath = $tenantsDir . DIRECTORY_SEPARATOR . $entry;
    if (!is_dir($dirPath)) continue;

    $hasConfig = is_file($dirPath . '/config.php') || is_file($dirPath . '/lib/config.php');
    if (!$hasConfig) continue;

    $tenants[] = [
        'domain' => $entry,
        'dir'    => $dirPath,
    ];
}

if (empty($tenants)) {
    echo "No se encontraron tiendas activas en {$tenantsDir}" . ($onlyDomain !== '' ? " (filtro: {$onlyDomain})" : '') . ".\n";
    exit(0);
}

$phpBin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
$failures = 0;

if ($task === 'status') {
    echo sprintf("%-35s | %-14s | %-10s\n", 'DOMINIO', 'SCHEMA', 'ESTADO');
    echo str_repeat('-', 66) . "\n";
}

foreach ($tenants as $t) {
    $domain = $t['domain'];
    $tDir   = $t['dir'];

    if ($task === 'cron') {
        $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($coreDir . '/cron_notifications.php') . ' --tenant=' . escapeshellarg($tDir);
        $output = [];
        $code   = 0;
        exec($cmd . ' 2>&1', $output, $code);
        $joined = trim(implode("\n", $output));
        if ($code !== 0 || stripos($joined, '[ARA CRON ERROR]') !== false) {
            $failures++;
            echo "[FAIL] {$domain}: {$joined}\n";
        } else {
            echo "[OK]   {$domain}: {$joined}\n";
        }
        continue;
    }

    if ($task === 'migrate') {
        $inline = 'define("ARA_CORE_DIR_CLI", ' . var_export($coreDir, true) . '); '
            . '$_SERVER["ARA_TENANT_DIR"] = ' . var_export($tDir, true) . '; '
            . '$_SERVER["ARA_TENANT_DOMAIN"] = ' . var_export($domain, true) . '; '
            . 'require_once ARA_CORE_DIR_CLI . "/lib/tenant.php"; '
            . 'require_once ARA_CORE_DIR_CLI . "/lib/schema.php"; '
            . '$pdo = getDBConnection(); '
            . 'checkAndMigrateDB($pdo); '
            . '$lockDir = dirname(TENANT_SCHEMA_LOCK); '
            . 'if (!is_dir($lockDir)) { @mkdir($lockDir, 0755, true); } '
            . '@file_put_contents(TENANT_SCHEMA_LOCK, strval(ARA_SCHEMA_VERSION)); '
            . 'echo "Migrado OK a v" . ARA_SCHEMA_VERSION;';
        $cmd = escapeshellarg($phpBin) . ' -r ' . escapeshellarg($inline);
        $output = [];
        $code   = 0;
        exec($cmd . ' 2>&1', $output, $code);
        $joined = trim(implode(' ', $output));
        if ($code !== 0) {
            $failures++;
            echo "[FAIL] {$domain}: {$joined}\n";
        } else {
            echo "[OK]   {$domain}: {$joined}\n";
        }
        continue;
    }

    // $task === 'status'
    $lockFile = $tDir . '/.schema_version';
    $currentVer = is_file($lockFile) ? intval(@file_get_contents($lockFile)) : 0;
    $schemaLabel = "v{$currentVer}/v{$targetSchemaVersion}";

    $inline = '$_SERVER["ARA_TENANT_DIR"] = ' . var_export($tDir, true) . '; '
        . '$_SERVER["ARA_TENANT_DOMAIN"] = ' . var_export($domain, true) . '; '
        . 'require_once ' . var_export($coreDir . '/lib/tenant.php', true) . '; '
        . '$pdo = getDBConnection(); '
        . '$pdo->query("SELECT 1")->fetchColumn(); '
        . 'echo "OK";';
    $cmd = escapeshellarg($phpBin) . ' -r ' . escapeshellarg($inline);
    $output = [];
    $code   = 0;
    exec($cmd . ' 2>&1', $output, $code);
    $joined = trim(implode(' ', $output));

    $statusText = ($code === 0 && $joined === 'OK') ? 'OK' : ('ERROR: ' . $joined);
    if ($statusText !== 'OK') {
        $failures++;
    }
    echo sprintf("%-35s | %-14s | %s\n", $domain, $schemaLabel, $statusText);
}

exit($failures > 0 ? 1 : 0);
