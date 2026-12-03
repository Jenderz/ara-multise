<?php

/**
 * ARA SUPER-ADMIN — GESTIÓN DE TENANTS, MÉTRICAS CACHEADAS, SSO, STAFF Y BACKUPS
 */

function saSanitizeDomain($domain)
{
    $domain = strtolower(trim((string)$domain));
    $domain = preg_replace('/^www\./', '', $domain);
    if ($domain === '' || strpos($domain, '..') !== false || strpos($domain, '/') !== false || strpos($domain, '\\') !== false) {
        return null;
    }
    if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,120}$/', $domain)) {
        return null;
    }
    $path = SA_TENANTS_DIR . '/' . $domain;
    if (!is_dir($path)) {
        return null;
    }
    return $domain;
}

function saFormatBytes($bytes)
{
    $bytes = floatval($bytes);
    if ($bytes < 1024) return intval($bytes) . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    if ($bytes < 1073741824) return round($bytes / 1048576, 1) . ' MB';
    return round($bytes / 1073741824, 2) . ' GB';
}

function saGetDirSizeBytes($dir)
{
    if (!is_dir($dir)) return 0;
    if (function_exists('exec') && stripos(PHP_OS, 'WIN') === false) {
        $out = [];
        $code = 0;
        @exec('du -sbL ' . escapeshellarg($dir) . ' 2>/dev/null', $out, $code);
        if ($code === 0 && !empty($out[0]) && preg_match('/^(\d+)\s+/', $out[0], $m)) {
            return intval($m[1]);
        }
    }
    $size = 0;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS)
        );
        foreach ($it as $file) {
            if ($file->isFile()) $size += $file->getSize();
        }
    } catch (Throwable $e) {
        return 0;
    }
    return $size;
}

function saReadTenantDbConfigArray($tenantDir)
{
    $cfgFile = is_file($tenantDir . '/config.php')
        ? $tenantDir . '/config.php'
        : (is_file($tenantDir . '/lib/config.php') ? $tenantDir . '/lib/config.php' : null);

    if (!$cfgFile) {
        throw new RuntimeException('Falta archivo config.php');
    }

    $loader = static function ($file) {
        return include $file;
    };
    $cfg = $loader($cfgFile);

    if (!is_array($cfg) || empty($cfg['db'])) {
        // Fallback: intentar parsear config.php legado sin ejecutar funciones globales
        $src = @file_get_contents($cfgFile) ?: '';
        preg_match('/\$host\s*=\s*[\'"]([^\'"]*)[\'"]/', $src, $mh);
        preg_match('/\$db\s*=\s*[\'"]([^\'"]*)[\'"]/', $src, $md);
        preg_match('/\$user\s*=\s*[\'"]([^\'"]*)[\'"]/', $src, $mu);
        preg_match('/\$pass\s*=\s*[\'"]([^\'"]*)[\'"]/', $src, $mp);
        if (!empty($md[1]) && !empty($mu[1])) {
            return [
                'host'    => $mh[1] ?? 'localhost',
                'db'      => $md[1],
                'user'    => $mu[1],
                'pass'    => $mp[1] ?? '',
                'charset' => 'utf8mb4',
            ];
        }
        throw new RuntimeException('Formato de config.php no compatible');
    }

    return [
        'host'    => $cfg['host'] ?? '127.0.0.1',
        'db'      => $cfg['db'],
        'user'    => $cfg['user'] ?? 'root',
        'pass'    => $cfg['pass'] ?? '',
        'charset' => $cfg['charset'] ?? 'utf8mb4',
    ];
}

function saConnectTenantDb($tenantDir)
{
    $cfg = saReadTenantDbConfigArray($tenantDir);
    $dsn = "mysql:host={$cfg['host']};dbname={$cfg['db']};charset={$cfg['charset']}";
    return new PDO($dsn, $cfg['user'], $cfg['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 2,
    ]);
}

function saGetTargetSchemaVersion()
{
    $schemaFile = SA_CORE_DIR . '/current/lib/schema.php';
    if (is_file($schemaFile)) {
        $content = @file_get_contents($schemaFile);
        if ($content && preg_match("/define\(\s*'ARA_SCHEMA_VERSION'\s*,\s*(\d+)\s*\)/", $content, $m)) {
            return intval($m[1]);
        }
    }
    return 15;
}

