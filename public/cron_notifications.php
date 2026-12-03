<?php

/**
 * ARA ECOMMERCE V 2.0 - CRON JOB DE NOTIFICACIONES AUTOMÁTICAS
 *
 * Configuración en cPanel / CloudPanel:
 * Frecuencia recomendada: Cada 1 hora (0 * * * *) o cada 30 minutos (0,30 * * * *)
 *
 * Comando CLI:
 * php /home/TU_USUARIO/htdocs/tudominio.com/cron_notifications.php
 *
 * O llamada cURL / Web:
 * curl -s "https://tudominio.com/cron_notifications.php?token=AraEcom_v5_Secure" > /dev/null 2>&1
 */

$isCli = (php_sapi_name() === 'cli' || defined('STDIN'));

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
}

try {
    // 1. Control de Acceso: Permitir si corre por línea de comandos (CLI) o con el token de seguridad
    $providedToken = $_GET['token'] ?? ($_SERVER['HTTP_X_APP_TOKEN'] ?? '');

    if (!$isCli && $providedToken !== 'AraEcom_v5_Secure') {
        http_response_code(403);
        echo json_encode(['error' => 'Acceso denegado. Token inválido o ausente.']);
        exit();
    }

    // 2. Cargar entorno y dependencias (soporte multi-tenant por CLI o FastCGI)
    if ($isCli && !empty($argv)) {
        foreach (array_slice($argv, 1) as $arg) {
            if (strpos($arg, '--tenant=') === 0) {
                $_SERVER['ARA_TENANT_DIR'] = substr($arg, 9);
                break;
            } elseif (strpos($arg, '-') !== 0) {
                $_SERVER['ARA_TENANT_DIR'] = $arg;
                break;
            }
        }
    }

    require_once __DIR__ . '/lib/tenant.php';

    if (!file_exists(__DIR__ . '/lib/schema.php')) {
        throw new \RuntimeException('No se encontró el archivo lib/schema.php');
    }
    require_once __DIR__ . '/lib/schema.php';

    if (!file_exists(__DIR__ . '/lib/push_sender.php')) {
        throw new \RuntimeException('No se encontró el archivo lib/push_sender.php');
    }
    require_once __DIR__ . '/lib/push_sender.php';

    $pdo = getDBConnection();

    // Asegurar que las tablas existan si es una instalación limpia
    if (function_exists('ensureTenantSchemaMigrated')) {
        ensureTenantSchemaMigrated($pdo, TENANT_SCHEMA_LOCK);
    } elseif (function_exists('checkAndMigrateDB')) {
        checkAndMigrateDB($pdo);
    }

    // 3. Ejecutar automatización de carritos abandonados (> 2 horas)
    $cartNotified = WebPushSender::sendAbandonedCartReminders($pdo);

    // 4. Ejecutar automatización de clientes inactivos (> 15 días)
    $inactiveNotified = WebPushSender::sendInactiveUserReminders($pdo, 15);

    $result = [
        'status' => 'success',
        'message' => 'Cron de notificaciones ejecutado correctamente.',
        'abandoned_cart_sent' => $cartNotified,
        'inactive_users_sent' => $inactiveNotified,
        'timestamp' => date('Y-m-d H:i:s')
    ];

    if ($isCli) {
        echo "[ARA CRON " . date('Y-m-d H:i:s') . "] Ejecución completada. Carrito abandonado: {$cartNotified}, Inactivos: {$inactiveNotified}\n";
    } else {
        echo json_encode($result);
    }
} catch (\Throwable $e) {
    if ($isCli) {
        echo "[ARA CRON ERROR] " . $e->getMessage() . "\n";
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Error en ejecución del Cron', 'details' => $e->getMessage()]);
    }
}
