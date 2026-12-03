<?php

/**
 * ARA SUPER-ADMIN — GESTIÓN CENTRALIZADA DE EVOLUTION API, PROXIES ISP,
 * OPENROUTER IA Y MONITOR DE SALUD 24/7 (CON INTEGRACIÓN UPTIME KUMA)
 */

function saDefaultCrmRubricPrompts()
{
    return [
        'general'    => 'Atiendes a clientes por WhatsApp como asesor comercial de la tienda: sé cercano, breve y natural (1 a 3 frases cortas, sin lenguaje robótico); consulta siempre stock y precios reales antes de responder.',
        'ropa'       => 'Confirma talla, color y disponibilidad real en sede antes de generar el presupuesto. Si falta una talla, ofrece alternativas parecidas.',
        'repuestos'  => 'Pregunta marca, modelo, año, motor o código SKU/OEM antes de confirmar compatibilidad del repuesto y aclara si aplica o requiere confirmación en tienda.',
        'belleza'    => 'Confirma tono, curvatura, grosor, longitud o presentación disponible en variantes antes de armar el presupuesto.',
        'joyeria'    => 'Aclara tipo de metal, quilataje, medidas y, si el producto se cotiza por peso, informa el gramaje y que su valor se calcula a la tasa vigente.',
        'tecnologia' => 'Confirma modelo exacto de equipo, capacidad, compatibilidad y garantía/accesorios antes de cotizar.',
        'farmacia'   => 'Confirma presentación, gramaje o contenido disponible; nunca recetes ni des diagnósticos médicos, y sugiere consultar con el especialista o equipo en sede.',
        'alimentos'  => 'Confirma presentación, peso/porciones, sabor o variedad disponible y coordina hora estimada de entrega o retiro.',
        'hogar'      => 'Confirma medidas, color/material o especificaciones técnicas (como voltaje o capacidad) antes de cerrar el presupuesto.',
    ];
}

function saDefaultCrmConfig()
{
    return [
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
        'uptime_kuma_url'           => '',
        'uptime_kuma_webhook_token' => '',
        'rubric_prompts'            => saDefaultCrmRubricPrompts(),
        'updated_at'                => '',
    ];
}

function saLoadCrmConfig()
{
    $defaults = saDefaultCrmConfig();
    if (!is_file(SA_CRM_CONFIG_FILE) || !is_readable(SA_CRM_CONFIG_FILE)) {
        return $defaults;
    }
    $loaded = require SA_CRM_CONFIG_FILE;
    if (!is_array($loaded)) {
        return $defaults;
    }
    $merged = array_merge($defaults, $loaded);
    if (!is_array($merged['rubric_prompts'] ?? null)) {
        $merged['rubric_prompts'] = saDefaultCrmRubricPrompts();
    } else {
        $merged['rubric_prompts'] = array_merge(saDefaultCrmRubricPrompts(), $merged['rubric_prompts']);
    }
    return $merged;
}

function saSaveCrmConfig($input)
{
    $current = saLoadCrmConfig();

    $cleanUrl = static function ($url) {
        $u = trim((string)$url);
        if ($u === '') return '';
        if (!preg_match('#^https?://#i', $u)) {
            $u = 'http://' . $u;
        }
        return rtrim($u, '/');
    };

    $keepSecret = static function ($newVal, $oldVal) {
        $v = trim((string)$newVal);
        return $v !== '' ? $v : (string)$oldVal;
    };

    $masterInst = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string)($input['master_instance'] ?? $current['master_instance'])));
    if ($masterInst === '') $masterInst = 'ara_superadmin';

    $kumaToken = trim((string)($current['uptime_kuma_webhook_token'] ?? ''));
    if ($kumaToken === '' || !empty($input['regenerate_kuma_token'])) {
        $kumaToken = bin2hex(random_bytes(24));
    }

    $encKey = trim((string)($current['encryption_key'] ?? ''));
    if ($encKey === '') {
        $encKey = bin2hex(random_bytes(32));
    }

    $prompts = $current['rubric_prompts'];
    if (isset($input['rubric_prompts']) && is_array($input['rubric_prompts'])) {
        foreach (saDefaultCrmRubricPrompts() as $k => $def) {
            if (isset($input['rubric_prompts'][$k])) {
                $prompts[$k] = trim((string)$input['rubric_prompts'][$k]);
            }
        }
    }

    $next = [
        'evolution_base_url'        => array_key_exists('evolution_base_url', $input) ? $cleanUrl($input['evolution_base_url']) : $current['evolution_base_url'],
        'evolution_global_apikey'   => $keepSecret($input['evolution_global_apikey'] ?? '', $current['evolution_global_apikey']),
        'master_instance'           => $masterInst,
        'admin_alert_whatsapp'      => array_key_exists('admin_alert_whatsapp', $input)
            ? preg_replace('/[^0-9+]/', '', trim((string)$input['admin_alert_whatsapp']))
            : $current['admin_alert_whatsapp'],
        'openrouter_management_key' => $keepSecret($input['openrouter_management_key'] ?? '', $current['openrouter_management_key']),
        'groq_whisper_key'          => $keepSecret($input['groq_whisper_key'] ?? '', $current['groq_whisper_key']),
        'encryption_key'            => $encKey,
        'default_model'             => trim((string)($input['default_model'] ?? $current['default_model'])) ?: 'qwen/qwen2.5-72b-instruct',
        'default_fallback'          => trim((string)($input['default_fallback'] ?? $current['default_fallback'])) ?: 'qwen/qwen-turbo',
        'default_vision'            => trim((string)($input['default_vision'] ?? $current['default_vision'])) ?: 'qwen/qwen-vl-plus',
        'default_msg_limit'         => max(100, min(100000, intval($input['default_msg_limit'] ?? $current['default_msg_limit']))),
        'default_usd_limit'         => max(0.5, min(500.0, floatval($input['default_usd_limit'] ?? $current['default_usd_limit']))),
        'uptime_kuma_url'           => array_key_exists('uptime_kuma_url', $input) ? $cleanUrl($input['uptime_kuma_url']) : $current['uptime_kuma_url'],
        'uptime_kuma_webhook_token' => $kumaToken,
        'rubric_prompts'            => $prompts,
        'updated_at'                => date('Y-m-d H:i:s'),
    ];

    $dir = dirname(SA_CRM_CONFIG_FILE);
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    $export = "<?php\n\nreturn " . var_export($next, true) . ";\n";
    if (@file_put_contents(SA_CRM_CONFIG_FILE, $export, LOCK_EX) === false) {
        throw new RuntimeException('No se pudo guardar ' . SA_CRM_CONFIG_FILE);
    }
    @chmod(SA_CRM_CONFIG_FILE, 0640);
    return $next;
}

function saMaskSecret($secret)
{
    $s = (string)$secret;
    if ($s === '') return '';
    $len = strlen($s);
    if ($len <= 6) return str_repeat('•', $len);
    return '••••' . substr($s, -4);
}

function saGetPublicCrmConfig()
{
    $cfg = saLoadCrmConfig();
    if (empty($cfg['uptime_kuma_webhook_token'])) {
        try {
            $cfg = saSaveCrmConfig([]);
        } catch (Throwable $e) {
        }
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/api.php')), '/');
    $kumaHookUrl = "{$scheme}://{$host}{$basePath}/api.php?action=kuma_webhook&token=" . urlencode((string)$cfg['uptime_kuma_webhook_token']);
    $evoGatewayUrl = "{$scheme}://{$host}{$basePath}/evo";

    return [
        'evolution_base_url'     => $cfg['evolution_base_url'],
        'evo_gateway_base_url'   => $evoGatewayUrl,
        'has_evolution_key'      => $cfg['evolution_global_apikey'] !== '',
        'evolution_key_mask'     => saMaskSecret($cfg['evolution_global_apikey']),
        'master_instance'        => $cfg['master_instance'],
        'admin_alert_whatsapp'   => $cfg['admin_alert_whatsapp'],
        'has_openrouter_key'     => $cfg['openrouter_management_key'] !== '',
        'openrouter_key_mask'    => saMaskSecret($cfg['openrouter_management_key']),
        'has_groq_key'           => $cfg['groq_whisper_key'] !== '',
        'groq_key_mask'          => saMaskSecret($cfg['groq_whisper_key']),
        'default_model'          => $cfg['default_model'],
        'default_fallback'       => $cfg['default_fallback'],
        'default_vision'         => $cfg['default_vision'],
        'default_msg_limit'      => intval($cfg['default_msg_limit']),
        'default_usd_limit'      => floatval($cfg['default_usd_limit']),
        'uptime_kuma_url'        => $cfg['uptime_kuma_url'],
        'kuma_webhook_url'       => $kumaHookUrl,
        'rubric_prompts'         => $cfg['rubric_prompts'],
        'updated_at'             => $cfg['updated_at'],
    ];
}

// -----------------------------------------------------------------------------
// CLIENTE HTTP EVOLUTION API v2
// -----------------------------------------------------------------------------

function saEvolutionRequest($method, $path, $body = null, $timeout = 12)
{
    $cfg = saLoadCrmConfig();
    $baseUrl = rtrim((string)$cfg['evolution_base_url'], '/');
    $apiKey  = (string)$cfg['evolution_global_apikey'];

    if ($baseUrl === '' || $apiKey === '') {
        throw new RuntimeException('Configura primero la URL y Global API Key de Evolution API.');
    }

    $url = $baseUrl . '/' . ltrim($path, '/');
    $ch = curl_init($url);
    $headers = [
        'apikey: ' . $apiKey,
        'Accept: application/json',
    ];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
    ];
    if ($body !== null) {
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = $json;
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);

    $t0       = microtime(true);
    $raw      = curl_exec($ch);
    $ms       = intval(round((microtime(true) - $t0) * 1000));
    $httpCode = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    $curlErr  = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $curlErr !== '') {
        throw new RuntimeException('No se pudo conectar a Evolution API (' . $curlErr . ').');
    }

    $decoded = json_decode($raw, true);
    if ($httpCode >= 400) {
        $msg = 'Evolution API HTTP ' . $httpCode;
        if (is_array($decoded)) {
            $errMsg = $decoded['response']['message'] ?? $decoded['message'] ?? $decoded['error'] ?? null;
            // Evolution API v2 puede devolver message como array de objetos (ej. número no existe)
            if (is_array($errMsg)) {
                $parts = [];
                foreach ($errMsg as $item) {
                    if (is_array($item)) {
                        // {"jid":"...","exists":false,"number":"..."}
                        if (isset($item['exists']) && !$item['exists']) {
                            $parts[] = 'El número ' . ($item['number'] ?? '?') . ' no existe en WhatsApp';
                        } else {
                            $parts[] = json_encode($item, JSON_UNESCAPED_UNICODE);
                        }
                    } else {
                        $parts[] = (string)$item;
                    }
                }
                $errMsg = implode('; ', $parts);
            }
            if (is_string($errMsg) && $errMsg !== '') $msg .= ': ' . $errMsg;
        }
        throw new RuntimeException($msg);
    }

    return [
        'http_code'  => $httpCode,
        'latency_ms' => $ms,
        'data'       => is_array($decoded) ? $decoded : $raw,
    ];
}