function saCollectSingleTenantMetrics($domain)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) {
        throw new RuntimeException('Tienda no encontrada.');
    }
    $tDir = SA_TENANTS_DIR . '/' . $clean;
    $todayStartMs = strtotime(date('Y-m-d 00:00:00')) * 1000;
    $monthStartMs = strtotime(date('Y-m-01 00:00:00')) * 1000;

    $uploadsBytes = saGetDirSizeBytes($tDir . '/uploads');
    $schemaLock   = $tDir . '/.schema_version';
    $schemaVer    = is_file($schemaLock) ? intval(@file_get_contents($schemaLock)) : 0;

    $metrics = [
        'storeName'       => $clean,
        'dbOk'            => false,
        'dbError'         => '',
        'schemaVersion'   => $schemaVer,
        'productsCount'   => 0,
        'ordersTotal'     => 0,
        'ordersToday'     => 0,
        'monthRevenue'    => 0.0,
        'lastOrderAt'     => null,
        'branchesCount'   => 0,
        'customersCount'  => 0,
        'pushSubscribers' => 0,
        'staffCount'      => 0,
        'uploadsBytes'    => $uploadsBytes,
        'plugins'         => [
            'jewelry'  => false,
            'crm'      => false,
            'credits'  => false,
            'planTier' => 'multi',
        ],
        'ssl'             => [
            'exists'    => false,
            'valid_to'  => '',
            'days_left' => null,
        ],
    ];

    try {
        $pdo = saConnectTenantDb($tDir);
        $metrics['dbOk'] = true;

        $stRows = $pdo->query("SELECT `setting_key`, `setting_value` FROM `settings` WHERE `setting_key` IN ('storeName', 'plugin_jewelry_enabled', 'plugin_crm_enabled', 'plugin_credits_enabled', 'planTier', 'users')")->fetchAll();
        foreach ($stRows as $sr) {
            $k = $sr['setting_key'];
            $v = (string)$sr['setting_value'];
            if ($k === 'storeName' && trim($v) !== '') {
                $metrics['storeName'] = trim($v);
            } elseif ($k === 'plugin_jewelry_enabled') {
                $lv = strtolower(trim($v));
                $metrics['plugins']['jewelry'] = ($lv === 'true' || $lv === '1');
            } elseif ($k === 'plugin_crm_enabled') {
                $lv = strtolower(trim($v));
                $metrics['plugins']['crm'] = ($lv === 'true' || $lv === '1');
            } elseif ($k === 'plugin_credits_enabled') {
                $lv = strtolower(trim($v));
                $metrics['plugins']['credits'] = ($lv === 'true' || $lv === '1');
            } elseif ($k === 'planTier') {
                $cleanTier = trim(str_replace('"', '', $v));
                $metrics['plugins']['planTier'] = ($cleanTier === 'single') ? 'single' : 'multi';
            } elseif ($k === 'users') {
                $uArr = json_decode($v, true);
                if (is_array($uArr)) $metrics['staffCount'] = count($uArr);
            }
        }

        $metrics['productsCount'] = intval($pdo->query("SELECT COUNT(*) FROM `products`")->fetchColumn() ?: 0);

        $ordAgg = $pdo->prepare("
            SELECT
                COUNT(*) AS total_orders,
                COALESCE(SUM(CASE WHEN `date` >= :today THEN 1 ELSE 0 END), 0) AS today_orders,
                COALESCE(SUM(CASE WHEN `date` >= :month AND LOWER(COALESCE(`status`, '')) NOT IN ('cancelled', 'canceled', 'anulado') THEN `total` ELSE 0 END), 0) AS month_rev,
                MAX(`date`) AS last_order
            FROM `orders`
        ");
        $ordAgg->execute([':today' => $todayStartMs, ':month' => $monthStartMs]);
        $oRow = $ordAgg->fetch();
        if ($oRow) {
            $metrics['ordersTotal']  = intval($oRow['total_orders'] ?? 0);
            $metrics['ordersToday']  = intval($oRow['today_orders'] ?? 0);
            $metrics['monthRevenue'] = round(floatval($oRow['month_rev'] ?? 0), 2);
            if (!empty($oRow['last_order'])) {
                $rawLast = intval($oRow['last_order']);
                $ts = $rawLast > 9999999999 ? intval($rawLast / 1000) : $rawLast;
                $metrics['lastOrderAt'] = date('Y-m-d H:i', $ts);
            }
        }

        try {
            $metrics['branchesCount'] = intval($pdo->query("SELECT COUNT(*) FROM `branches` WHERE `is_active` = 1")->fetchColumn() ?: 0);
        } catch (Throwable $e) {}
        try {
            $metrics['customersCount'] = intval($pdo->query("SELECT COUNT(*) FROM `customers`")->fetchColumn() ?: 0);
        } catch (Throwable $e) {}
        try {
            $metrics['pushSubscribers'] = intval($pdo->query("SELECT COUNT(*) FROM `push_subscriptions`")->fetchColumn() ?: 0);
        } catch (Throwable $e) {}
        try {
            if ($pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn()) {
                $crmRow = $pdo->query("SELECT `evolution_status`, `ai_monthly_msg_used`, `ai_monthly_msg_limit`, `ai_trial_msgs_left`, `ai_current_spend_usd` FROM `crm_settings` WHERE `id` = 1 LIMIT 1")->fetch();
                if ($crmRow) {
                    $metrics['crmLive'] = [
                        'evolution_status'     => (string)$crmRow['evolution_status'],
                        'ai_monthly_msg_used'  => intval($crmRow['ai_monthly_msg_used']),
                        'ai_monthly_msg_limit' => intval($crmRow['ai_monthly_msg_limit']),
                        'ai_trial_msgs_left'   => intval($crmRow['ai_trial_msgs_left']),
                        'ai_current_spend_usd' => round(floatval($crmRow['ai_current_spend_usd']), 2),
                    ];
                }
            }
        } catch (Throwable $e) {}
    } catch (Throwable $e) {
        $metrics['dbOk'] = false;
        // Mensaje técnico acotado sin filtrar contraseñas
        $msg = preg_replace('/using password:.*$/i', 'credenciales rechazadas', $e->getMessage());
        $metrics['dbError'] = substr($msg, 0, 140);
    }

    // Obtener estado SSL vía wrapper privilegiado
    [$sslOk, , $sslData] = saRunPrivileged('ssl-info', [$clean]);
    if ($sslOk && is_array($sslData)) {
        $metrics['ssl'] = [
            'exists'    => !empty($sslData['exists']),
            'valid_to'  => (string)($sslData['valid_to'] ?? ''),
            'days_left' => isset($sslData['days_left']) ? intval($sslData['days_left']) : null,
        ];
    }

    saSaveCachedMetrics($clean, $metrics);
    $metrics['_cached_at'] = time();
    return $metrics;
}

