<?php

/**
 * LYBERATE - MODULAR API GATEWAY V4
 */

// ════════════════════════════════════════════════════════════════════
// RATE LIMITER — Protección contra ráfagas (Imunify360 / Firewall)
// Límite: 120 peticiones por minuto por IP (= 2 req/seg).
// Si se excede → HTTP 429. El frontend lo ignora con gracia.
// ════════════════════════════════════════════════════════════════════
$_rl_ip     = $_SERVER['HTTP_CF_CONNECTING_IP'] 
    ?? (isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? trim(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])[0]) : null)
    ?? ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
$_rl_host   = strtolower(preg_replace('/^www\./i', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
$_rl_file   = sys_get_temp_dir() . '/rl_' . md5($_rl_host . '|' . $_rl_ip) . '.json';
$_rl_now    = time();
$_rl_window = 60;  // ventana de 60 segundos
$_rl_max    = 120; // máximo 120 req/min por IP

$_rl_data = @json_decode(@file_get_contents($_rl_file), true)
    ?: ['count' => 0, 'start' => $_rl_now];

if ($_rl_now - $_rl_data['start'] >= $_rl_window) {
    $_rl_data = ['count' => 0, 'start' => $_rl_now];
}
$_rl_data['count']++;

if ($_rl_data['count'] > $_rl_max) {
    http_response_code(429);
    header('Content-Type: application/json');
    header('Retry-After: ' . ($_rl_window - ($_rl_now - $_rl_data['start'])));
    echo json_encode(['error' => 'Too Many Requests']);
    exit;
}
@file_put_contents($_rl_file, json_encode($_rl_data), LOCK_EX);
// ════════════════════════════════════════════════════════════════════

// 1. Cargar Núcleo y Contexto del Tenant
require_once __DIR__ . '/lib/tenant.php';
require_once __DIR__ . '/lib/schema.php';
require_once __DIR__ . '/lib/auth.php';

// --- CANJE DE TICKET SSO DE UN SOLO USO (SOPORTE DESDE SUPER-ADMIN) ---
if (($_GET['action'] ?? '') === 'sso_exchange') {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Referrer-Policy: no-referrer');

    $ticket = trim((string)($_GET['ticket'] ?? ''));
    if (!preg_match('/^[a-f0-9]{48,64}$/', $ticket)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="es"><body style="font-family:system-ui,sans-serif;padding:40px;color:#111;"><h3>Enlace de acceso no válido</h3><p>El ticket de soporte es inválido o ha expirado.</p></body></html>';
        exit;
    }

    $ticketFile = TENANT_ROOT . '/.sso_' . $ticket . '.json';
    if (!is_file($ticketFile)) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="es"><body style="font-family:system-ui,sans-serif;padding:40px;color:#111;"><h3>Enlace expirado o ya utilizado</h3><p>Genera un nuevo acceso desde el Panel Super-Admin.</p></body></html>';
        exit;
    }

    $rawTicket = @file_get_contents($ticketFile);
    @unlink($ticketFile); // Estricto un solo uso
    $tData = safeJsonDecode($rawTicket);

    if (empty($tData['exp']) || time() > intval($tData['exp'])) {
        http_response_code(403);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="es"><body style="font-family:system-ui,sans-serif;padding:40px;color:#111;"><h3>Ticket expirado</h3><p>El enlace de acceso temporal ha caducado (máximo 60 segundos).</p></body></html>';
        exit;
    }

    try {
        $pdoSso = getDBConnection();
        $secret = getServerSecret($pdoSso);
        $supportUser = [
            'id'               => 'ara-support',
            'username'         => 'soporte',
            'name'             => 'Soporte Técnico',
            'role'             => 'admin',
            'permissions'      => ['all'],
            'assignedBranchId' => 0,
        ];
        $jwt = generateSessionToken($supportUser, $secret, 7200); // 2 horas

        try {
            $pdoSso->prepare("INSERT INTO `activity_logs` (id, user_id, user_name, user_role, action, details, ip_address, timestamp) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([
                    generateUniqueId(),
                    'ara-support',
                    'Soporte Técnico (' . ($tData['actor'] ?? 'admin') . ')',
                    'admin',
                    'sso_login',
                    'Acceso directo de soporte desde Panel Super-Admin',
                    $_rl_ip ?? ($_SERVER['REMOTE_ADDR'] ?? ''),
                    time() * 1000
                ]);
        } catch (\Throwable $logErr) {}

        $jwtJson  = json_encode($jwt, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $userJson = json_encode($supportUser, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        header('Content-Type: text/html; charset=UTF-8');
        echo "<!DOCTYPE html><html lang=\"es\"><head><meta charset=\"UTF-8\"><meta name=\"robots\" content=\"noindex,nofollow\"><title>Redirigiendo...</title></head><body><script>try{localStorage.setItem('lyberate_auth_token',{$jwtJson});localStorage.setItem('lyberate_user',JSON.stringify({$userJson}));localStorage.setItem('lyberate_role','admin');}catch(e){}window.location.replace('/#/admin');</script></body></html>";
        exit;
    } catch (\Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!DOCTYPE html><html lang="es"><body style="font-family:system-ui,sans-serif;padding:40px;color:#111;"><h3>Error de autenticación SSO</h3><p>No se pudo iniciar la sesión de soporte en esta tienda.</p></body></html>';
        exit;
    }
}

araInitApiRuntime();

// --- SEGURIDAD DE APLICACIÓN (PARA EVITAR BLOQUEOS ANTIVIRUS) ---
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("X-Server-Time: " . intval(microtime(true) * 1000));

if (($_SERVER['HTTP_X_APP_TOKEN'] ?? '') !== 'AraEcom_v5_Secure') {
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['error' => 'Security Token Missing']);
    exit;
}
// ------------------------------------------------------------- 

// Verificar suspensión comercial de la tienda (controlada desde Super-Admin)
$suspendFile = TENANT_ROOT . '/.suspended.json';
if (is_file($suspendFile)) {
    $sData = safeJsonDecode(@file_get_contents($suspendFile));
    if (!empty($sData['suspended'])) {
        jsonResponse([
            'error'     => 'STORE_SUSPENDED',
            'suspended' => true,
            'reason'    => !empty($sData['reason']) ? $sData['reason'] : 'Esta tienda se encuentra temporalmente suspendida.',
            'contact'   => $sData['contact'] ?? ''
        ], 402);
    }
}

// 2. Iniciar DB y Migraciones Condicionales aisladas por tienda
$pdo = getDBConnection();

ensureTenantSchemaMigrated($pdo, TENANT_SCHEMA_LOCK);

// 3. Contexto
$branchId = isset($_SERVER['HTTP_X_BRANCH_ID']) ? intval($_SERVER['HTTP_X_BRANCH_ID']) : 1;
if ($branchId < 0) $branchId = 1;

$action = $_GET['action'] ?? '';
$rawInput = file_get_contents('php://input');
$input = safeJsonDecode($rawInput);

// 4. Enrutador Modular
try {
    switch ($action) {
        // --- HORA AUTORITATIVA DEL SERVIDOR ---
        case 'server_time':
            $nowMs = intval(microtime(true) * 1000);
            jsonResponse([
                'now' => $nowMs,
                'tz' => 'America/Caracas',
                'offsetMinutes' => -240
            ]);
            break;

        // --- AUTENTICACIÓN & MIGRACIONES ---
        case 'login':
            handleLogin($pdo, $input);
            break;
        case 'migrate':
            $authUser = getAuthUser($pdo);
            if (!$authUser) {
                jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
            }
            if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
                jsonResponse(['error' => 'Acceso denegado. Se requiere rol de administrador.'], 403);
            }
            checkAndMigrateDB($pdo);
            $lockDir = dirname(TENANT_SCHEMA_LOCK);
            if (!is_dir($lockDir)) {
                @mkdir($lockDir, 0755, true);
            }
            @file_put_contents(TENANT_SCHEMA_LOCK, strval(ARA_SCHEMA_VERSION));
            jsonResponse(['status' => 'success', 'message' => 'Base de datos migrada e indexada correctamente.']);
            break;

        // --- LECTURA ---
        case 'get_all':
            require_once 'lib/read.php';
            handleGetAll($pdo, $branchId);
            break;
        case 'get_settings':
            require_once 'lib/read.php';
            handleGetSettings($pdo);
            break;
        case 'get_products':
            require_once 'lib/read.php';
            handleGetProducts($pdo, $branchId);
            break;
        case 'get_product':
            require_once 'lib/read.php';
            handleGetSingleProduct($pdo, $branchId);
            break;
        case 'get_orders':
            require_once 'lib/read.php';
            handleGetOrders($pdo, $branchId);
            break;
        case 'get_customers':
            require_once 'lib/read.php';
            handleGetCustomers($pdo);
            break;
        case 'get_stagnant_stock':
            require_once 'lib/read.php';
            handleGetStagnantStock($pdo, $branchId);
            break;
        case 'get_advanced_stats':
            require_once 'lib/analytics.php';
            handleGetAdvancedStats($pdo, $branchId);
            break;

        // --- ESCRITURA ---
        case 'save_product':
            require_once 'lib/write.php';
            handleSaveProduct($pdo, $input, $branchId);
            break;
        case 'bulk_update_prices':
            require_once 'lib/write.php';
            handleBulkUpdatePrices($pdo, $input);
            break;
        case 'update_product_offer':
            require_once 'lib/write.php';
            handleUpdateProductOffer($pdo, $input);
            break;
        case 'save_order':
            require_once 'lib/write.php';
            handleSaveOrder($pdo, $input, $branchId);
            break;
        case 'save_customer':
            require_once 'lib/write.php';
            // Auto-recuperación de cédulas legadas: si la cédula viene vacía, se intenta extraer del address ("Calle X | CI: V-12345678")
            $cedulaIn = strtoupper(trim(strval($input['cedula'] ?? '')));
            if ($cedulaIn === '' && !empty($input['address'])) {
                if (preg_match('/(?:CI|C\.I\.|RIF|CEDULA|DNI)[\s:\-#]*([VEJG]?[-.\s]?\d{5,10}[A-Z0-9]?)/i', strval($input['address']), $mCed)) {
                    $cedulaIn = strtoupper(str_replace(['.', ' '], '', trim($mCed[1])));
                } else if (preg_match('/(?:^|\s|[|,;])([VEJG]-?\d{6,9}(?:-\d)?)(?:$|\s|[|,;])/i', strval($input['address']), $mCed)) {
                    $cedulaIn = strtoupper(str_replace(['.', ' '], '', trim($mCed[1])));
                }
            }
            $categoryIn = strval($input['category'] ?? 'regular');
            if (!in_array($categoryIn, ['regular', 'vip', 'wholesale'])) $categoryIn = 'regular';
            $stmt = $pdo->prepare("INSERT INTO `customers` (phone, `name`, cedula, email, notes, category, address, total_spent, order_count, last_order_date, order_ids, created_at) VALUES (:p, :n, :cedula, :email, :notes, :category, :a, :t, :c, :d, :i, :ca) ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), cedula=COALESCE(NULLIF(VALUES(cedula), ''), customers.cedula), email=VALUES(email), notes=VALUES(notes), category=VALUES(category), address=VALUES(address), total_spent=VALUES(total_spent), order_count=VALUES(order_count), last_order_date=VALUES(last_order_date), order_ids=VALUES(order_ids)");
            $stmt->execute([
                ':p' => $input['phone'], ':n' => $input['name'], ':cedula' => $cedulaIn,
                ':email' => strval($input['email'] ?? ''), ':notes' => strval($input['notes'] ?? ''), ':category' => $categoryIn,
                ':a' => $input['address'], ':t' => floatval($input['totalSpent']), ':c' => intval($input['orderCount']),
                ':d' => intval($input['lastOrderDate']), ':i' => safeJsonEncode($input['orderIds']),
                ':ca' => !empty($input['createdAt']) ? intval($input['createdAt']) : (time() * 1000)
            ]);
            jsonResponse(['status' => 'success']);
            break;
        case 'save_settings':
            require_once 'lib/write.php';
            handleSaveSettings($pdo, $input);
            break;

        // --- BATCH (Respaldo) ---
        case 'batch_write':
            require_once 'lib/batch.php';
            handleBatchWrite($pdo, $input, $branchId);
            break;

        // --- INVENTARIO ---
        case 'adjust_stock':
            require_once 'lib/inventory.php';
            handleAdjustStock($pdo, $input, $branchId);
            break;
        case 'transfer_stock':
            require_once 'lib/inventory.php';
            handleTransferStock($pdo, $input);
            break;
        case 'get_movements':
            require_once 'lib/inventory.php';
            handleGetMovements($pdo);
            break;
        case 'get_stock_breakdown':
            require_once 'lib/inventory.php';
            handleStockBreakdown($pdo);
            break;
        case 'get_inventory_audit':
            require_once 'lib/inventory.php';
            handleGetInventoryAudit($pdo, $branchId);
            break;
        case 'acknowledge_audit_order':
            require_once 'lib/inventory.php';
            handleAcknowledgeAuditOrder($pdo, $input);
            break;
        case 'get_product_history':
            $stmt = $pdo->prepare("SELECT * FROM `product_movements` WHERE `product_id` = ? ORDER BY `date` DESC LIMIT 100");
            $stmt->execute([$_GET['product_id']]);
            jsonResponse($stmt->fetchAll());
            break;

        // --- OTROS (Simples) ---
        case 'delete_product':
            require_once 'lib/write.php';
            handleDelete($pdo, 'products', 'id', $input['id'] ?? '');
            break;
        case 'delete_order':
            require_once 'lib/write.php';
            handleDelete($pdo, 'orders', 'id', $input['id'] ?? '');
            break;
        case 'delete_customer':
            require_once 'lib/write.php';
            handleDelete($pdo, 'customers', 'phone', $input['phone'] ?? '');
            break;
        case 'save_category':
            $authUser = getAuthUser($pdo);
            if (!$authUser) {
                jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
            }
            if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
                jsonResponse(['error' => 'Acceso denegado. Se requiere rol de administrador para gestionar categorías.'], 403);
            }

            $catId   = $input['id'] ?? '';
            $catName = trim($input['name'] ?? '');
            $catImg  = $input['image'] ?? '';

            // Verificar si es una categoría nueva antes de insertar
            $checkCat = $pdo->prepare("SELECT id FROM `categories` WHERE id = ?");
            $checkCat->execute([$catId]);
            $isNewCategory = ($checkCat->fetchColumn() === false);

            $stmt = $pdo->prepare("INSERT INTO `categories` (id, name, image) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE name=VALUES(name), image=VALUES(image)");
            $stmt->execute([$catId, $catName, $catImg]);

            if ($isNewCategory && !empty($catName)) {
                try {
                    require_once __DIR__ . '/lib/push_sender.php';
                    WebPushSender::notifyNewCategory($pdo, $catName, $catId, $catImg);
                } catch (Exception $e) {
                    error_log("[WebPush Category Error] " . $e->getMessage());
                }
            }

            jsonResponse(['status' => 'success']);
            break;
        case 'delete_category':
            require_once 'lib/write.php';
            handleDelete($pdo, 'categories', 'id', $input['id']);
            break;
        case 'save_branch':
            require_once 'lib/write.php';
            handleSaveBranch($pdo, $input);
            break;
        case 'delete_branch':
            require_once 'lib/write.php';
            handleDelete($pdo, 'branches', 'id', $input['id']);
            break;
        case 'reset_database':
            $authUser = getAuthUser($pdo);
            if (!$authUser) {
                jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
            }
            if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
                jsonResponse(['error' => 'Acceso denegado. Se requiere sesión de administrador para reiniciar la base de datos.'], 403);
            }
            require_once 'lib/write.php';
            handleReset($pdo, $input);
            break;
        case 'save_coupon':
            $authUser = getAuthUser($pdo);
            if (!$authUser) {
                jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
            }
            if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
                jsonResponse(['error' => 'Acceso denegado. Se requiere rol de administrador para gestionar cupones.'], 403);
            }
            $c = $input;
            $code = strtoupper(trim(preg_replace('/\s+/', '', (string)($c['code'] ?? ''))));
            if (empty($code)) {
                jsonResponse(['error' => 'Código de cupón requerido'], 400);
            }
            $discountType = (isset($c['discountType']) && $c['discountType'] === 'fixed') || (isset($c['discount_type']) && $c['discount_type'] === 'fixed') ? 'fixed' : 'percentage';
            $value = floatval($c['value'] ?? 0);
            $active = isset($c['active']) ? ($c['active'] ? 1 : 0) : 1;
            $stmt = $pdo->prepare("INSERT INTO `coupons` (code, discount_type, value, active) VALUES (:c, :t, :v, :a) ON DUPLICATE KEY UPDATE discount_type=:t, value=:v, active=:a");
            $stmt->execute([':c' => $code, ':t' => $discountType, ':v' => $value, ':a' => $active]);

            if ($active == 1) {
                try {
                    require_once __DIR__ . '/lib/push_sender.php';
                    $discText = $discountType === 'percentage' ? "{$value}% de descuento" : "\${$value} de descuento";
                    WebPushSender::notifyNewCoupon($pdo, $code, $discText);
                } catch (Exception $e) {
                    error_log("[WebPush Coupon Error] " . $e->getMessage());
                }
            }

            jsonResponse(['status' => 'success']);
            break;
        case 'delete_coupon':
            require_once 'lib/write.php';
            handleDelete($pdo, 'coupons', 'code', $input['code']);
            break;

        // --- LOGS & ACTIVIDAD ---
        case 'get_logs':
            require_once 'lib/logs.php';
            handleGetLogs($pdo);
            break;
        case 'log_activity':
            require_once 'lib/logs.php';
            handleLogActivity($pdo, $input);
            break;
        case 'clear_logs':
            require_once 'lib/logs.php';
            handleClearLogs($pdo);
            break;

        case 'upload_pwa_screenshot':
            $authUser = getAuthUser($pdo);
            if (!$authUser) {
                jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
            }
            if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
                jsonResponse(['error' => 'Acceso denegado. Se requiere rol de administrador.'], 403);
            }
            $b64Data = $input['base64'] ?? '';
            $fileName = $input['fileName'] ?? ''; // desktop.jpg or mobile.jpg

            if (empty($b64Data) || empty($fileName)) jsonResponse(['error' => 'Missing data or filename'], 400);

            // Validar nombre de archivo por seguridad
            if (!in_array($fileName, ['desktop.jpg', 'mobile.jpg'])) {
                jsonResponse(['error' => 'Invalid filename. Only desktop.jpg and mobile.jpg are allowed.'], 400);
            }

            // Decodificar Base64 de forma robusta
            $cleanB64 = (strpos($b64Data, ',') !== false) ? substr($b64Data, strpos($b64Data, ',') + 1) : $b64Data;
            $imgData = base64_decode($cleanB64);
            if ($imgData === false) jsonResponse(['error' => 'Invalid base64 image data'], 400);

            // Directorio screenshots aislado por tienda
            $screenshotsDir = TENANT_SCREENSHOTS_DIR;
            if (!is_dir($screenshotsDir)) {
                mkdir($screenshotsDir, 0755, true);
            }

            $filePath = $screenshotsDir . '/' . $fileName;

            if (file_put_contents($filePath, $imgData)) {
                $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'];
                // Usar ?t=timestamp para evitar cache
                $publicUrl = $protocol . '://' . $host . '/screenshots/' . $fileName . '?t=' . time();
                jsonResponse(['url' => $publicUrl, 'status' => 'success']);
            } else {
                jsonResponse(['error' => 'Failed to save PWA screenshot'], 500);
            }
            break;

        case 'update_pwa_icon':
            $authUser = getAuthUser($pdo);
            if (!$authUser) {
                jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
            }
            if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
                jsonResponse(['error' => 'Acceso denegado. Se requiere rol de administrador.'], 403);
            }
            $b64Data = $input['base64'] ?? '';
            if (empty($b64Data)) jsonResponse(['error' => 'Missing data'], 400);

            // Decodificar Base64 de forma robusta
            $cleanB64 = (strpos($b64Data, ',') !== false) ? substr($b64Data, strpos($b64Data, ',') + 1) : $b64Data;
            $imgData = base64_decode($cleanB64);
            if ($imgData === false) jsonResponse(['error' => 'Invalid base64 image data'], 400);

            // Ruta al icono principal aislado por tienda
            $iconPath = TENANT_ICON_PATH;
            $iconDir = dirname($iconPath);
            if (!is_dir($iconDir)) {
                @mkdir($iconDir, 0755, true);
            }

            if (file_put_contents($iconPath, $imgData)) {
                $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host = $_SERVER['HTTP_HOST'];
                $publicUrl = $protocol . '://' . $host . '/icon.png?t=' . time();
                jsonResponse(['url' => $publicUrl, 'status' => 'success']);
            } else {
                jsonResponse(['error' => 'Failed to save PWA Icon'], 500);
            }
            break;

        case 'upload_image_stealth':
            $authUser = getAuthUser($pdo);
            if (!$authUser) {
                jsonResponse(['error' => 'No autorizado. Se requiere sesión activa para subir imágenes.'], 401);
            }
            $b64Data = $input['base64'] ?? '';
            if (empty($b64Data)) jsonResponse(['error' => 'No data'], 400);

            // Decodificar Base64 de forma robusta
            $cleanB64 = (strpos($b64Data, ',') !== false) ? substr($b64Data, strpos($b64Data, ',') + 1) : $b64Data;
            $imgData = base64_decode($cleanB64);
            if ($imgData === false) jsonResponse(['error' => 'Invalid base64 image data'], 400);

            // Blindaje de seguridad: límite máximo de 10 MB para proteger memoria del servidor
            if (strlen($imgData) > 10 * 1024 * 1024) {
                jsonResponse(['error' => 'El archivo de imagen supera el límite permitido de 10 MB'], 400);
            }

            // Identificar Dominio/Tienda
            $host = $_SERVER['HTTP_HOST'];
            $storeFolder = preg_replace('/^www\./', '', $host);
            $storeFolder = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $storeFolder);

            // Crear directorio local aislado por tienda si no existe
            $uploadDir = TENANT_UPLOADS_DIR . '/' . $storeFolder;
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            // Generar nombre único
            $filename = 'img_' . uniqid() . '_' . bin2hex(random_bytes(4)) . '.jpg';
            $filePath = $uploadDir . '/' . $filename;

            // Guardar archivo
            if (file_put_contents($filePath, $imgData)) {
                // Construir URL pública (sin /public/ porque es la raíz del sitio)
                $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $publicUrl = $protocol . '://' . $host . '/uploads/' . $storeFolder . '/' . $filename;

                jsonResponse(['url' => $publicUrl]);
            } else {
                jsonResponse(['error' => 'Failed to save file'], 500);
            }
            break;

        case 'subscribe_push':
            $sub = $input;
            $keys = $sub['keys'] ?? [];
            $endpoint = $sub['endpoint'] ?? '';
            if (!empty($endpoint)) {
                $p256dh   = $keys['p256dh'] ?? '';
                $auth     = $keys['auth'] ?? '';
                $bId      = !empty($sub['branchId']) ? intval($sub['branchId']) : 1;
                $userName = !empty($sub['userName']) ? trim($sub['userName']) : null;
                $staffAuth = getAuthUser($pdo);
                if ($staffAuth && in_array($staffAuth['role'] ?? '', ['admin', 'master', 'seller', 'cashier'], true)) {
                    $userName = 'staff:' . ($staffAuth['username'] ?: ($staffAuth['role'] ?? 'admin'));
                }
                $cartJson = !empty($sub['cart']) ? safeJsonEncode($sub['cart']) : null;
                $cartUpdated = $cartJson ? date('Y-m-d H:i:s') : null;

                $stmt = $pdo->prepare("INSERT INTO `push_subscriptions` 
                    (endpoint, p256dh, auth, branch_id, user_name, cart_items, cart_updated_at, cart_notified, last_active) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, 0, NOW()) 
                    ON DUPLICATE KEY UPDATE 
                    p256dh = VALUES(p256dh), 
                    auth = VALUES(auth), 
                    branch_id = VALUES(branch_id), 
                    user_name = COALESCE(VALUES(user_name), user_name),
                    cart_items = COALESCE(VALUES(cart_items), cart_items),
                    cart_updated_at = COALESCE(VALUES(cart_updated_at), cart_updated_at),
                    last_active = NOW()");
                $stmt->execute([$endpoint, $p256dh, $auth, $bId, $userName, $cartJson, $cartUpdated]);
            }
            jsonResponse(['status' => 'success']);
            break;

        case 'sync_push_activity':
            $endpoint = $input['endpoint'] ?? '';
            if (!empty($endpoint)) {
                $hasCart = array_key_exists('cart', $input);
                $cart = $input['cart'] ?? [];
                $cartEmpty = empty($cart);
                $cartJson = $cartEmpty ? null : safeJsonEncode($cart);
                $staffAuth = getAuthUser($pdo);
                $staffTag = ($staffAuth && in_array($staffAuth['role'] ?? '', ['admin', 'master', 'seller', 'cashier'], true))
                    ? ('staff:' . ($staffAuth['username'] ?: ($staffAuth['role'] ?? 'admin')))
                    : null;

                if ($hasCart) {
                    $stmt = $pdo->prepare("UPDATE `push_subscriptions` SET 
                        cart_items = :cart, 
                        cart_updated_at = :cart_time, 
                        cart_notified = 0,
                        user_name = COALESCE(:uname, user_name),
                        last_active = NOW() 
                        WHERE endpoint = :endpoint");
                    $stmt->execute([
                        ':cart' => $cartJson,
                        ':cart_time' => $cartEmpty ? null : date('Y-m-d H:i:s'),
                        ':uname' => $staffTag,
                        ':endpoint' => $endpoint
                    ]);
                } else {
                    $stmt = $pdo->prepare("UPDATE `push_subscriptions` SET user_name = COALESCE(?, user_name), last_active = NOW() WHERE endpoint = ?");
                    $stmt->execute([$staffTag, $endpoint]);
                }
            }
            jsonResponse(['status' => 'success']);
            break;

        case 'test_push':
            $authUser = getAuthUser($pdo);
            if (!$authUser || ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master')) {
                jsonResponse(['error' => 'No autorizado. Se requiere rol de administrador.'], 403);
            }
            require_once __DIR__ . '/lib/push_sender.php';
            $storeName = WebPushSender::getStoreName($pdo);
            $endpoint = $input['endpoint'] ?? '';
            $testPayload = [
                'title' => "🔔 Notificación de Prueba - {$storeName}",
                'body'  => "El sistema Web Push nativo de {$storeName} está activo y funcionando correctamente.",
                'icon'  => './icon.png',
                'url'   => './'
            ];

            if (!empty($endpoint)) {
                $stmt = $pdo->prepare("SELECT p256dh, auth FROM `push_subscriptions` WHERE endpoint = ?");
                $stmt->execute([$endpoint]);
                $sub = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($sub) {
                    $res = WebPushSender::sendNotification($pdo, $endpoint, $sub['p256dh'], $sub['auth'], $testPayload);
                    if (!$res['success']) {
                        jsonResponse([
                            'status' => 'error',
                            'error'  => $res['error'] ?: ('El servicio Push rechazó la entrega (Código HTTP ' . $res['statusCode'] . ')'),
                            'result' => $res
                        ], 400);
                    }
                    jsonResponse(['status' => 'success', 'result' => $res]);
                } else {
                    jsonResponse(['error' => 'Endpoint no registrado en la base de datos'], 404);
                }
            } else {
                $res = WebPushSender::broadcast($pdo, $testPayload);
                if ($res['total'] === 0) {
                    jsonResponse([
                        'status' => 'error',
                        'error'  => 'No hay ningún dispositivo suscrito a notificaciones aún en la base de datos.',
                        'broadcast_result' => $res
                    ], 400);
                }
                jsonResponse(['status' => 'success', 'broadcast_result' => $res]);
            }
            break;

        case 'send_custom_push':
            $authUser = getAuthUser($pdo);
            if (!$authUser || ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master')) {
                jsonResponse(['error' => 'No autorizado. Se requiere rol de administrador.'], 403);
            }
            require_once __DIR__ . '/lib/push_sender.php';
            $title = trim($input['title'] ?? '');
            $body  = trim($input['body'] ?? '');
            $url   = trim($input['url'] ?? './');
            $targetBranch = !empty($input['branchId']) ? intval($input['branchId']) : null;

            if (empty($body)) {
                jsonResponse(['error' => 'El mensaje de la notificación no puede estar vacío.'], 400);
            }

            if (empty($title)) {
                $title = WebPushSender::getStoreName($pdo);
            }

            $payload = [
                'title' => $title,
                'body'  => $body,
                'icon'  => !empty($input['icon']) ? $input['icon'] : './icon.png',
                'url'   => $url
            ];

            $res = WebPushSender::broadcast($pdo, $payload, $targetBranch);
            jsonResponse([
                'status' => 'success',
                'message' => "Notificación enviada a {$res['success']} dispositivos.",
                'stats' => $res
            ]);
            break;

        case 'get_push_stats':
            $authUser = getAuthUser($pdo);
            if (!$authUser || ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master')) {
                jsonResponse(['error' => 'No autorizado.'], 403);
            }
            try {
                $stmt = $pdo->query("SELECT 
                    COUNT(*) as total_subscribers,
                    COUNT(CASE WHEN last_active >= (NOW() - INTERVAL 30 DAY) THEN 1 END) as active_30d,
                    COUNT(CASE WHEN cart_items IS NOT NULL AND cart_items != '' AND cart_items != '[]' THEN 1 END) as carts_pending
                    FROM `push_subscriptions`");
                $data = $stmt->fetch(PDO::FETCH_ASSOC);
                jsonResponse([
                    'total' => intval($data['total_subscribers'] ?? 0),
                    'active30d' => intval($data['active_30d'] ?? 0),
                    'cartsPending' => intval($data['carts_pending'] ?? 0)
                ]);
            } catch (Exception $e) {
                jsonResponse(['total' => 0, 'active30d' => 0, 'cartsPending' => 0]);
            }
            break;

        default:
            if (strpos($action, 'credits_') === 0) {
                require_once __DIR__ . '/lib/credits_api.php';
                handleCreditsAction($pdo, $action, $input, $branchId);
                break;
            }
            if (strpos($action, 'crm_') === 0) {
                require_once __DIR__ . '/lib/crm_api.php';
                handleCrmAction($pdo, $action, $input);
                break;
            }
            jsonResponse(['message' => 'API LYBERATE 4.0 Modular - OK', 'branch' => $branchId]);
            break;
    }
} catch (\Throwable $e) {
    jsonResponse(['error' => 'Internal Server Error', 'details' => $e->getMessage()], 500);
}