function saNormalizeEvolutionInstanceRow($row)
{
    if (!is_array($row)) return null;
    $inst = $row['instance'] ?? $row;
    $name = (string)($inst['instanceName'] ?? $inst['name'] ?? $row['name'] ?? '');
    if ($name === '') return null;

    $statusRaw = strtolower((string)($inst['status'] ?? $inst['connectionStatus'] ?? $row['connectionStatus'] ?? 'close'));
    if ($statusRaw === 'connected') $statusRaw = 'open';
    if ($statusRaw === 'disconnected') $statusRaw = 'close';
    $ownerJid  = (string)($inst['owner'] ?? $inst['ownerJid'] ?? $row['ownerJid'] ?? '');
    $phone     = $ownerJid !== '' ? preg_replace('/@.*$/', '', $ownerJid) : (string)($inst['number'] ?? $row['number'] ?? '');
    $profile   = (string)($inst['profileName'] ?? $row['profileName'] ?? '');
    $engine    = (string)($inst['integration'] ?? $row['integration'] ?? 'WHATSAPP-BAILEYS');

    return [
        'instanceName' => $name,
        'status'       => $statusRaw,
        'phone'        => $phone,
        'profileName'  => $profile,
        'integration'  => $engine,
    ];
}

function saFetchEvolutionInstances()
{
    $res = saEvolutionRequest('GET', '/instance/fetchInstances', null, 10);
    $list = is_array($res['data']) ? $res['data'] : [];
    $cfg = saLoadCrmConfig();
    $masterName = $cfg['master_instance'] ?? 'ara_superadmin';

    $crmMap = saGetAllTenantCrmMeta();
    $byInstance = [];
    $proxyByInst = [];
    foreach ($crmMap as $domain => $meta) {
        if (!empty($meta['evolution_instance'])) {
            $instKey = $meta['evolution_instance'];
            $byInstance[$instKey] = $domain;
            $proxyByInst[$instKey] = intval($meta['proxy_id'] ?? 0);
        }
    }

    $extByInstance = [];
    try {
        foreach (saListExternalApps() as $ext) {
            $instKey = $ext['evolution_instance'] ?? '';
            if ($instKey !== '') {
                $extByInstance[$instKey] = $ext;
            }
        }
    } catch (Throwable $ignored) {
    }

    $normalized = [];
    $openCount = 0;
    foreach ($list as $rawRow) {
        $item = saNormalizeEvolutionInstanceRow($rawRow);
        if (!$item) continue;
        $n = $item['instanceName'];
        $ext = $extByInstance[$n] ?? null;
        $item['isMaster']    = ($n === $masterName);
        $item['domain']      = $byInstance[$n] ?? null;
        $item['isExternal']  = ($ext !== null);
        $item['externalApp'] = $ext ? [
            'id'       => $ext['id'],
            'app_name' => $ext['app_name'],
            'status'   => $ext['status'],
        ] : null;
        $item['proxy_id']    = $proxyByInst[$n] ?? ($ext ? intval($ext['proxy_id']) : 0);
        $item['orphan']      = (!$item['isMaster'] && $item['domain'] === null && !$item['isExternal']);
        if ($item['status'] === 'open') $openCount++;
        $normalized[] = $item;
    }

    return [
        'latency_ms' => $res['latency_ms'],
        'total'      => count($normalized),
        'open'       => $openCount,
        'instances'  => $normalized,
    ];
}

function saValidateInstanceName($name)
{
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string)$name));
    if ($clean === '' || strlen($clean) > 64) {
        throw new RuntimeException('Nombre de instancia inválido (solo letras, números, - o _).');
    }
    return $clean;
}

function saCreateEvolutionInstance($instanceName, $webhookUrl = '', $webhookSecret = '', $proxyId = 0, $withQr = true, $webhookEvents = null, $webhookBase64 = false)
{
    $cleanName = saValidateInstanceName($instanceName);
    $payload = [
        'instanceName' => $cleanName,
        'integration'  => 'WHATSAPP-BAILEYS',
        'qrcode'       => (bool)$withQr,
    ];
    if ($webhookUrl !== '') {
        $events = saParseWebhookEvents($webhookEvents);
        $headers = $webhookSecret !== ''
            ? ['X-CRM-Secret' => $webhookSecret, 'X-Webhook-Secret' => $webhookSecret]
            : new stdClass();
        $payload['webhook'] = [
            'enabled'  => true,
            'url'      => $webhookUrl,
            'byEvents' => false,
            'base64'   => (bool)$webhookBase64,
            'headers'  => $headers,
            'events'   => $events,
        ];
    }

    $res = saEvolutionRequest('POST', '/instance/create', $payload, 15);
    $proxyApplied = false;
    if ($proxyId > 0) {
        saSetInstanceProxy($cleanName, $proxyId);
        $proxyApplied = true;
    }

    return [
        'instanceName'  => $cleanName,
        'proxy_applied' => $proxyApplied,
        'response'      => $res['data'],
    ];
}

function saConnectInstanceQr($instanceName)
{
    $cleanName = saValidateInstanceName($instanceName);
    $res = saEvolutionRequest('GET', '/instance/connect/' . rawurlencode($cleanName), null, 15);
    $d = is_array($res['data']) ? $res['data'] : [];

    $base64 = $d['base64'] ?? ($d['qrcode']['base64'] ?? '');
    if (is_string($base64) && $base64 !== '' && strpos($base64, 'data:image') !== 0) {
        $base64 = 'data:image/png;base64,' . $base64;
    }
    $state = strtolower((string)($d['instance']['state'] ?? $d['state'] ?? ''));

    return [
        'instanceName' => $cleanName,
        'state'        => $state,
        'base64'       => $base64,
        'pairingCode'  => (string)($d['pairingCode'] ?? ''),
        'code'         => (string)($d['code'] ?? ''),
    ];
}

function saRestartInstance($instanceName)
{
    $cleanName = saValidateInstanceName($instanceName);
    return saEvolutionRequest('POST', '/instance/restart/' . rawurlencode($cleanName), null, 12);
}

function saLogoutInstance($instanceName)
{
    $cleanName = saValidateInstanceName($instanceName);
    return saEvolutionRequest('DELETE', '/instance/logout/' . rawurlencode($cleanName), null, 12);
}

function saForceDeleteInstance($instanceName)
{
    $cleanName = saValidateInstanceName($instanceName);
    try {
        $res = saEvolutionRequest('DELETE', '/instance/delete/' . rawurlencode($cleanName), null, 12);
    } catch (RuntimeException $e) {
        // Evolution API v2 puede responder 400 si Baileys sigue inicializando/conectando; intentar logout y reintentar delete
        if (strpos($e->getMessage(), 'HTTP 400') === false) {
            throw $e;
        }
        try {
            saLogoutInstance($cleanName);
        } catch (Throwable $ignored) {
        }
        usleep(500000);
        $res = saEvolutionRequest('DELETE', '/instance/delete/' . rawurlencode($cleanName), null, 12);
    }

    // Desvincular de tenant_crm_meta si alguna tienda apuntaba a esta instancia
    try {
        $pdo = saGetMetaPdo();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE tenant_crm_meta SET evolution_instance = '', updated_at = ? WHERE evolution_instance = ?")
            ->execute([$now, $cleanName]);
    } catch (Throwable $ignored) {
    }

    return $res;
}

function saDeleteInstance($instanceName)
{
    $cleanName = saValidateInstanceName($instanceName);
    try {
        $pdo = saGetMetaPdo();
        $stmt = $pdo->prepare("SELECT id, app_name FROM crm_external_apps WHERE evolution_instance = ? LIMIT 1");
        $stmt->execute([$cleanName]);
        $ext = $stmt->fetch();
        if ($ext) {
            throw new RuntimeException("Esta instancia pertenece a la app externa \"{$ext['app_name']}\". Elimínala desde la pestaña Apps Externas.");
        }
    } catch (RuntimeException $e) {
        throw $e;
    } catch (Throwable $ignored) {
    }

    return saForceDeleteInstance($cleanName);
}