function saListTenants($forceRefresh = false, $cacheTtl = 300)
{
    $targetSchema = saGetTargetSchemaVersion();
    $metaMap      = saGetAllMeta();
    $crmMap       = function_exists('saGetAllTenantCrmMeta') ? saGetAllTenantCrmMeta() : [];
    $cacheMap     = saGetAllCachedMetrics();
    $tenants      = [];
    $now          = time();

    if (!is_dir(SA_TENANTS_DIR)) return $tenants;
    $entries = @scandir(SA_TENANTS_DIR);
    if ($entries === false) return $tenants;

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') continue;
        $tDir = SA_TENANTS_DIR . '/' . $entry;
        if (!is_dir($tDir)) continue;
        if (!is_file($tDir . '/config.php') && !is_file($tDir . '/lib/config.php')) continue;

        $cached = $cacheMap[$entry] ?? null;
        $isStale = $forceRefresh || !$cached || (($now - intval($cached['_cached_at'] ?? 0)) > $cacheTtl);
        $metrics = $isStale ? saCollectSingleTenantMetrics($entry) : $cached;

        $meta = $metaMap[$entry] ?? saGetMeta($entry);

        $daysUntilDue = null;
        if (!empty($meta['next_billing_date'])) {
            $dueTs = strtotime($meta['next_billing_date'] . ' 00:00:00');
            if ($dueTs !== false) {
                $todayTs = strtotime(date('Y-m-d 00:00:00'));
                $daysUntilDue = intval(round(($dueTs - $todayTs) / 86400));
            }
        }

        // Estado vivo de suspensión y lock de esquema (lecturas instantáneas de disco)
        $suspendFile = $tDir . '/.suspended.json';
        $suspended = false;
        $suspendReason = '';
        $suspendContact = '';
        if (is_file($suspendFile)) {
            $sData = @json_decode(@file_get_contents($suspendFile), true);
            if (!empty($sData['suspended'])) {
                $suspended = true;
                $suspendReason = (string)($sData['reason'] ?? '');
                $suspendContact = (string)($sData['contact'] ?? '');
            }
        }
        $schemaLock = $tDir . '/.schema_version';
        $liveSchema = is_file($schemaLock) ? intval(@file_get_contents($schemaLock)) : intval($metrics['schemaVersion'] ?? 0);

        $tenants[] = [
            'domain'              => $entry,
            'storeName'           => $metrics['storeName'] ?? $entry,
            'dbOk'                => !empty($metrics['dbOk']),
            'dbError'             => (string)($metrics['dbError'] ?? ''),
            'schemaVersion'       => $liveSchema,
            'targetSchemaVersion' => $targetSchema,
            'productsCount'       => intval($metrics['productsCount'] ?? 0),
            'ordersTotal'         => intval($metrics['ordersTotal'] ?? 0),
            'ordersToday'         => intval($metrics['ordersToday'] ?? 0),
            'monthRevenue'        => round(floatval($metrics['monthRevenue'] ?? 0), 2),
            'lastOrderAt'         => $metrics['lastOrderAt'] ?? null,
            'branchesCount'       => intval($metrics['branchesCount'] ?? 0),
            'customersCount'      => intval($metrics['customersCount'] ?? 0),
            'pushSubscribers'     => intval($metrics['pushSubscribers'] ?? 0),
            'staffCount'          => intval($metrics['staffCount'] ?? 0),
            'uploadsBytes'        => intval($metrics['uploadsBytes'] ?? 0),
            'uploadsFormatted'    => saFormatBytes($metrics['uploadsBytes'] ?? 0),
            'cachedAt'            => intval($metrics['_cached_at'] ?? $now),
            'suspended'           => $suspended,
            'suspendReason'       => $suspendReason,
            'suspendContact'      => $suspendContact,
            'ssl'                 => $metrics['ssl'] ?? ['exists' => false, 'valid_to' => '', 'days_left' => null],
            'plugins'             => [
                'jewelry'  => !empty($metrics['plugins']['jewelry']),
                'credits'  => !empty($metrics['plugins']['credits']),
                'crm'      => isset($crmMap[$entry])
                    ? (($crmMap[$entry]['crm_tier'] ?? 'off') !== 'off')
                    : !empty($metrics['plugins']['crm']),
                'planTier' => ($metrics['plugins']['planTier'] ?? 'multi') === 'single' ? 'single' : 'multi',
            ],
            'meta'                => [
                'plan'              => (string)($meta['plan'] ?? 'Básico'),
                'monthly_price'     => floatval($meta['monthly_price'] ?? 0),
                'billing_cycle'     => (string)($meta['billing_cycle'] ?? 'monthly'),
                'next_billing_date' => (string)($meta['next_billing_date'] ?? ''),
                'days_until_due'    => $daysUntilDue,
                'grace_days'        => intval($meta['grace_days'] ?? 5),
                'auto_suspend'      => !empty($meta['auto_suspend']),
                'owner_name'        => (string)($meta['owner_name'] ?? ''),
                'owner_phone'       => (string)($meta['owner_phone'] ?? ''),
                'notes'             => (string)($meta['notes'] ?? ''),
            ],
            'crm'                 => array_merge(
                $crmMap[$entry] ?? (function_exists('saDefaultTenantCrm') ? saDefaultTenantCrm($entry) : [
                    'crm_tier' => 'off', 'wa_engine' => 'baileys', 'evolution_instance' => '', 'proxy_id' => 0,
                    'ai_monthly_msg_limit' => 1500, 'ai_monthly_limit_usd' => 3.0, 'campaigns_enabled' => false, 'campaign_daily_limit' => 100,
                ]),
                is_array($metrics['crmLive'] ?? null) ? $metrics['crmLive'] : []
            ),
        ];
    }

    usort($tenants, fn($a, $b) => strcmp($a['domain'], $b['domain']));
    return $tenants;
}

