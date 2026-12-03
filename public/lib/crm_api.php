<?php

/**
 * ARA CRM — API INTERNA PARA EL PANEL ADMINISTRATIVO DE CADA TIENDA (<CRMHub />)
 */

require_once __DIR__ . '/crm_common.php';
require_once __DIR__ . '/crm_notify.php';
require_once __DIR__ . '/crm_png.php';
require_once __DIR__ . '/crm_tools.php';
require_once __DIR__ . '/crm_ai.php';

function crmRequireStaffAuth($pdo, $requireAdmin = false)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
    }
    $role = strtolower((string)($authUser['role'] ?? ''));
    if (!in_array($role, ['admin', 'master', 'seller', 'cashier'], true)) {
        jsonResponse(['error' => 'Acceso denegado.'], 403);
    }
    if ($requireAdmin && !in_array($role, ['admin', 'master'], true)) {
        jsonResponse(['error' => 'Se requiere rol de administrador para esta acción.'], 403);
    }
    if (!$requireAdmin && !in_array($role, ['admin', 'master'], true)) {
        $perms = is_array($authUser['permissions'] ?? null) ? $authUser['permissions'] : [];
        if (!in_array('customers', $perms, true) && !in_array('orders', $perms, true) && !in_array('all', $perms, true)) {
            jsonResponse(['error' => 'No tienes permisos para acceder al CRM.'], 403);
        }
    }
    return $authUser;
}

function crmSanitizeSettingsForClient($crmSettings)
{
    // Nunca exponer llaves OpenRouter, secretos de webhook ni montos USD internos de OpenRouter
    $safe = [
        'crm_tier'               => (string)($crmSettings['crm_tier'] ?? 'off'),
        'mode'                   => (string)($crmSettings['mode'] ?? 'notify'),
        'effective_mode'         => crmEffectiveMode($crmSettings),
        'wa_engine'              => (string)($crmSettings['wa_engine'] ?? 'baileys'),
        'evolution_instance'     => (string)($crmSettings['evolution_instance'] ?? ''),
        'evolution_status'       => (string)($crmSettings['evolution_status'] ?? 'disconnected'),
        'proxy_label'            => (string)($crmSettings['proxy_label'] ?? ''),
        'ai_custom_instructions' => (string)($crmSettings['ai_custom_instructions'] ?? ''),
        'ai_monthly_msg_limit'   => intval($crmSettings['ai_monthly_msg_limit'] ?? 1500),
        'ai_monthly_msg_used'    => intval($crmSettings['ai_monthly_msg_used'] ?? 0),
        'ai_trial_msgs_left'     => intval($crmSettings['ai_trial_msgs_left'] ?? 50),
        'ai_cycle_reset_at'      => intval($crmSettings['ai_cycle_reset_at'] ?? 0),
        'human_takeover_minutes' => intval($crmSettings['human_takeover_minutes'] ?? 30),
        'hybrid_schedule_json'   => (string)($crmSettings['hybrid_schedule_json'] ?? ''),
        'owner_whatsapp'         => (string)($crmSettings['owner_whatsapp'] ?? ''),
        'notify_order_pending'   => !empty($crmSettings['notify_order_pending']),
        'notify_order_completed' => !empty($crmSettings['notify_order_completed']),
        'notify_order_cancelled' => !empty($crmSettings['notify_order_cancelled']),
        'notify_pos_receipt'     => !empty($crmSettings['notify_pos_receipt']),
        'notify_stock_arrival'   => !empty($crmSettings['notify_stock_arrival']),
        'notify_owner_daily'     => !empty($crmSettings['notify_owner_daily']),
        'campaigns_enabled'      => !empty($crmSettings['campaigns_enabled']),
        'campaign_daily_limit'   => intval($crmSettings['campaign_daily_limit'] ?? 100),
    ];
    return $safe;
}

function crmBuildSegmentPhones($pdo, $segmentType, $segmentFilter = [])
{
    $filter = is_array($segmentFilter) ? $segmentFilter : (json_decode((string)$segmentFilter, true) ?: []);
    $nowMs = intval(microtime(true) * 1000);

    // Cargar mapa de opt-out y conversaciones previas (contactos tibios)
    $warmMap = [];
    $optoutMap = [];
    foreach ($pdo->query("SELECT `customer_phone`, `wa_optout` FROM `crm_conversations`") as $row) {
        $c10 = crmCanonicalPhone10($row['customer_phone']);
        if ($c10 === '') continue;
        $warmMap[$c10] = true;
        if (!empty($row['wa_optout'])) {
            $optoutMap[$c10] = true;
        }
    }

    $candidates = [];
    if ($segmentType === 'category' || $segmentType === 'stagnant') {
        $catTarget = trim((string)($filter['category'] ?? ''));
        $prodTarget = trim((string)($filter['product_id'] ?? ''));
        $productCatsMap = [];
        if ($catTarget !== '') {
            foreach ($pdo->query("SELECT `id`, `category`, `extra_categories` FROM `products`") as $pr) {
                $productCatsMap[(string)$pr['id']] = [
                    'category' => (string)($pr['category'] ?? ''),
                    'extra'    => (string)($pr['extra_categories'] ?? ''),
                ];
            }
        }
        $ordersStmt = $pdo->query("SELECT `customer_phone`, `customer_name`, `items` FROM `orders` WHERE `status` != 'cancelled' AND `customer_phone` != '' ORDER BY `date` DESC LIMIT 2000");
        while ($ord = $ordersStmt->fetch(PDO::FETCH_ASSOC)) {
            $items = json_decode((string)$ord['items'], true) ?: [];
            $matched = false;
            foreach ($items as $it) {
                $pid = (string)($it['productId'] ?? '');
                if ($prodTarget !== '' && $pid === $prodTarget) {
                    $matched = true;
                    break;
                }
                if ($catTarget !== '' && $pid !== '' && isset($productCatsMap[$pid])) {
                    $pRow = $productCatsMap[$pid];
                    if ($pRow['category'] === $catTarget || strpos($pRow['extra'], $catTarget) !== false) {
                        $matched = true;
                        break;
                    }
                }
            }
            if ($matched) {
                $c10 = crmCanonicalPhone10($ord['customer_phone']);
                if ($c10 !== '' && !isset($candidates[$c10])) {
                    $candidates[$c10] = [
                        'phone' => crmFormatWhatsappPhone($ord['customer_phone']),
                        'name'  => (string)($ord['customer_name'] ?? 'Cliente'),
                    ];
                }
            }
        }
        // Si es stock estancado y nadie compró ese artículo antes, incluir clientes recurrentes/recientes de la misma categoría o generales
        if (empty($candidates) && $segmentType === 'stagnant') {
            $segmentType = 'recurring';
        }
    }

    if (empty($candidates) && !in_array($segmentType, ['category'], true)) {
        $sql = "SELECT `phone`, `name`, `category`, `order_count`, `last_order_date` FROM `customers` WHERE `phone` != ''";
        if ($segmentType === 'vip') {
            $sql .= " AND (`category` = 'vip' OR `total_spent` >= 100)";
        } elseif ($segmentType === 'wholesale') {
            $sql .= " AND `category` = 'wholesale'";
        } elseif ($segmentType === 'recurring') {
            $sql .= " AND `order_count` >= 2";
        } elseif ($segmentType === 'inactive_30') {
            $cut = $nowMs - (30 * 86400 * 1000);
            $sql .= " AND `last_order_date` > 0 AND `last_order_date` <= {$cut}";
        } elseif ($segmentType === 'inactive_60') {
            $cut = $nowMs - (60 * 86400 * 1000);
            $sql .= " AND `last_order_date` > 0 AND `last_order_date` <= {$cut}";
        }
        $sql .= " ORDER BY `last_order_date` DESC LIMIT 1500";

        foreach ($pdo->query($sql) as $c) {
            $c10 = crmCanonicalPhone10($c['phone']);
            if ($c10 === '' || strlen($c10) < 7) continue;
            if (!isset($candidates[$c10])) {
                $candidates[$c10] = [
                    'phone' => crmFormatWhatsappPhone($c['phone']),
                    'name'  => (string)($c['name'] ?: 'Cliente'),
                ];
            }
        }
    }

    $warmList = [];
    $coldList = [];
    $excludedOptout = 0;

    foreach ($candidates as $c10 => $entry) {
        if (isset($optoutMap[$c10])) {
            $excludedOptout++;
            continue;
        }
        $entry['warm'] = isset($warmMap[$c10]);
        if ($entry['warm']) $warmList[] = $entry;
        else $coldList[] = $entry;
    }

    // Priorizar contactos tibios (ya chatearon por WhatsApp antes = menor riesgo anti-ban)
    $ordered = array_merge($warmList, $coldList);
    return [
        'recipients'      => $ordered,
        'total_matched'   => count($ordered),
        'warm_contacts'   => count($warmList),
        'cold_contacts'   => count($coldList),
        'excluded_optout' => $excludedOptout,
    ];
}

