<?php

/**
 * ARA E-COMMERCE MULTISEDE — RESOLUTOR DE TENANT (NÚCLEO COMPARTIDO OPCIÓN A)
 *
 * Resuelve la carpeta aislada del cliente activo a partir de ARA_TENANT_DIR
 * (inyectado por Nginx/FastCGI o CLI) o hace fallback automático a la raíz
 * del proyecto en instalaciones locales / tradicionales.
 */

if (!defined('ARA_CORE_DIR')) {
    define('ARA_CORE_DIR', dirname(__DIR__));
}

if (!defined('TENANT_DOMAIN')) {
    $rawDomain = $_SERVER['ARA_TENANT_DOMAIN'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost';
    $rawDomain = strtolower(trim((string)$rawDomain));
    // Quitar puerto si viene en HTTP_HOST (ej. localhost:3000)
    $rawDomain = preg_replace('/:\d+$/', '', $rawDomain);
    // Quitar prefijo www.
    $rawDomain = preg_replace('/^www\./i', '', $rawDomain);
    $cleanDomain = preg_replace('/[^a-z0-9.\-]/', '', $rawDomain);
    define('TENANT_DOMAIN', $cleanDomain !== '' ? $cleanDomain : 'localhost');
}

if (!defined('TENANT_ROOT')) {
    $envTenantDir = $_SERVER['ARA_TENANT_DIR'] ?? getenv('ARA_TENANT_DIR');
    $resolvedRoot = '';

    if (is_string($envTenantDir) && trim($envTenantDir) !== '') {
        $candidateDir = rtrim(trim($envTenantDir), '/\\');
        // Seguridad: rechazar path traversal con '..'
        if (strpos($candidateDir, '..') === false) {
            $resolvedRoot = $candidateDir;
        }
    }

    if ($resolvedRoot === '') {
        $resolvedRoot = ARA_CORE_DIR;
    }

    define('TENANT_ROOT', $resolvedRoot);
}

if (!defined('ARA_IS_SHARED_CORE')) {
    $realTenant = realpath(TENANT_ROOT) ?: str_replace('\\', '/', TENANT_ROOT);
    $realCore   = realpath(ARA_CORE_DIR) ?: str_replace('\\', '/', ARA_CORE_DIR);
    define('ARA_IS_SHARED_CORE', $realTenant !== $realCore);
}

if (!defined('TENANT_UPLOADS_DIR'))     define('TENANT_UPLOADS_DIR', TENANT_ROOT . '/uploads');
if (!defined('TENANT_SCREENSHOTS_DIR')) define('TENANT_SCREENSHOTS_DIR', TENANT_ROOT . '/screenshots');
if (!defined('TENANT_ICON_PATH'))       define('TENANT_ICON_PATH', TENANT_ROOT . '/icon.png');
if (!defined('TENANT_CACHE_DIR'))       define('TENANT_CACHE_DIR', TENANT_ROOT . '/cache');
if (!defined('TENANT_SCHEMA_LOCK'))     define('TENANT_SCHEMA_LOCK', TENANT_ROOT . '/.schema_version');

// Cargar helpers y mappers compartidos del núcleo
require_once __DIR__ . '/helpers.php';

// Cargar configuración del tenant
if (!defined('TENANT_CONFIG_FILE')) {
    $configCandidates = [
        TENANT_ROOT . '/config.php',
        TENANT_ROOT . '/lib/config.php',
    ];

    if (!ARA_IS_SHARED_CORE) {
        $configCandidates[] = ARA_CORE_DIR . '/lib/config.php';
        $configCandidates[] = ARA_CORE_DIR . '/lib/config.example.php';
    }

    $foundConfigFile = '';
    foreach ($configCandidates as $candidate) {
        if (is_file($candidate) && is_readable($candidate)) {
            $foundConfigFile = $candidate;
            break;
        }
    }

    define('TENANT_CONFIG_FILE', $foundConfigFile);
    define('ARA_TENANT_CONFIG_FOUND', $foundConfigFile !== '');

    if ($foundConfigFile !== '') {
        $loadedCfg = require_once $foundConfigFile;
        if (is_array($loadedCfg)) {
            $GLOBALS['ARA_TENANT_DB_CONFIG'] = $loadedCfg;

            $tzToSet = (!empty($loadedCfg['timezone']) && is_string($loadedCfg['timezone']))
                ? $loadedCfg['timezone']
                : 'America/Caracas';
            @date_default_timezone_set($tzToSet);
            if (!empty($loadedCfg['vapid_public_key']) && !defined('VAPID_PUBLIC_KEY')) {
                define('VAPID_PUBLIC_KEY', (string)$loadedCfg['vapid_public_key']);
            }
            if (!empty($loadedCfg['vapid_private_key_pem']) && !defined('VAPID_PRIVATE_KEY_PEM')) {
                define('VAPID_PRIVATE_KEY_PEM', (string)$loadedCfg['vapid_private_key_pem']);
            }
            if (!empty($loadedCfg['vapid_subject']) && !defined('VAPID_SUBJECT')) {
                define('VAPID_SUBJECT', (string)$loadedCfg['vapid_subject']);
            }
        } else {
            @date_default_timezone_set('America/Caracas');
        }
    } else {
        @date_default_timezone_set('America/Caracas');
    }
}

if (!function_exists('getDBConnection')) {
    function getDBConnection($forceNew = false)
    {
        static $pdo = null;
        if ($forceNew) {
            $pdo = null;
        }
        if ($pdo !== null) {
            return $pdo;
        }

        $cfg = $GLOBALS['ARA_TENANT_DB_CONFIG'] ?? null;
        $isCli = (php_sapi_name() === 'cli' || defined('STDIN'));

        if (!is_array($cfg) || empty($cfg['db'])) {
            if ($isCli) {
                throw new \RuntimeException('Configuración de tienda no encontrada para tenant: ' . TENANT_DOMAIN . ' (' . TENANT_ROOT . ')');
            }
            jsonResponse([
                'error'  => 'Configuración de tienda no encontrada',
                'tenant' => TENANT_DOMAIN
            ], 500);
        }

        $host    = $cfg['host'] ?? '127.0.0.1';
        $db      = $cfg['db'];
        $user    = $cfg['user'] ?? 'root';
        $pass    = $cfg['pass'] ?? '';
        $charset = $cfg['charset'] ?? 'utf8mb4';
        $mysqlTz = $cfg['mysql_timezone'] ?? '-04:00';

        $dsn = "mysql:host={$host};dbname={$db};charset={$charset}";
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => true,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$charset} COLLATE {$charset}_unicode_ci"
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            try {
                $stmtTz = $pdo->prepare("SET time_zone = ?");
                $stmtTz->execute([$mysqlTz]);
            } catch (\Throwable $tzEx) {
                // Continuar si MySQL no tiene cargadas tablas de zona horaria
            }
            return $pdo;
        } catch (\PDOException $e) {
            if ($isCli) {
                throw new \RuntimeException('Error de conexión a la DB (' . $db . '): ' . $e->getMessage());
            }
            jsonResponse(['error' => 'Error de conexión a la DB', 'details' => $e->getMessage()], 500);
        }
    }
}