function saSetSuspended($domain, $suspended, $reason = '', $contact = '')
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');
    $file = SA_TENANTS_DIR . '/' . $clean . '/.suspended.json';

    if ($suspended) {
        $payload = [
            'suspended' => true,
            'reason'    => trim((string)$reason) ?: 'Esta tienda se encuentra temporalmente suspendida por facturación o mantenimiento.',
            'contact'   => trim((string)$contact),
            'updatedAt' => date('Y-m-d H:i:s'),
        ];
        if (@file_put_contents($file, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false) {
            throw new RuntimeException('No se pudo escribir el estado de suspensión.');
        }
        @chmod($file, 0644);
    } else {
        if (is_file($file) && !@unlink($file)) {
            throw new RuntimeException('No se pudo eliminar el bloqueo de suspensión.');
        }
    }

    // Si el tenant ya cuenta con crm_settings en MySQL, pausar/restaurar IA + sub-key OpenRouter sin borrar su QR
    try {
        $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
        if ($pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn()) {
            $keyRow = $pdo->query("SELECT `openrouter_key_id`, `ai_monthly_limit_usd` FROM `crm_settings` WHERE `id` = 1 LIMIT 1")->fetch();
            $orKeyId = trim((string)($keyRow['openrouter_key_id'] ?? ''));
            if ($suspended) {
                $pdo->exec("UPDATE `crm_settings` SET `mode` = 'off' WHERE `id` = 1");
                if ($orKeyId !== '' && function_exists('saUpdateOpenRouterSubkey')) {
                    saUpdateOpenRouterSubkey($orKeyId, 0, true);
                }
            } else {
                $crmMeta = function_exists('saGetTenantCrm') ? saGetTenantCrm($clean) : null;
                $restoreMode = ($crmMeta && ($crmMeta['crm_tier'] ?? 'off') === 'ai') ? 'auto' : (($crmMeta && ($crmMeta['crm_tier'] ?? 'off') === 'whatsapp') ? 'notify' : 'off');
                $pdo->prepare("UPDATE `crm_settings` SET `mode` = ? WHERE `id` = 1")->execute([$restoreMode]);
                if ($orKeyId !== '' && function_exists('saUpdateOpenRouterSubkey')) {
                    $usdLim = floatval($crmMeta['ai_monthly_limit_usd'] ?? ($keyRow['ai_monthly_limit_usd'] ?? 3.00));
                    $keepDisabled = ($restoreMode === 'off');
                    saUpdateOpenRouterSubkey($orKeyId, $keepDisabled ? 0 : $usdLim, $keepDisabled);
                }
            }
        }
    } catch (Throwable $ignored) {
    }
}

