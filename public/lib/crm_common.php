<?php

/**
 * ARA CRM WHATSAPP + AGENTE IA — LIBRERÍA COMÚN DEL NÚCLEO COMPARTIDO
 *
 * Compartida por webhook_whatsapp.php, crm_api.php, crm_tools.php,
 * ara-crm-worker.php, write.php e inventory.php.
 */

if (!function_exists('crmLoadMasterConfig')) {
    function crmLoadMasterConfig()
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }

        $defaults = [
            'evolution_base_url'        => '',
            'evolution_global_apikey'   => '',
            'master_instance'           => 'ara_superadmin',
            'admin_alert_whatsapp'      => '',
            'openrouter_management_key' => '',
            'groq_whisper_key'          => '',
            'encryption_key'            => '',
            'default_model'             => 'qwen/qwen2.5-72b-instruct',
            'default_fallback'          => 'qwen/qwen-turbo',
            'default_vision'            => 'qwen/qwen-vl-plus',
            'default_msg_limit'         => 1500,
            'default_usd_limit'         => 3.00,
            'rubric_prompts'            => [],
        ];

        $candidates = [];
        $envPath = getenv('ARA_CRM_CONFIG_FILE');
        if (is_string($envPath) && trim($envPath) !== '') {
            $candidates[] = trim($envPath);
        }
        $candidates[] = '/home/ara-core/crm_config.php';
        if (defined('ARA_CORE_DIR')) {
            $candidates[] = dirname(dirname(ARA_CORE_DIR)) . '/crm_config.php';
        }

        foreach ($candidates as $file) {
            if (is_file($file) && is_readable($file)) {
                $loaded = @include $file;
                if (is_array($loaded)) {
                    $cached = array_merge($defaults, $loaded);
                    return $cached;
                }
            }
        }

        $cached = $defaults;
        return $cached;
    }
}

if (!function_exists('crmEncryptSecret')) {
    function crmEncryptSecret($plaintext, $key = '')
    {
        $plain = (string)$plaintext;
        if ($plain === '') return '';
        if ($key === '') {
            $cfg = crmLoadMasterConfig();
            $key = (string)($cfg['encryption_key'] ?? ($cfg['openrouter_management_key'] ?? 'ara_crm_fallback_secret'));
        }
        if (!function_exists('openssl_encrypt')) {
            return 'b64:' . base64_encode($plain);
        }
        $binKey = hash('sha256', $key, true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $binKey, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            return 'b64:' . base64_encode($plain);
        }
        return 'v1:' . base64_encode($iv . $tag . $cipher);
    }
}

if (!function_exists('crmDecryptSecret')) {
    function crmDecryptSecret($ciphertext, $key = '')
    {
        $raw = trim((string)$ciphertext);
        if ($raw === '') return '';
        if (strpos($raw, 'b64:') === 0) {
            $dec = base64_decode(substr($raw, 4), true);
            return $dec !== false ? $dec : '';
        }
        if (strpos($raw, 'v1:') !== 0) {
            return $raw;
        }
        if ($key === '') {
            $cfg = crmLoadMasterConfig();
            $key = (string)($cfg['encryption_key'] ?? ($cfg['openrouter_management_key'] ?? 'ara_crm_fallback_secret'));
        }
        if (!function_exists('openssl_decrypt')) {
            return '';
        }
        $blob = base64_decode(substr($raw, 3), true);
        if ($blob === false || strlen($blob) < 29) {
            return '';
        }
        $iv = substr($blob, 0, 12);
        $tag = substr($blob, 12, 16);
        $cipher = substr($blob, 28);
        $binKey = hash('sha256', $key, true);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $binKey, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain !== false ? $plain : '';
    }
}

if (!function_exists('crmNormalizePhone')) {
    function crmNormalizePhone($raw)
    {
        $str = trim((string)$raw);
        if ($str === '') return '';
        if (strpos($str, '@') !== false) {
            $str = substr($str, 0, strpos($str, '@'));
        }
        if (strpos($str, ':') !== false) {
            $str = substr($str, 0, strpos($str, ':'));
        }
        return preg_replace('/\D+/', '', $str) ?: '';
    }
}

if (!function_exists('crmCanonicalPhone10')) {
    function crmCanonicalPhone10($raw)
    {
        $digits = crmNormalizePhone($raw);
        if ($digits === '') return '';
        if (strlen($digits) > 10) {
            return substr($digits, -10);
        }
        return $digits;
    }
}

if (!function_exists('crmFormatWhatsappPhone')) {
    function crmFormatWhatsappPhone($raw, $defaultCountryPrefix = '58')
    {
        $digits = crmNormalizePhone($raw);
        if ($digits === '') return '';
        // Prefijo país seguido de cero local redundante (ej. +5804141234567 -> 584141234567)
        $prefixZero = $defaultCountryPrefix . '0';
        if (strlen($digits) === strlen($defaultCountryPrefix) + 11 && strpos($digits, $prefixZero) === 0) {
            return $defaultCountryPrefix . substr($digits, strlen($prefixZero));
        }
        // Número local con cero inicial (ej. 04141234567 -> 584141234567)
        if (strlen($digits) === 11 && $digits[0] === '0') {
            return $defaultCountryPrefix . substr($digits, 1);
        }
        // Número móvil sin código país (10 dígitos empezando en 4 -> 584141234567)
        if (strlen($digits) === 10 && $digits[0] === '4') {
            return $defaultCountryPrefix . $digits;
        }
        return $digits;
    }
}

