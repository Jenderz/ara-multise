<?php

/**
 * ARA SUPER-ADMIN — MANTENIMIENTO PERIÓDICO CLI (CADA 15 MINUTOS)
 * 1. Refresca tenant_metrics_cache para que el dashboard cargue en <100ms.
 * 2. Evalúa auto_suspend en tiendas con mora superior a grace_days.
 * 3. Ejecuta el monitor 24/7 (Evolution API + tiendas + SSL) con alertas con cooldown.
 */

if (php_sapi_name() !== 'cli' && !defined('STDIN')) {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/meta.php';
require_once __DIR__ . '/lib/tenants.php';
require_once __DIR__ . '/lib/crm.php';

$tenants = saListTenants(true, 0);
$autoSuspended = 0;

foreach ($tenants as $t) {
    $domain = $t['domain'];
    $meta   = $t['meta'];

    if (!$t['suspended'] && !empty($meta['auto_suspend']) && $meta['days_until_due'] !== null) {
        $overdueDays = -$meta['days_until_due'];
        $grace = intval($meta['grace_days'] ?? 5);
        if ($overdueDays > $grace) {
            try {
                saSetSuspended(
                    $domain,
                    true,
                    'Servicio suspendido automáticamente por vencimiento de suscripción. Contacta a soporte para reactivar.',
                    ''
                );
                saAddAudit('auto_suspend', $domain, "Mora de {$overdueDays} días (gracia: {$grace}d)", 'cron');
                $autoSuspended++;
            } catch (Throwable $e) {
                error_log("[SuperAdmin Maintenance] Error auto-suspendiendo {$domain}: " . $e->getMessage());
            }
        }
    }
}

echo "[" . date('Y-m-d H:i:s') . "] Mantenimiento OK. Tiendas refrescadas: " . count($tenants) . " | Auto-suspendidas: {$autoSuspended}";

try {
    $crmCfg = saLoadCrmConfig();
    // Recordatorios automáticos de cobranza 3 días antes de next_billing_date vía Instancia Maestra
    $billingRemindersSent = 0;
    if (!empty($crmCfg['evolution_base_url']) && !empty($crmCfg['master_instance'])) {
        foreach ($tenants as $t) {
            if (!empty($t['suspended'])) continue;
            $dueDays = $t['meta']['days_until_due'] ?? null;
            $dueDate = (string)($t['meta']['next_billing_date'] ?? '');
            $ownerPhone = preg_replace('/\D+/', '', (string)($t['meta']['owner_phone'] ?? ''));
            if ($dueDays === 3 && $dueDate !== '' && strlen($ownerPhone) >= 7) {
                $remLock = rtrim(sys_get_temp_dir(), '/\\') . '/ara_bill_rem_' . md5($t['domain'] . '|' . $dueDate);
                if (!is_file($remLock)) {
                    try {
                        $price = number_format(floatval($t['meta']['monthly_price'] ?? 0), 2);
                        $txt = "Hola " . ($t['meta']['owner_name'] ?: $t['storeName']) . " 👋, te recordamos que la mensualidad de *{$t['storeName']}* (\${$price} USD) vence en 3 días ({$dueDate}). ¡Gracias por seguir con ARA!";
                        saSendEvolutionTestMessage($crmCfg['master_instance'], $ownerPhone, $txt);
                        @touch($remLock);
                        $billingRemindersSent++;
                    } catch (Throwable $ignored) {
                    }
                }
            }
        }
    }

    // Limpieza diaria de sesiones inactivas > 15 días para liberar RAM en Contabo
    $cleanLock = rtrim(sys_get_temp_dir(), '/\\') . '/ara_crm_stale_clean_' . date('Y-m-d');
    if (!is_file($cleanLock) && function_exists('saCleanupStaleCrmInstances')) {
        saCleanupStaleCrmInstances(15);
        @touch($cleanLock);
    }

    if (!empty($crmCfg['evolution_base_url']) || !empty($crmCfg['uptime_kuma_url'])) {
        $lockFile = rtrim(sys_get_temp_dir(), '/\\') . '/ara_sa_monitor_alert.lock';
        $canNotify = !is_file($lockFile) || (time() - intval(@filemtime($lockFile))) >= 7200;
        $mon = saRunGlobalHealthMonitor($canNotify);
        $failures = intval($mon['failures'] ?? 0);
        if ($failures > 0 && $canNotify) {
            @touch($lockFile);
        } elseif ($failures === 0 && is_file($lockFile)) {
            @unlink($lockFile);
        }
        echo " | Monitor: " . intval($mon['total'] ?? 0) . " obj ({$failures} fallos) | Recordatorios: {$billingRemindersSent}";
    }
} catch (Throwable $e) {
    error_log('[SuperAdmin Maintenance] Error en monitor CRM: ' . $e->getMessage());
}

echo "\n";
