<?php

/**
 * ARA SUPER-ADMIN — ALMACÉN SQLITE EN MODO WAL
 * Tablas: tenant_meta, billing_payments, tenant_metrics_cache, audit_log
 */

function saGetMetaPdo()
{
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $dir = dirname(SA_META_DB);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }

    $pdo = new PDO('sqlite:' . SA_META_DB);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA busy_timeout = 5000;');
    $pdo->exec('PRAGMA synchronous = NORMAL;');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tenant_meta (
            domain TEXT PRIMARY KEY,
            plan TEXT NOT NULL DEFAULT 'Básico',
            monthly_price REAL NOT NULL DEFAULT 0,
            billing_cycle TEXT NOT NULL DEFAULT 'monthly',
            next_billing_date TEXT NOT NULL DEFAULT '',
            grace_days INTEGER NOT NULL DEFAULT 5,
            auto_suspend INTEGER NOT NULL DEFAULT 0,
            owner_name TEXT NOT NULL DEFAULT '',
            owner_phone TEXT NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '',
            updated_at TEXT NOT NULL DEFAULT ''
        )
    ");

    // Migración incremental sobre tablas existentes
    $existingCols = [];
    foreach ($pdo->query("PRAGMA table_info(tenant_meta)") as $col) {
        $existingCols[$col['name']] = true;
    }
    if (!isset($existingCols['billing_cycle'])) {
        $pdo->exec("ALTER TABLE tenant_meta ADD COLUMN billing_cycle TEXT NOT NULL DEFAULT 'monthly'");
    }
    if (!isset($existingCols['grace_days'])) {
        $pdo->exec("ALTER TABLE tenant_meta ADD COLUMN grace_days INTEGER NOT NULL DEFAULT 5");
    }
    if (!isset($existingCols['auto_suspend'])) {
        $pdo->exec("ALTER TABLE tenant_meta ADD COLUMN auto_suspend INTEGER NOT NULL DEFAULT 0");
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS billing_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            domain TEXT NOT NULL,
            amount REAL NOT NULL DEFAULT 0,
            method TEXT NOT NULL DEFAULT 'Transferencia',
            reference TEXT NOT NULL DEFAULT '',
            period_months INTEGER NOT NULL DEFAULT 1,
            paid_at TEXT NOT NULL,
            next_due_after TEXT NOT NULL DEFAULT '',
            actor TEXT NOT NULL DEFAULT 'admin'
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_bp_domain ON billing_payments(domain)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_bp_paid_at ON billing_payments(paid_at)");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tenant_metrics_cache (
            domain TEXT PRIMARY KEY,
            payload_json TEXT NOT NULL,
            cached_at INTEGER NOT NULL
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS audit_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor TEXT NOT NULL,
            action TEXT NOT NULL,
            target TEXT NOT NULL DEFAULT '',
            details TEXT NOT NULL DEFAULT '',
            ip TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at)");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS crm_proxies (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            label TEXT NOT NULL,
            protocol TEXT NOT NULL DEFAULT 'socks5',
            host TEXT NOT NULL,
            port INTEGER NOT NULL,
            username TEXT NOT NULL DEFAULT '',
            password TEXT NOT NULL DEFAULT '',
            notes TEXT NOT NULL DEFAULT '',
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tenant_crm_meta (
            domain TEXT PRIMARY KEY,
            crm_tier TEXT NOT NULL DEFAULT 'off',
            wa_engine TEXT NOT NULL DEFAULT 'baileys',
            evolution_instance TEXT NOT NULL DEFAULT '',
            proxy_id INTEGER NOT NULL DEFAULT 0,
            ai_monthly_msg_limit INTEGER NOT NULL DEFAULT 1500,
            ai_monthly_limit_usd REAL NOT NULL DEFAULT 3.00,
            campaigns_enabled INTEGER NOT NULL DEFAULT 0,
            campaign_daily_limit INTEGER NOT NULL DEFAULT 100,
            updated_at TEXT NOT NULL DEFAULT ''
        )
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS sa_monitor_checks (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            target TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'up',
            http_code INTEGER NOT NULL DEFAULT 0,
            latency_ms INTEGER NOT NULL DEFAULT 0,
            ssl_days INTEGER DEFAULT NULL,
            message TEXT NOT NULL DEFAULT '',
            source TEXT NOT NULL DEFAULT 'superadmin',
            checked_at TEXT NOT NULL
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_monitor_checked ON sa_monitor_checks(checked_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_monitor_target ON sa_monitor_checks(target)");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS crm_external_apps (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            app_name TEXT NOT NULL,
            evolution_instance TEXT UNIQUE NOT NULL,
            gateway_key TEXT UNIQUE NOT NULL,
            webhook_url TEXT NOT NULL DEFAULT '',
            webhook_secret TEXT NOT NULL DEFAULT '',
            webhook_events TEXT NOT NULL DEFAULT 'MESSAGES_UPSERT,CONNECTION_UPDATE,QRCODE_UPDATED',
            webhook_base64 INTEGER NOT NULL DEFAULT 0,
            proxy_id INTEGER NOT NULL DEFAULT 0,
            allowed_ips TEXT NOT NULL DEFAULT '',
            rate_limit_rpm INTEGER NOT NULL DEFAULT 60,
            status TEXT NOT NULL DEFAULT 'active',
            notes TEXT NOT NULL DEFAULT '',
            requests_count INTEGER NOT NULL DEFAULT 0,
            last_used_at TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL,
            updated_at TEXT NOT NULL
        )
    ");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ext_apps_key ON crm_external_apps(gateway_key)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ext_apps_inst ON crm_external_apps(evolution_instance)");

    return $pdo;
}