if (!function_exists('crmIsTenantSuspended')) {
    function crmIsTenantSuspended($tenantRoot = null)
    {
        $root = $tenantRoot ?: (defined('TENANT_ROOT') ? TENANT_ROOT : '');
        if ($root === '') return false;
        $suspendFile = rtrim($root, '/\\') . '/.suspended.json';
        if (!is_file($suspendFile)) return false;
        $data = @json_decode(@file_get_contents($suspendFile), true);
        return !empty($data['suspended']);
    }
}

if (!function_exists('crmHasTables')) {
    function crmHasTables($pdo)
    {
        try {
            $found = $pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn();
            return (bool)$found;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('crmGetSettings')) {
    function crmGetSettings($pdo, $autoResetCycle = false)
    {
        $defaults = [
            'id'                     => 1,
            'crm_tier'               => 'off',
            'mode'                   => 'notify',
            'wa_engine'              => 'baileys',
            'evolution_instance'     => '',
            'evolution_token'        => '',
            'evolution_status'       => 'disconnected',
            'proxy_label'            => '',
            'webhook_secret'         => '',
            'openrouter_key_id'      => '',
            'openrouter_key_enc'     => '',
            'ai_model'               => 'qwen/qwen2.5-72b-instruct',
            'ai_fallback_model'      => 'qwen/qwen-turbo',
            'ai_vision_model'        => 'qwen/qwen-vl-plus',
            'ai_custom_instructions' => '',
            'ai_monthly_msg_limit'   => 1500,
            'ai_monthly_msg_used'    => 0,
            'ai_trial_msgs_left'     => 50,
            'ai_monthly_limit_usd'   => 3.00,
            'ai_current_spend_usd'   => 0.00,
            'ai_cycle_reset_at'      => 0,
            'human_takeover_minutes' => 30,
            'hybrid_schedule_json'   => '',
            'owner_whatsapp'         => '',
            'notify_order_pending'   => 1,
            'notify_order_completed' => 1,
            'notify_order_cancelled' => 1,
            'notify_pos_receipt'     => 0,
            'notify_stock_arrival'   => 1,
            'notify_owner_daily'     => 0,
            'campaigns_enabled'      => 0,
            'campaign_daily_limit'   => 100,
        ];

        if (!crmHasTables($pdo)) {
            return $defaults;
        }

        try {
            $row = $pdo->query("SELECT * FROM `crm_settings` WHERE `id` = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return $defaults;
            }
            $merged = array_merge($defaults, $row);
            $merged['ai_monthly_msg_limit'] = intval($merged['ai_monthly_msg_limit']);
            $merged['ai_monthly_msg_used']  = intval($merged['ai_monthly_msg_used']);
            $merged['ai_trial_msgs_left']   = intval($merged['ai_trial_msgs_left']);
            $merged['ai_monthly_limit_usd'] = floatval($merged['ai_monthly_limit_usd']);
            $merged['ai_current_spend_usd'] = floatval($merged['ai_current_spend_usd']);
            $merged['ai_cycle_reset_at']    = intval($merged['ai_cycle_reset_at']);
            $merged['human_takeover_minutes'] = max(1, intval($merged['human_takeover_minutes'] ?: 30));
            $merged['campaigns_enabled']    = !empty($merged['campaigns_enabled']) ? 1 : 0;
            $merged['campaign_daily_limit'] = max(0, intval($merged['campaign_daily_limit']));

            // Respetar el switch maestro de módulo `plugin_crm_enabled` en `settings` (activable/desactivable desde Super-Admin)
            try {
                $modRaw = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'plugin_crm_enabled' LIMIT 1")->fetchColumn();
                if ($modRaw !== false && $modRaw !== null) {
                    $modLow = strtolower(trim((string)$modRaw));
                    if ($modLow === 'false' || $modLow === '0' || $modLow === '') {
                        $merged['crm_tier'] = 'off';
                        $merged['mode']     = 'off';
                    }
                }
            } catch (\Throwable $ignored) {
            }

            if ($autoResetCycle && $merged['ai_cycle_reset_at'] > 0 && time() >= $merged['ai_cycle_reset_at']) {
                $nextReset = time() + 2592000;
                $pdo->prepare("UPDATE `crm_settings` SET `ai_monthly_msg_used` = 0, `ai_current_spend_usd` = 0.00, `ai_cycle_reset_at` = ? WHERE `id` = 1")
                    ->execute([$nextReset]);
                $merged['ai_monthly_msg_used'] = 0;
                $merged['ai_current_spend_usd'] = 0.00;
                $merged['ai_cycle_reset_at'] = $nextReset;
            }

            return $merged;
        } catch (\Throwable $e) {
            return $defaults;
        }
    }
}

if (!function_exists('crmEffectiveMode')) {
    function crmEffectiveMode($crmSettings)
    {
        $tier = (string)($crmSettings['crm_tier'] ?? 'off');
        $mode = (string)($crmSettings['mode'] ?? 'notify');
        if ($tier === 'off') return 'off';
        if ($mode === 'off' || $mode === 'notify') return $mode;

        $rawSched = trim((string)($crmSettings['hybrid_schedule_json'] ?? ''));
        if ($rawSched !== '') {
            $sched = json_decode($rawSched, true);
            if (is_array($sched) && !empty($sched['enabled'])) {
                $day = intval(date('N')); // 1 = Lunes .. 7 = Domingo
                $workDays = isset($sched['work_days']) && is_array($sched['work_days'])
                    ? array_map('intval', $sched['work_days'])
                    : [1, 2, 3, 4, 5];
                $start = (string)($sched['start'] ?? '08:00');
                $end   = (string)($sched['end'] ?? '18:00');
                $nowHm = date('H:i');

                $inWorkHours = in_array($day, $workDays, true) && ($nowHm >= $start && $nowHm <= $end);
                $targetMode = $inWorkHours
                    ? (string)($sched['work_mode'] ?? 'copilot')
                    : (string)($sched['off_mode'] ?? 'auto');
                if (in_array($targetMode, ['off', 'notify', 'copilot', 'auto'], true)) {
                    $mode = $targetMode;
                }
            }
        }

        return $mode;
    }
}

if (!function_exists('crmIsAutoCheckoutActive')) {
    /**
     * Determina si la tienda tiene WhatsApp CRM conectado y listo para enviar
     * presupuestos automáticos en checkout web (omitiendo la redirección a wa.me).
     */
    function crmIsAutoCheckoutActive($pdo, $crmSettings = null)
    {
        try {
            if (!crmHasTables($pdo) || crmIsTenantSuspended()) {
                return false;
            }
            $st = $crmSettings ?: crmGetSettings($pdo, false);
            if (($st['crm_tier'] ?? 'off') === 'off' || ($st['mode'] ?? 'off') === 'off') {
                return false;
            }
            if (trim((string)($st['evolution_instance'] ?? '')) === '') {
                return false;
            }
            if (strtolower(trim((string)($st['evolution_status'] ?? ''))) !== 'open') {
                return false;
            }
            if (empty($st['notify_order_pending'])) {
                return false;
            }

            $rawCfg = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'crm_notify_config' LIMIT 1")->fetchColumn();
            if (is_string($rawCfg) && trim($rawCfg) !== '') {
                $parsed = json_decode($rawCfg, true);
                if (is_array($parsed) && array_key_exists('skip_checkout_wa_redirect', $parsed) && empty($parsed['skip_checkout_wa_redirect'])) {
                    return false;
                }
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('crmGetStoreContext')) {
    function crmGetStoreContext($pdo)
    {
        $settings = [];
        try {
            $stmt = $pdo->query("SELECT `setting_key`, `setting_value` FROM `settings`");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $k = $row['setting_key'];
                if (in_array($k, ['app_secret', 'adminPassword', 'sellerPassword', 'masterPassword'], true)) {
                    continue;
                }
                $v = $row['setting_value'];
                $vLower = is_string($v) ? strtolower(trim($v)) : '';
                if ($v === 'true' || $vLower === 'true' || $v === '1') {
                    $v = true;
                } elseif ($v === 'false' || $vLower === 'false' || $v === '0') {
                    $v = false;
                } else {
                    $j = json_decode((string)$v, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $v = $j;
                    }
                }
                $settings[$k] = $v;
            }
        } catch (\Throwable $e) {
        }

        $branches = [];
        try {
            $branches = $pdo->query("SELECT `id`, `name`, `address`, `is_active` FROM `branches` WHERE `is_active` = 1 ORDER BY `id` ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
        }

        $categories = [];
        try {
            $catRows = $pdo->query("SELECT `name` FROM `categories` ORDER BY `name` ASC LIMIT 24")->fetchAll(PDO::FETCH_COLUMN);
            if (is_array($catRows)) {
                $categories = array_values(array_filter(array_map(fn($c) => trim((string)$c), $catRows)));
            }
        } catch (\Throwable $e) {
        }

        // Tasas cacheadas compartidas de rates.php
        $ratesCacheFile = rtrim(sys_get_temp_dir(), '/\\') . '/ara_rates_cache.json';
        $rates = ['bcv' => 0.0, 'binance' => 0.0, 'euro' => 0.0];
        if (is_file($ratesCacheFile)) {
            $rawRates = @json_decode(@file_get_contents($ratesCacheFile), true);
            if (is_array($rawRates)) {
                $rates['bcv']     = floatval($rawRates['bcv']['value'] ?? 0);
                $rates['binance'] = floatval($rawRates['binance']['value'] ?? 0);
                $rates['euro']    = floatval($rawRates['euro']['value'] ?? 0);
            }
        }

        $rateMode = (string)($settings['currencyRateMode'] ?? 'bcv');
        if ($rateMode === 'paralelo') {
            $activeRate = $rates['binance'] > 0 ? $rates['binance'] : $rates['bcv'];
            $symbol = '$';
        } elseif ($rateMode === 'euro_bcv') {
            $activeRate = $rates['euro'] > 0 ? $rates['euro'] : $rates['bcv'];
            $symbol = '€';
        } else {
            $activeRate = $rates['bcv'];
            $symbol = '$';
        }

        return [
            'settings'   => $settings,
            'branches'   => $branches,
            'categories' => $categories,
            'rates'      => $rates,
            'activeRate' => floatval($activeRate),
            'currencySymbol' => $symbol,
            'rateMode'   => $rateMode,
        ];
    }
}

if (!function_exists('crmComputeProductPrice')) {
    function crmComputeProductPrice($productRow, $variant = null, $storeCtx = [])
    {
        $settings = $storeCtx['settings'] ?? [];
        $jewelryOn = !empty($settings['plugin_jewelry_enabled']);
        $pricingType = (string)($productRow['pricing_type'] ?? ($productRow['pricingType'] ?? 'fixed'));

        if ($jewelryOn && $pricingType === 'by_weight') {
            $defaultMetalRates = [
                'gold_24k'   => 85.00,
                'gold_18k'   => 68.00,
                'gold_14k'   => 54.00,
                'gold_10k'   => 40.00,
                'silver_925' => 1.20,
            ];
            $metalKey = (string)($productRow['metal_type'] ?? ($productRow['metalType'] ?? 'gold_18k'));
            $customRates = is_array($settings['jewelry_metal_rates'] ?? null) ? $settings['jewelry_metal_rates'] : [];
            $ratePerGram = floatval($customRates[$metalKey] ?? ($defaultMetalRates[$metalKey] ?? 0));

            $weight = floatval(
                ($variant && isset($variant['weightGram']) && floatval($variant['weightGram']) > 0)
                    ? $variant['weightGram']
                    : ($productRow['weight_gram'] ?? ($productRow['weightGram'] ?? 0))
            );
            if ($weight > 0 && $ratePerGram > 0) {
                $makingCost = max(0, floatval($productRow['making_cost'] ?? ($productRow['makingCost'] ?? 0)));
                $makingType = (string)($productRow['making_cost_type'] ?? ($productRow['makingCostType'] ?? 'fixed'));
                $metalBase = $weight * $ratePerGram;
                $makingUsd = ($makingType === 'per_gram') ? ($weight * $makingCost) : $makingCost;
                return round($metalBase + $makingUsd, 2);
            }
        }

        if ($variant && is_array($variant)) {
            $vPrice = floatval($variant['price'] ?? 0);
            $vSale  = floatval($variant['salePrice'] ?? ($variant['sale_price'] ?? 0));
            if ($vPrice > 0) {
                return ($vSale > 0 && $vSale < $vPrice) ? round($vSale, 2) : round($vPrice, 2);
            }
        }

        $basePrice = floatval($productRow['price'] ?? 0);
        $salePrice = floatval($productRow['sale_price'] ?? ($productRow['salePrice'] ?? 0));
        if ($salePrice > 0 && $salePrice < $basePrice) {
            return round($salePrice, 2);
        }
        return round($basePrice, 2);
    }
}

if (!function_exists('crmEnqueueJob')) {
    function crmEnqueueJob($pdo, $jobType, $payload = [], $delaySeconds = 0, $conversationId = null, $dedupKey = null)
    {
        if (!crmHasTables($pdo)) {
            return false;
        }
        $now = time();
        $runAfter = $now + max(0, intval($delaySeconds));
        $jobId = 'job_' . bin2hex(random_bytes(12));
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        try {
            if ($dedupKey !== null && $dedupKey !== '') {
                if ($jobType === 'ai_reply') {
                    // Debounce verdadero: extiende run_after para agrupar ráfagas si aún no fue bloqueado
                    $stmt = $pdo->prepare("
                        INSERT INTO `crm_jobs` (`id`, `job_type`, `conversation_id`, `dedup_key`, `payload_json`, `run_after`, `locked`, `lock_until`, `attempts`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, 0, 0, 0, ?)
                        ON DUPLICATE KEY UPDATE
                            `payload_json` = VALUES(`payload_json`),
                            `run_after` = IF(`locked` = 0, VALUES(`run_after`), `run_after`),
                            `attempts` = IF(`locked` = 0, 0, `attempts`)
                    ");
                    $stmt->execute([$jobId, $jobType, $conversationId, $dedupKey, $payloadJson, $runAfter, $now]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT IGNORE INTO `crm_jobs` (`id`, `job_type`, `conversation_id`, `dedup_key`, `payload_json`, `run_after`, `locked`, `lock_until`, `attempts`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, 0, 0, 0, ?)
                    ");
                    $stmt->execute([$jobId, $jobType, $conversationId, $dedupKey, $payloadJson, $runAfter, $now]);
                }
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO `crm_jobs` (`id`, `job_type`, `conversation_id`, `dedup_key`, `payload_json`, `run_after`, `locked`, `lock_until`, `attempts`, `created_at`)
                    VALUES (?, ?, ?, NULL, ?, ?, 0, 0, 0, ?)
                ");
                $stmt->execute([$jobId, $jobType, $conversationId, $payloadJson, $runAfter, $now]);
            }
            return true;
        } catch (\Throwable $e) {
            error_log('[ARA CRM] Error encolando job (' . $jobType . '): ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('crmUpsertConversation')) {
    function crmUpsertConversation($pdo, $remoteJid, $customerPhone, $customerName = null)
    {
        $jid = trim((string)$remoteJid);
        $isPureLid = ($jid !== '' && strpos($jid, '@lid') !== false && trim((string)$customerPhone) === '');
        $cleanPhone = $isPureLid ? '' : crmNormalizePhone($customerPhone ?: $jid);
        $canon10 = $cleanPhone !== '' ? crmCanonicalPhone10($cleanPhone) : '';
        if ($jid === '' && $cleanPhone !== '') {
            $jid = crmFormatWhatsappPhone($cleanPhone) . '@s.whatsapp.net';
        }

        $conv = null;
        if ($jid !== '') {
            $st = $pdo->prepare("SELECT * FROM `crm_conversations` WHERE `remote_jid` = ? LIMIT 1");
            $st->execute([$jid]);
            $conv = $st->fetch(PDO::FETCH_ASSOC);
        }

        if (!$conv && $canon10 !== '') {
            $st = $pdo->prepare("SELECT * FROM `crm_conversations` WHERE RIGHT(REPLACE(REPLACE(`customer_phone`, '+', ''), ' ', ''), 10) = ? ORDER BY `last_message_at` DESC LIMIT 1");
            $st->execute([$canon10]);
            $conv = $st->fetch(PDO::FETCH_ASSOC);
        }

        if ($conv) {
            $updates = [];
            $params = [];
            if ($jid !== '' && $conv['remote_jid'] !== $jid && strpos($jid, '@lid') === false) {
                $updates[] = "`remote_jid` = ?";
                $params[] = $jid;
                $conv['remote_jid'] = $jid;
            }
            if ($customerName && trim($customerName) !== '' && empty($conv['customer_name'])) {
                $updates[] = "`customer_name` = ?";
                $params[] = trim($customerName);
                $conv['customer_name'] = trim($customerName);
            }
            if ($cleanPhone !== '' && (empty($conv['customer_phone']) || strlen($cleanPhone) > strlen($conv['customer_phone']))) {
                $updates[] = "`customer_phone` = ?";
                $params[] = $cleanPhone;
                $conv['customer_phone'] = $cleanPhone;
            }
            if (!empty($updates)) {
                $params[] = $conv['id'];
                $pdo->prepare("UPDATE `crm_conversations` SET " . implode(', ', $updates) . " WHERE `id` = ?")
                    ->execute($params);
            }
            return $conv;
        }

        // Intentar enriquecer nombre desde tabla customers si no vino en pushName
        $resolvedName = trim((string)$customerName);
        if ($resolvedName === '' && $canon10 !== '') {
            try {
                $cSt = $pdo->prepare("SELECT `name` FROM `customers` WHERE RIGHT(REPLACE(REPLACE(`phone`, '+', ''), ' ', ''), 10) = ? LIMIT 1");
                $cSt->execute([$canon10]);
                $dbName = $cSt->fetchColumn();
                if ($dbName) $resolvedName = trim((string)$dbName);
            } catch (\Throwable $e) {
            }
        }

        $convId = 'conv_' . bin2hex(random_bytes(10));
        try {
            $stmtIns = $pdo->prepare("
                INSERT INTO `crm_conversations`
                    (`id`, `remote_jid`, `customer_phone`, `customer_name`, `unread_count`, `status`, `last_message_at`, `last_customer_msg_at`)
                VALUES (?, ?, ?, ?, 0, 'bot', 0, 0)
            ");
            $stmtIns->execute([
                $convId,
                $jid,
                $cleanPhone,
                $resolvedName !== '' ? $resolvedName : null,
            ]);
        } catch (\Throwable $insErr) {
            // Recuperación segura ante inserción concurrente por ráfaga del mismo cliente
            if ($jid !== '') {
                $stRetry = $pdo->prepare("SELECT * FROM `crm_conversations` WHERE `remote_jid` = ? LIMIT 1");
                $stRetry->execute([$jid]);
                $retryConv = $stRetry->fetch(PDO::FETCH_ASSOC);
                if ($retryConv) return $retryConv;
            }
            throw $insErr;
        }

        return [
            'id'                   => $convId,
            'remote_jid'           => $jid,
            'customer_phone'       => $cleanPhone,
            'customer_name'        => $resolvedName !== '' ? $resolvedName : null,
            'unread_count'         => 0,
            'status'               => 'bot',
            'silenced_until'       => 0,
            'lock_until'           => 0,
            'assigned_user_id'     => null,
            'last_message'         => null,
            'last_message_at'      => 0,
            'last_customer_msg_at' => 0,
            'ai_summary'           => null,
            'bot_draft'            => null,
            'crm_profile_json'     => null,
            'wa_optout'            => 0,
        ];
    }
}

if (!function_exists('crmEvolutionRequest')) {
    function crmEvolutionRequest($method, $path, $body = null, $timeout = 18, $masterCfg = null)
    {
        $cfg = $masterCfg ?: crmLoadMasterConfig();
        $base = rtrim((string)($cfg['evolution_base_url'] ?? ''), '/');
        $key  = (string)($cfg['evolution_global_apikey'] ?? '');
        if ($base === '' || $key === '') {
            throw new \RuntimeException('Evolution API no está configurada en crm_config.php.');
        }

        $url = $base . '/' . ltrim($path, '/');
        $ch = curl_init($url);
        $headers = [
            'apikey: ' . $key,
            'Accept: application/json',
        ];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ];
        if ($body !== null) {
            $json = is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
            $opts[CURLOPT_POSTFIELDS] = $json;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $raw  = curl_exec($ch);
        $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        $err  = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $err !== '') {
            throw new \RuntimeException('Error conectando a Evolution API: ' . ($err ?: 'sin respuesta'));
        }
        $decoded = json_decode($raw, true);
        if ($code >= 400) {
            $msg = is_array($decoded)
                ? ($decoded['message'] ?? ($decoded['error'] ?? ($decoded['response']['message'] ?? $raw)))
                : $raw;
            if (is_array($msg)) $msg = json_encode($msg);
            throw new \RuntimeException('Evolution API HTTP ' . $code . ': ' . substr((string)$msg, 0, 240));
        }

        return is_array($decoded) ? $decoded : ['raw' => $raw];
    }
}

if (!function_exists('crmExtractWaMessageId')) {
    function crmExtractWaMessageId($evoRes)
    {
        if (!is_array($evoRes)) return null;
        return $evoRes['key']['id']
            ?? ($evoRes['data']['key']['id']
            ?? ($evoRes['message']['key']['id']
            ?? ($evoRes['id'] ?? null)));
    }
}

if (!function_exists('crmComputeHumanTypingDelay')) {
    function crmComputeHumanTypingDelay($text)
    {
        $len = function_exists('mb_strlen') ? mb_strlen((string)$text, 'UTF-8') : strlen((string)$text);
        return max(1300, min(3400, 1000 + ($len * 14)));
    }
}

if (!function_exists('crmSendWhatsAppPresence')) {
    function crmSendWhatsAppPresence($crmSettings, $remoteJidOrPhone, $presence = 'composing', $delayMs = 1500)
    {
        $inst = trim((string)($crmSettings['evolution_instance'] ?? ''));
        $target = trim((string)$remoteJidOrPhone);
        if ($target !== '' && strpos($target, '@') === false) {
            $target = crmFormatWhatsappPhone($target);
        }
        if ($inst === '' || $target === '') return;
        try {
            crmEvolutionRequest('POST', '/chat/sendPresence/' . rawurlencode($inst), [
                'number'   => $target,
                'delay'    => max(800, min(5000, intval($delayMs))),
                'presence' => in_array($presence, ['composing', 'recording', 'paused'], true) ? $presence : 'composing',
            ], 6);
        } catch (\Throwable $e) {
            // No bloquear el flujo principal si la presencia falla
        }
    }
}

if (!function_exists('crmComputeTakeoverSilenceUntil')) {
    function crmComputeTakeoverSilenceUntil($pdo, $crmSettings, $nowSec = null)
    {
        $now = $nowSec ?: time();
        $isSticky = false;
        try {
            $raw = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'crm_notify_config' LIMIT 1")->fetchColumn();
            if (is_string($raw) && trim($raw) !== '') {
                $parsed = json_decode($raw, true);
                if (is_array($parsed) && !empty($parsed['sticky_human_takeover'])) {
                    $isSticky = true;
                }
            }
        } catch (\Throwable $e) {
        }
        if ($isSticky) {
            // -1 indica pausa manual indefinida hasta que un asesor reactive atención automática
            return -1;
        }
        $takeoverSec = max(60, intval($crmSettings['human_takeover_minutes'] ?? 30) * 60);
        return $now + $takeoverSec;
    }
}

if (!function_exists('crmIsConvHumanPaused')) {
    function crmIsConvHumanPaused($conv, $nowSec = null)
    {
        $now = $nowSec ?: time();
        $sil = intval($conv['silenced_until'] ?? 0);
        $st  = (string)($conv['status'] ?? 'bot');
        if ($sil < 0 || $sil > $now) {
            return true;
        }
        if ($st === 'human' && $sil === 0) {
            return true;
        }
        return false;
    }
}

if (!function_exists('crmSendWhatsAppText')) {
    function crmSendWhatsAppText($crmSettings, $remoteJidOrPhone, $text, $delayMs = null)
    {
        $inst = trim((string)($crmSettings['evolution_instance'] ?? ''));
        if ($inst === '') {
            throw new \RuntimeException('La tienda no tiene instancia WhatsApp configurada.');
        }
        $target = trim((string)$remoteJidOrPhone);
        if (strpos($target, '@') === false) {
            $target = crmFormatWhatsappPhone($target);
        }
        if ($target === '') {
            throw new \RuntimeException('Número destino inválido.');
        }
        $resolvedDelay = $delayMs !== null ? max(600, min(5000, intval($delayMs))) : crmComputeHumanTypingDelay($text);
        return crmEvolutionRequest('POST', '/message/sendText/' . rawurlencode($inst), [
            'number' => $target,
            'text'   => (string)$text,
            'delay'  => $resolvedDelay,
        ], 22);
    }
}

if (!function_exists('crmSendWhatsAppMedia')) {
    function crmSendWhatsAppMedia($crmSettings, $remoteJidOrPhone, $mediaType, $mediaSourceOrBase64, $caption = '', $fileName = 'archivo.png', $mimeType = 'image/png')
    {
        $inst = trim((string)($crmSettings['evolution_instance'] ?? ''));
        if ($inst === '') {
            throw new \RuntimeException('La tienda no tiene instancia WhatsApp configurada.');
        }
        $target = trim((string)$remoteJidOrPhone);
        if (strpos($target, '@') === false) {
            $target = crmFormatWhatsappPhone($target);
        }
        if ($target === '') {
            throw new \RuntimeException('Número destino inválido.');
        }

        $cleanMedia = (string)$mediaSourceOrBase64;
        if (strpos($cleanMedia, 'data:') === 0 && strpos($cleanMedia, ',') !== false) {
            $cleanMedia = substr($cleanMedia, strpos($cleanMedia, ',') + 1);
        }

        $payload = [
            'number'    => $target,
            'mediatype' => in_array($mediaType, ['image', 'document', 'video', 'audio'], true) ? $mediaType : 'image',
            'mimetype'  => $mimeType,
            'caption'   => (string)$caption,
            'media'     => $cleanMedia,
            'fileName'  => $fileName,
        ];

        return crmEvolutionRequest('POST', '/message/sendMedia/' . rawurlencode($inst), $payload, 30);
    }
}

if (!function_exists('crmReserveOutgoingMessage')) {
    /**
     * Inserta un mensaje saliente en estado `pending` ANTES de enviarlo a Evolution API.
     * Evita la race condition donde Evolution dispara el webhook `fromMe=true` antes
     * de devolver el HTTP response, evitando falsos silenciamientos del bot y errores
     * de clave duplicada en `wa_message_id`.
     */
    function crmReserveOutgoingMessage($pdo, $conversationId, $sender, $type, $content, $mediaUrl = null, $relatedOrderId = null, $senderUserId = null)
    {
        $msgId = 'msg_' . bin2hex(random_bytes(10));
        $nowMs = intval(microtime(true) * 1000);
        $stmt = $pdo->prepare("
            INSERT INTO `crm_messages`
                (`id`, `conversation_id`, `sender`, `sender_user_id`, `type`, `content`, `media_url`, `related_order_id`, `wa_message_id`, `status`, `tokens_in`, `tokens_out`, `credits_used`, `cost_usd`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, 'pending', 0, 0, 0, 0, ?)
        ");
        $stmt->execute([
            $msgId,
            $conversationId,
            in_array($sender, ['customer', 'bot', 'agent'], true) ? $sender : 'bot',
            $senderUserId,
            in_array($type, ['text', 'image', 'audio', 'document', 'sticker', 'location'], true) ? $type : 'text',
            $content,
            $mediaUrl,
            $relatedOrderId,
            $nowMs,
        ]);
        return [$msgId, $nowMs];
    }
}

if (!function_exists('crmFinalizeOutgoingMessage')) {
    function crmFinalizeOutgoingMessage($pdo, $msgId, $conversationId, $type, $content, $waMessageId = null, $extra = [], $failed = false)
    {
        if ($failed) {
            try {
                $pdo->prepare("UPDATE `crm_messages` SET `status` = 'failed' WHERE `id` = ?")->execute([$msgId]);
            } catch (\Throwable $e) {
            }
            return $msgId;
        }

        $nowMs = intval(microtime(true) * 1000);
        try {
            $stmt = $pdo->prepare("
                UPDATE `crm_messages`
                SET `wa_message_id` = COALESCE(`wa_message_id`, ?),
                    `status` = 'sent',
                    `tokens_in` = ?,
                    `tokens_out` = ?,
                    `credits_used` = ?,
                    `cost_usd` = ?
                WHERE `id` = ?
            ");
            $stmt->execute([
                $waMessageId ?: null,
                intval($extra['tokens_in'] ?? 0),
                intval($extra['tokens_out'] ?? 0),
                intval($extra['credits_used'] ?? 0),
                floatval($extra['cost_usd'] ?? 0),
                $msgId,
            ]);
        } catch (\Throwable $e) {
            // Si el webhook ya grabó ese wa_message_id en otra fila, actualizar solo métricas/estado sin fallar
            try {
                $pdo->prepare("
                    UPDATE `crm_messages`
                    SET `status` = 'sent', `tokens_in` = ?, `tokens_out` = ?, `credits_used` = ?, `cost_usd` = ?
                    WHERE `id` = ?
                ")->execute([
                    intval($extra['tokens_in'] ?? 0),
                    intval($extra['tokens_out'] ?? 0),
                    intval($extra['credits_used'] ?? 0),
                    floatval($extra['cost_usd'] ?? 0),
                    $msgId,
                ]);
            } catch (\Throwable $ignored) {
            }
        }

        $preview = trim((string)$content);
        if ($preview === '') {
            $preview = $type === 'image' ? '📷 Imagen enviada' : ($type === 'document' ? '📄 Documento enviado' : 'Mensaje enviado');
        }
        $preview = function_exists('mb_substr') ? mb_substr($preview, 0, 140, 'UTF-8') : substr($preview, 0, 140);
        $pdo->prepare("UPDATE `crm_conversations` SET `last_message` = ?, `last_message_at` = ? WHERE `id` = ?")
            ->execute([$preview, $nowMs, $conversationId]);

        return $msgId;
    }
}

if (!function_exists('crmRecordOutgoingMessage')) {
    function crmRecordOutgoingMessage($pdo, $conversationId, $sender, $type, $content, $waMessageId = null, $mediaUrl = null, $relatedOrderId = null, $senderUserId = null, $extra = [])
    {
        $msgId = 'msg_' . bin2hex(random_bytes(10));
        $nowMs = intval(microtime(true) * 1000);
        $stmt = $pdo->prepare("
            INSERT INTO `crm_messages`
                (`id`, `conversation_id`, `sender`, `sender_user_id`, `type`, `content`, `media_url`, `related_order_id`, `wa_message_id`, `status`, `tokens_in`, `tokens_out`, `credits_used`, `cost_usd`, `created_at`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'sent', ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                `sender` = VALUES(`sender`),
                `media_url` = COALESCE(VALUES(`media_url`), `media_url`),
                `related_order_id` = COALESCE(VALUES(`related_order_id`), `related_order_id`),
                `status` = 'sent',
                `tokens_in` = GREATEST(`tokens_in`, VALUES(`tokens_in`)),
                `tokens_out` = GREATEST(`tokens_out`, VALUES(`tokens_out`)),
                `credits_used` = GREATEST(`credits_used`, VALUES(`credits_used`)),
                `cost_usd` = GREATEST(`cost_usd`, VALUES(`cost_usd`))
        ");
        $stmt->execute([
            $msgId,
            $conversationId,
            in_array($sender, ['customer', 'bot', 'agent'], true) ? $sender : 'bot',
            $senderUserId,
            in_array($type, ['text', 'image', 'audio', 'document', 'sticker', 'location'], true) ? $type : 'text',
            $content,
            $mediaUrl,
            $relatedOrderId,
            $waMessageId ?: null,
            intval($extra['tokens_in'] ?? 0),
            intval($extra['tokens_out'] ?? 0),
            intval($extra['credits_used'] ?? 0),
            floatval($extra['cost_usd'] ?? 0),
            $nowMs,
        ]);

        $preview = trim((string)$content);
        if ($preview === '') {
            $preview = $type === 'image' ? '📷 Imagen enviada' : ($type === 'document' ? '📄 Documento enviado' : 'Mensaje enviado');
        }
        if (function_exists('mb_substr')) {
            $preview = mb_substr($preview, 0, 140, 'UTF-8');
        } else {
            $preview = substr($preview, 0, 140);
        }

        $pdo->prepare("UPDATE `crm_conversations` SET `last_message` = ?, `last_message_at` = ? WHERE `id` = ?")
            ->execute([$preview, $nowMs, $conversationId]);

        return $msgId;
    }
}

if (!function_exists('crmSlugify')) {
    function crmSlugify($text)
    {
        $str = strtolower((string)$text);
        if (function_exists('iconv')) {
            $trans = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str);
            if ($trans !== false) $str = strtolower($trans);
        }
        $str = preg_replace('/[^a-z0-9\s-]/', '', $str);
        $str = trim((string)$str);
        $str = preg_replace('/\s+/', '-', $str);
        $str = preg_replace('/-+/', '-', $str);
        return substr((string)$str, 0, 60);
    }
}

if (!function_exists('crmSaveUploadBinary')) {
    function crmSaveUploadBinary($subFolder, $filename, $binary)
    {
        $baseDir = defined('TENANT_UPLOADS_DIR') ? TENANT_UPLOADS_DIR : (dirname(__DIR__) . '/uploads');
        $cleanSub = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$subFolder);
        $cleanFile = preg_replace('/[^a-zA-Z0-9_.-]/', '_', (string)$filename);
        $targetDir = rtrim($baseDir, '/\\') . '/' . $cleanSub;
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }
        $fullPath = $targetDir . '/' . $cleanFile;
        if (@file_put_contents($fullPath, $binary) === false) {
            return null;
        }
        return [
            'path' => $fullPath,
            'url'  => '/uploads/' . $cleanSub . '/' . $cleanFile,
        ];
    }
}