function handleCrmAction($pdo, $action, $input)
{
    if (!crmHasTables($pdo)) {
        jsonResponse(['error' => 'Base de datos aún no migrada al esquema CRM v15.'], 409);
    }

    switch ($action) {
        case 'crm_get_state': {
            crmRequireStaffAuth($pdo, false);
            $st = crmGetSettings($pdo, true);
            $unread = intval($pdo->query("SELECT COALESCE(SUM(`unread_count`), 0) FROM `crm_conversations`")->fetchColumn() ?: 0);
            $waiting = intval($pdo->query("SELECT COUNT(*) FROM `crm_conversations` WHERE `status` = 'waiting_payment'")->fetchColumn() ?: 0);
            jsonResponse([
                'ok'                    => true,
                'settings'              => crmSanitizeSettingsForClient($st),
                'notify_config'         => crmGetNotifyConfig($pdo),
                'notify_defaults'       => crmDefaultNotifyTemplates(),
                'unread_total'          => $unread,
                'waiting_payment_count' => $waiting,
            ]);
            break;
        }

        case 'crm_get_qr': {
            crmRequireStaffAuth($pdo, true);
            $st = crmGetSettings($pdo, false);
            if (($st['crm_tier'] ?? 'off') === 'off') {
                jsonResponse(['error' => 'El módulo CRM no está activado para esta tienda.'], 403);
            }
            $inst = trim((string)($st['evolution_instance'] ?? ''));
            if ($inst === '') {
                jsonResponse(['error' => 'Instancia WhatsApp aún no aprovisionada. Solicita activación al soporte ARA.'], 400);
            }

            try {
                $stateRes = crmEvolutionRequest('GET', '/instance/connectionState/' . rawurlencode($inst), null, 10);
                $state = strtolower((string)($stateRes['instance']['state'] ?? ($stateRes['state'] ?? 'close')));
                $qrData = null;

                if ($state === 'open') {
                    $pdo->prepare("UPDATE `crm_settings` SET `evolution_status` = 'open' WHERE `id` = 1")->execute();
                } else {
                    $qrRes = crmEvolutionRequest('GET', '/instance/connect/' . rawurlencode($inst), null, 15);
                    $qrData = [
                        'base64'      => $qrRes['base64'] ?? ($qrRes['qrcode']['base64'] ?? null),
                        'code'        => $qrRes['code'] ?? ($qrRes['qrcode']['code'] ?? null),
                        'pairingCode' => $qrRes['pairingCode'] ?? null,
                    ];
                    $pdo->prepare("UPDATE `crm_settings` SET `evolution_status` = 'connecting' WHERE `id` = 1")->execute();
                }

                jsonResponse([
                    'ok'     => true,
                    'status' => $state,
                    'qr'     => $qrData,
                ]);
            } catch (\Throwable $e) {
                jsonResponse(['error' => $e->getMessage()], 502);
            }
            break;
        }

        case 'crm_restart_instance':
        case 'crm_logout_instance': {
            crmRequireStaffAuth($pdo, true);
            $st = crmGetSettings($pdo, false);
            $inst = trim((string)($st['evolution_instance'] ?? ''));
            if ($inst === '') jsonResponse(['error' => 'Instancia no configurada'], 400);
            try {
                if ($action === 'crm_restart_instance') {
                    crmEvolutionRequest('PUT', '/instance/restart/' . rawurlencode($inst), null, 15);
                } else {
                    crmEvolutionRequest('DELETE', '/instance/logout/' . rawurlencode($inst), null, 15);
                    $pdo->prepare("UPDATE `crm_settings` SET `evolution_status` = 'disconnected' WHERE `id` = 1")->execute();
                }
                jsonResponse(['ok' => true]);
            } catch (\Throwable $e) {
                jsonResponse(['error' => $e->getMessage()], 502);
            }
            break;
        }

        case 'crm_get_conversations': {
            crmRequireStaffAuth($pdo, false);
            $filter = strtolower(trim((string)($_GET['filter'] ?? 'all')));
            $search = trim((string)($_GET['search'] ?? ''));
            $limit  = max(10, min(100, intval($_GET['limit'] ?? 40)));

            $where = ['1=1'];
            $params = [];
            if (in_array($filter, ['bot', 'human', 'waiting_payment', 'closed'], true)) {
                $where[] = "`status` = ?";
                $params[] = $filter;
            }
            if ($search !== '') {
                $where[] = "(`customer_name` LIKE ? OR `customer_phone` LIKE ? OR `last_message` LIKE ?)";
                $like = '%' . $search . '%';
                $params[] = $like;
                $params[] = $like;
                $params[] = $like;
            }

            $sql = "SELECT c.*,
                    (SELECT COUNT(*) FROM `crm_order_captures` cap WHERE cap.conversation_id = c.id AND cap.review_status = 'pending_review') AS pending_captures
                    FROM `crm_conversations` c
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY c.last_message_at DESC, c.id DESC
                    LIMIT {$limit}";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $unreadTotal = intval($pdo->query("SELECT COALESCE(SUM(`unread_count`), 0) FROM `crm_conversations`")->fetchColumn() ?: 0);
            jsonResponse([
                'ok'            => true,
                'conversations' => $rows,
                'unread_total'  => $unreadTotal,
            ]);
            break;
        }

        case 'crm_get_messages': {
            crmRequireStaffAuth($pdo, false);
            $convId = trim((string)($_GET['conversation_id'] ?? ''));
            $since  = intval($_GET['since'] ?? 0);
            if ($convId === '') jsonResponse(['error' => 'conversation_id requerido'], 400);

            $stConv = $pdo->prepare("SELECT * FROM `crm_conversations` WHERE `id` = ? LIMIT 1");
            $stConv->execute([$convId]);
            $conv = $stConv->fetch(PDO::FETCH_ASSOC);
            if (!$conv) jsonResponse(['error' => 'Conversación no encontrada'], 404);

            if (intval($conv['unread_count']) > 0) {
                $pdo->prepare("UPDATE `crm_conversations` SET `unread_count` = 0 WHERE `id` = ?")->execute([$convId]);
                $conv['unread_count'] = 0;
            }

            if ($since > 0) {
                $stMsgs = $pdo->prepare("SELECT * FROM `crm_messages` WHERE `conversation_id` = ? AND `created_at` > ? ORDER BY `created_at` ASC LIMIT 100");
                $stMsgs->execute([$convId, $since]);
                $messages = $stMsgs->fetchAll(PDO::FETCH_ASSOC);
            } else {
                $stMsgs = $pdo->prepare("SELECT * FROM `crm_messages` WHERE `conversation_id` = ? ORDER BY `created_at` DESC LIMIT 80");
                $stMsgs->execute([$convId]);
                $messages = array_reverse($stMsgs->fetchAll(PDO::FETCH_ASSOC));
            }

            $canon10 = crmCanonicalPhone10($conv['customer_phone'] ?? '');
            $customer = null;
            $orders = [];
            if ($canon10 !== '') {
                $stCust = $pdo->prepare("SELECT * FROM `customers` WHERE RIGHT(REPLACE(REPLACE(`phone`, '+', ''), ' ', ''), 10) = ? LIMIT 1");
                $stCust->execute([$canon10]);
                $cRow = $stCust->fetch(PDO::FETCH_ASSOC);
                if ($cRow) $customer = mapCustomer($cRow);

                $stOrd = $pdo->prepare("SELECT * FROM `orders` WHERE RIGHT(REPLACE(REPLACE(`customer_phone`, '+', ''), ' ', ''), 10) = ? ORDER BY `date` DESC LIMIT 10");
                $stOrd->execute([$canon10]);
                $orders = array_map('mapOrder', $stOrd->fetchAll(PDO::FETCH_ASSOC));
            }

            $stCap = $pdo->prepare("SELECT * FROM `crm_order_captures` WHERE `conversation_id` = ? ORDER BY `created_at` DESC LIMIT 15");
            $stCap->execute([$convId]);
            $captures = $stCap->fetchAll(PDO::FETCH_ASSOC);

            $creditSummary = null;
            if ($canon10 !== '' && is_file(__DIR__ . '/credits_ledger.php')) {
                require_once __DIR__ . '/credits_ledger.php';
                if (creditsHasTables($pdo) && creditsIsPluginEnabled($pdo)) {
                    $stCr = $pdo->prepare("
                        SELECT `id`, `code`, `principal_usd`, `total_paid_usd`, `balance_usd`, `due_at`, `status`, `rate_policy`
                        FROM `credit_accounts`
                        WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue') AND `balance_usd` > 0.009
                        ORDER BY `issued_at` ASC
                    ");
                    $stCr->execute([$canon10]);
                    $openAccs = $stCr->fetchAll(PDO::FETCH_ASSOC);
                    $debtSum = 0.0;
                    $overdueSum = 0.0;
                    foreach ($openAccs as $oa) {
                        $bal = floatval($oa['balance_usd']);
                        $debtSum = round($debtSum + $bal, 2);
                        if (($oa['status'] ?? '') === 'overdue') {
                            $overdueSum = round($overdueSum + $bal, 2);
                        }
                    }
                    $creditSummary = [
                        'balance_usd'         => $debtSum,
                        'overdue_usd'         => $overdueSum,
                        'wallet_balance_usd'  => round(floatval($customer['walletBalanceUsd'] ?? 0), 2),
                        'open_accounts_count' => count($openAccs),
                        'open_accounts'       => $openAccs,
                    ];
                }
            }

            jsonResponse([
                'ok'             => true,
                'conversation'   => $conv,
                'messages'       => $messages,
                'customer'       => $customer,
                'orders'         => $orders,
                'captures'       => $captures,
                'credit_summary' => $creditSummary,
            ]);
            break;
        }

        case 'crm_open_or_create_chat': {
            crmRequireStaffAuth($pdo, false);
            $phone = trim((string)($input['phone'] ?? ''));
            $name  = trim((string)($input['name'] ?? ''));
            if (crmNormalizePhone($phone) === '') {
                jsonResponse(['error' => 'Número de teléfono inválido'], 400);
            }
            $conv = crmUpsertConversation($pdo, '', $phone, $name);
            jsonResponse(['ok' => true, 'conversation' => $conv]);
            break;
        }

        case 'crm_send_message': {
            $authUser = crmRequireStaffAuth($pdo, false);
            $st = crmGetSettings($pdo, false);
            if (($st['crm_tier'] ?? 'off') === 'off') {
                jsonResponse(['error' => 'El CRM está desactivado para esta tienda.'], 403);
            }

            $convId  = trim((string)($input['conversation_id'] ?? ''));
            $text    = trim((string)($input['text'] ?? ''));
            $imgB64  = trim((string)($input['image_base64'] ?? ''));
            $orderId = !empty($input['related_order_id']) ? trim((string)$input['related_order_id']) : null;
            if ($convId === '' || ($text === '' && $imgB64 === '')) {
                jsonResponse(['error' => 'Conversación y mensaje requeridos'], 400);
            }

            $stConv = $pdo->prepare("SELECT * FROM `crm_conversations` WHERE `id` = ? LIMIT 1");
            $stConv->execute([$convId]);
            $conv = $stConv->fetch(PDO::FETCH_ASSOC);
            if (!$conv) jsonResponse(['error' => 'Conversación no encontrada'], 404);

            if ($imgB64 !== '') {
                $mime = 'image/png';
                $ext  = 'png';
                $cleanB64 = $imgB64;
                if (preg_match('#^data:(image/[a-zA-Z0-9.+-]+);base64,(.+)$#s', $imgB64, $dm)) {
                    $mime = strtolower($dm[1]);
                    $ext = (strpos($mime, 'jpeg') !== false || strpos($mime, 'jpg') !== false)
                        ? 'jpg'
                        : (strpos($mime, 'webp') !== false ? 'webp' : (strpos($mime, 'gif') !== false ? 'gif' : 'png'));
                    $cleanB64 = $dm[2];
                } elseif (strpos($imgB64, ',') !== false) {
                    $cleanB64 = substr($imgB64, strpos($imgB64, ',') + 1);
                }
                $bin = base64_decode($cleanB64, true);
                if ($bin === false || strlen($bin) > 6 * 1024 * 1024) {
                    jsonResponse(['error' => 'Imagen inválida o supera el tamaño máximo de 6 MB.'], 400);
                }
                $saved = $bin ? crmSaveUploadBinary('crm_media', 'out_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext, $bin) : null;
                [$msgId] = crmReserveOutgoingMessage($pdo, $convId, 'agent', 'image', $text, $saved['url'] ?? null, $orderId, $authUser['id'] ?? null);
                try {
                    $evoRes = crmSendWhatsAppMedia($st, $conv['remote_jid'], 'image', $cleanB64, $text, 'imagen.' . $ext, $mime);
                    $waId = crmExtractWaMessageId($evoRes);
                    crmFinalizeOutgoingMessage($pdo, $msgId, $convId, 'image', $text, $waId);
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $msgId, $convId, 'image', $text, null, [], true);
                    jsonResponse(['error' => 'No se pudo enviar por WhatsApp: ' . $e->getMessage()], 502);
                }
            } else {
                [$msgId] = crmReserveOutgoingMessage($pdo, $convId, 'agent', 'text', $text, null, $orderId, $authUser['id'] ?? null);
                try {
                    $evoRes = crmSendWhatsAppText($st, $conv['remote_jid'], $text);
                    $waId = crmExtractWaMessageId($evoRes);
                    crmFinalizeOutgoingMessage($pdo, $msgId, $convId, 'text', $text, $waId);
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $msgId, $convId, 'text', $text, null, [], true);
                    jsonResponse(['error' => 'No se pudo enviar por WhatsApp: ' . $e->getMessage()], 502);
                }
            }

            $nextStatus = ($conv['status'] === 'waiting_payment') ? 'waiting_payment' : 'human';
            $silencedUntil = crmComputeTakeoverSilenceUntil($pdo, $st);
            $pdo->prepare("UPDATE `crm_conversations` SET `status` = ?, `silenced_until` = ?, `unread_count` = 0, `bot_draft` = NULL WHERE `id` = ?")
                ->execute([$nextStatus, $silencedUntil, $convId]);

            jsonResponse(['ok' => true, 'message_id' => $msgId]);
            break;
        }

        case 'crm_send_order_budget': {
            $authUser = crmRequireStaffAuth($pdo, false);
            $st = crmGetSettings($pdo, false);
            if (($st['crm_tier'] ?? 'off') === 'off') {
                jsonResponse(['error' => 'El CRM está desactivado para esta tienda.'], 403);
            }

            $orderId = trim((string)($input['order_id'] ?? ''));
            $imgB64  = trim((string)($input['image_base64'] ?? ''));
            if ($orderId === '') jsonResponse(['error' => 'order_id requerido'], 400);

            $stOrd = $pdo->prepare("SELECT * FROM `orders` WHERE `id` = ? LIMIT 1");
            $stOrd->execute([$orderId]);
            $order = $stOrd->fetch(PDO::FETCH_ASSOC);
            if (!$order) jsonResponse(['error' => 'Pedido no encontrado'], 404);

            $phone = trim((string)($order['customer_phone'] ?? ''));
            if (crmNormalizePhone($phone) === '') {
                jsonResponse(['error' => 'Este pedido no tiene un número de teléfono válido para WhatsApp.'], 400);
            }

            $conv = crmUpsertConversation($pdo, '', $phone, (string)($order['customer_name'] ?? ''));
            $storeCtx = crmGetStoreContext($pdo);
            $notifyCfg = crmGetNotifyConfig($pdo);
            $shortId = strtoupper(substr($orderId, 0, 8));
            $isPending = ($order['status'] === 'pending');
            $domain = defined('TENANT_DOMAIN') ? TENANT_DOMAIN : preg_replace('/^www\./i', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
            $vars = crmBuildOrderNotifyVars($order, $storeCtx, $notifyCfg, $domain);
            $dm = (string)($order['delivery_method'] ?? 'pos');
            $defaultTplKey = $isPending
                ? 'order_pending'
                : ($dm === 'pickup' ? 'order_completed_pickup' : ($dm === 'pos' ? 'order_completed_pos' : 'order_completed_delivery'));

            $caption = trim((string)($input['caption'] ?? '')) ?: crmRenderNotifyTemplate($notifyCfg['templates'][$defaultTplKey], $vars);

            $mediaUrl = null;
            $fileName = ($isPending ? "presupuesto_{$shortId}.png" : "comprobante_{$shortId}.png");
            if ($imgB64 !== '') {
                $cleanB64 = strpos($imgB64, ',') !== false ? substr($imgB64, strpos($imgB64, ',') + 1) : $imgB64;
                $bin = base64_decode($cleanB64, true);
                if ($bin) {
                    $saved = crmSaveUploadBinary('crm_budgets', ($isPending ? 'budget_' : 'receipt_') . "{$shortId}_" . time() . '.png', $bin);
                    $mediaUrl = $saved['url'] ?? null;
                }
            } else {
                $png = crmGenerateBudgetPng($pdo, $order, $storeCtx, $isPending ? 'budget' : 'receipt');
                if (!$png) jsonResponse(['error' => 'No se pudo generar la imagen PNG del documento en el servidor.'], 500);
                $cleanB64 = $png['base64'];
                $mediaUrl = $png['url'];
                $fileName = $png['fileName'];
            }

            [$msgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'agent', 'image', $caption, $mediaUrl, $orderId, $authUser['id'] ?? null);
            try {
                $evoRes = crmSendWhatsAppMedia($st, $conv['remote_jid'], 'image', $cleanB64, $caption, $fileName, 'image/png');
                $waId = crmExtractWaMessageId($evoRes);
                crmFinalizeOutgoingMessage($pdo, $msgId, $conv['id'], 'image', $caption, $waId);
                jsonResponse([
                    'ok'              => true,
                    'conversation_id' => $conv['id'],
                    'message_id'      => $msgId,
                    'media_url'       => $mediaUrl,
                ]);
            } catch (\Throwable $e) {
                crmFinalizeOutgoingMessage($pdo, $msgId, $conv['id'], 'image', $caption, null, [], true);
                jsonResponse(['error' => 'Error enviando presupuesto por WhatsApp: ' . $e->getMessage()], 502);
            }
            break;
        }

        case 'crm_update_conversation': {
            crmRequireStaffAuth($pdo, false);
            $convId = trim((string)($input['conversation_id'] ?? ''));
            if ($convId === '') jsonResponse(['error' => 'conversation_id requerido'], 400);

            $updates = [];
            $params  = [];
            if (!empty($input['resume_bot'])) {
                $updates[] = "`status` = 'bot'";
                $updates[] = "`silenced_until` = 0";
            } else {
                if (isset($input['status']) && in_array($input['status'], ['bot', 'human', 'waiting_payment', 'closed'], true)) {
                    $updates[] = "`status` = ?";
                    $params[] = $input['status'];
                }
                if (isset($input['silence_minutes'])) {
                    $mins = max(0, intval($input['silence_minutes']));
                    $updates[] = "`silenced_until` = ?";
                    $params[] = $mins > 0 ? (time() + ($mins * 60)) : 0;
                } elseif (!empty($input['use_default_silence']) || (($input['status'] ?? '') === 'human')) {
                    $stCur = crmGetSettings($pdo, false);
                    $updates[] = "`silenced_until` = ?";
                    $params[] = crmComputeTakeoverSilenceUntil($pdo, $stCur);
                }
            }
            if (array_key_exists('crm_profile_json', $input)) {
                $updates[] = "`crm_profile_json` = ?";
                $params[] = is_string($input['crm_profile_json']) ? $input['crm_profile_json'] : json_encode($input['crm_profile_json']);
            }
            if (!empty($input['clear_draft'])) {
                $updates[] = "`bot_draft` = NULL";
            }
            if (!empty($updates)) {
                $params[] = $convId;
                $pdo->prepare("UPDATE `crm_conversations` SET " . implode(', ', $updates) . " WHERE `id` = ?")->execute($params);
            }
            jsonResponse(['ok' => true]);
            break;
        }

        case 'crm_review_capture': {
            $authUser = crmRequireStaffAuth($pdo, false);
            $capId    = trim((string)($input['capture_id'] ?? ''));
            $decision = trim((string)($input['decision'] ?? ''));
            $orderId  = !empty($input['order_id']) ? trim((string)$input['order_id']) : null;
            $creditId = !empty($input['credit_id']) ? trim((string)$input['credit_id']) : null;
            if ($capId === '' || !in_array($decision, ['approved_by_human', 'rejected_by_human'], true)) {
                jsonResponse(['error' => 'Datos inválidos para revisar comprobante'], 400);
            }

            $pdo->prepare("
                UPDATE `crm_order_captures`
                SET `review_status` = ?, `reviewed_by` = ?, `order_id` = COALESCE(?, `order_id`), `credit_id` = COALESCE(?, `credit_id`)
                WHERE `id` = ?
            ")->execute([$decision, (string)($authUser['name'] ?? 'Admin'), $orderId, $creditId, $capId]);

            if (!empty($input['conversation_id'])) {
                if ($decision === 'approved_by_human') {
                    $pdo->prepare("UPDATE `crm_conversations` SET `status` = 'bot', `silenced_until` = 0 WHERE `id` = ?")
                        ->execute([$input['conversation_id']]);
                } else {
                    $silUntil = crmComputeTakeoverSilenceUntil($pdo, crmGetSettings($pdo, false));
                    $pdo->prepare("UPDATE `crm_conversations` SET `status` = 'human', `silenced_until` = ? WHERE `id` = ?")
                        ->execute([$silUntil, $input['conversation_id']]);
                }
            }
            jsonResponse(['ok' => true]);
            break;
        }

        case 'crm_save_settings': {
            crmRequireStaffAuth($pdo, true);
            $cur = crmGetSettings($pdo, false);
            if (($cur['crm_tier'] ?? 'off') === 'off') {
                jsonResponse(['error' => 'El CRM aún no está habilitado para esta tienda.'], 403);
            }

            $mode = (string)($input['mode'] ?? $cur['mode']);
            if (!in_array($mode, ['off', 'notify', 'copilot', 'auto'], true)) {
                $mode = 'notify';
            }
            if (($cur['crm_tier'] === 'whatsapp') && in_array($mode, ['copilot', 'auto'], true) && intval($cur['ai_trial_msgs_left']) <= 0) {
                jsonResponse(['error' => 'Se agotaron los 50 mensajes de prueba IA. Activa el plan Piloto Automático IA para usar modo Auto o Copiloto.'], 403);
            }

            $schedJson = array_key_exists('hybrid_schedule_json', $input)
                ? (is_string($input['hybrid_schedule_json']) ? $input['hybrid_schedule_json'] : json_encode($input['hybrid_schedule_json']))
                : $cur['hybrid_schedule_json'];

            $stmt = $pdo->prepare("
                UPDATE `crm_settings`
                SET `mode` = ?,
                    `ai_custom_instructions` = ?,
                    `human_takeover_minutes` = ?,
                    `hybrid_schedule_json` = ?,
                    `owner_whatsapp` = ?,
                    `notify_order_pending` = ?,
                    `notify_order_completed` = ?,
                    `notify_order_cancelled` = ?,
                    `notify_pos_receipt` = ?,
                    `notify_stock_arrival` = ?,
                    `notify_owner_daily` = ?
                WHERE `id` = 1
            ");
            $stmt->execute([
                $mode,
                trim((string)($input['ai_custom_instructions'] ?? $cur['ai_custom_instructions'])),
                max(1, min(1440, intval($input['human_takeover_minutes'] ?? $cur['human_takeover_minutes']))),
                $schedJson,
                crmNormalizePhone($input['owner_whatsapp'] ?? $cur['owner_whatsapp']),
                !empty($input['notify_order_pending']) ? 1 : 0,
                !empty($input['notify_order_completed']) ? 1 : 0,
                !empty($input['notify_order_cancelled']) ? 1 : 0,
                !empty($input['notify_pos_receipt']) ? 1 : 0,
                !empty($input['notify_stock_arrival']) ? 1 : 0,
                !empty($input['notify_owner_daily']) ? 1 : 0,
            ]);

            $savedNotifyCfg = (isset($input['notify_config']) && is_array($input['notify_config']))
                ? crmSaveNotifyConfig($pdo, $input['notify_config'])
                : crmGetNotifyConfig($pdo);

            jsonResponse([
                'ok'            => true,
                'settings'      => crmSanitizeSettingsForClient(crmGetSettings($pdo, false)),
                'notify_config' => $savedNotifyCfg,
            ]);
            break;
        }

        case 'crm_test_notify': {
            crmRequireStaffAuth($pdo, true);
            $st = crmGetSettings($pdo, false);
            if (($st['crm_tier'] ?? 'off') === 'off') {
                jsonResponse(['error' => 'El CRM no está activado para esta tienda.'], 403);
            }
            if (empty($st['evolution_instance'])) {
                jsonResponse(['error' => 'La tienda aún no tiene instancia WhatsApp configurada.'], 400);
            }

            $tplKey = trim((string)($input['template_key'] ?? 'order_pending'));
            $allowedKeys = array_merge(array_keys(crmDefaultNotifyTemplates()), ['daily_summary', 'low_stock']);
            if (!in_array($tplKey, $allowedKeys, true)) {
                jsonResponse(['error' => 'Tipo de aviso de prueba inválido.'], 400);
            }

            $targetPhone = crmNormalizePhone($input['target_phone'] ?? ($st['owner_whatsapp'] ?? ''));
            if ($targetPhone === '') {
                jsonResponse(['error' => 'Indica un número WhatsApp destino (o guarda el WhatsApp del Dueño) para enviar la prueba.'], 400);
            }

            // Fusionar configuración guardada con vista previa sin guardar del editor
            $notifyCfg = crmGetNotifyConfig($pdo);
            if (isset($input['notify_config']) && is_array($input['notify_config'])) {
                $ov = $input['notify_config'];
                foreach (['send_receipt_png_completed', 'include_items_in_text', 'include_payment_in_pending', 'quiet_hours_enabled', 'dispatch_owner_alert'] as $bk) {
                    if (array_key_exists($bk, $ov)) $notifyCfg[$bk] = !empty($ov[$bk]);
                }
                if (array_key_exists('payment_instructions', $ov)) {
                    $notifyCfg['payment_instructions'] = mb_substr(trim((string)$ov['payment_instructions']), 0, 800, 'UTF-8');
                }
                if (isset($ov['templates']) && is_array($ov['templates'])) {
                    foreach ($ov['templates'] as $tk => $tv) {
                        if (isset($notifyCfg['templates'][$tk]) && trim((string)$tv) !== '') {
                            $notifyCfg['templates'][$tk] = mb_substr(trim((string)$tv), 0, 1500, 'UTF-8');
                        }
                    }
                }
            }

            $storeCtx = crmGetStoreContext($pdo);
            $storeCtx['settings']['crm_notify_config'] = $notifyCfg;
            $domain = defined('TENANT_DOMAIN') ? TENANT_DOMAIN : preg_replace('/^www\./i', '', (string)($_SERVER['HTTP_HOST'] ?? ''));
            $storeName = trim((string)($storeCtx['settings']['storeName'] ?? 'Tienda ARA')) ?: 'Tienda ARA';
            $sym  = (string)($storeCtx['currencySymbol'] ?? '$');
            $rate = floatval($storeCtx['activeRate'] ?? 0);

            // Cargar orden real reciente o generar ejemplo realista
            $sampleOrder = null;
            try {
                $sampleOrder = $pdo->query("SELECT * FROM `orders` ORDER BY `date` DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (\Throwable $e) {}
            if (!$sampleOrder) {
                $sampleOrder = [
                    'id'               => 'DEMO2026',
                    'branch_id'        => intval($storeCtx['branches'][0]['id'] ?? 1),
                    'pickup_branch_id' => intval($storeCtx['branches'][0]['id'] ?? 1),
                    'customer_name'    => 'María Prueba',
                    'customer_phone'   => $targetPhone,
                    'customer_address' => 'Av. Principal, Edif. Centro, Piso 2',
                    'items'            => json_encode([
                        ['productTitle' => 'Producto Destacado A', 'quantity' => 2, 'price' => 15.00, 'selectedOptions' => ['Negro', 'M']],
                        ['productTitle' => 'Accesorio Premium B', 'quantity' => 1, 'price' => 15.00],
                    ], JSON_UNESCAPED_UNICODE),
                    'subtotal'         => 45.00,
                    'discount'         => 0,
                    'total'            => 45.00,
                    'status'           => 'pending',
                    'date'             => intval(microtime(true) * 1000),
                    'payment_method'   => 'Pago Móvil',
                    'delivery_method'  => 'delivery',
                ];
            }

            if ($tplKey === 'order_completed_pickup') {
                $sampleOrder['status'] = 'completed';
                $sampleOrder['delivery_method'] = 'pickup';
            } elseif ($tplKey === 'order_completed_delivery') {
                $sampleOrder['status'] = 'completed';
                $sampleOrder['delivery_method'] = 'delivery';
            } elseif ($tplKey === 'order_completed_pos') {
                $sampleOrder['status'] = 'completed';
                $sampleOrder['delivery_method'] = 'pos';
            } elseif (in_array($tplKey, ['order_pending', 'order_pending_remind'], true)) {
                $sampleOrder['status'] = 'pending';
            }

            $finalText = '';
            $png = null;

            if ($tplKey === 'daily_summary') {
                $todayStartMs = strtotime(date('Y-m-d 00:00:00')) * 1000;
                $stOrd = $pdo->prepare("SELECT `status`, `total`, `payment_method` FROM `orders` WHERE `date` >= ?");
                $stOrd->execute([$todayStartMs]);
                $rows = $stOrd->fetchAll(PDO::FETCH_ASSOC);
                $cnt = 0; $tot = 0.0; $pend = 0; $byPay = [];
                foreach ($rows as $r) {
                    if (($r['status'] ?? '') === 'completed') {
                        $cnt++;
                        $tot += floatval($r['total']);
                        $pm = trim((string)($r['payment_method'] ?? '')) ?: 'Sin método';
                        $byPay[$pm] = ($byPay[$pm] ?? 0.0) + floatval($r['total']);
                    } elseif (($r['status'] ?? '') === 'pending') {
                        $pend++;
                    }
                }
                $bsPart = ($rate > 0 && $tot > 0) ? (' (Bs ' . number_format($tot * $rate, 2, ',', '.') . ')') : '';
                $lines = [
                    "*Cierre diario de {$storeName}* (" . date('d/m/Y') . ")",
                    "",
                    "*Ventas completadas hoy:* {$cnt} (*{$sym}" . number_format($tot, 2) . "*{$bsPart})",
                    "*Pendientes por cobrar:* {$pend}",
                ];
                if (!empty($byPay)) {
                    arsort($byPay);
                    $lines[] = "";
                    $lines[] = "*Por método de pago:*";
                    foreach (array_slice($byPay, 0, 5, true) as $pmN => $pmA) {
                        $lines[] = "- {$pmN}: {$sym}" . number_format($pmA, 2);
                    }
                }
                $finalText = implode("\n", $lines);
            } elseif ($tplKey === 'low_stock') {
                $pSample = $pdo->query("SELECT `title`, `code`, `min_stock` FROM `products` WHERE `is_visible` = 1 ORDER BY `created_at` DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $pTitle = $pSample['title'] ?? 'Producto de Ejemplo';
                $pCode  = !empty($pSample['code']) ? " (Cód: {$pSample['code']})" : '';
                $pMin   = intval($pSample['min_stock'] ?? 5);
                $bName  = $storeCtx['branches'][0]['name'] ?? 'Sede Principal';
                $finalText = "*Stock bajo* ({$storeName})\n"
                    . "- Producto: *{$pTitle}*{$pCode}\n"
                    . "- Sede: {$bName}\n"
                    . "- Stock actual: *2 ud.* (Mínimo: {$pMin})\n"
                    . "- Origen: Prueba del sistema";
            } elseif ($tplKey === 'waitlist_restock') {
                $pSample = $pdo->query("SELECT `id`, `title`, `price`, `sale_price`, `pricing_type`, `metal_type`, `weight_gram`, `making_cost`, `making_cost_type` FROM `products` WHERE `is_visible` = 1 ORDER BY `created_at` DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $pTitle = $pSample['title'] ?? 'Producto Estrella';
                $pPrice = $pSample ? crmComputeProductPrice($pSample, null, $storeCtx) : 25.00;
                $pBs    = $rate > 0 ? ('Bs ' . number_format($pPrice * $rate, 2, ',', '.')) : '';
                $pLink  = $domain !== ''
                    ? ("https://{$domain}/product/" . crmSlugify($pTitle) . '--' . rawurlencode((string)($pSample['id'] ?? 'demo')))
                    : 'https://tutienda.com/product/ejemplo';
                $finalText = crmRenderNotifyTemplate($notifyCfg['templates']['waitlist_restock'], [
                    'tienda'          => $storeName,
                    'producto'        => $pTitle,
                    'precio'          => $sym . number_format($pPrice, 2),
                    'precio_bs'       => $pBs,
                    'precio_bs_paren' => $pBs !== '' ? " ({$pBs})" : '',
                    'link'            => $pLink,
                ]);
            } elseif ($tplKey === 'capture_ack') {
                $finalText = crmRenderNotifyTemplate($notifyCfg['templates']['capture_ack'], [
                    'cliente'      => 'María',
                    'tienda'       => $storeName,
                    'pedido'       => 'A1B2C3D4',
                    'pedido_paren' => ' (Ref #A1B2C3D4)',
                ]);
            } elseif (in_array($tplKey, ['welcome_work', 'welcome_offhours'], true)) {
                $hoursTxt = trim((string)($storeCtx['settings']['businessHours'] ?? '')) ?: ($notifyCfg['work_start'] . ' – ' . $notifyCfg['work_end']);
                $finalText = crmRenderNotifyTemplate($notifyCfg['templates'][$tplKey], [
                    'cliente'     => 'María',
                    'tienda'      => $storeName,
                    'link_tienda' => $domain !== '' ? ("https://{$domain}") : 'https://tutienda.com',
                    'horario'     => $hoursTxt,
                ]);
            } elseif (strpos($tplKey, 'credit_') === 0) {
                require_once __DIR__ . '/credits_dunning.php';
                $vars = creditsBuildNotifyVars($pdo, $targetPhone, $storeCtx, [
                    'customer_name'    => 'María Prueba',
                    'codigo'           => 'CRED-DEMO01',
                    'receipt_code'     => 'ABO-DEMO01',
                    'principal_usd'    => 60.00,
                    'down_payment_usd' => 20.00,
                    'paid_usd'         => ($tplKey === 'credit_paid_off' ? 40.00 : 15.00),
                    'remaining_usd'    => ($tplKey === 'credit_paid_off' ? 0.00 : ($tplKey === 'credit_payment_receipt' ? 25.00 : 40.00)),
                    'payment_method'   => 'Pago Móvil',
                    'reference_code'   => '00459182',
                ]);
                $finalText = crmRenderNotifyTemplate($notifyCfg['templates'][$tplKey] ?? '', $vars);
            } else {
                $vars = crmBuildOrderNotifyVars($sampleOrder, $storeCtx, $notifyCfg, $domain);
                $finalText = crmRenderNotifyTemplate($notifyCfg['templates'][$tplKey], $vars);
                if ($tplKey === 'order_pending') {
                    $png = crmGenerateBudgetPng($pdo, $sampleOrder, $storeCtx, 'budget');
                } elseif (in_array($tplKey, ['order_completed_pickup', 'order_completed_delivery', 'order_completed_pos'], true) && !empty($notifyCfg['send_receipt_png_completed'])) {
                    $png = crmGenerateBudgetPng($pdo, $sampleOrder, $storeCtx, 'receipt');
                }
            }

            $sendText = $finalText . "\n\n_(Mensaje de prueba - {$storeName})_";
            try {
                if ($png) {
                    crmSendWhatsAppMedia($st, $targetPhone, 'image', $png['base64'], $sendText, $png['fileName'], 'image/png');
                } else {
                    crmSendWhatsAppText($st, $targetPhone, $sendText);
                }
                jsonResponse([
                    'ok'           => true,
                    'sent_to'      => crmFormatWhatsappPhone($targetPhone),
                    'template_key' => $tplKey,
                    'preview'      => $finalText,
                    'media_url'    => $png ? $png['url'] : null,
                ]);
            } catch (\Throwable $e) {
                jsonResponse(['error' => 'No se pudo enviar la prueba por WhatsApp: ' . $e->getMessage()], 502);
            }
            break;
        }

        case 'crm_get_insights': {
            crmRequireStaffAuth($pdo, false);
            $missedAgg = $pdo->query("
                SELECT LOWER(TRIM(`query_text`)) AS query_text, `reason`, COUNT(*) AS total, MAX(`created_at`) AS last_at
                FROM `crm_missed_searches`
                GROUP BY LOWER(TRIM(`query_text`)), `reason`
                ORDER BY total DESC, last_at DESC
                LIMIT 30
            ")->fetchAll(PDO::FETCH_ASSOC);

            $waitlist = $pdo->query("
                SELECT w.*, p.title AS product_title, p.code AS product_code
                FROM `crm_waitlist` w
                LEFT JOIN `products` p ON p.id = w.product_id
                ORDER BY w.notified ASC, w.created_at DESC
                LIMIT 60
            ")->fetchAll(PDO::FETCH_ASSOC);

            jsonResponse([
                'ok'              => true,
                'missed_searches' => $missedAgg,
                'waitlist'        => $waitlist,
            ]);
            break;
        }

        case 'crm_save_waitlist': {
            crmRequireStaffAuth($pdo, false);
            $prodId = trim((string)($input['product_id'] ?? ''));
            $phone  = crmNormalizePhone($input['customer_phone'] ?? '');
            if ($prodId === '' || $phone === '') {
                jsonResponse(['error' => 'Producto y teléfono requeridos'], 400);
            }
            $id = 'wl_' . bin2hex(random_bytes(8));
            $pdo->prepare("INSERT INTO `crm_waitlist` (`id`, `product_id`, `variant_id`, `customer_phone`, `notified`, `created_at`) VALUES (?, ?, ?, ?, 0, ?)")
                ->execute([$id, $prodId, !empty($input['variant_id']) ? (string)$input['variant_id'] : null, $phone, intval(microtime(true) * 1000)]);
            jsonResponse(['ok' => true, 'id' => $id]);
            break;
        }

        case 'crm_delete_waitlist': {
            crmRequireStaffAuth($pdo, false);
            $id = trim((string)($input['id'] ?? ''));
            if ($id !== '') {
                $pdo->prepare("DELETE FROM `crm_waitlist` WHERE `id` = ?")->execute([$id]);
            }
            jsonResponse(['ok' => true]);
            break;
        }

        case 'crm_sandbox_chat': {
            crmRequireStaffAuth($pdo, true);
            $st = crmGetSettings($pdo, false);
            if (($st['crm_tier'] ?? 'off') === 'off') {
                jsonResponse(['error' => 'Módulo de mensajería no habilitado.'], 403);
            }
            if ($st['crm_tier'] === 'whatsapp' && intval($st['ai_trial_msgs_left']) <= 0) {
                jsonResponse(['error' => 'Sin mensajes de prueba disponibles para este canal.'], 403);
            }

            $msg = trim((string)($input['message'] ?? ''));
            if ($msg === '') jsonResponse(['error' => 'Escribe un mensaje para probar la respuesta.'], 400);
            if (isset($input['custom_instructions'])) {
                $st['ai_custom_instructions'] = (string)$input['custom_instructions'];
            }

            $storeCtx = crmGetStoreContext($pdo);
            $fakeConv = [
                'id'             => 'sandbox',
                'customer_phone' => trim((string)($input['phone'] ?? '584120000000')),
                'customer_name'  => 'Cliente de Prueba',
            ];
            $notifyOverride = isset($input['notify_config']) && is_array($input['notify_config'])
                ? $input['notify_config']
                : [];
            try {
                $res = crmRunAgentTurn($pdo, $fakeConv, $st, $storeCtx, $msg, [
                    'sandbox'         => true,
                    'history'         => $input['history'] ?? [],
                    'notify_override' => $notifyOverride,
                ]);
                jsonResponse(array_merge(['ok' => true], $res));
            } catch (\Throwable $e) {
                jsonResponse(['error' => 'No se pudo generar la respuesta de prueba: ' . $e->getMessage()], 500);
            }
            break;
        }

        // --- CAMPAÑAS WHATSAPP ANTI-BAN ---
        case 'crm_preview_campaign_segment': {
            crmRequireStaffAuth($pdo, true);
            $segType = trim((string)($input['segment_type'] ?? 'all'));
            $filter  = $input['segment_filter'] ?? [];
            $res = crmBuildSegmentPhones($pdo, $segType, $filter);
            jsonResponse([
                'ok'              => true,
                'total_matched'   => $res['total_matched'],
                'warm_contacts'   => $res['warm_contacts'],
                'cold_contacts'   => $res['cold_contacts'],
                'excluded_optout' => $res['excluded_optout'],
                'sample'          => array_slice($res['recipients'], 0, 8),
            ]);
            break;
        }

        case 'crm_get_campaigns': {
            crmRequireStaffAuth($pdo, true);
            $camps = $pdo->query("SELECT * FROM `crm_campaigns` ORDER BY `created_at` DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($camps as &$c) {
                $attributedOrders = 0;
                $attributedRevenue = 0.0;
                try {
                    if (!empty($c['coupon_code'])) {
                        $stCoup = $pdo->prepare("SELECT COUNT(*) AS cnt, COALESCE(SUM(`total`), 0) AS rev FROM `orders` WHERE `coupon_code` = ? AND `date` >= ? AND `status` != 'cancelled'");
                        $stCoup->execute([strtoupper(trim((string)$c['coupon_code'])), intval($c['created_at'])]);
                        $rowC = $stCoup->fetch(PDO::FETCH_ASSOC);
                        $attributedOrders  = intval($rowC['cnt'] ?? 0);
                        $attributedRevenue = round(floatval($rowC['rev'] ?? 0), 2);
                    } else {
                        $stAttr = $pdo->prepare("
                            SELECT COUNT(*) AS cnt, COALESCE(SUM(o.total), 0) AS rev
                            FROM `orders` o
                            WHERE o.status != 'cancelled'
                              AND EXISTS (
                                  SELECT 1 FROM `crm_campaign_recipients` r
                                  WHERE r.campaign_id = ?
                                    AND r.status IN ('sent', 'replied')
                                    AND r.sent_at IS NOT NULL
                                    AND RIGHT(REPLACE(REPLACE(o.customer_phone, '+', ''), ' ', ''), 10) = RIGHT(REPLACE(REPLACE(r.customer_phone, '+', ''), ' ', ''), 10)
                                    AND o.date >= r.sent_at
                                    AND o.date <= (r.sent_at + 604800000)
                              )
                        ");
                        $stAttr->execute([$c['id']]);
                        $rowA = $stAttr->fetch(PDO::FETCH_ASSOC);
                        $attributedOrders  = intval($rowA['cnt'] ?? 0);
                        $attributedRevenue = round(floatval($rowA['rev'] ?? 0), 2);
                    }
                } catch (\Throwable $e) {
                }
                $c['attributed_orders']  = $attributedOrders;
                $c['attributed_revenue'] = $attributedRevenue;
            }
            unset($c);
            jsonResponse(['ok' => true, 'campaigns' => $camps]);
            break;
        }

        case 'crm_create_campaign': {
            $authUser = crmRequireStaffAuth($pdo, true);
            $st = crmGetSettings($pdo, false);
            if (($st['crm_tier'] ?? 'off') !== 'ai' || empty($st['campaigns_enabled'])) {
                jsonResponse(['error' => 'Las Campañas WhatsApp están reservadas para el plan Piloto Automático IA habilitado por Super-Admin.'], 403);
            }

            $name = trim((string)($input['name'] ?? ''));
            $tpl  = trim((string)($input['message_template'] ?? ''));
            $segType = trim((string)($input['segment_type'] ?? 'all'));
            $segFilter = $input['segment_filter'] ?? [];
            $mediaUrl = trim((string)($input['media_url'] ?? ''));
            $couponCode = strtoupper(trim((string)($input['coupon_code'] ?? '')));
            $startNow = !isset($input['start_now']) || !empty($input['start_now']);

            if ($name === '' || $tpl === '') {
                jsonResponse(['error' => 'Nombre y plantilla del mensaje son obligatorios.'], 400);
            }

            $segData = crmBuildSegmentPhones($pdo, $segType, $segFilter);
            if ($segData['total_matched'] === 0) {
                jsonResponse(['error' => 'No hay destinatarios disponibles (o todos solicitaron PARAR).'], 400);
            }

            $campId = 'camp_' . bin2hex(random_bytes(8));
            $nowMs  = intval(microtime(true) * 1000);
            $status = $startNow ? 'running' : 'draft';

            $pdo->beginTransaction();
            try {
                $pdo->prepare("
                    INSERT INTO `crm_campaigns` (`id`, `name`, `segment_type`, `segment_filter`, `message_template`, `media_url`, `coupon_code`, `status`, `total_targets`, `created_by`, `created_at`)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    $campId,
                    $name,
                    $segType,
                    json_encode($segFilter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    $tpl,
                    $mediaUrl !== '' ? $mediaUrl : null,
                    $couponCode !== '' ? $couponCode : null,
                    $status,
                    $segData['total_matched'],
                    (string)($authUser['name'] ?? 'Admin'),
                    $nowMs,
                ]);

                $insRec = $pdo->prepare("INSERT INTO `crm_campaign_recipients` (`id`, `campaign_id`, `customer_phone`, `status`) VALUES (?, ?, ?, 'queued')");
                foreach (array_values($segData['recipients']) as $idx => $r) {
                    $recId = sprintf('crec_%06d_%s', $idx, bin2hex(random_bytes(4)));
                    $insRec->execute([$recId, $campId, $r['phone']]);
                }
                $pdo->commit();
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                jsonResponse(['error' => 'Error creando campaña: ' . $e->getMessage()], 500);
            }

            if ($startNow) {
                crmEnqueueJob($pdo, 'campaign_msg', ['campaign_id' => $campId], 2, null, 'camp:' . $campId);
            }

            jsonResponse([
                'ok'            => true,
                'campaign_id'   => $campId,
                'total_targets' => $segData['total_matched'],
            ]);
            break;
        }

        case 'crm_toggle_campaign': {
            crmRequireStaffAuth($pdo, true);
            $campId = trim((string)($input['campaign_id'] ?? ''));
            $nextStatus = trim((string)($input['status'] ?? ''));
            if ($campId === '' || !in_array($nextStatus, ['running', 'paused', 'cancelled'], true)) {
                jsonResponse(['error' => 'Parámetros inválidos'], 400);
            }
            $pdo->prepare("UPDATE `crm_campaigns` SET `status` = ? WHERE `id` = ?")->execute([$nextStatus, $campId]);
            $pdo->prepare("DELETE FROM `crm_jobs` WHERE `dedup_key` = ? AND `locked` = 0")->execute(['camp:' . $campId]);
            if ($nextStatus === 'running') {
                crmEnqueueJob($pdo, 'campaign_msg', ['campaign_id' => $campId], 2, null, 'camp:' . $campId);
            }
            jsonResponse(['ok' => true, 'status' => $nextStatus]);
            break;
        }

        case 'crm_delete_campaign': {
            crmRequireStaffAuth($pdo, true);
            $campId = trim((string)($input['campaign_id'] ?? ''));
            if ($campId !== '') {
                $pdo->prepare("DELETE FROM `crm_jobs` WHERE `dedup_key` = ? AND `locked` = 0")->execute(['camp:' . $campId]);
                $pdo->prepare("DELETE FROM `crm_campaign_recipients` WHERE `campaign_id` = ?")->execute([$campId]);
                $pdo->prepare("DELETE FROM `crm_campaigns` WHERE `id` = ?")->execute([$campId]);
            }
            jsonResponse(['ok' => true]);
            break;
        }

        default:
            jsonResponse(['error' => 'Acción CRM desconocida'], 404);
    }
}