function saSetInstanceProxy($instanceName, $proxyId)
{
    $cleanName = saValidateInstanceName($instanceName);
    $proxyId = intval($proxyId);

    if ($proxyId <= 0) {
        $res = saEvolutionRequest('POST', '/proxy/set/' . rawurlencode($cleanName), [
            'enabled' => false,
            'host'    => '',
            'port'    => '',
            'protocol'=> 'socks5',
            'username'=> '',
            'password'=> '',
        ], 10);
    } else {
        $proxy = saGetProxyById($proxyId);
        if (!$proxy) {
            throw new RuntimeException('Proxy ISP no encontrado.');
        }

        $res = saEvolutionRequest('POST', '/proxy/set/' . rawurlencode($cleanName), [
            'enabled'  => true,
            'host'     => (string)$proxy['host'],
            'port'     => (string)$proxy['port'],
            'protocol' => (string)$proxy['protocol'],
            'username' => (string)$proxy['username'],
            'password' => (string)$proxy['password'],
        ], 10);
    }

    // Sincronizar proxy_id en metadatos si corresponde
    try {
        $pdo = saGetMetaPdo();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE tenant_crm_meta SET proxy_id = ?, updated_at = ? WHERE evolution_instance = ?")
            ->execute([$proxyId, $now, $cleanName]);
        $pdo->prepare("UPDATE crm_external_apps SET proxy_id = ?, updated_at = ? WHERE evolution_instance = ?")
            ->execute([$proxyId, $now, $cleanName]);
    } catch (Throwable $ignored) {
    }

    return $res;
}

function saSendEvolutionTestMessage($instanceName, $phone, $text)
{
    $cleanName = saValidateInstanceName($instanceName);
    $digits = preg_replace('/\D/', '', (string)$phone);
    if (strlen($digits) < 8) {
        throw new RuntimeException('Número de WhatsApp inválido (incluye código de país, ej. 584121234567).');
    }
    $msg = trim((string)$text);
    if ($msg === '') {
        $msg = '✅ Prueba exitosa desde ARA Super-Admin hacia Evolution API (' . date('H:i:s') . ').';
    }

    return saEvolutionRequest('POST', '/message/sendText/' . rawurlencode($cleanName), [
        'number' => $digits,
        'text'   => $msg,
    ], 15);
}

// -----------------------------------------------------------------------------
// POOL DE PROXIES ISP ESTÁTICOS (SQLite)
// -----------------------------------------------------------------------------

function saGetProxyById($id)
{
    $pdo = saGetMetaPdo();
    $stmt = $pdo->prepare("SELECT * FROM crm_proxies WHERE id = ? LIMIT 1");
    $stmt->execute([intval($id)]);
    return $stmt->fetch() ?: null;
}

function saListProxies()
{
    $pdo = saGetMetaPdo();
    $rows = $pdo->query("SELECT * FROM crm_proxies ORDER BY id DESC")->fetchAll();
    $usage = [];
    foreach ($pdo->query("SELECT proxy_id, COUNT(*) AS cnt FROM tenant_crm_meta WHERE proxy_id > 0 GROUP BY proxy_id") as $u) {
        $pid = intval($u['proxy_id']);
        $usage[$pid] = ($usage[$pid] ?? 0) + intval($u['cnt']);
    }
    foreach ($pdo->query("SELECT proxy_id, COUNT(*) AS cnt FROM crm_external_apps WHERE proxy_id > 0 GROUP BY proxy_id") as $u) {
        $pid = intval($u['proxy_id']);
        $usage[$pid] = ($usage[$pid] ?? 0) + intval($u['cnt']);
    }

    $out = [];
    foreach ($rows as $r) {
        $id = intval($r['id']);
        $out[] = [
            'id'           => $id,
            'label'        => (string)$r['label'],
            'protocol'     => (string)$r['protocol'],
            'host'         => (string)$r['host'],
            'port'         => intval($r['port']),
            'username'     => (string)$r['username'],
            'has_password' => $r['password'] !== '',
            'notes'        => (string)$r['notes'],
            'is_active'    => !empty($r['is_active']),
            'assigned_cnt' => $usage[$id] ?? 0,
            'created_at'   => (string)$r['created_at'],
        ];
    }
    return $out;
}