function saUpdateTenantCapabilities($domain, $plugins)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
    $stmt = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)");

    if (array_key_exists('jewelry', $plugins)) {
        $stmt->execute(['plugin_jewelry_enabled', !empty($plugins['jewelry']) ? 'true' : 'false']);
    }
    if (array_key_exists('credits', $plugins)) {
        $stmt->execute(['plugin_credits_enabled', !empty($plugins['credits']) ? 'true' : 'false']);
    }
    if (array_key_exists('planTier', $plugins)) {
        $tier = ($plugins['planTier'] === 'single') ? 'single' : 'multi';
        $stmt->execute(['planTier', $tier]);
    }
    if (array_key_exists('crm', $plugins)) {
        $crmOn = !empty($plugins['crm']);
        $stmt->execute(['plugin_crm_enabled', $crmOn ? 'true' : 'false']);
        if (function_exists('saSaveTenantCrm')) {
            $curCrm = function_exists('saGetTenantCrm') ? saGetTenantCrm($clean) : ['crm_tier' => 'off'];
            $reqTier = strtolower(trim((string)($plugins['crmTier'] ?? '')));
            if (!in_array($reqTier, ['whatsapp', 'ai'], true)) {
                $reqTier = ($curCrm['crm_tier'] ?? '') === 'ai' ? 'ai' : 'whatsapp';
            }
            saSaveTenantCrm($clean, [
                'crm_tier' => $crmOn ? $reqTier : 'off',
            ]);
        }
    }
    saCollectSingleTenantMetrics($clean);
}

function saGetTenantUsers($domain)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
    $raw = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'users' LIMIT 1")->fetchColumn();
    $users = is_string($raw) ? json_decode($raw, true) : [];
    if (!is_array($users)) $users = [];

    $safe = [];
    foreach ($users as $u) {
        if (!is_array($u)) continue;
        $safe[] = [
            'id'       => (string)($u['id'] ?? ''),
            'username' => (string)($u['username'] ?? ''),
            'name'     => (string)($u['name'] ?? ''),
            'role'     => (string)($u['role'] ?? 'seller'),
            'active'   => !isset($u['active']) || !empty($u['active']),
        ];
    }
    return $safe;
}