function saGetAllMeta()
{
    $pdo = saGetMetaPdo();
    $rows = $pdo->query("SELECT * FROM tenant_meta")->fetchAll();
    $map = [];
    foreach ($rows as $row) {
        $map[$row['domain']] = $row;
    }
    return $map;
}

function saGetMeta($domain)
{
    $pdo = saGetMetaPdo();
    $stmt = $pdo->prepare("SELECT * FROM tenant_meta WHERE domain = ? LIMIT 1");
    $stmt->execute([$domain]);
    $row = $stmt->fetch();
    return $row ?: [
        'domain'            => $domain,
        'plan'              => 'Básico',
        'monthly_price'     => 0,
        'billing_cycle'     => 'monthly',
        'next_billing_date' => '',
        'grace_days'        => 5,
        'auto_suspend'      => 0,
        'owner_name'        => '',
        'owner_phone'       => '',
        'notes'             => '',
        'updated_at'        => '',
    ];
}

function saSaveMeta($domain, $data)
{
    $pdo = saGetMetaPdo();
    $existing = saGetMeta($domain);

    $cycle = (string)($data['billing_cycle'] ?? $existing['billing_cycle'] ?? 'monthly');
    if (!in_array($cycle, ['monthly', 'annual'], true)) $cycle = 'monthly';

    $stmt = $pdo->prepare("
        INSERT INTO tenant_meta (
            domain, plan, monthly_price, billing_cycle, next_billing_date,
            grace_days, auto_suspend, owner_name, owner_phone, notes, updated_at
        )
        VALUES (
            :domain, :plan, :monthly_price, :billing_cycle, :next_billing_date,
            :grace_days, :auto_suspend, :owner_name, :owner_phone, :notes, :updated_at
        )
        ON CONFLICT(domain) DO UPDATE SET
            plan = excluded.plan,
            monthly_price = excluded.monthly_price,
            billing_cycle = excluded.billing_cycle,
            next_billing_date = excluded.next_billing_date,
            grace_days = excluded.grace_days,
            auto_suspend = excluded.auto_suspend,
            owner_name = excluded.owner_name,
            owner_phone = excluded.owner_phone,
            notes = excluded.notes,
            updated_at = excluded.updated_at
    ");
    $stmt->execute([
        ':domain'            => $domain,
        ':plan'              => trim((string)($data['plan'] ?? $existing['plan'])) ?: 'Básico',
        ':monthly_price'     => max(0, floatval($data['monthly_price'] ?? $existing['monthly_price'])),
        ':billing_cycle'     => $cycle,
        ':next_billing_date' => trim((string)($data['next_billing_date'] ?? $existing['next_billing_date'])),
        ':grace_days'        => max(0, min(60, intval($data['grace_days'] ?? $existing['grace_days']))),
        ':auto_suspend'      => !empty($data['auto_suspend']) ? 1 : 0,
        ':owner_name'        => trim((string)($data['owner_name'] ?? $existing['owner_name'])),
        ':owner_phone'       => trim((string)($data['owner_phone'] ?? $existing['owner_phone'])),
        ':notes'             => trim((string)($data['notes'] ?? $existing['notes'])),
        ':updated_at'        => date('Y-m-d H:i:s'),
    ]);
}

function saRecordPayment($domain, $amount, $method, $reference, $months, $actor = 'admin')
{
    $pdo = saGetMetaPdo();
    $meta = saGetMeta($domain);
    $months = max(1, min(36, intval($months)));

    // Calcular nueva fecha de corte desde el vencimiento previo (si es futuro) o desde hoy
    $baseTs = strtotime(date('Y-m-d'));
    if (!empty($meta['next_billing_date'])) {
        $prevTs = strtotime($meta['next_billing_date']);
        if ($prevTs !== false && $prevTs > $baseTs) {
            $baseTs = $prevTs;
        }
    }
    $nextDue = date('Y-m-d', strtotime("+{$months} month", $baseTs));
    $paidAt = date('Y-m-d H:i:s');

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("
            INSERT INTO billing_payments (domain, amount, method, reference, period_months, paid_at, next_due_after, actor)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $domain,
            max(0, floatval($amount)),
            trim((string)$method) ?: 'Transferencia',
            trim((string)$reference),
            $months,
            $paidAt,
            $nextDue,
            $actor,
        ]);

        $meta['next_billing_date'] = $nextDue;
        saSaveMeta($domain, $meta);

        $pdo->commit();
        return ['paid_at' => $paidAt, 'next_billing_date' => $nextDue];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function saGetPayments($domain = '', $limit = 100)
{
    $pdo = saGetMetaPdo();
    $limit = max(1, min(500, intval($limit)));
    if ($domain !== '') {
        $stmt = $pdo->prepare("SELECT * FROM billing_payments WHERE domain = ? ORDER BY id DESC LIMIT {$limit}");
        $stmt->execute([$domain]);
        return $stmt->fetchAll();
    }
    return $pdo->query("SELECT * FROM billing_payments ORDER BY id DESC LIMIT {$limit}")->fetchAll();
}

function saGetMonthCollected()
{
    $pdo = saGetMetaPdo();
    $prefix = date('Y-m') . '%';
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM billing_payments WHERE paid_at LIKE ?");
    $stmt->execute([$prefix]);
    return round(floatval($stmt->fetchColumn() ?: 0), 2);
}

function saGetAllCachedMetrics()
{
    $pdo = saGetMetaPdo();
    $rows = $pdo->query("SELECT domain, payload_json, cached_at FROM tenant_metrics_cache")->fetchAll();
    $map = [];
    foreach ($rows as $row) {
        $decoded = json_decode($row['payload_json'], true);
        if (is_array($decoded)) {
            $decoded['_cached_at'] = intval($row['cached_at']);
            $map[$row['domain']] = $decoded;
        }
    }
    return $map;
}

function saSaveCachedMetrics($domain, $payload)
{
    $pdo = saGetMetaPdo();
    $stmt = $pdo->prepare("
        INSERT INTO tenant_metrics_cache (domain, payload_json, cached_at)
        VALUES (?, ?, ?)
        ON CONFLICT(domain) DO UPDATE SET payload_json = excluded.payload_json, cached_at = excluded.cached_at
    ");
    $stmt->execute([
        $domain,
        json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        time(),
    ]);
}

function saAddAudit($action, $target = '', $details = '', $actor = null)
{
    try {
        $pdo = saGetMetaPdo();
        $who = $actor ?? ($_SESSION['sa_user'] ?? (php_sapi_name() === 'cli' ? 'cron' : 'system'));
        $ip  = php_sapi_name() === 'cli' ? '127.0.0.1' : saGetClientIp();
        $stmt = $pdo->prepare("
            INSERT INTO audit_log (actor, action, target, details, ip, created_at)
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$who, $action, $target, $details, $ip, date('Y-m-d H:i:s')]);
    } catch (Throwable $e) {
        error_log('[SuperAdmin Audit Error] ' . $e->getMessage());
    }
}

function saGetAuditLog($limit = 120, $target = '')
{
    $pdo = saGetMetaPdo();
    $limit = max(1, min(500, intval($limit)));
    if ($target !== '') {
        $stmt = $pdo->prepare("SELECT * FROM audit_log WHERE target = ? ORDER BY id DESC LIMIT {$limit}");
        $stmt->execute([$target]);
        return $stmt->fetchAll();
    }
    return $pdo->query("SELECT * FROM audit_log ORDER BY id DESC LIMIT {$limit}")->fetchAll();
}