function saSaveProxy($data)
{
    $pdo = saGetMetaPdo();
    $id = intval($data['id'] ?? 0);
    $label = trim((string)($data['label'] ?? ''));
    $protocol = strtolower(trim((string)($data['protocol'] ?? 'socks5')));
    if (!in_array($protocol, ['socks5', 'http', 'https'], true)) $protocol = 'socks5';
    $host = trim((string)($data['host'] ?? ''));
    $port = intval($data['port'] ?? 0);
    $user = trim((string)($data['username'] ?? ''));
    $pass = (string)($data['password'] ?? '');
    $notes = trim((string)($data['notes'] ?? ''));
    $active = !isset($data['is_active']) || !empty($data['is_active']) ? 1 : 0;

    if ($label === '' || $host === '' || $port <= 0 || $port > 65535) {
        throw new RuntimeException('Completa etiqueta, host y puerto válido (1-65535).');
    }

    if ($id > 0) {
        $existing = saGetProxyById($id);
        if (!$existing) throw new RuntimeException('Proxy no encontrado.');
        $finalPass = $pass !== '' ? $pass : (string)$existing['password'];
        $stmt = $pdo->prepare("
            UPDATE crm_proxies
            SET label = ?, protocol = ?, host = ?, port = ?, username = ?, password = ?, notes = ?, is_active = ?
            WHERE id = ?
        ");
        $stmt->execute([$label, $protocol, $host, $port, $user, $finalPass, $notes, $active, $id]);
        return $id;
    }

    $stmt = $pdo->prepare("
        INSERT INTO crm_proxies (label, protocol, host, port, username, password, notes, is_active, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([$label, $protocol, $host, $port, $user, $pass, $notes, $active, date('Y-m-d H:i:s')]);
    return intval($pdo->lastInsertId());
}

function saDeleteProxy($id)
{
    $pdo = saGetMetaPdo();
    $id = intval($id);
    $pdo->prepare("UPDATE tenant_crm_meta SET proxy_id = 0 WHERE proxy_id = ?")->execute([$id]);
    $pdo->prepare("UPDATE crm_external_apps SET proxy_id = 0 WHERE proxy_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM crm_proxies WHERE id = ?")->execute([$id]);
}

function saTestProxyConnectivity($id)
{
    $proxy = saGetProxyById($id);
    if (!$proxy) {
        throw new RuntimeException('Proxy ISP no encontrado.');
    }

    $ch = curl_init('https://web.whatsapp.com/');
    $proxyType = CURLPROXY_HTTP;
    if ($proxy['protocol'] === 'socks5') {
        $proxyType = defined('CURLPROXY_SOCKS5_HOSTNAME') ? CURLPROXY_SOCKS5_HOSTNAME : CURLPROXY_SOCKS5;
    } elseif ($proxy['protocol'] === 'https' && defined('CURLPROXY_HTTPS')) {
        $proxyType = CURLPROXY_HTTPS;
    }

    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_NOBODY         => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_PROXY          => (string)$proxy['host'],
        CURLOPT_PROXYPORT      => intval($proxy['port']),
        CURLOPT_PROXYTYPE      => $proxyType,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
    ];
    if ((string)$proxy['username'] !== '') {
        $opts[CURLOPT_PROXYUSERPWD] = (string)$proxy['username'] . ':' . (string)$proxy['password'];
    }
    curl_setopt_array($ch, $opts);

    $t0   = microtime(true);
    curl_exec($ch);
    $ms   = intval(round((microtime(true) - $t0) * 1000));
    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    $err  = curl_error($ch);
    curl_close($ch);

    if ($err !== '' || $code <= 0) {
        throw new RuntimeException("Fallo conectando vía {$proxy['label']} ({$err}). Si usa IP whitelist, recuerda probar desde la IP de Contabo.");
    }

    return [
        'ok'         => ($code >= 200 && $code < 500),
        'http_code'  => $code,
        'latency_ms' => $ms,
        'label'      => (string)$proxy['label'],
    ];
}

// -----------------------------------------------------------------------------
// FICHA CRM POR TIENDA (SQLite + Sync opcional a MySQL crm_settings)
// -----------------------------------------------------------------------------

function saDefaultTenantCrm($domain = '')
{
    return [
        'domain'               => $domain,
        'crm_tier'             => 'off',
        'wa_engine'            => 'baileys',
        'evolution_instance'   => '',
        'proxy_id'             => 0,
        'ai_monthly_msg_limit' => 1500,
        'ai_monthly_limit_usd' => 3.00,
        'campaigns_enabled'    => false,
        'campaign_daily_limit' => 100,
        'updated_at'           => '',
    ];
}

function saGetAllTenantCrmMeta()
{
    $pdo = saGetMetaPdo();
    $rows = $pdo->query("SELECT * FROM tenant_crm_meta")->fetchAll();
    $map = [];
    foreach ($rows as $r) {
        $map[$r['domain']] = [
            'domain'               => (string)$r['domain'],
            'crm_tier'             => (string)$r['crm_tier'],
            'wa_engine'            => (string)$r['wa_engine'],
            'evolution_instance'   => (string)$r['evolution_instance'],
            'proxy_id'             => intval($r['proxy_id']),
            'ai_monthly_msg_limit' => intval($r['ai_monthly_msg_limit']),
            'ai_monthly_limit_usd' => floatval($r['ai_monthly_limit_usd']),
            'campaigns_enabled'    => !empty($r['campaigns_enabled']),
            'campaign_daily_limit' => intval($r['campaign_daily_limit']),
            'updated_at'           => (string)$r['updated_at'],
        ];
    }
    return $map;
}

function saGetTenantCrm($domain)
{
    $pdo = saGetMetaPdo();
    $stmt = $pdo->prepare("SELECT * FROM tenant_crm_meta WHERE domain = ? LIMIT 1");
    $stmt->execute([$domain]);
    $r = $stmt->fetch();
    if (!$r) return saDefaultTenantCrm($domain);
    return [
        'domain'               => (string)$r['domain'],
        'crm_tier'             => (string)$r['crm_tier'],
        'wa_engine'            => (string)$r['wa_engine'],
        'evolution_instance'   => (string)$r['evolution_instance'],
        'proxy_id'             => intval($r['proxy_id']),
        'ai_monthly_msg_limit' => intval($r['ai_monthly_msg_limit']),
        'ai_monthly_limit_usd' => floatval($r['ai_monthly_limit_usd']),
        'campaigns_enabled'    => !empty($r['campaigns_enabled']),
        'campaign_daily_limit' => intval($r['campaign_daily_limit']),
        'updated_at'           => (string)$r['updated_at'],
    ];
}

function saCrmEncryptSecret($plaintext, $key = '')
{
    $plain = (string)$plaintext;
    if ($plain === '') return '';
    if ($key === '') {
        $cfg = saLoadCrmConfig();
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

function saOpenRouterMgmtRequest($method, $endpoint, $body = null, $timeout = 12)
{
    $cfg = saLoadCrmConfig();
    $mgmtKey = trim((string)($cfg['openrouter_management_key'] ?? ''));
    if ($mgmtKey === '') {
        return null;
    }
    $ch = curl_init('https://openrouter.ai/api/v1/' . ltrim($endpoint, '/'));
    $headers = [
        'Authorization: Bearer ' . $mgmtKey,
        'Accept: application/json',
    ];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_TIMEOUT        => $timeout,
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw  = curl_exec($ch);
    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    $err  = curl_error($ch);
    curl_close($ch);
    if ($raw === false || $err !== '' || $code >= 400) {
        return null;
    }
    return json_decode($raw, true);
}

function saCreateOpenRouterSubkey($domain, $usdLimit = 3.00)
{
    $res = saOpenRouterMgmtRequest('POST', 'keys', [
        'name'        => 'ara_' . $domain,
        'limit'       => round(max(0.1, floatval($usdLimit)), 2),
        'limit_reset' => 'monthly',
    ]);
    if (!is_array($res) || empty($res['key']) || empty($res['data']['hash'])) {
        return null;
    }
    return [
        'hash' => (string)$res['data']['hash'],
        'key'  => (string)$res['key'],
    ];
}

function saUpdateOpenRouterSubkey($keyHash, $usdLimit = null, $disabled = null)
{
    $hash = trim((string)$keyHash);
    if ($hash === '') return false;
    $payload = [];
    if ($usdLimit !== null) $payload['limit'] = round(max(0, floatval($usdLimit)), 2);
    if ($disabled !== null) $payload['disabled'] = (bool)$disabled;
    if (empty($payload)) return false;
    $res = saOpenRouterMgmtRequest('PATCH', 'keys/' . rawurlencode($hash), $payload);
    return is_array($res);
}

function saSyncTenantMysqlCrmSettings($domain, $crmMeta, $webhookSecret = '', $syncOpenRouter = true)
{
    try {
        $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $domain);
        $hasTable = $pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn();
        if (!$hasTable) {
            return false;
        }
        $masterCfg = saLoadCrmConfig();
        $proxyLabel = null;
        if (!empty($crmMeta['proxy_id'])) {
            $p = saGetProxyById($crmMeta['proxy_id']);
            if ($p) $proxyLabel = $p['label'];
        }
        $existingRow = $pdo->query("SELECT crm_tier, mode, openrouter_key_id, openrouter_key_enc FROM crm_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $oldTier = $existingRow ? (string)($existingRow['crm_tier'] ?? 'off') : 'off';
        $newTier = (string)($crmMeta['crm_tier'] ?? 'off');
        $defaultMode = ($newTier === 'off') ? 'off' : (($newTier === 'ai') ? 'auto' : 'notify');
        $nextMode = ($newTier === 'off')
            ? 'off'
            : ((!$existingRow || $oldTier !== $newTier) ? $defaultMode : (string)($existingRow['mode'] ?: $defaultMode));

        $stmt = $pdo->prepare("
            INSERT INTO crm_settings (id, crm_tier, mode, wa_engine, evolution_instance, proxy_label, ai_model, ai_fallback_model, ai_vision_model, ai_monthly_msg_limit, ai_monthly_limit_usd, campaigns_enabled, campaign_daily_limit, ai_cycle_reset_at)
            VALUES (1, :tier, :mode, :engine, :inst, :proxy_label, :m_main, :m_fall, :m_vis, :msg_limit, :usd_limit, :camp_on, :camp_lim, :reset_at)
            ON DUPLICATE KEY UPDATE
                crm_tier = VALUES(crm_tier),
                mode = VALUES(mode),
                wa_engine = VALUES(wa_engine),
                evolution_instance = VALUES(evolution_instance),
                proxy_label = VALUES(proxy_label),
                ai_monthly_msg_limit = VALUES(ai_monthly_msg_limit),
                ai_monthly_limit_usd = VALUES(ai_monthly_limit_usd),
                campaigns_enabled = VALUES(campaigns_enabled),
                campaign_daily_limit = VALUES(campaign_daily_limit)
        ");
        $stmt->execute([
            ':tier'        => $newTier,
            ':mode'        => $nextMode,
            ':engine'      => $crmMeta['wa_engine'],
            ':inst'        => $crmMeta['evolution_instance'] !== '' ? $crmMeta['evolution_instance'] : null,
            ':proxy_label' => $proxyLabel,
            ':m_main'      => $masterCfg['default_model'] ?: 'qwen/qwen2.5-72b-instruct',
            ':m_fall'      => $masterCfg['default_fallback'] ?: 'qwen/qwen-turbo',
            ':m_vis'       => $masterCfg['default_vision'] ?: 'qwen/qwen-vl-plus',
            ':msg_limit'   => intval($crmMeta['ai_monthly_msg_limit']),
            ':usd_limit'   => floatval($crmMeta['ai_monthly_limit_usd']),
            ':camp_on'     => !empty($crmMeta['campaigns_enabled']) ? 1 : 0,
            ':camp_lim'    => intval($crmMeta['campaign_daily_limit']),
            ':reset_at'    => time() + 2592000,
        ]);
        if ($webhookSecret !== '') {
            $pdo->prepare("UPDATE crm_settings SET webhook_secret = ? WHERE id = 1")->execute([$webhookSecret]);
        }

        // Mantener sincronizado el flag de módulo `plugin_crm_enabled` en `settings`
        try {
            $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('plugin_crm_enabled', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
                ->execute([$newTier !== 'off' ? 'true' : 'false']);
        } catch (Throwable $ignored) {
        }

        // Provisionar o actualizar sub-key OpenRouter automáticamente si hay Management Key
        if ($syncOpenRouter) {
            $curRow = $pdo->query("SELECT openrouter_key_id, openrouter_key_enc FROM crm_settings WHERE id = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $curKeyId = trim((string)($curRow['openrouter_key_id'] ?? ''));
            if ($curKeyId === '' && $crmMeta['crm_tier'] !== 'off' && !empty($masterCfg['openrouter_management_key'])) {
                $sub = saCreateOpenRouterSubkey($domain, floatval($crmMeta['ai_monthly_limit_usd'] ?: 3.00));
                if ($sub) {
                    $enc = saCrmEncryptSecret($sub['key'], (string)($masterCfg['encryption_key'] ?? ''));
                    $pdo->prepare("UPDATE crm_settings SET openrouter_key_id = ?, openrouter_key_enc = ? WHERE id = 1")
                        ->execute([$sub['hash'], $enc]);
                }
            } elseif ($curKeyId !== '') {
                saUpdateOpenRouterSubkey($curKeyId, floatval($crmMeta['ai_monthly_limit_usd']), ($crmMeta['crm_tier'] === 'off'));
            }
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

function saSaveTenantCrm($domain, $data)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $cur = saGetTenantCrm($clean);
    $tier = strtolower(trim((string)($data['crm_tier'] ?? $cur['crm_tier'])));
    if (!in_array($tier, ['off', 'whatsapp', 'ai'], true)) $tier = 'off';

    $engine = strtolower(trim((string)($data['wa_engine'] ?? $cur['wa_engine'])));
    if (!in_array($engine, ['baileys', 'cloud_api'], true)) $engine = 'baileys';

    $inst = preg_replace('/[^a-zA-Z0-9_-]/', '', trim((string)($data['evolution_instance'] ?? $cur['evolution_instance'])));
    $proxyId = array_key_exists('proxy_id', $data) ? max(0, intval($data['proxy_id'])) : intval($cur['proxy_id']);
    $msgLim  = max(0, min(500000, intval($data['ai_monthly_msg_limit'] ?? $cur['ai_monthly_msg_limit'])));
    $usdLim  = max(0, min(1000.0, floatval($data['ai_monthly_limit_usd'] ?? $cur['ai_monthly_limit_usd'])));
    $campOn  = array_key_exists('campaigns_enabled', $data) ? (!empty($data['campaigns_enabled']) ? 1 : 0) : ($cur['campaigns_enabled'] ? 1 : 0);
    $campLim = max(0, min(5000, intval($data['campaign_daily_limit'] ?? $cur['campaign_daily_limit'])));

    $pdo = saGetMetaPdo();
    $now = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare("
        INSERT INTO tenant_crm_meta (domain, crm_tier, wa_engine, evolution_instance, proxy_id, ai_monthly_msg_limit, ai_monthly_limit_usd, campaigns_enabled, campaign_daily_limit, updated_at)
        VALUES (:domain, :tier, :engine, :inst, :proxy_id, :msg_lim, :usd_lim, :camp_on, :camp_lim, :updated_at)
        ON CONFLICT(domain) DO UPDATE SET
            crm_tier = excluded.crm_tier,
            wa_engine = excluded.wa_engine,
            evolution_instance = excluded.evolution_instance,
            proxy_id = excluded.proxy_id,
            ai_monthly_msg_limit = excluded.ai_monthly_msg_limit,
            ai_monthly_limit_usd = excluded.ai_monthly_limit_usd,
            campaigns_enabled = excluded.campaigns_enabled,
            campaign_daily_limit = excluded.campaign_daily_limit,
            updated_at = excluded.updated_at
    ");
    $stmt->execute([
        ':domain'     => $clean,
        ':tier'       => $tier,
        ':engine'     => $engine,
        ':inst'       => $inst,
        ':proxy_id'   => $proxyId,
        ':msg_lim'    => $msgLim,
        ':usd_lim'    => $usdLim,
        ':camp_on'    => $campOn,
        ':camp_lim'   => $campLim,
        ':updated_at' => $now,
    ]);

    $saved = saGetTenantCrm($clean);
    $whSecret = trim((string)($data['_webhook_secret'] ?? ''));
    $syncOr = !array_key_exists('_sync_openrouter', $data) || !empty($data['_sync_openrouter']);
    saSyncTenantMysqlCrmSettings($clean, $saved, $whSecret, $syncOr);

    if ($inst !== '' && array_key_exists('apply_proxy', $data) && !empty($data['apply_proxy'])) {
        saSetInstanceProxy($inst, $proxyId);
    }

    if (function_exists('saCollectSingleTenantMetrics')) {
        try {
            saCollectSingleTenantMetrics($clean);
        } catch (Throwable $ignored) {
        }
    }

    return $saved;
}

function saSuggestInstanceName($domain)
{
    $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', (string)$domain));
    $slug = trim($slug, '_');
    return 'ara_' . substr($slug, 0, 48);
}

function saProvisionTenantCrm($domain, $opts = [])
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');

    $cur = saGetTenantCrm($clean);
    $tier = strtolower(trim((string)($opts['crm_tier'] ?? ($cur['crm_tier'] !== 'off' ? $cur['crm_tier'] : 'whatsapp'))));
    if (!in_array($tier, ['whatsapp', 'ai'], true)) $tier = 'whatsapp';

    $instName = trim((string)($opts['evolution_instance'] ?? $cur['evolution_instance']));
    if ($instName === '') $instName = saSuggestInstanceName($clean);
    $instName = saValidateInstanceName($instName);

    $proxyId = array_key_exists('proxy_id', $opts) ? max(0, intval($opts['proxy_id'])) : intval($cur['proxy_id']);
    $webhookSecret = bin2hex(random_bytes(24));
    $webhookUrl = "https://{$clean}/webhook_whatsapp.php";

    $alreadyExists = false;
    try {
        $existingEvo = saFetchEvolutionInstances();
        foreach ($existingEvo['instances'] ?? [] as $row) {
            if (($row['instanceName'] ?? '') === $instName) {
                $alreadyExists = true;
                break;
            }
        }
    } catch (Throwable $ignored) {
    }

    $proxyWarning = '';
    if ($alreadyExists) {
        try {
            saEvolutionRequest('POST', '/webhook/set/' . rawurlencode($instName), [
                'webhook' => [
                    'enabled'  => true,
                    'url'      => $webhookUrl,
                    'byEvents' => false,
                    'base64'   => false,
                    'headers'  => ['X-CRM-Secret' => $webhookSecret],
                    'events'   => ['MESSAGES_UPSERT', 'CONNECTION_UPDATE', 'QRCODE_UPDATED'],
                ],
            ], 10);
        } catch (Throwable $ignored) {
        }
        $evoCreated = ['instanceName' => $instName, 'reused' => true, 'proxy_applied' => false];
    } else {
        // Crear instancia sin proxy primero para no perder el registro si el proxy falla luego
        $evoCreated = saCreateEvolutionInstance($instName, $webhookUrl, $webhookSecret, 0, true);
    }

    $saved = saSaveTenantCrm($clean, array_merge($opts, [
        'crm_tier'           => $tier,
        'evolution_instance' => $instName,
        'proxy_id'           => $proxyId,
        '_webhook_secret'    => $webhookSecret,
    ]));

    if ($proxyId > 0) {
        try {
            saSetInstanceProxy($instName, $proxyId);
            $evoCreated['proxy_applied'] = true;
        } catch (Throwable $e) {
            $proxyWarning = 'Instancia guardada, pero falló aplicar proxy: ' . $e->getMessage();
        }
    }

    return [
        'crm'           => $saved,
        'evolution'     => $evoCreated,
        'webhookUrl'    => $webhookUrl,
        'proxy_warning' => $proxyWarning,
    ];
}

// -----------------------------------------------------------------------------
// OPENROUTER MANAGEMENT API (Consulta de saldo y sub-keys)
// -----------------------------------------------------------------------------

function saGetOpenRouterMasterStatus()
{
    $cfg = saLoadCrmConfig();
    $mgmtKey = (string)$cfg['openrouter_management_key'];
    if ($mgmtKey === '') {
        return ['configured' => false];
    }

    $call = static function ($endpoint) use ($mgmtKey) {
        $ch = curl_init('https://openrouter.ai/api/v1/' . ltrim($endpoint, '/'));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $mgmtKey,
                'Accept: application/json',
            ],
        ]);
        $raw  = curl_exec($ch);
        $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        $err  = curl_error($ch);
        curl_close($ch);
        if ($raw === false || $err !== '' || $code >= 400) {
            return null;
        }
        return json_decode($raw, true);
    };

    $credits = $call('credits');
    $keys    = $call('keys');

    return [
        'configured'    => true,
        'total_credits' => floatval($credits['data']['total_credits'] ?? 0),
        'total_usage'   => floatval($credits['data']['total_usage'] ?? 0),
        'keys_count'    => is_array($keys['data'] ?? null) ? count($keys['data']) : 0,
    ];
}

// -----------------------------------------------------------------------------
// MONITOREO 24/7 INTEGRADO + WEBHOOK UPTIME KUMA
// -----------------------------------------------------------------------------

function saRecordMonitorCheck($target, $status, $httpCode = 0, $latencyMs = 0, $sslDays = null, $message = '', $source = 'superadmin')
{
    $pdo = saGetMetaPdo();
    $stmt = $pdo->prepare("
        INSERT INTO sa_monitor_checks (target, status, http_code, latency_ms, ssl_days, message, source, checked_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $stmt->execute([
        (string)$target,
        in_array($status, ['up', 'down', 'warn'], true) ? $status : 'up',
        intval($httpCode),
        intval($latencyMs),
        $sslDays !== null ? intval($sslDays) : null,
        substr((string)$message, 0, 240),
        (string)$source,
        date('Y-m-d H:i:s'),
    ]);

    // Mantener máximo últimos 250 registros
    $pdo->exec("DELETE FROM sa_monitor_checks WHERE id NOT IN (SELECT id FROM sa_monitor_checks ORDER BY id DESC LIMIT 250)");
}

function saGetLatestMonitors($historyLimit = 40)
{
    $pdo = saGetMetaPdo();
    $latestRows = $pdo->query("
        SELECT m.*
        FROM sa_monitor_checks m
        INNER JOIN (
            SELECT target, MAX(id) AS max_id
            FROM sa_monitor_checks
            GROUP BY target
        ) g ON g.max_id = m.id
        ORDER BY m.target ASC
    ")->fetchAll();

    $historyStmt = $pdo->prepare("SELECT * FROM sa_monitor_checks ORDER BY id DESC LIMIT ?");
    $historyStmt->execute([max(1, min(100, intval($historyLimit)))]);
    $history = $historyStmt->fetchAll();

    return [
        'latest'  => $latestRows,
        'history' => $history,
    ];
}

function saProbeHttpUrl($url, $timeout = 6)
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_FOLLOWLOCATION => true,
    ]);
    $t0   = microtime(true);
    curl_exec($ch);
    $ms   = intval(round((microtime(true) - $t0) * 1000));
    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    $err  = curl_error($ch);
    curl_close($ch);
    return ['ok' => ($err === '' && $code >= 200 && $code < 400), 'http_code' => $code, 'latency_ms' => $ms, 'error' => $err];
}

function saRunGlobalHealthMonitor($notifyOnFailure = false)
{
    @set_time_limit(180);
    $cfg = saLoadCrmConfig();
    $results = [];
    $failures = [];

    // 1. Verificar Evolution API (VPS 2 Contabo)
    if (!empty($cfg['evolution_base_url']) && !empty($cfg['evolution_global_apikey'])) {
        try {
            $evo = saFetchEvolutionInstances();
            $msg = "{$evo['open']}/{$evo['total']} instancias activas";
            saRecordMonitorCheck('evolution-api (Contabo)', 'up', 200, $evo['latency_ms'], null, $msg, 'superadmin');
            $results[] = ['target' => 'evolution-api (Contabo)', 'status' => 'up', 'http_code' => 200, 'latency_ms' => $evo['latency_ms'], 'message' => $msg];
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            saRecordMonitorCheck('evolution-api (Contabo)', 'down', 0, 0, null, $msg, 'superadmin');
            $results[] = ['target' => 'evolution-api (Contabo)', 'status' => 'down', 'http_code' => 0, 'latency_ms' => 0, 'message' => $msg];
            $failures[] = "Contabo Evolution API: {$msg}";
        }
    }

    // 2. Verificar Uptime Kuma si tiene URL accesible configurada
    if (!empty($cfg['uptime_kuma_url'])) {
        $probe = saProbeHttpUrl($cfg['uptime_kuma_url'], 5);
        $st = $probe['ok'] ? 'up' : 'down';
        $msg = $probe['ok'] ? 'Panel Uptime Kuma accesible' : ($probe['error'] ?: 'HTTP ' . $probe['http_code']);
        saRecordMonitorCheck('uptime-kuma', $st, $probe['http_code'], $probe['latency_ms'], null, $msg, 'superadmin');
        $results[] = ['target' => 'uptime-kuma', 'status' => $st, 'http_code' => $probe['http_code'], 'latency_ms' => $probe['latency_ms'], 'message' => $msg];
    }

    // 3. Verificar todas las tiendas activas del núcleo
    $tenants = saListTenants(false, 600);
    foreach ($tenants as $t) {
        if (!empty($t['suspended'])) continue;
        $domain = $t['domain'];
        try {
            $h = saCheckTenantHealth($domain);
            $homeCode = intval($h['home']['http_code'] ?? 0);
            $apiCode  = intval($h['api']['http_code'] ?? 0);
            $lat      = intval($h['api']['latency_ms'] ?? $h['home']['latency_ms'] ?? 0);
            $sslDays  = isset($h['ssl']['days_left']) ? intval($h['ssl']['days_left']) : null;

            $isUp = ($homeCode >= 200 && $homeCode < 400) && ($apiCode === 200);
            $st   = $isUp ? (($sslDays !== null && $sslDays <= 10) ? 'warn' : 'up') : 'down';
            $msg  = "Web {$homeCode} · API {$apiCode}" . ($sslDays !== null ? " · SSL {$sslDays}d" : '');

            saRecordMonitorCheck($domain, $st, $apiCode ?: $homeCode, $lat, $sslDays, $msg, 'superadmin');
            $results[] = ['target' => $domain, 'status' => $st, 'http_code' => $apiCode ?: $homeCode, 'latency_ms' => $lat, 'ssl_days' => $sslDays, 'message' => $msg];

            if ($st === 'down') {
                $failures[] = "{$domain} ({$msg})";
            } elseif ($st === 'warn') {
                $failures[] = "{$domain} SSL por vencer ({$sslDays} días)";
            }
        } catch (Throwable $e) {
            saRecordMonitorCheck($domain, 'down', 0, 0, null, $e->getMessage(), 'superadmin');
            $failures[] = "{$domain}: " . $e->getMessage();
        }
    }

    // 4. Notificación opcional por WhatsApp si hubo fallos
    if ($notifyOnFailure && !empty($failures) && !empty($cfg['admin_alert_whatsapp']) && !empty($cfg['master_instance'])) {
        try {
            $alertTxt = "🚨 *Alerta ARA Monitor*\n" . implode("\n• ", array_merge([''], $failures));
            saSendEvolutionTestMessage($cfg['master_instance'], $cfg['admin_alert_whatsapp'], trim($alertTxt));
        } catch (Throwable $ignored) {
        }
    }

    return [
        'checked_at' => date('Y-m-d H:i:s'),
        'total'      => count($results),
        'failures'   => count($failures),
        'results'    => $results,
    ];
}

// -----------------------------------------------------------------------------
// APPS EXTERNAS / INTEGRACIONES DE TERCEROS (GATEWAY + WEBHOOKS AISLADOS)
// -----------------------------------------------------------------------------

function saDefaultWebhookEvents()
{
    return ['MESSAGES_UPSERT', 'CONNECTION_UPDATE', 'QRCODE_UPDATED'];
}

function saParseWebhookEvents($raw)
{
    $list = is_array($raw) ? $raw : explode(',', (string)$raw);
    $clean = [];
    foreach ($list as $ev) {
        $e = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', trim((string)$ev)));
        if ($e !== '' && !in_array($e, $clean, true)) {
            $clean[] = $e;
        }
    }
    return !empty($clean) ? $clean : saDefaultWebhookEvents();
}

function saValidateWebhookUrl($url)
{
    $u = trim((string)$url);
    if ($u === '') return '';
    if (!filter_var($u, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('La URL del webhook no es válida.');
    }
    $parts = parse_url($u);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
        throw new RuntimeException('La URL del webhook debe usar http:// o https://.');
    }
    $host = strtolower((string)$parts['host']);
    if ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1') {
        throw new RuntimeException('La URL del webhook no puede apuntar a localhost.');
    }
    return $u;
}

function saValidateAllowedIps($raw)
{
    $parts = array_filter(array_map('trim', explode(',', (string)$raw)), static function ($v) {
        return $v !== '';
    });
    $clean = [];
    foreach ($parts as $item) {
        if (strpos($item, '/') !== false) {
            [$ip, $mask] = explode('/', $item, 2);
            $isV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
            $isV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
            $m = intval($mask);
            if ((!$isV4 && !$isV6) || !is_numeric($mask) || ($isV4 && ($m < 0 || $m > 32)) || ($isV6 && ($m < 0 || $m > 128))) {
                throw new RuntimeException("CIDR inválido en IPs permitidas: {$item}");
            }
            $clean[] = "{$ip}/{$m}";
        } else {
            if (filter_var($item, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException("IP inválida en IPs permitidas: {$item}");
            }
            $clean[] = $item;
        }
    }
    return implode(', ', array_unique($clean));
}

function saSyncEvolutionWebhook($instanceName, $webhookUrl, $webhookSecret = '', $events = null, $base64 = false, $disableUrlFallback = '')
{
    $cleanName = saValidateInstanceName($instanceName);
    $url = trim((string)$webhookUrl);
    if ($url === '') {
        if ($disableUrlFallback === '') {
            return ['skipped' => true];
        }
        return saEvolutionRequest('POST', '/webhook/set/' . rawurlencode($cleanName), [
            'webhook' => [
                'enabled'  => false,
                'url'      => $disableUrlFallback,
                'byEvents' => false,
                'base64'   => false,
                'events'   => saParseWebhookEvents($events),
            ],
        ], 10);
    }

    $headers = $webhookSecret !== ''
        ? ['X-CRM-Secret' => $webhookSecret, 'X-Webhook-Secret' => $webhookSecret]
        : new stdClass();

    return saEvolutionRequest('POST', '/webhook/set/' . rawurlencode($cleanName), [
        'webhook' => [
            'enabled'  => true,
            'url'      => $url,
            'byEvents' => false,
            'base64'   => (bool)$base64,
            'headers'  => $headers,
            'events'   => saParseWebhookEvents($events),
        ],
    ], 10);
}

function saSuggestExternalInstanceName($appName)
{
    $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '_', (string)$appName));
    $slug = trim($slug, '_');
    if ($slug === '') $slug = 'app_' . substr(bin2hex(random_bytes(3)), 0, 6);
    if (strpos($slug, 'ext_') === 0) {
        return substr($slug, 0, 56);
    }
    return 'ext_' . substr($slug, 0, 52);
}

function saFormatExternalAppRow($r)
{
    if (!is_array($r)) return null;
    return [
        'id'                 => intval($r['id']),
        'app_name'           => (string)$r['app_name'],
        'evolution_instance' => (string)$r['evolution_instance'],
        'gateway_key'        => (string)$r['gateway_key'],
        'gateway_key_mask'   => saMaskSecret($r['gateway_key']),
        'webhook_url'        => (string)$r['webhook_url'],
        'webhook_secret'     => (string)$r['webhook_secret'],
        'webhook_events'     => (string)$r['webhook_events'],
        'webhook_base64'     => !empty($r['webhook_base64']),
        'proxy_id'           => intval($r['proxy_id']),
        'allowed_ips'        => (string)$r['allowed_ips'],
        'rate_limit_rpm'     => intval($r['rate_limit_rpm']),
        'status'             => (string)$r['status'],
        'notes'              => (string)$r['notes'],
        'requests_count'     => intval($r['requests_count']),
        'last_used_at'       => (string)$r['last_used_at'],
        'created_at'         => (string)$r['created_at'],
        'updated_at'         => (string)$r['updated_at'],
    ];
}

function saListExternalApps()
{
    $pdo = saGetMetaPdo();
    $rows = $pdo->query("SELECT * FROM crm_external_apps ORDER BY id DESC")->fetchAll();
    return array_values(array_filter(array_map('saFormatExternalAppRow', $rows)));
}

function saGetExternalApp($id)
{
    $pdo = saGetMetaPdo();
    $stmt = $pdo->prepare("SELECT * FROM crm_external_apps WHERE id = ? LIMIT 1");
    $stmt->execute([intval($id)]);
    $row = $stmt->fetch();
    return $row ? saFormatExternalAppRow($row) : null;
}

function saGetExternalAppByGatewayKey($key)
{
    $clean = trim((string)$key);
    if ($clean === '') return null;
    $pdo = saGetMetaPdo();
    $stmt = $pdo->prepare("SELECT * FROM crm_external_apps WHERE gateway_key = ? LIMIT 1");
    $stmt->execute([$clean]);
    $row = $stmt->fetch();
    if (!$row || !hash_equals((string)$row['gateway_key'], $clean)) {
        return null;
    }
    return $row;
}

function saEnsureInstanceAvailableForExternal($instanceName, $ignoreExtId = 0)
{
    $cfg = saLoadCrmConfig();
    if ($instanceName === ($cfg['master_instance'] ?? 'ara_superadmin')) {
        throw new RuntimeException("La instancia {$instanceName} está reservada como Maestra Super-Admin.");
    }

    $pdo = saGetMetaPdo();
    $stTenant = $pdo->prepare("SELECT domain FROM tenant_crm_meta WHERE evolution_instance = ? LIMIT 1");
    $stTenant->execute([$instanceName]);
    $t = $stTenant->fetch();
    if ($t) {
        throw new RuntimeException("La instancia {$instanceName} ya pertenece a la tienda {$t['domain']}.");
    }

    $stExt = $pdo->prepare("SELECT id, app_name FROM crm_external_apps WHERE evolution_instance = ? AND id != ? LIMIT 1");
    $stExt->execute([$instanceName, intval($ignoreExtId)]);
    $e = $stExt->fetch();
    if ($e) {
        throw new RuntimeException("La instancia {$instanceName} ya está asignada a la app \"{$e['app_name']}\".");
    }
}

function saSaveExternalApp($data)
{
    $pdo = saGetMetaPdo();
    $id = intval($data['id'] ?? 0);
    $appName = trim((string)($data['app_name'] ?? ''));
    if ($appName === '') {
        throw new RuntimeException('Indica un nombre para la app o integración externa.');
    }

    $webhookUrl = saValidateWebhookUrl($data['webhook_url'] ?? '');
    $eventsArr  = saParseWebhookEvents($data['webhook_events'] ?? '');
    $eventsCsv  = implode(',', $eventsArr);
    $whBase64   = !empty($data['webhook_base64']) ? 1 : 0;
    $proxyId    = max(0, intval($data['proxy_id'] ?? 0));
    $allowedIps = saValidateAllowedIps($data['allowed_ips'] ?? '');
    $rateRpm    = max(0, min(6000, intval($data['rate_limit_rpm'] ?? 60)));
    $notes      = trim((string)($data['notes'] ?? ''));
    $now        = date('Y-m-d H:i:s');

    if ($id > 0) {
        $existing = saGetExternalApp($id);
        if (!$existing) {
            throw new RuntimeException('App externa no encontrada.');
        }

        $instName = $existing['evolution_instance'];
        $whSecret = array_key_exists('webhook_secret', $data) && trim((string)$data['webhook_secret']) !== ''
            ? trim((string)$data['webhook_secret'])
            : $existing['webhook_secret'];
        $status = in_array(($data['status'] ?? $existing['status']), ['active', 'suspended'], true)
            ? (string)($data['status'] ?? $existing['status'])
            : $existing['status'];

        $stmt = $pdo->prepare("
            UPDATE crm_external_apps
            SET app_name = ?, webhook_url = ?, webhook_secret = ?, webhook_events = ?, webhook_base64 = ?,
                proxy_id = ?, allowed_ips = ?, rate_limit_rpm = ?, status = ?, notes = ?, updated_at = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $appName, $webhookUrl, $whSecret, $eventsCsv, $whBase64,
            $proxyId, $allowedIps, $rateRpm, $status, $notes, $now, $id
        ]);

        $warnings = [];
        try {
            saSyncEvolutionWebhook($instName, $webhookUrl, $whSecret, $eventsArr, (bool)$whBase64, $existing['webhook_url']);
        } catch (Throwable $e) {
            $warnings[] = 'Webhook: ' . $e->getMessage();
        }
        if ($proxyId !== intval($existing['proxy_id']) || !empty($data['apply_proxy'])) {
            try {
                saSetInstanceProxy($instName, $proxyId);
            } catch (Throwable $e) {
                $warnings[] = 'Proxy: ' . $e->getMessage();
            }
        }

        return [
            'app'             => saGetExternalApp($id),
            'reused_instance' => true,
            'warning'         => implode(' · ', $warnings),
        ];
    }

    $rawInst = trim((string)($data['evolution_instance'] ?? ''));
    $instName = saValidateInstanceName($rawInst !== '' ? $rawInst : saSuggestExternalInstanceName($appName));
    saEnsureInstanceAvailableForExternal($instName, 0);

    $gatewayKey = 'aragw_' . bin2hex(random_bytes(24));
    $whSecret = trim((string)($data['webhook_secret'] ?? ''));
    if ($whSecret === '') {
        $whSecret = bin2hex(random_bytes(20));
    }

    // Verificar si ya existe la instancia en Evolution API (ej. instancia huérfana adoptada)
    $alreadyExists = false;
    try {
        $existingEvo = saFetchEvolutionInstances();
        foreach ($existingEvo['instances'] ?? [] as $row) {
            if (($row['instanceName'] ?? '') === $instName) {
                $alreadyExists = true;
                break;
            }
        }
    } catch (Throwable $ignored) {
    }

    $warnings = [];
    if ($alreadyExists) {
        try {
            saSyncEvolutionWebhook($instName, $webhookUrl, $whSecret, $eventsArr, (bool)$whBase64);
        } catch (Throwable $e) {
            $warnings[] = 'Webhook: ' . $e->getMessage();
        }
    } else {
        saCreateEvolutionInstance($instName, $webhookUrl, $whSecret, 0, true, $eventsArr, (bool)$whBase64);
    }

    $stmt = $pdo->prepare("
        INSERT INTO crm_external_apps (
            app_name, evolution_instance, gateway_key, webhook_url, webhook_secret,
            webhook_events, webhook_base64, proxy_id, allowed_ips, rate_limit_rpm,
            status, notes, requests_count, last_used_at, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, 0, '', ?, ?)
    ");
    $stmt->execute([
        $appName, $instName, $gatewayKey, $webhookUrl, $whSecret,
        $eventsCsv, $whBase64, $proxyId, $allowedIps, $rateRpm,
        $notes, $now, $now
    ]);
    $newId = intval($pdo->lastInsertId());

    if ($proxyId > 0) {
        try {
            saSetInstanceProxy($instName, $proxyId);
        } catch (Throwable $e) {
            $warnings[] = 'Proxy: ' . $e->getMessage();
        }
    }

    return [
        'app'             => saGetExternalApp($newId),
        'reused_instance' => $alreadyExists,
        'warning'         => implode(' · ', $warnings),
    ];
}

function saRotateExternalAppKey($id)
{
    $app = saGetExternalApp($id);
    if (!$app) throw new RuntimeException('App externa no encontrada.');

    $newKey = 'aragw_' . bin2hex(random_bytes(24));
    $pdo = saGetMetaPdo();
    $pdo->prepare("UPDATE crm_external_apps SET gateway_key = ?, updated_at = ? WHERE id = ?")
        ->execute([$newKey, date('Y-m-d H:i:s'), intval($id)]);

    return saGetExternalApp($id);
}

function saToggleExternalAppStatus($id, $status = '')
{
    $app = saGetExternalApp($id);
    if (!$app) throw new RuntimeException('App externa no encontrada.');

    $next = ($status === 'active' || $status === 'suspended')
        ? $status
        : ($app['status'] === 'active' ? 'suspended' : 'active');

    $pdo = saGetMetaPdo();
    $pdo->prepare("UPDATE crm_external_apps SET status = ?, updated_at = ? WHERE id = ?")
        ->execute([$next, date('Y-m-d H:i:s'), intval($id)]);

    return saGetExternalApp($id);
}

function saDeleteExternalApp($id, $deleteInstance = false)
{
    $app = saGetExternalApp($id);
    if (!$app) throw new RuntimeException('App externa no encontrada.');

    $evoWarning = '';
    if ($deleteInstance && $app['evolution_instance'] !== '') {
        try {
            saForceDeleteInstance($app['evolution_instance']);
        } catch (Throwable $e) {
            $evoWarning = $e->getMessage();
        }
    }

    $pdo = saGetMetaPdo();
    $pdo->prepare("DELETE FROM crm_external_apps WHERE id = ?")->execute([intval($id)]);

    return ['deleted' => $app, 'evo_warning' => $evoWarning];
}

function saTestExternalWebhook($id)
{
    $app = saGetExternalApp($id);
    if (!$app) throw new RuntimeException('App externa no encontrada.');
    if ($app['webhook_url'] === '') {
        throw new RuntimeException('Esta app no tiene Webhook URL configurada.');
    }

    $payload = json_encode([
        'event'    => 'TEST_WEBHOOK',
        'instance' => $app['evolution_instance'],
        'app'      => $app['app_name'],
        'date_time'=> date('c'),
        'data'     => [
            'message' => 'Prueba de conectividad desde ARA Super-Admin',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $headers = [
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    if ($app['webhook_secret'] !== '') {
        $headers[] = 'X-CRM-Secret: ' . $app['webhook_secret'];
        $headers[] = 'X-Webhook-Secret: ' . $app['webhook_secret'];
    }

    $ch = curl_init($app['webhook_url']);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $payload,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $t0   = microtime(true);
    $raw  = curl_exec($ch);
    $ms   = intval(round((microtime(true) - $t0) * 1000));
    $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
    $err  = curl_error($ch);
    curl_close($ch);

    if ($raw === false || $err !== '') {
        throw new RuntimeException("No se pudo conectar al webhook ({$err}).");
    }
    if ($code >= 400 || $code <= 0) {
        throw new RuntimeException("El webhook respondió HTTP {$code} en {$ms} ms.");
    }

    return [
        'http_code'  => $code,
        'latency_ms' => $ms,
        'preview'    => substr(trim((string)$raw), 0, 160),
    ];
}

// -----------------------------------------------------------------------------
// TELEMETRÍA EN VIVO, CUPOS, QA BOT Y LIMPIEZA DE SESIONES INACTIVAS
// -----------------------------------------------------------------------------

function saGetTenantCrmLiveUsage($domain)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) return null;
    try {
        $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
        if (!$pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn()) {
            return null;
        }
        $st = $pdo->query("
            SELECT crm_tier, mode, evolution_instance, evolution_status,
                   ai_monthly_msg_limit, ai_monthly_msg_used, ai_trial_msgs_left,
                   ai_monthly_limit_usd, ai_current_spend_usd, openrouter_key_id,
                   campaigns_enabled, campaign_daily_limit
            FROM crm_settings WHERE id = 1 LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC);
        if (!$st) return null;

        $jobsPending = intval($pdo->query("SELECT COUNT(*) FROM crm_jobs")->fetchColumn() ?: 0);
        return [
            'domain'               => $clean,
            'crm_tier'             => (string)$st['crm_tier'],
            'mode'                 => (string)$st['mode'],
            'evolution_status'     => (string)$st['evolution_status'],
            'ai_monthly_msg_limit' => intval($st['ai_monthly_msg_limit']),
            'ai_monthly_msg_used'  => intval($st['ai_monthly_msg_used']),
            'ai_trial_msgs_left'   => intval($st['ai_trial_msgs_left']),
            'ai_monthly_limit_usd' => floatval($st['ai_monthly_limit_usd']),
            'ai_current_spend_usd' => round(floatval($st['ai_current_spend_usd']), 4),
            'has_subkey'           => !empty($st['openrouter_key_id']),
            'campaigns_enabled'    => !empty($st['campaigns_enabled']),
            'jobs_pending'         => $jobsPending,
        ];
    } catch (Throwable $e) {
        return null;
    }
}

function saGetAllTenantsCrmUsage()
{
    $metaMap = saGetAllTenantCrmMeta();
    $list = [];
    $totalJobs = 0;
    foreach ($metaMap as $domain => $meta) {
        if (($meta['crm_tier'] ?? 'off') === 'off') continue;
        $u = saGetTenantCrmLiveUsage($domain);
        if ($u) {
            $totalJobs += intval($u['jobs_pending']);
            $list[] = $u;
        }
    }
    usort($list, fn($a, $b) => $b['ai_current_spend_usd'] <=> $a['ai_current_spend_usd']);
    return ['tenants' => $list, 'total_jobs_pending' => $totalJobs];
}

function saGetCrmWorkerStatus()
{
    $candidates = [
        SA_LOGS_DIR . '/ara-crm-worker.heartbeat',
        rtrim(sys_get_temp_dir(), '/\\') . '/ara_crm_worker.heartbeat',
    ];
    $hbData = null;
    foreach ($candidates as $f) {
        if (is_file($f)) {
            $dec = @json_decode((string)@file_get_contents($f), true);
            if (is_array($dec)) {
                $hbData = $dec;
                break;
            }
        }
    }
    $ageSec = $hbData && !empty($hbData['ts']) ? (time() - intval($hbData['ts'])) : null;
    $alive = ($ageSec !== null && $ageSec <= 45);
    return [
        'alive'           => $alive,
        'age_seconds'     => $ageSec,
        'pid'             => $hbData['pid'] ?? null,
        'updated_at'      => $hbData['updated_at'] ?? '',
        'processed_total' => intval($hbData['processed_total'] ?? 0),
        'tenants_active'  => intval($hbData['tenants_active'] ?? 0),
    ];
}

function saGrantTenantTrialMsgs($domain, $count = 50)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');
    $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
    if (!$pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn()) {
        throw new RuntimeException('Esta tienda aún no migra su BD al esquema v15.');
    }
    $add = max(1, min(1000, intval($count)));
    $pdo->prepare("UPDATE crm_settings SET ai_trial_msgs_left = ai_trial_msgs_left + ? WHERE id = 1")->execute([$add]);
    return saGetTenantCrmLiveUsage($clean);
}

function saTopupTenantAiMsgs($domain, $addMsgs = 1500)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');
    $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
    if (!$pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn()) {
        throw new RuntimeException('Esta tienda aún no migra su BD al esquema v15.');
    }
    $add = max(100, min(100000, intval($addMsgs)));
    $pdo->prepare("UPDATE crm_settings SET ai_monthly_msg_limit = ai_monthly_msg_limit + ? WHERE id = 1")->execute([$add]);
    $newLim = intval($pdo->query("SELECT ai_monthly_msg_limit FROM crm_settings WHERE id = 1")->fetchColumn());
    saSaveTenantCrm($clean, ['ai_monthly_msg_limit' => $newLim]);
    return saGetTenantCrmLiveUsage($clean);
}

function saEmergencyPauseTenantAi($domain)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');
    $pdo = saConnectTenantDb(SA_TENANTS_DIR . '/' . $clean);
    if (!$pdo->query("SHOW TABLES LIKE 'crm_settings'")->fetchColumn()) {
        throw new RuntimeException('Esta tienda aún no migra su BD al esquema v15.');
    }
    $row = $pdo->query("SELECT openrouter_key_id FROM crm_settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    $pdo->exec("UPDATE crm_settings SET mode = 'notify', campaigns_enabled = 0 WHERE id = 1");
    try {
        $pdo->exec("UPDATE crm_campaigns SET status = 'paused' WHERE status = 'running'");
        $pdo->exec("DELETE FROM crm_jobs WHERE job_type IN ('ai_reply', 'campaign_msg') AND locked = 0");
    } catch (Throwable $ignored) {
    }
    if (!empty($row['openrouter_key_id'])) {
        saUpdateOpenRouterSubkey($row['openrouter_key_id'], 0, true);
    }
    // Actualizar meta local sin re-habilitar la sub-key de OpenRouter recién bloqueada
    saSaveTenantCrm($clean, ['campaigns_enabled' => false, '_sync_openrouter' => false]);
    return saGetTenantCrmLiveUsage($clean);
}

function saTestTenantQaBot($domain, $message)
{
    $clean = saSanitizeDomain($domain);
    if (!$clean) throw new RuntimeException('Tienda no válida.');
    $msg = trim((string)$message);
    if ($msg === '') throw new RuntimeException('Escribe un mensaje para probar el QA Bot.');

    $tDir = SA_TENANTS_DIR . '/' . $clean;
    $coreCurrent = SA_CORE_DIR . '/current';
    if (!is_file($coreCurrent . '/lib/crm_ai.php')) {
        throw new RuntimeException('El núcleo actual aún no incluye lib/crm_ai.php.');
    }

    $phpBin = defined('SA_PHP_BIN') ? SA_PHP_BIN : 'php';
    $inline = 'error_reporting(E_ERROR | E_PARSE); ini_set("display_errors", "0"); '
        . '$_SERVER["ARA_TENANT_DIR"] = ' . var_export($tDir, true) . '; '
        . '$_SERVER["ARA_TENANT_DOMAIN"] = ' . var_export($clean, true) . '; '
        . 'require_once ' . var_export($coreCurrent . '/lib/tenant.php', true) . '; '
        . 'require_once ' . var_export($coreCurrent . '/lib/crm_ai.php', true) . '; '
        . '$pdo = getDBConnection(); '
        . '$st = crmGetSettings($pdo, false); '
        . '$ctx = crmGetStoreContext($pdo); '
        . '$res = crmRunAgentTurn($pdo, ["id" => "qa", "customer_phone" => "584120000000", "customer_name" => "QA SuperAdmin"], $st, $ctx, ' . var_export($msg, true) . ', ["sandbox" => true, "tenant_domain" => ' . var_export($clean, true) . ']); '
        . 'echo "\n" . json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);';

    $cmd = escapeshellarg($phpBin) . ' -r ' . escapeshellarg($inline);
    $out = [];
    $code = 0;
    exec($cmd . ' 2>&1', $out, $code);
    $raw = trim(implode("\n", $out));
    $lines = array_values(array_filter(array_map('trim', $out), static fn($l) => $l !== ''));
    $lastLine = !empty($lines) ? end($lines) : $raw;
    $dec = json_decode((string)$lastLine, true);
    if ($code !== 0 || !is_array($dec) || !isset($dec['reply'])) {
        throw new RuntimeException('Error ejecutando QA Bot: ' . substr($raw, 0, 240));
    }
    return $dec;
}

function saCleanupStaleCrmInstances($days = 15)
{
    $days = max(3, intval($days));
    $cutoffTs = time() - ($days * 86400);
    $tenants = saListTenants(false, 600);
    $cleaned = [];
    foreach ($tenants as $t) {
        $domain = $t['domain'];
        $crm = $t['crm'] ?? [];
        $inst = trim((string)($crm['evolution_instance'] ?? ''));
        if ($inst === '') continue;

        $shouldClean = false;
        // Caso 1: tienda suspendida con archivo .suspended.json más viejo que $days
        $suspFile = SA_TENANTS_DIR . '/' . $domain . '/.suspended.json';
        if (!empty($t['suspended']) && is_file($suspFile) && intval(@filemtime($suspFile)) <= $cutoffTs) {
            $shouldClean = true;
        }
        // Caso 2: tier gratuito whatsapp desconectado por más de $days días
        if (!$shouldClean && ($crm['crm_tier'] ?? '') === 'whatsapp' && !empty($crm['updated_at'])) {
            $updTs = strtotime((string)$crm['updated_at']);
            $liveUsage = saGetTenantCrmLiveUsage($domain);
            if ($liveUsage && ($liveUsage['evolution_status'] ?? '') === 'disconnected' && $updTs && $updTs <= $cutoffTs) {
                $shouldClean = true;
            }
        }

        if ($shouldClean) {
            try {
                saLogoutInstance($inst);
                $cleaned[] = ['domain' => $domain, 'instance' => $inst];
            } catch (Throwable $ignored) {
            }
        }
    }
    return $cleaned;
}