function saResetTenantAdminPassword($domain, $username, $newPassword)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');
    $username = trim((string)$username) ?: 'admin';
    if (strlen((string)$newPassword) < 6) {
        throw new RuntimeException('La contraseña debe tener al menos 6 caracteres.');
    }

    $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
    $hash = hash('sha256', (string)$newPassword);

    $raw = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'users' LIMIT 1")->fetchColumn();
    $users = is_string($raw) ? json_decode($raw, true) : [];
    if (!is_array($users)) $users = [];

    $updated = false;
    foreach ($users as &$u) {
        if (strtolower(trim((string)($u['username'] ?? ''))) === strtolower($username)) {
            $u['password'] = $hash;
            $u['active']   = true;
            $updated = true;
            break;
        }
    }
    unset($u);

    if (!$updated && strtolower($username) === 'admin') {
        $users[] = [
            'id'               => 'admin-main',
            'username'         => 'admin',
            'name'             => 'Administrador',
            'password'         => $hash,
            'role'             => 'admin',
            'active'           => true,
            'permissions'      => ['all'],
            'assignedBranchId' => 0,
        ];
        $updated = true;
    }

    if (!$updated) {
        throw new RuntimeException("No se encontró el usuario '{$username}' en {$clean}.");
    }

    $stmt = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)");
    $stmt->execute(['users', json_encode($users, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    if (strtolower($username) === 'admin') {
        $stmt->execute(['adminPassword', $hash]);
    }
}

function saCreateSsoTicket($domain, $actor = 'admin')
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $ticket = bin2hex(random_bytes(32));
    $file   = SA_TENANTS_DIR . '/' . $clean . '/.sso_' . $ticket . '.json';
    $payload = [
        'actor'      => $actor,
        'created_at' => time(),
        'exp'        => time() + 60,
    ];
    if (@file_put_contents($file, json_encode($payload)) === false) {
        throw new RuntimeException('No se pudo crear el ticket SSO en el directorio del cliente.');
    }
    @chmod($file, 0640);
    return "https://{$clean}/api.php?action=sso_exchange&ticket={$ticket}";
}

function saStreamTenantBackup($domain)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $cfg = saReadTenantDbConfigArray(SA_TENANTS_DIR . '/' . $clean);
    $filename = preg_replace('/[^a-z0-9.-]/', '_', $clean) . '_' . date('Ymd_Hi') . '.sql.gz';

    $cmd = sprintf(
        'mysqldump --single-transaction --quick --no-tablespaces --host=%s --user=%s %s | gzip -c',
        escapeshellarg($cfg['host']),
        escapeshellarg($cfg['user']),
        escapeshellarg($cfg['db'])
    );

    $env = [
        'PATH'      => '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
        'MYSQL_PWD' => (string)$cfg['pass'],
    ];

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($cmd, $descriptors, $pipes, null, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('No se pudo iniciar mysqldump.');
    }
    fclose($pipes[0]);

    if (ob_get_length()) ob_end_clean();
    header('Content-Type: application/gzip');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('X-Content-Type-Options: nosniff');

    while (!feof($pipes[1])) {
        $chunk = fread($pipes[1], 65536);
        if ($chunk !== false && $chunk !== '') {
            echo $chunk;
            flush();
        }
    }
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);

    if ($exitCode !== 0 && $stderr) {
        error_log("[SuperAdmin Backup Error {$clean}] {$stderr}");
    }
    exit;
}

function saCheckTenantHealth($domain)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $probe = static function ($url, $headers = []) use ($clean) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 5,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_RESOLVE        => ["{$clean}:443:127.0.0.1"],
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $t0 = microtime(true);
        curl_exec($ch);
        $ms   = intval(round((microtime(true) - $t0) * 1000));
        $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        $err  = curl_error($ch);
        curl_close($ch);
        return ['http_code' => $code, 'latency_ms' => $ms, 'error' => $err];
    };

    $home = $probe("https://{$clean}/");
    $api  = $probe("https://{$clean}/api.php?action=server_time", ['X-App-Token: AraEcom_v5_Secure']);
    [$sslOk, , $sslData] = saRunPrivileged('ssl-info', [$clean]);

    return [
        'domain' => $clean,
        'home'   => $home,
        'api'    => $api,
        'ssl'    => ($sslOk && is_array($sslData)) ? $sslData : ['exists' => false],
        'checked_at' => date('Y-m-d H:i:s'),
    ];
}

function saClearTenantCache($domain)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $cacheRoot = SA_TENANTS_DIR . '/' . $clean . '/cache';
    $deleted = 0;
    foreach (['seo', 'sitemaps', 'favicons'] as $sub) {
        $dir = $cacheRoot . '/' . $sub;
        if (!is_dir($dir)) continue;
        $files = @scandir($dir);
        if (!$files) continue;
        foreach ($files as $f) {
            if ($f === '.' || $f === '..' || $f === '.htaccess') continue;
            $full = $dir . '/' . $f;
            if (is_file($full) && @unlink($full)) $deleted++;
        }
    }
    return $deleted;
}

