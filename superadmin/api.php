<?php

/**
 * ARA SUPER-ADMIN — API GATEWAY COMPLETO
 */

require_once __DIR__ . '/lib/bootstrap.php';
require_once __DIR__ . '/lib/totp.php';
require_once __DIR__ . '/lib/meta.php';
require_once __DIR__ . '/lib/tenants.php';
require_once __DIR__ . '/lib/crm.php';

saStartSession();

$action = trim((string)($_GET['action'] ?? ''));
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// Descarga binaria de backup antes de cabeceras JSON
if ($action === 'download_backup') {
    saRequireAuth();
    $domain = saSanitizeDomain($_GET['domain'] ?? '');
    if (!$domain) {
        saJson(['error' => 'Tienda no válida.'], 400);
    }
    saAddAudit('download_backup', $domain, 'Descarga de respaldo SQL comprimido');
    saStreamTenantBackup($domain);
}

saSendSecurityHeaders(true);

$rawBody = file_get_contents('php://input');
$input = [];
if (is_string($rawBody) && trim($rawBody) !== '') {
    $decoded = json_decode($rawBody, true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

try {
    switch ($action) {
        case 'session':
            $auth = saIsAuthenticated();
            $cfg  = saLoadAuthConfig();
            saJson([
                'authenticated' => $auth,
                'username'      => $auth ? ($_SESSION['sa_user'] ?? 'admin') : null,
                'csrf_token'    => saGetCsrfToken(),
                'totp_enabled'  => !empty($cfg['totp_enabled']),
            ]);
            break;

        case 'login':
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);

            $ip = saGetClientIp();
            [$allowed, $retryAfter] = saCheckRateLimit($ip);
            if (!$allowed) {
                saJson(['error' => 'Demasiados intentos fallidos. Espera ' . ceil($retryAfter / 60) . ' minutos.'], 429);
            }

            $cfg = saLoadAuthConfig();
            if (!$cfg || empty($cfg['username']) || empty($cfg['password_hash'])) {
                saJson(['error' => 'Super-Admin no inicializado en el servidor.'], 500);
            }

            $user = trim((string)($input['username'] ?? ''));
            $pass = (string)($input['password'] ?? '');
            $totp = trim((string)($input['totp_code'] ?? ''));

            if (!hash_equals((string)$cfg['username'], $user) || !password_verify($pass, (string)$cfg['password_hash'])) {
                saRecordLoginFail($ip);
                saAddAudit('login_failed', $user, 'Credenciales incorrectas', 'guest');
                saJson(['error' => 'Usuario o contraseña incorrectos.'], 401);
            }

            if (!empty($cfg['totp_enabled']) && !empty($cfg['totp_secret'])) {
                if ($totp === '') {
                    saJson(['totp_required' => true, 'error' => 'Ingresa el código 2FA de tu aplicación autenticadora.'], 401);
                }
                if (!saTotpVerify($cfg['totp_secret'], $totp, 1)) {
                    saRecordLoginFail($ip);
                    saAddAudit('login_failed', $user, 'Código 2FA inválido', 'guest');
                    saJson(['totp_required' => true, 'error' => 'Código 2FA incorrecto o expirado.'], 401);
                }
            }

            saClearLoginFails($ip);
            session_regenerate_id(true);
            $_SESSION['sa_auth']       = true;
            $_SESSION['sa_user']       = $cfg['username'];
            $_SESSION['sa_secret_sig'] = (string)($cfg['session_secret'] ?? '');
            $_SESSION['sa_last_seen']  = time();
            $_SESSION['sa_csrf']       = bin2hex(random_bytes(32));

            saAddAudit('login', $cfg['username'], 'Inicio de sesión exitoso', $cfg['username']);

            saJson([
                'ok'           => true,
                'username'     => $cfg['username'],
                'csrf_token'   => $_SESSION['sa_csrf'],
                'totp_enabled' => !empty($cfg['totp_enabled']),
            ]);
            break;

        case 'logout':
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            if (saIsAuthenticated()) {
                saVerifyCsrf();
                saAddAudit('logout', $_SESSION['sa_user'] ?? 'admin', 'Cierre de sesión');
            }
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
            }
            session_destroy();
            saJson(['ok' => true]);
            break;

        case 'change_password':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $cfg = saLoadAuthConfig();
            if (!$cfg) saJson(['error' => 'Archivo de credenciales no encontrado.'], 500);

            $current = (string)($input['current_password'] ?? '');
            $next    = (string)($input['new_password'] ?? '');

            if (!password_verify($current, (string)$cfg['password_hash'])) {
                saJson(['error' => 'La contraseña actual es incorrecta.'], 400);
            }
            if (strlen($next) < 8) {
                saJson(['error' => 'La nueva contraseña debe tener al menos 8 caracteres.'], 400);
            }

            $cfg['password_hash']  = password_hash($next, PASSWORD_BCRYPT);
            $cfg['session_secret'] = bin2hex(random_bytes(32));
            $cfg['updated_at']     = date('Y-m-d H:i:s');
            if (!saSaveAuthConfig($cfg)) {
                saJson(['error' => 'No se pudo guardar la nueva contraseña.'], 500);
            }
            // Mantener vigente solo la sesión actual
            $_SESSION['sa_secret_sig'] = $cfg['session_secret'];
            saAddAudit('change_password', $cfg['username'], 'Contraseña actualizada y otras sesiones invalidadas');
            saJson(['ok' => true, 'message' => 'Contraseña actualizada correctamente.']);
            break;

        case 'totp_setup':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $secret = saTotpGenerateSecret(20);
            $_SESSION['sa_pending_totp'] = $secret;
            $uri = saTotpBuildUri($_SESSION['sa_user'] ?? 'admin', $secret, 'ARA Master');
            saJson(['ok' => true, 'secret' => $secret, 'uri' => $uri]);
            break;

        case 'totp_enable':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $secret = (string)($_SESSION['sa_pending_totp'] ?? '');
            $code   = trim((string)($input['code'] ?? ''));
            if ($secret === '' || !saTotpVerify($secret, $code, 1)) {
                saJson(['error' => 'Código de verificación 2FA incorrecto.'], 400);
            }
            $cfg = saLoadAuthConfig();
            $cfg['totp_enabled'] = true;
            $cfg['totp_secret']  = $secret;
            $cfg['updated_at']   = date('Y-m-d H:i:s');
            if (!saSaveAuthConfig($cfg)) saJson(['error' => 'No se pudo guardar 2FA.'], 500);
            unset($_SESSION['sa_pending_totp']);
            saAddAudit('totp_enable', $cfg['username'], '2FA TOTP activado');
            saJson(['ok' => true, 'totp_enabled' => true, 'message' => 'Verificación en dos pasos (2FA) activada.']);
            break;

        case 'totp_disable':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $pass = (string)($input['password'] ?? '');
            $cfg  = saLoadAuthConfig();
            if (!$cfg || !password_verify($pass, (string)$cfg['password_hash'])) {
                saJson(['error' => 'Contraseña incorrecta.'], 400);
            }
            $cfg['totp_enabled'] = false;
            unset($cfg['totp_secret']);
            $cfg['updated_at'] = date('Y-m-d H:i:s');
            if (!saSaveAuthConfig($cfg)) saJson(['error' => 'No se pudo desactivar 2FA.'], 500);
            saAddAudit('totp_disable', $cfg['username'], '2FA TOTP desactivado');
            saJson(['ok' => true, 'totp_enabled' => false, 'message' => 'Verificación en dos pasos desactivada.']);
            break;

        case 'dashboard':
            saRequireAuth();
            $t0           = microtime(true);
            $forceRefresh = !empty($_GET['refresh']);
            $system       = saGetSystemStats();
            $tenants      = saListTenants($forceRefresh, 300);

            $activeCount    = 0;
            $suspendedCount = 0;
            $dueSoonCount   = 0;
            $overdueCount   = 0;
            $dbErrorCount   = 0;
            $mrr            = 0.0;
            $ordersToday    = 0;
            $uploadsBytes   = 0;
            $oldestCache    = null;

            foreach ($tenants as $t) {
                if ($t['suspended']) $suspendedCount++;
                else $activeCount++;

                if (!$t['dbOk']) $dbErrorCount++;

                $days = $t['meta']['days_until_due'];
                if ($days !== null && $days < 0) $overdueCount++;
                elseif ($days !== null && $days <= 7) $dueSoonCount++;

                if (!$t['suspended']) {
                    $mrr += floatval($t['meta']['monthly_price'] ?? 0);
                }
                $ordersToday  += intval($t['ordersToday'] ?? 0);
                $uploadsBytes += intval($t['uploadsBytes'] ?? 0);
                if ($oldestCache === null || $t['cachedAt'] < $oldestCache) {
                    $oldestCache = $t['cachedAt'];
                }
            }

            saJson([
                'ok'         => true,
                'elapsed_ms' => intval(round((microtime(true) - $t0) * 1000)),
                'cached_at'  => $oldestCache,
                'system'     => $system,
                'tenants'    => $tenants,
                'summary'    => [
                    'total'            => count($tenants),
                    'active'           => $activeCount,
                    'suspended'        => $suspendedCount,
                    'dueSoon'          => $dueSoonCount,
                    'overdue'          => $overdueCount,
                    'dbErrors'         => $dbErrorCount,
                    'mrr'              => round($mrr, 2),
                    'monthCollected'   => saGetMonthCollected(),
                    'ordersToday'      => $ordersToday,
                    'uploadsFormatted' => saFormatBytes($uploadsBytes),
                ],
            ]);
            break;

        case 'refresh_tenant':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            saCollectSingleTenantMetrics($domain);
            saJson(['ok' => true, 'message' => "Métricas de {$domain} actualizadas."]);
            break;

        case 'tenant_detail':
            saRequireAuth();
            $domain = saSanitizeDomain($_GET['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            $users = [];
            try { $users = saGetTenantUsers($domain); } catch (Throwable $e) {}
            $payments = saGetPayments($domain, 50);
            $audit    = saGetAuditLog(40, $domain);
            saJson([
                'ok'       => true,
                'domain'   => $domain,
                'users'    => $users,
                'payments' => $payments,
                'audit'    => $audit,
            ]);
            break;

        case 'save_tenant':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            if (isset($input['meta']) && is_array($input['meta'])) {
                saSaveMeta($domain, $input['meta']);
            }
            if (isset($input['plugins']) && is_array($input['plugins'])) {
                saUpdateTenantCapabilities($domain, $input['plugins']);
            }
            saAddAudit('save_tenant', $domain, 'Actualización de suscripción y/o módulos');
            saJson(['ok' => true, 'message' => "Configuración de {$domain} guardada."]);
            break;

        case 'record_payment':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            $amount         = floatval($input['amount'] ?? 0);
            $methodPay      = trim((string)($input['method'] ?? 'Transferencia'));
            $reference      = trim((string)($input['reference'] ?? ''));
            $months         = intval($input['period_months'] ?? 1);
            $autoReactivate = !isset($input['auto_reactivate']) || !empty($input['auto_reactivate']);

            $res = saRecordPayment($domain, $amount, $methodPay, $reference, $months, $_SESSION['sa_user'] ?? 'admin');
            if ($autoReactivate) {
                saSetSuspended($domain, false);
            }
            saAddAudit('record_payment', $domain, sprintf('$%.2f vía %s (ref: %s) · +%d mes(es) -> %s', $amount, $methodPay, $reference ?: '-', $months, $res['next_billing_date']));
            saJson([
                'ok'      => true,
                'payment' => $res,
                'message' => "Pago registrado. Nuevo vencimiento: {$res['next_billing_date']}.",
            ]);
            break;

        case 'toggle_suspend':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain    = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            $suspended = !empty($input['suspended']);
            $reason    = (string)($input['reason'] ?? '');
            $contact   = (string)($input['contact'] ?? '');

            saSetSuspended($domain, $suspended, $reason, $contact);
            saAddAudit($suspended ? 'suspend_tenant' : 'reactivate_tenant', $domain, $suspended ? $reason : 'Reactivación manual');
            saJson([
                'ok'        => true,
                'suspended' => $suspended,
                'message'   => $suspended ? "Tienda {$domain} suspendida." : "Tienda {$domain} reactivada.",
            ]);
            break;

        case 'impersonate_tenant':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            $ssoUrl = saCreateSsoTicket($domain, $_SESSION['sa_user'] ?? 'admin');
            saAddAudit('sso_impersonate', $domain, 'Enlace temporal de acceso al /admin emitido');
            saJson(['ok' => true, 'url' => $ssoUrl]);
            break;

        case 'reset_store_admin':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain   = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            $username = trim((string)($input['username'] ?? 'admin'));
            $newPass  = (string)($input['new_password'] ?? '');

            saResetTenantAdminPassword($domain, $username, $newPass);
            saAddAudit('reset_store_admin', $domain, "Contraseña restablecida para usuario '{$username}'");
            saJson(['ok' => true, 'message' => "Contraseña de '{$username}' en {$domain} actualizada."]);
            break;

        case 'check_health':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            $health = saCheckTenantHealth($domain);
            saJson(['ok' => true, 'health' => $health]);
            break;

        case 'migrate_tenant':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            [$ok, $output] = saRunCoreTask('migrate', $domain);
            saCollectSingleTenantMetrics($domain);
            saAddAudit('migrate_tenant', $domain, $ok ? 'Migración exitosa' : $output);
            saJson([
                'ok'      => $ok,
                'output'  => $output,
                'message' => $ok ? "BD de {$domain} migrada correctamente." : "Error migrando {$domain}.",
            ], $ok ? 200 : 500);
            break;

        case 'clear_cache':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);

            $deleted = saClearTenantCache($domain);
            saAddAudit('clear_cache', $domain, "Eliminados {$deleted} archivos de caché");
            saJson([
                'ok'      => true,
                'deleted' => $deleted,
                'message' => "Caché de {$domain} limpiado ({$deleted} archivos).",
            ]);
            break;

        case 'discover_unlinked':
            saRequireAuth();
            [$ok, $raw, $json] = saRunPrivileged('discover-unlinked');
            if (!$ok || !is_array($json)) {
                saJson(['error' => 'No se pudo escanear sitios pendientes.', 'details' => $raw], 500);
            }
            $sites = [];
            foreach ($json['sites'] ?? [] as $s) {
                $s['uploads_formatted'] = saFormatBytes($s['uploads_bytes'] ?? 0);
                $sites[] = $s;
            }
            saJson(['ok' => true, 'sites' => $sites]);
            break;

        case 'link_existing':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain = strtolower(trim((string)($input['domain'] ?? '')));
            if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,120}$/', $domain)) {
                saJson(['error' => 'Dominio inválido.'], 400);
            }
            [$ok, $raw, $json] = saRunPrivileged('link-existing', [$domain]);
            if (!$ok || empty($json['ok'])) {
                saJson(['error' => $json['error'] ?? 'Falló la vinculación al núcleo.', 'details' => $raw], 500);
            }
            try { saCollectSingleTenantMetrics($domain); } catch (Throwable $e) {}
            saAddAudit('link_existing', $domain, 'Tienda existente vinculada al núcleo compartido');
            saJson(['ok' => true, 'result' => $json, 'message' => "{$domain} vinculada al núcleo compartido."]);
            break;

        case 'provision_new':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $domain    = strtolower(trim((string)($input['domain'] ?? '')));
            $siteUser  = strtolower(trim((string)($input['site_user'] ?? '')));
            $storeName = trim((string)($input['store_name'] ?? $domain));
            $adminPass = (string)($input['admin_password'] ?? '');

            if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,120}$/', $domain)) {
                saJson(['error' => 'Dominio inválido (ej. mitienda.com).'], 400);
            }
            if (!preg_match('/^[a-z][a-z0-9_-]{2,24}$/', $siteUser)) {
                saJson(['error' => 'Usuario de sitio inválido (3-25 caracteres, letras minúsculas, números o guion).'], 400);
            }
            if (strlen($adminPass) < 6) {
                saJson(['error' => 'La contraseña inicial debe tener al menos 6 caracteres.'], 400);
            }

            [$ok, $raw, $json] = saRunPrivileged('provision-new', [
                $domain,
                $siteUser,
                base64_encode($storeName),
                base64_encode($adminPass),
            ]);
            if (!$ok || empty($json['ok'])) {
                saJson(['error' => $json['error'] ?? 'Error al aprovisionar el sitio.', 'details' => $raw], 500);
            }

            // Guardar ficha comercial inicial
            saSaveMeta($domain, [
                'plan'              => (string)($input['plan'] ?? 'Básico'),
                'monthly_price'     => floatval($input['monthly_price'] ?? 0),
                'next_billing_date' => (string)($input['next_billing_date'] ?? date('Y-m-d', strtotime('+1 month'))),
                'owner_name'        => (string)($input['owner_name'] ?? ''),
                'owner_phone'       => (string)($input['owner_phone'] ?? ''),
            ]);
            try { saCollectSingleTenantMetrics($domain); } catch (Throwable $e) {}
            saAddAudit('provision_new', $domain, "Sitio nuevo aprovisionado (usuario: {$siteUser})");
            saJson(['ok' => true, 'result' => $json, 'message' => "Tienda {$domain} aprovisionada correctamente."]);
            break;

        case 'rollback_core':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $relId = trim((string)($input['release_id'] ?? ''));
            if (!preg_match('/^[0-9]{8}_[0-9]{6}$/', $relId)) {
                saJson(['error' => 'ID de release inválido.'], 400);
            }
            [$ok, $raw, $json] = saRunPrivileged('rollback-core', [$relId]);
            if (!$ok || empty($json['ok'])) {
                saJson(['error' => $json['error'] ?? 'Error al cambiar de release.', 'details' => $raw], 500);
            }
            saAddAudit('rollback_core', 'ara-core', "Release activa cambiada a {$relId}");
            saJson(['ok' => true, 'release' => $relId, 'message' => "Núcleo cambiado a la release {$relId}."]);
            break;

        case 'reload_fpm':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            [$ok, $raw, $json] = saRunPrivileged('reload-fpm');
            if (!$ok) saJson(['error' => 'Error recargando PHP-FPM.', 'details' => $raw], 500);
            saAddAudit('reload_fpm', 'ara-core', 'PHP 8.3 FPM recargado (OPcache limpio)');
            saJson(['ok' => true, 'message' => $json['message'] ?? 'PHP-FPM recargado.']);
            break;

        case 'run_global_task':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();

            $task = trim((string)($input['task'] ?? ''));
            if (!in_array($task, ['migrate', 'cron'], true)) {
                saJson(['error' => 'Tarea global no válida.'], 400);
            }
            [$ok, $output] = saRunCoreTask($task);
            saAddAudit('run_global_task', 'all-tenants', "Tarea {$task}: " . ($ok ? 'OK' : 'Error'));
            saJson(['ok' => $ok, 'task' => $task, 'output' => $output], $ok ? 200 : 500);
            break;

        case 'payments':
            saRequireAuth();
            $domain = trim((string)($_GET['domain'] ?? ''));
            if ($domain !== '') {
                $domain = saSanitizeDomain($domain) ?? '';
            }
            saJson([
                'ok'             => true,
                'monthCollected' => saGetMonthCollected(),
                'payments'       => saGetPayments($domain, 200),
            ]);
            break;

        case 'audit':
            saRequireAuth();
            saJson(['ok' => true, 'entries' => saGetAuditLog(150)]);
            break;

        case 'logs':
            saRequireAuth();
            $type = trim((string)($_GET['type'] ?? 'php'));
            if (!in_array($type, ['php', 'cron'], true)) saJson(['error' => 'Tipo de log inválido.'], 400);
            saJson(['ok' => true, 'type' => $type, 'content' => saTailLog($type, 120)]);
            break;

        // --- CRM, EVOLUTION API, PROXIES ISP Y MONITOR 24/7 ---
        case 'kuma_webhook':
            $cfg = saLoadCrmConfig();
            $expected = (string)($cfg['uptime_kuma_webhook_token'] ?? '');
            $provided = (string)($_GET['token'] ?? ($_SERVER['HTTP_X_KUMA_TOKEN'] ?? ''));
            if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
                saJson(['error' => 'Token de webhook inválido.'], 403);
            }
            $monitorName = trim((string)($input['monitor']['name'] ?? $input['monitorName'] ?? 'uptime-kuma'));
            $hbStatus = isset($input['heartbeat']['status']) ? intval($input['heartbeat']['status']) : 1;
            $status = ($hbStatus === 0) ? 'down' : (($hbStatus === 2 || $hbStatus === 3) ? 'warn' : 'up');
            $msg = trim((string)($input['msg'] ?? $input['heartbeat']['msg'] ?? 'Evento recibido desde Uptime Kuma'));
            $lat = intval($input['heartbeat']['ping'] ?? 0);
            saRecordMonitorCheck($monitorName, $status, 0, $lat, null, $msg, 'uptime-kuma');
            saAddAudit('kuma_webhook', $monitorName, strtoupper($status) . ' · ' . $msg, 'uptime-kuma');
            saJson(['ok' => true]);
            break;

        case 'crm_overview':
            saRequireAuth();
            $config = saGetPublicCrmConfig();
            $proxies = saListProxies();
            $externalApps = saListExternalApps();
            $monitors = saGetLatestMonitors(50);
            $evolution = ['configured' => ($config['evolution_base_url'] !== '' && $config['has_evolution_key']), 'online' => false, 'instances' => [], 'total' => 0, 'open' => 0, 'latency_ms' => 0, 'error' => ''];
            if ($evolution['configured']) {
                try {
                    $evoData = saFetchEvolutionInstances();
                    $evolution['online']     = true;
                    $evolution['instances']  = $evoData['instances'];
                    $evolution['total']      = $evoData['total'];
                    $evolution['open']       = $evoData['open'];
                    $evolution['latency_ms'] = $evoData['latency_ms'];
                } catch (Throwable $e) {
                    $evolution['error'] = $e->getMessage();
                }
            }
            $openrouter = ['configured' => false];
            if (!empty($_GET['with_or'])) {
                $openrouter = saGetOpenRouterMasterStatus();
            } else {
                $openrouter = ['configured' => $config['has_openrouter_key']];
            }
            $usageSummary = saGetAllTenantsCrmUsage();
            $workerStatus = saGetCrmWorkerStatus();
            saJson([
                'ok'            => true,
                'config'        => $config,
                'evolution'     => $evolution,
                'proxies'       => $proxies,
                'external_apps' => $externalApps,
                'monitors'      => $monitors,
                'openrouter'    => $openrouter,
                'worker_status' => $workerStatus,
                'usage_ranking' => $usageSummary['tenants'],
                'jobs_pending'  => $usageSummary['total_jobs_pending'],
            ]);
            break;

        case 'crm_save_config':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            saSaveCrmConfig($input);
            saAddAudit('crm_save_config', 'crm_config', 'Actualizada configuración maestra Evolution API / OpenRouter / Monitor');
            saJson([
                'ok'      => true,
                'config'  => saGetPublicCrmConfig(),
                'message' => 'Configuración de Evolution API, IA y Monitor guardada.',
            ]);
            break;

        case 'crm_test_evolution':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $evo = saFetchEvolutionInstances();
            saRecordMonitorCheck('evolution-api (Contabo)', 'up', 200, $evo['latency_ms'], null, "{$evo['open']}/{$evo['total']} instancias activas", 'superadmin');
            saJson([
                'ok'        => true,
                'evolution' => $evo,
                'message'   => "Conexión OK con Contabo ({$evo['latency_ms']} ms · {$evo['open']}/{$evo['total']} activas).",
            ]);
            break;

        case 'crm_create_instance':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $instName  = (string)($input['instanceName'] ?? '');
            $proxyId   = intval($input['proxy_id'] ?? 0);
            $whUrl     = saValidateWebhookUrl($input['webhook_url'] ?? '');
            $whSecret  = trim((string)($input['webhook_secret'] ?? ''));
            $whEvents  = $input['webhook_events'] ?? null;
            $whBase64  = !empty($input['webhook_base64']);
            $created   = saCreateEvolutionInstance($instName, $whUrl, $whSecret, $proxyId, true, $whEvents, $whBase64);
            saAddAudit('crm_create_instance', $created['instanceName'], 'Instancia creada en Evolution API');
            saJson([
                'ok'      => true,
                'result'  => $created,
                'message' => "Instancia {$created['instanceName']} creada en Contabo.",
            ]);
            break;

        case 'crm_connect_qr':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $instName = (string)($input['instanceName'] ?? '');
            $qr = saConnectInstanceQr($instName);
            saJson(['ok' => true, 'qr' => $qr]);
            break;

        case 'crm_restart_instance':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $instName = (string)($input['instanceName'] ?? '');
            saRestartInstance($instName);
            saAddAudit('crm_restart_instance', $instName, 'Instancia reiniciada en Evolution API');
            saJson(['ok' => true, 'message' => "Instancia {$instName} reiniciada."]);
            break;

        case 'crm_logout_instance':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $instName = (string)($input['instanceName'] ?? '');
            saLogoutInstance($instName);
            saAddAudit('crm_logout_instance', $instName, 'Sesión WhatsApp desconectada');
            saJson(['ok' => true, 'message' => "Sesión de {$instName} desconectada."]);
            break;

        case 'crm_delete_instance':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $instName = (string)($input['instanceName'] ?? '');
            saDeleteInstance($instName);
            saAddAudit('crm_delete_instance', $instName, 'Instancia eliminada de Evolution API');
            saJson(['ok' => true, 'message' => "Instancia {$instName} eliminada de Contabo."]);
            break;

        case 'crm_set_instance_proxy':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $instName = (string)($input['instanceName'] ?? '');
            $proxyId  = intval($input['proxy_id'] ?? 0);
            saSetInstanceProxy($instName, $proxyId);
            saAddAudit('crm_set_instance_proxy', $instName, $proxyId > 0 ? "Proxy #{$proxyId} asignado" : 'Proxy desactivado');
            saJson(['ok' => true, 'message' => $proxyId > 0 ? "Proxy asignado a {$instName}." : "Proxy desactivado en {$instName}."]);
            break;

        case 'crm_send_test':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $cfg = saLoadCrmConfig();
            $instName = trim((string)($input['instanceName'] ?? $cfg['master_instance']));
            $phone    = trim((string)($input['phone'] ?? $cfg['admin_alert_whatsapp']));
            $text     = (string)($input['text'] ?? '');
            saSendEvolutionTestMessage($instName, $phone, $text);
            saAddAudit('crm_send_test', $instName, "Mensaje de prueba enviado a {$phone}");
            saJson(['ok' => true, 'message' => "Mensaje de prueba enviado vía {$instName} a {$phone}."]);
            break;

        case 'crm_save_proxy':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $proxyId = saSaveProxy($input);
            saAddAudit('crm_save_proxy', "proxy#{$proxyId}", (string)($input['label'] ?? 'Proxy ISP'));
            saJson(['ok' => true, 'id' => $proxyId, 'proxies' => saListProxies(), 'message' => 'Proxy ISP guardado.']);
            break;

        case 'crm_delete_proxy':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $proxyId = intval($input['id'] ?? 0);
            saDeleteProxy($proxyId);
            saAddAudit('crm_delete_proxy', "proxy#{$proxyId}", 'Proxy eliminado del pool');
            saJson(['ok' => true, 'proxies' => saListProxies(), 'message' => 'Proxy eliminado.']);
            break;

        case 'crm_test_proxy':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $proxyId = intval($input['id'] ?? 0);
            $probe = saTestProxyConnectivity($proxyId);
            saJson([
                'ok'      => true,
                'probe'   => $probe,
                'message' => "Proxy {$probe['label']} OK hacia web.whatsapp.com (HTTP {$probe['http_code']} · {$probe['latency_ms']} ms).",
            ]);
            break;

        case 'crm_save_tenant':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            $saved = saSaveTenantCrm($domain, $input);
            saAddAudit('crm_save_tenant', $domain, "Tier: {$saved['crm_tier']} · Motor: {$saved['wa_engine']} · Instancia: " . ($saved['evolution_instance'] ?: '-'));
            saJson(['ok' => true, 'crm' => $saved, 'message' => "Configuración CRM de {$domain} guardada."]);
            break;

        case 'crm_provision_tenant':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            $res = saProvisionTenantCrm($domain, $input);
            saAddAudit('crm_provision_tenant', $domain, "Instancia {$res['crm']['evolution_instance']} aprovisionada ({$res['crm']['crm_tier']})");
            $msg = !empty($res['proxy_warning']) ? $res['proxy_warning'] : "Instancia {$res['crm']['evolution_instance']} lista y vinculada a {$domain}.";
            saJson(['ok' => true, 'result' => $res, 'message' => $msg]);
            break;

        case 'crm_run_monitor':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $notify = !empty($input['notify']);
            $res = saRunGlobalHealthMonitor($notify);
            saAddAudit('crm_run_monitor', 'all', "Chequeo {$res['total']} objetivos · {$res['failures']} alerta(s)");
            saJson(['ok' => true, 'monitor' => $res, 'monitors' => saGetLatestMonitors(50), 'message' => "Chequeo completado ({$res['total']} revisados, {$res['failures']} alertas)."]);
            break;

        case 'crm_save_external_app':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $res = saSaveExternalApp($input);
            $app = $res['app'];
            saAddAudit('crm_save_external_app', $app['evolution_instance'], "{$app['app_name']} (ID #{$app['id']})");
            $msg = !empty($res['warning'])
                ? "App \"{$app['app_name']}\" guardada con aviso: {$res['warning']}"
                : "App externa \"{$app['app_name']}\" guardada ({$app['evolution_instance']}).";
            saJson([
                'ok'            => true,
                'app'           => $app,
                'result'        => $res,
                'external_apps' => saListExternalApps(),
                'message'       => $msg,
            ]);
            break;

        case 'crm_toggle_external_app':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $id = intval($input['id'] ?? 0);
            $app = saToggleExternalAppStatus($id, (string)($input['status'] ?? ''));
            saAddAudit('crm_toggle_external_app', $app['evolution_instance'], "{$app['app_name']} -> {$app['status']}");
            saJson([
                'ok'            => true,
                'app'           => $app,
                'external_apps' => saListExternalApps(),
                'message'       => $app['status'] === 'active'
                    ? "Gateway activado para \"{$app['app_name']}\"."
                    : "Gateway suspendido para \"{$app['app_name']}\".",
            ]);
            break;

        case 'crm_rotate_external_key':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $id = intval($input['id'] ?? 0);
            $app = saRotateExternalAppKey($id);
            saAddAudit('crm_rotate_external_key', $app['evolution_instance'], "Gateway key rotada para {$app['app_name']}");
            saJson([
                'ok'            => true,
                'app'           => $app,
                'external_apps' => saListExternalApps(),
                'message'       => "Gateway API Key regenerada para \"{$app['app_name']}\".",
            ]);
            break;

        case 'crm_delete_external_app':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $id = intval($input['id'] ?? 0);
            $delInst = !empty($input['delete_instance']);
            $res = saDeleteExternalApp($id, $delInst);
            $app = $res['deleted'];
            saAddAudit('crm_delete_external_app', $app['evolution_instance'], ($delInst ? 'Eliminada app e instancia: ' : 'Desvinculada app: ') . $app['app_name']);
            $msg = !empty($res['evo_warning'])
                ? "App eliminada del panel, pero aviso en Contabo: {$res['evo_warning']}"
                : ($delInst ? "App \"{$app['app_name']}\" e instancia eliminadas." : "App \"{$app['app_name']}\" eliminada (instancia conservada en Contabo).");
            saJson([
                'ok'            => true,
                'external_apps' => saListExternalApps(),
                'message'       => $msg,
            ]);
            break;

        case 'crm_test_external_webhook':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $id = intval($input['id'] ?? 0);
            $probe = saTestExternalWebhook($id);
            saJson([
                'ok'      => true,
                'probe'   => $probe,
                'message' => "Webhook respondió HTTP {$probe['http_code']} en {$probe['latency_ms']} ms.",
            ]);
            break;

        case 'crm_grant_trial':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            $cnt = intval($input['count'] ?? 50);
            $usage = saGrantTenantTrialMsgs($domain, $cnt);
            saAddAudit('crm_grant_trial', $domain, "+{$cnt} mensajes IA de prueba otorgados");
            saJson(['ok' => true, 'usage' => $usage, 'message' => "+{$cnt} mensajes de prueba añadidos a {$domain}."]);
            break;

        case 'crm_topup_msgs':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            $cnt = intval($input['count'] ?? 1500);
            $usage = saTopupTenantAiMsgs($domain, $cnt);
            saAddAudit('crm_topup_msgs', $domain, "Recarga +{$cnt} mensajes IA mensuales");
            saJson(['ok' => true, 'usage' => $usage, 'message' => "Recargados +{$cnt} mensajes IA para {$domain}."]);
            break;

        case 'crm_emergency_pause':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            $usage = saEmergencyPauseTenantAi($domain);
            saAddAudit('crm_emergency_pause', $domain, 'Pausa de emergencia IA y campañas activada');
            saJson(['ok' => true, 'usage' => $usage, 'message' => "IA y campañas pausadas de emergencia en {$domain}."]);
            break;

        case 'crm_qa_bot':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $domain = saSanitizeDomain($input['domain'] ?? '');
            if (!$domain) saJson(['error' => 'Tienda no válida.'], 400);
            $res = saTestTenantQaBot($domain, (string)($input['message'] ?? ''));
            saJson(['ok' => true, 'qa' => $res]);
            break;

        case 'crm_cleanup_stale':
            saRequireAuth();
            if ($method !== 'POST') saJson(['error' => 'Método no permitido'], 405);
            saVerifyCsrf();
            $days = intval($input['days'] ?? 15);
            $cleaned = saCleanupStaleCrmInstances($days);
            saAddAudit('crm_cleanup_stale', 'evolution', 'Limpieza instancias inactivas >' . $days . 'd: ' . count($cleaned));
            saJson(['ok' => true, 'cleaned' => $cleaned, 'message' => count($cleaned) . " sesión(es) inactiva(s) desconectada(s) para liberar RAM."]);
            break;

        default:
            saJson(['error' => 'Acción desconocida.'], 404);
            break;
    }
} catch (Throwable $e) {
    saJson(['error' => $e->getMessage()], 500);
}