function saRunCoreTask($task, $onlyDomain = '')
{
    if (!in_array($task, ['migrate', 'cron', 'status'], true)) {
        throw new RuntimeException('Tarea no permitida.');
    }
    $script = SA_CORE_DIR . '/current/cli/run_all_tenants.php';
    if (!is_file($script)) {
        throw new RuntimeException('No se encontró run_all_tenants.php en el núcleo.');
    }

    $cmd = escapeshellarg(SA_PHP_BIN) . ' ' . escapeshellarg($script)
        . ' --task=' . escapeshellarg($task)
        . ' --tenants-dir=' . escapeshellarg(SA_TENANTS_DIR);

    if ($onlyDomain !== '') {
        $clean = saSanitizeDomain($onlyDomain);
        if (!$clean) throw new RuntimeException('Tienda no válida.');
        $cmd .= ' --only=' . escapeshellarg($clean);
    }

    $out = [];
    $code = 0;
    @exec($cmd . ' 2>&1', $out, $code);
    return [$code === 0, trim(implode("\n", $out))];
}

function saReadReleaseMetadata($relPath, $relId)
{
    $metaFile = $relPath . '/lib/release.json';
    $meta = [];
    if (is_file($metaFile) && is_readable($metaFile)) {
        $decoded = @json_decode(@file_get_contents($metaFile), true);
        if (is_array($decoded)) $meta = $decoded;
    }

    $appVersion = trim((string)($meta['appVersion'] ?? ''));
    $schemaVer  = !empty($meta['schemaVersion']) ? intval($meta['schemaVersion']) : 0;
    $summary    = trim((string)($meta['summary'] ?? ''));
    $gitCommit  = trim((string)($meta['gitCommit'] ?? ''));
    $bundle     = trim((string)($meta['adminBundle'] ?? ''));

    if ($schemaVer <= 0 && is_file($relPath . '/lib/schema.php')) {
        $sc = @file_get_contents($relPath . '/lib/schema.php');
        if ($sc && preg_match("/define\(\s*'ARA_SCHEMA_VERSION'\s*,\s*(\d+)\s*\)/", $sc, $m)) {
            $schemaVer = intval($m[1]);
        }
    }

    if ($bundle === '') {
        $adm = glob($relPath . '/assets/Admin-*.js') ?: [];
        if (!empty($adm)) {
            $bundle = basename($adm[0]);
        } else {
            $idx = glob($relPath . '/assets/index-*.js') ?: [];
            if (!empty($idx)) $bundle = basename($idx[0]);
        }
    }

    if ($appVersion === '') {
        $scanFiles = array_merge(
            glob($relPath . '/assets/Admin-*.js') ?: [],
            glob($relPath . '/assets/index-*.js') ?: []
        );
        foreach ($scanFiles as $sf) {
            $content = @file_get_contents($sf);
            if (!$content) continue;
            if (preg_match('/Notas de la versi[oó]n ARA v([0-9]+\.[0-9]+(?:\.[0-9]+)?)/u', $content, $vm)) {
                $appVersion = $vm[1];
                break;
            }
            if (preg_match('/\bARA v([0-9]+\.[0-9]+(?:\.[0-9]+)?)\b/', $content, $vm)) {
                $appVersion = $vm[1];
                break;
            }
        }
    }

    if ($summary === '') {
        $hasAnalytics = is_file($relPath . '/lib/analytics.php');
        if ($hasAnalytics || strpos($appVersion, '2.3') === 0) {
            $summary = 'Estadísticas BI avanzadas, vista 1 año y corrección de borrado en inventario.';
        } elseif (strpos($appVersion, '2.2') === 0) {
            $summary = 'Blindaje de inventario, auditoría Kardex, variantes aditivas y bloqueo optimista.';
        } else {
            $summary = 'Build compilado del núcleo compartido.';
        }
    }

    $sizeBytes = saGetDirSizeBytes($relPath);
    $mtimeTs   = @filemtime($relPath) ?: time();
    $deployedAt = trim((string)($meta['deployedAt'] ?? ''));
    if ($deployedAt === '' && preg_match('/^(\d{4})(\d{2})(\d{2})_(\d{2})(\d{2})(\d{2})$/', $relId, $dm)) {
        $deployedAt = "{$dm[1]}-{$dm[2]}-{$dm[3]} {$dm[4]}:{$dm[5]}";
    }

    return [
        'appVersion'    => $appVersion !== '' ? $appVersion : 'desconocida',
        'schemaVersion' => $schemaVer > 0 ? $schemaVer : 14,
        'summary'       => $summary,
        'gitCommit'     => $gitCommit,
        'bundle'        => $bundle,
        'sizeBytes'     => $sizeBytes,
        'sizeFormatted' => saFormatBytes($sizeBytes),
        'mtime'         => $deployedAt !== '' ? substr($deployedAt, 0, 16) : date('Y-m-d H:i', $mtimeTs),
        'hasAnalytics'  => is_file($relPath . '/lib/analytics.php'),
    ];
}

function saGetSystemStats()
{
    $currentLink = SA_CORE_DIR . '/current';
    $currentRelease = is_link($currentLink) ? basename((string)@readlink($currentLink)) : 'N/A';

    $releases = [];
    $currentMeta = null;
    $relDir = SA_CORE_DIR . '/releases';
    if (is_dir($relDir)) {
        $dirs = @scandir($relDir);
        if ($dirs) {
            foreach ($dirs as $d) {
                if ($d === '.' || $d === '..') continue;
                $full = $relDir . '/' . $d;
                if (is_dir($full)) {
                    $rm = saReadReleaseMetadata($full, $d);
                    $isCur = ($d === $currentRelease);
                    $item = [
                        'id'            => $d,
                        'isCurrent'     => $isCur,
                        'mtime'         => $rm['mtime'],
                        'appVersion'    => $rm['appVersion'],
                        'schemaVersion' => $rm['schemaVersion'],
                        'summary'       => $rm['summary'],
                        'gitCommit'     => $rm['gitCommit'],
                        'bundle'        => $rm['bundle'],
                        'sizeFormatted' => $rm['sizeFormatted'],
                    ];
                    $releases[] = $item;
                    if ($isCur) $currentMeta = $item;
                }
            }
            usort($releases, fn($a, $b) => strcmp($b['id'], $a['id']));
        }
    }

    $diskTotal = @disk_total_space(SA_BASE_DIR) ?: 0;
    $diskFree  = @disk_free_space(SA_BASE_DIR) ?: 0;
    $diskUsed  = max(0, $diskTotal - $diskFree);
    $diskPct   = $diskTotal > 0 ? round(($diskUsed / $diskTotal) * 100, 1) : 0;

    $memTotalKb = 0;
    $memAvailKb = 0;
    if (is_readable('/proc/meminfo')) {
        $memInfo = @file_get_contents('/proc/meminfo');
        if ($memInfo && preg_match('/MemTotal:\s+(\d+)\s+kB/', $memInfo, $m1)) $memTotalKb = intval($m1[1]);
        if ($memInfo && preg_match('/MemAvailable:\s+(\d+)\s+kB/', $memInfo, $m2)) $memAvailKb = intval($m2[1]);
    }
    $memTotalBytes = $memTotalKb * 1024;
    $memAvailBytes = $memAvailKb * 1024;
    $memUsedBytes  = max(0, $memTotalBytes - $memAvailBytes);
    $memPct        = $memTotalBytes > 0 ? round(($memUsedBytes / $memTotalBytes) * 100, 1) : 0;

    return [
        'currentRelease'    => $currentRelease,
        'currentAppVersion' => $currentMeta['appVersion'] ?? 'N/A',
        'currentMeta'       => $currentMeta,
        'releases'          => $releases,
        'schemaVersion'     => saGetTargetSchemaVersion(),
        'phpVersion'     => PHP_VERSION,
        'serverTime'     => date('Y-m-d H:i:s'),
        'timezone'       => date_default_timezone_get(),
        'disk'           => [
            'total'   => saFormatBytes($diskTotal),
            'used'    => saFormatBytes($diskUsed),
            'free'    => saFormatBytes($diskFree),
            'percent' => $diskPct,
        ],
        'memory'         => [
            'total'   => saFormatBytes($memTotalBytes),
            'used'    => saFormatBytes($memUsedBytes),
            'free'    => saFormatBytes($memAvailBytes),
            'percent' => $memPct,
        ],
    ];
}

function saTailLog($type, $lines = 120)
{
    $map = [
        'php'  => SA_LOGS_DIR . '/php/error.log',
        'cron' => SA_LOGS_DIR . '/cron.log',
    ];
    if (!isset($map[$type])) {
        throw new RuntimeException('Tipo de log inválido.');
    }
    $file = $map[$type];
    if (!is_file($file) || !is_readable($file)) {
        return "El archivo de log aún no existe o está vacío ({$file}).";
    }
    $all = @file($file, FILE_IGNORE_NEW_LINES);
    if (!is_array($all) || empty($all)) {
        return 'Sin registros.';
    }
    return implode("\n", array_slice($all, -abs(intval($lines))));
}
