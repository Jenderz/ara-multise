<?php

/**
 * ARA CRM MULTITENANT WORKER (systemd / CLI)
 *
 * Procesa trabajos en `crm_jobs` fuera del pool PHP-FPM de las tiendas:
 *   - `ai_reply`: Debounce 4s, Whisper (Groq), Vision (Qwen VL), Agente IA Qwen + 9 tools
 *   - `order_notify`: Presupuestos PNG, confirmaciones de pago, cancelaciones y despacho
 *   - `waitlist_notify`: Avisos de reposición con jitter anti-ban
 *   - `campaign_msg`: Cola de goteo anti-ban (20-45s, horario diurno, Spintax, opt-out)
 *   - `owner_report`: Alertas de merma y resumen nocturno al dueño
 *
 * Uso:
 *   php ara-crm-worker.php --tenants-dir=/home/ara-core/tenants
 *   php ara-crm-worker.php --tenants-dir=/home/ara-core/tenants --once
 */

if (php_sapi_name() !== 'cli' && !defined('STDIN')) {
    http_response_code(403);
    echo json_encode(['error' => 'Solo ejecutable por CLI']);
    exit(1);
}

$coreDir    = dirname(__DIR__);
$tenantsDir = '/home/ara-core/tenants';
$onlyDomain = '';
$runOnce    = false;
$sleepSec   = 2;

foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--tenants-dir=') === 0) {
        $tenantsDir = rtrim(trim(substr($arg, 14)), '/\\');
    } elseif (strpos($arg, '--only=') === 0) {
        $onlyDomain = strtolower(trim(substr($arg, 7)));
    } elseif ($arg === '--once') {
        $runOnce = true;
    } elseif (strpos($arg, '--sleep=') === 0) {
        $sleepSec = max(1, min(30, intval(substr($arg, 8))));
    }
}

define('ARA_CORE_DIR', $coreDir);

require_once $coreDir . '/lib/helpers.php';
require_once $coreDir . '/lib/crm_common.php';
require_once $coreDir . '/lib/crm_notify.php';
require_once $coreDir . '/lib/crm_png.php';
require_once $coreDir . '/lib/crm_tools.php';
require_once $coreDir . '/lib/crm_ai.php';
require_once $coreDir . '/lib/push_sender.php';

date_default_timezone_set('America/Caracas');

$running = true;
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$running) { $running = false; });
    pcntl_signal(SIGINT, function () use (&$running) { $running = false; });
}

function workerWriteHeartbeat($processedTotal, $tenantsCount)
{
    $logDir = '/home/ara-core/logs';
    $hbFile = is_dir($logDir) && is_writable($logDir)
        ? $logDir . '/ara-crm-worker.heartbeat'
        : rtrim(sys_get_temp_dir(), '/\\') . '/ara_crm_worker.heartbeat';

    @file_put_contents($hbFile, json_encode([
        'pid'             => function_exists('getmypid') ? getmypid() : 0,
        'ts'              => time(),
        'updated_at'      => date('Y-m-d H:i:s'),
        'processed_total' => $processedTotal,
        'tenants_active'  => $tenantsCount,
    ], JSON_UNESCAPED_SLASHES));
}

function workerNotifyStaff($pdo, $title, $body)
{
    try {
        $subs = $pdo->query("SELECT endpoint, p256dh, auth FROM `push_subscriptions` WHERE `user_name` LIKE 'staff:%'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($subs as $sub) {
            WebPushSender::sendNotification($pdo, $sub['endpoint'], $sub['p256dh'], $sub['auth'], [
                'title' => $title,
                'body'  => $body,
                'icon'  => './icon.png',
                'url'   => './#/admin',
            ]);
        }
    } catch (\Throwable $e) {
    }
}

function workerConnectTenant($tDir)
{
    $cfgFile = is_file($tDir . '/config.php')
        ? $tDir . '/config.php'
        : (is_file($tDir . '/lib/config.php') ? $tDir . '/lib/config.php' : null);
    if (!$cfgFile) return null;

    $loader = static function ($f) {
        return include $f;
    };
    $cfg = $loader($cfgFile);
    if (!is_array($cfg) || empty($cfg['db'])) return null;

    if (!empty($cfg['timezone'])) {
        @date_default_timezone_set((string)$cfg['timezone']);
    }

    $host    = $cfg['host'] ?? '127.0.0.1';
    $db      = $cfg['db'];
    $user    = $cfg['user'] ?? 'root';
    $pass    = $cfg['pass'] ?? '';
    $charset = $cfg['charset'] ?? 'utf8mb4';
    $mysqlTz = $cfg['mysql_timezone'] ?? '-04:00';

    $pdo = new PDO("mysql:host={$host};dbname={$db};charset={$charset}", $user, $pass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT            => 3,
    ]);
    try {
        $pdo->prepare("SET time_zone = ?")->execute([$mysqlTz]);
    } catch (\Throwable $e) {
    }
    return $pdo;
}

function workerHandleAiReply($pdo, $domain, $job, $crmSettings, $storeCtx, $masterCfg)
{
    $payload = json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [];
    $convId  = (string)($job['conversation_id'] ?? ($payload['conversation_id'] ?? ''));
    if ($convId === '') return;

    // Lock atómico por conversación para evitar dos turnos IA simultáneos en el mismo chat
    $nowLock = time();
    $convLock = $pdo->prepare("UPDATE `crm_conversations` SET `lock_until` = ? WHERE `id` = ? AND (`lock_until` IS NULL OR `lock_until` < ?)");
    $convLock->execute([$nowLock + 60, $convId, $nowLock]);
    if ($convLock->rowCount() === 0) {
        return;
    }

    try {
        $stConv = $pdo->prepare("SELECT * FROM `crm_conversations` WHERE `id` = ? LIMIT 1");
        $stConv->execute([$convId]);
        $conv = $stConv->fetch(PDO::FETCH_ASSOC);
        if (!$conv) return;

        // Determinar antes de descargar medios si este turno usará IA o modo 0 tokens (Solo Avisos / cuota agotada)
        $tier = (string)($crmSettings['crm_tier'] ?? 'off');
        $effMode = crmEffectiveMode($crmSettings);
        $aiEligible = ($tier !== 'off' && in_array($effMode, ['copilot', 'auto'], true));
        if ($aiEligible && $tier === 'whatsapp' && intval($crmSettings['ai_trial_msgs_left'] ?? 0) <= 0) {
            $aiEligible = false;
        }
        if ($aiEligible && $tier === 'ai') {
            if (
                intval($crmSettings['ai_monthly_msg_used'] ?? 0) >= intval($crmSettings['ai_monthly_msg_limit'] ?? 1500)
                || floatval($crmSettings['ai_current_spend_usd'] ?? 0) >= floatval($crmSettings['ai_monthly_limit_usd'] ?? 3.0)
            ) {
                $aiEligible = false;
            }
        }

        // 1. Descargar medios pendientes de esta conversación y procesar audios/captures primero
        $stPendingMedia = $pdo->prepare("
            SELECT * FROM `crm_messages`
            WHERE `conversation_id` = ? AND `sender` = 'customer' AND `media_url` LIKE 'evo_pending://%'
            ORDER BY `created_at` ASC
            LIMIT 5
        ");
        $stPendingMedia->execute([$convId]);
        $mediaMsgs = $stPendingMedia->fetchAll(PDO::FETCH_ASSOC);

        $extraPromptParts = [];
        $paymentCaptureHandled = false;
        $sentCaptureAckThisTurn = false;
        $extraCredits = 0;
        $extraCost = 0.0;

        foreach ($mediaMsgs as $mm) {
            $downloaded = crmDownloadEvolutionMedia($crmSettings, $mm['media_url']);
            if (!$downloaded) {
                $pdo->prepare("UPDATE `crm_messages` SET `media_url` = NULL WHERE `id` = ?")->execute([$mm['id']]);
                continue;
            }

            if ($mm['type'] === 'audio') {
                $savedAudio = crmSaveUploadBinary('crm_media', 'aud_' . time() . '_' . bin2hex(random_bytes(3)) . '.ogg', $downloaded['binary']);
                $audioUrl = $savedAudio ? $savedAudio['url'] : null;
                if ($aiEligible) {
                    $transcript = crmTranscribeAudioGroq((string)($masterCfg['groq_whisper_key'] ?? ''), $downloaded['binary'], $downloaded['mimetype']);
                    $newContent = $transcript ? "[Nota de voz transcrita]: {$transcript}" : '[Nota de voz sin audio claro]';
                    if ($transcript) {
                        $extraCredits += 1;
                    }
                } else {
                    // En modo Solo Avisos ($0 tokens) guardamos el audio para el equipo humano sin gastar Whisper
                    $newContent = '[Nota de voz]';
                }
                $pdo->prepare("UPDATE `crm_messages` SET `content` = ?, `media_url` = ? WHERE `id` = ?")
                    ->execute([$newContent, $audioUrl, $mm['id']]);
            } elseif ($mm['type'] === 'image') {
                $ext = strpos($downloaded['mimetype'], 'png') !== false ? 'png' : 'jpg';
                $savedImg = crmSaveUploadBinary('crm_captures', 'img_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext, $downloaded['binary']);
                $imgUrl = $savedImg ? $savedImg['url'] : null;
                $pdo->prepare("UPDATE `crm_messages` SET `media_url` = ? WHERE `id` = ?")->execute([$imgUrl, $mm['id']]);

                // Buscar orden pendiente o cuentas por cobrar abiertas del cliente para enlazar posible capture
                $canon10 = crmCanonicalPhone10($conv['customer_phone'] ?? '');
                $pendingOrderId = null;
                $creditId = null;
                $openCredits = [];
                $extractedMetaJson = null;
                if ($canon10 !== '') {
                    $stOrd = $pdo->prepare("
                        SELECT `id` FROM `orders`
                        WHERE RIGHT(REPLACE(REPLACE(`customer_phone`, '+', ''), ' ', ''), 10) = ?
                          AND `status` = 'pending'
                        ORDER BY `date` DESC LIMIT 1
                    ");
                    $stOrd->execute([$canon10]);
                    $pendingOrderId = $stOrd->fetchColumn() ?: null;

                    if ($pendingOrderId === null && is_file(__DIR__ . '/../lib/credits_ledger.php')) {
                        require_once __DIR__ . '/../lib/credits_ledger.php';
                        if (creditsHasTables($pdo) && creditsIsPluginEnabled($pdo)) {
                            $stCr = $pdo->prepare("
                                SELECT `id`, `code`, `balance_usd` FROM `credit_accounts`
                                WHERE `phone_canon10` = ?
                                  AND `status` IN ('active', 'partial', 'overdue')
                                  AND `balance_usd` > 0.009
                                ORDER BY `issued_at` ASC
                                LIMIT 5
                            ");
                            $stCr->execute([$canon10]);
                            $openCredits = $stCr->fetchAll(PDO::FETCH_ASSOC);
                            if (!empty($openCredits)) {
                                $creditId = $openCredits[0]['id'];
                                $extractedMetaJson = json_encode([
                                    'open_credits_count' => count($openCredits),
                                    'credit_code'        => $openCredits[0]['code'],
                                    'vision_summary'     => '',
                                ], JSON_UNESCAPED_UNICODE);
                            }
                        }
                    }
                }

                $vis = ['kind' => 'other', 'summary' => '', 'search_query' => '', 'cost_usd' => 0.0];
                if ($aiEligible) {
                    $apiKey = crmResolveOpenRouterKey($crmSettings, $masterCfg);
                    $visionModel = (string)($crmSettings['ai_vision_model'] ?? ($masterCfg['default_vision'] ?? 'qwen/qwen-vl-plus'));
                    $vis = crmInspectImageVision($apiKey, $visionModel, $downloaded['base64'], $downloaded['mimetype'], (string)($mm['content'] ?? ''));
                    $extraCost += floatval($vis['cost_usd'] ?? 0);
                    if ($creditId !== null) {
                        $extractedMetaJson = json_encode([
                            'open_credits_count' => count($openCredits),
                            'credit_code'        => $openCredits[0]['code'] ?? '',
                            'vision_summary'     => (string)($vis['summary'] ?? ''),
                        ], JSON_UNESCAPED_UNICODE);
                    }
                }

                // Si parece comprobante o el cliente tiene pedido pending o crédito abierto (funciona también en modo $0 tokens sin IA)
                $isPaymentProof = ($vis['kind'] === 'payment_proof')
                    || (($pendingOrderId !== null || $creditId !== null) && $vis['kind'] !== 'product_photo');

                if ($isPaymentProof && $imgUrl) {
                    $capId = 'cap_' . bin2hex(random_bytes(8));
                    $pdo->prepare("
                        INSERT INTO `crm_order_captures` (`id`, `conversation_id`, `order_id`, `credit_id`, `image_path`, `customer_note`, `extracted_meta_json`, `review_status`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, ?, 'pending_review', ?)
                    ")->execute([$capId, $convId, $pendingOrderId, $creditId, $imgUrl, (string)($mm['content'] ?? ''), $extractedMetaJson, intval(microtime(true) * 1000)]);

                    $pdo->prepare("UPDATE `crm_conversations` SET `status` = 'waiting_payment', `bot_draft` = NULL WHERE `id` = ?")
                        ->execute([$convId]);

                    $cName = $conv['customer_name'] ?: ($conv['customer_phone'] ?: 'Cliente');
                    $pushBody = $pendingOrderId
                        ? "Pedido #" . substr($pendingOrderId, 0, 8)
                        : ($creditId ? ("Abono Crédito " . ($openCredits[0]['code'] ?? '')) : "Adjuntó capture de pago en CRM");
                    workerNotifyStaff($pdo, "Comprobante por verificar: {$cName}", $pushBody);

                    if (!$sentCaptureAckThisTurn && !empty($crmSettings['evolution_instance']) && !empty($conv['remote_jid'])) {
                        // Evitar acuse repetitivo si el cliente mandó múltiples captures en ráfaga (<90s)
                        $ackWindowMs = (time() - 90) * 1000;
                        $stAckDup = $pdo->prepare("SELECT COUNT(*) FROM `crm_order_captures` WHERE `conversation_id` = ? AND `created_at` >= ? AND `id` != ?");
                        $stAckDup->execute([$convId, $ackWindowMs, $capId]);
                        if (intval($stAckDup->fetchColumn()) === 0) {
                            $ackCfg = crmGetNotifyConfig($pdo);
                            $ackTpl = (string)($ackCfg['templates']['capture_ack'] ?? 'Recibido, {cliente}. Ya pasamos tu comprobante{pedido_paren} para verificarlo en cuenta y confirmarte por aquí.');
                            $ackShortOrder = $pendingOrderId
                                ? strtoupper(substr($pendingOrderId, 0, 8))
                                : ($creditId && !empty($openCredits[0]['code']) ? $openCredits[0]['code'] : '');
                            $ackStoreName = trim((string)($storeCtx['settings']['storeName'] ?? 'Nuestra tienda')) ?: 'Nuestra tienda';
                            $ackText = crmRenderNotifyTemplate($ackTpl, [
                                'cliente'      => $cName,
                                'tienda'       => $ackStoreName,
                                'pedido'       => $ackShortOrder,
                                'pedido_paren' => $ackShortOrder !== '' ? " (Ref #{$ackShortOrder})" : '',
                            ]);
                            if ($ackText === '') {
                                $ackText = 'Recibido. Ya pasamos tu comprobante para verificarlo en cuenta y confirmarte por aquí.';
                            }
                            [$ackMsgId] = crmReserveOutgoingMessage($pdo, $convId, 'bot', 'text', $ackText, null, $pendingOrderId);
                            try {
                                $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $ackText);
                                crmFinalizeOutgoingMessage($pdo, $ackMsgId, $convId, 'text', $ackText, crmExtractWaMessageId($evoRes));
                                $sentCaptureAckThisTurn = true;
                            } catch (\Throwable $ackErr) {
                                crmFinalizeOutgoingMessage($pdo, $ackMsgId, $convId, 'text', $ackText, null, [], true);
                                throw $ackErr;
                            }
                        } else {
                            $sentCaptureAckThisTurn = true;
                        }
                    }
                    $paymentCaptureHandled = true;
                } elseif ($aiEligible && $vis['kind'] === 'product_photo') {
                    $extraCredits += 1;
                    $extraPromptParts[] = "[Imagen de producto enviada por el cliente: {$vis['summary']}. Palabras sugeridas para buscar: {$vis['search_query']}]";
                }
            } elseif ($mm['type'] === 'document') {
                $ext = strpos($downloaded['mimetype'], 'pdf') !== false ? 'pdf' : 'bin';
                $savedDoc = crmSaveUploadBinary('crm_captures', 'doc_' . time() . '_' . bin2hex(random_bytes(3)) . '.' . $ext, $downloaded['binary']);
                $pdo->prepare("UPDATE `crm_messages` SET `media_url` = ? WHERE `id` = ?")->execute([$savedDoc ? $savedDoc['url'] : null, $mm['id']]);
            }
        }

        if ($paymentCaptureHandled) {
            if ($extraCost > 0) {
                $pdo->prepare("UPDATE `crm_settings` SET `ai_current_spend_usd` = `ai_current_spend_usd` + ? WHERE `id` = 1")->execute([$extraCost]);
            }
            return;
        }

        // 2. Verificar silenciamiento humano (temporal o indefinido) e identidad de dueño
        if (crmIsConvHumanPaused($conv)) {
            return;
        }
        if (($conv['status'] ?? '') === 'human' && intval($conv['silenced_until'] ?? 0) > 0 && intval($conv['silenced_until'] ?? 0) <= time()) {
            // Expiró el tiempo de pausa temporal: restaurar conversación a modo automático
            $pdo->prepare("UPDATE `crm_conversations` SET `status` = 'bot', `silenced_until` = 0 WHERE `id` = ?")
                ->execute([$convId]);
            $conv['status'] = 'bot';
            $conv['silenced_until'] = 0;
        }
        if ($tier === 'off' || ($crmSettings['mode'] ?? 'off') === 'off') {
            return;
        }

        $canon10 = crmCanonicalPhone10($conv['customer_phone'] ?? '');
        $owner10 = crmCanonicalPhone10($crmSettings['owner_whatsapp'] ?? '');
        $isOwner = ($owner10 !== '' && $canon10 !== '' && $canon10 === $owner10);

        // 2B. Si no aplica IA (modo Solo Avisos o cuota agotada), ejecutar Auto-Bienvenida / Fuera de horario sin IA (0 tokens)
        if (!$aiEligible) {
            if ($isOwner || !empty($conv['wa_optout']) || empty($crmSettings['evolution_instance']) || empty($conv['remote_jid'])) {
                return;
            }
            $notifyCfg = crmGetNotifyConfig($pdo);
            if (empty($notifyCfg['auto_welcome_enabled'])) {
                return;
            }
            $cooldownMs = (time() - (max(1, intval($notifyCfg['welcome_cooldown_hours'] ?? 12)) * 3600)) * 1000;
            $stCool = $pdo->prepare("SELECT COUNT(*) FROM `crm_messages` WHERE `conversation_id` = ? AND `sender` IN ('bot', 'agent') AND `created_at` >= ?");
            $stCool->execute([$convId, $cooldownMs]);
            if (intval($stCool->fetchColumn()) > 0) {
                return;
            }

            $inWork = crmIsBusinessHoursNow($notifyCfg);
            $tplKey = $inWork ? 'welcome_work' : 'welcome_offhours';
            $tpl    = (string)($notifyCfg['templates'][$tplKey] ?? '');
            if ($tpl === '') return;

            $storeSettings = $storeCtx['settings'] ?? [];
            $hoursTxt = trim((string)($storeSettings['businessHours'] ?? '')) ?: ($notifyCfg['work_start'] . ' – ' . $notifyCfg['work_end']);
            $welcomeTxt = crmRenderNotifyTemplate($tpl, [
                'cliente'     => trim((string)($conv['customer_name'] ?? '')) ?: 'Cliente',
                'tienda'      => trim((string)($storeSettings['storeName'] ?? 'Nuestra tienda')) ?: 'Nuestra tienda',
                'link_tienda' => $domain !== '' ? ("https://{$domain}") : '',
                'horario'     => $hoursTxt,
            ]);
            if ($welcomeTxt === '') return;

            [$wMsgId] = crmReserveOutgoingMessage($pdo, $convId, 'bot', 'text', $welcomeTxt);
            try {
                $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $welcomeTxt);
                crmFinalizeOutgoingMessage($pdo, $wMsgId, $convId, 'text', $welcomeTxt, crmExtractWaMessageId($evoRes));
            } catch (\Throwable $wErr) {
                crmFinalizeOutgoingMessage($pdo, $wMsgId, $convId, 'text', $welcomeTxt, null, [], true);
                throw $wErr;
            }
            return;
        }

        // Anti-abuso por cliente final: máx 20 respuestas bot en la última hora
        $hourCutoff = (time() - 3600) * 1000;
        $stRate = $pdo->prepare("SELECT COUNT(*) FROM `crm_messages` WHERE `conversation_id` = ? AND `sender` = 'bot' AND `created_at` >= ?");
        $stRate->execute([$convId, $hourCutoff]);
        if (intval($stRate->fetchColumn()) >= 20) {
            return;
        }

        // Recopilar ráfaga reciente de mensajes del cliente desde el último mensaje no-cliente
        $lastNonCust = $pdo->prepare("SELECT COALESCE(MAX(`created_at`), 0) FROM `crm_messages` WHERE `conversation_id` = ? AND `sender` != 'customer'");
        $lastNonCust->execute([$convId]);
        $sinceMs = intval($lastNonCust->fetchColumn() ?: 0);

        $burstStmt = $pdo->prepare("SELECT `type`, `content` FROM `crm_messages` WHERE `conversation_id` = ? AND `sender` = 'customer' AND `created_at` > ? ORDER BY `created_at` ASC LIMIT 6");
        $burstStmt->execute([$convId, $sinceMs]);
        $burstRows = $burstStmt->fetchAll(PDO::FETCH_ASSOC);

        $parts = [];
        foreach ($burstRows as $br) {
            $c = trim((string)($br['content'] ?? ''));
            if ($c !== '') $parts[] = $c;
        }
        foreach ($extraPromptParts as $ep) {
            $parts[] = $ep;
        }
        $combinedText = trim(implode("\n", $parts));
        if ($combinedText === '') return;

        $aiRes = crmRunAgentTurn($pdo, $conv, $crmSettings, $storeCtx, $combinedText, [
            'is_owner'          => $isOwner,
            'tenant_domain'     => $domain,
            'history_before_ms' => $sinceMs,
        ]);

        $creditsUsed = 1 + $extraCredits;
        $totalCost   = floatval($aiRes['cost_usd'] ?? 0) + $extraCost;

        if ($effMode === 'copilot' && !$isOwner) {
            $pdo->prepare("UPDATE `crm_conversations` SET `bot_draft` = ? WHERE `id` = ?")
                ->execute([$aiRes['reply'], $convId]);
        } else {
            $notifyCfg = crmGetNotifyConfig($pdo);
            $fullReply = trim((string)$aiRes['reply']);
            $bubbles   = [$fullReply];

            // Dividir respuestas largas (>220 chars) con 2 párrafos en 2 burbujas naturales
            if (!$isOwner && !empty($notifyCfg['natural_splitting']) && mb_strlen($fullReply, 'UTF-8') > 220) {
                $splitPos = strpos($fullReply, "\n\n");
                if ($splitPos !== false) {
                    $part1 = trim(substr($fullReply, 0, $splitPos));
                    $part2 = trim(substr($fullReply, $splitPos + 2));
                    if (mb_strlen($part1, 'UTF-8') >= 35 && mb_strlen($part2, 'UTF-8') >= 30) {
                        $bubbles = [$part1, $part2];
                    }
                }
            }

            crmSendWhatsAppPresence($crmSettings, $conv['remote_jid'], 'composing', 1400);

            foreach ($bubbles as $bIdx => $bText) {
                if ($bIdx > 0) {
                    crmSendWhatsAppPresence($crmSettings, $conv['remote_jid'], 'composing', 1200);
                    usleep(850000);
                }
                [$botMsgId] = crmReserveOutgoingMessage($pdo, $convId, 'bot', 'text', $bText);
                try {
                    $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $bText);
                    $waId   = crmExtractWaMessageId($evoRes);
                    $metrics = ($bIdx === 0) ? [
                        'tokens_in'    => $aiRes['tokens_in'],
                        'tokens_out'   => $aiRes['tokens_out'],
                        'credits_used' => $creditsUsed,
                        'cost_usd'     => $totalCost,
                    ] : [];
                    crmFinalizeOutgoingMessage($pdo, $botMsgId, $convId, 'text', $bText, $waId, $metrics);
                } catch (\Throwable $sendErr) {
                    crmFinalizeOutgoingMessage($pdo, $botMsgId, $convId, 'text', $bText, null, [], true);
                    throw $sendErr;
                }
            }
        }

        // Actualizar contadores de consumo y alertas 80% / 100%
        if ($tier === 'whatsapp') {
            $pdo->prepare("
                UPDATE `crm_settings`
                SET `ai_trial_msgs_left` = GREATEST(0, `ai_trial_msgs_left` - ?),
                    `ai_current_spend_usd` = `ai_current_spend_usd` + ?
                WHERE `id` = 1
            ")->execute([$creditsUsed, $totalCost]);
        } else {
            $pdo->prepare("
                UPDATE `crm_settings`
                SET `ai_monthly_msg_used` = `ai_monthly_msg_used` + ?,
                    `ai_current_spend_usd` = `ai_current_spend_usd` + ?
                WHERE `id` = 1
            ")->execute([$creditsUsed, $totalCost]);

            $newUsed = intval($crmSettings['ai_monthly_msg_used']) + $creditsUsed;
            $limit   = max(1, intval($crmSettings['ai_monthly_msg_limit'] ?: 1500));
            $pctPrev = (intval($crmSettings['ai_monthly_msg_used']) / $limit) * 100;
            $pctNow  = ($newUsed / $limit) * 100;
            if ($pctPrev < 80 && $pctNow >= 80 && $pctNow < 100) {
                workerNotifyStaff($pdo, '📊 80% del cupo de respuestas usado', "Has usado {$newUsed}/{$limit} respuestas automáticas este mes.");
            } elseif ($pctPrev < 100 && $pctNow >= 100) {
                workerNotifyStaff($pdo, '⏸️ Respuestas automáticas pausadas (cupo mensual)', "Se alcanzó el límite de {$limit} respuestas automáticas. La bandeja y los avisos de pedidos siguen activos.");
            }
        }
    } finally {
        try {
            $pdo->prepare("UPDATE `crm_conversations` SET `lock_until` = 0 WHERE `id` = ?")->execute([$convId]);
        } catch (\Throwable $e) {
        }
    }
}

function workerHandleOrderNotify($pdo, $domain, $job, $crmSettings, $storeCtx)
{
    $payload = json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [];
    $orderId = trim((string)($payload['order_id'] ?? ''));
    $newStatus = trim((string)($payload['new_status'] ?? ''));
    if ($orderId === '' || $newStatus === '') return;

    $st = $pdo->prepare("SELECT * FROM `orders` WHERE `id` = ? LIMIT 1");
    $st->execute([$orderId]);
    $order = $st->fetch(PDO::FETCH_ASSOC);
    if (!$order) return;

    $phone = trim((string)($order['customer_phone'] ?? ''));
    if ($phone === '' || crmNormalizePhone($phone) === '') return;

    $notifyCfg      = crmGetNotifyConfig($pdo);
    $vars           = crmBuildOrderNotifyVars($order, $storeCtx, $notifyCfg, $domain);
    $templates      = $notifyCfg['templates'];
    $deliveryMethod = (string)($order['delivery_method'] ?? 'pos');

    if ($newStatus === 'pending') {
        $conv = crmUpsertConversation($pdo, '', $phone, (string)($order['customer_name'] ?? ''));

        // Si fue creado por el bot IA con `crear_presupuesto`, el bot ya envió la imagen PNG inicial
        if (!empty($crmSettings['notify_order_pending']) && ($order['seller_id'] ?? '') !== 'ara-crm-bot') {
            $png = crmGenerateBudgetPng($pdo, $order, $storeCtx, 'budget');
            $caption = crmRenderNotifyTemplate($templates['order_pending'], $vars);

            if ($png) {
                [$oMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'image', $caption, $png['url'], $orderId);
                try {
                    $evoRes = crmSendWhatsAppMedia($crmSettings, $conv['remote_jid'], 'image', $png['base64'], $caption, $png['fileName'], 'image/png');
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'image', $caption, crmExtractWaMessageId($evoRes));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'image', $caption, null, [], true);
                    throw $e;
                }
            } else {
                [$oMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $caption, null, $orderId);
                try {
                    $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $caption);
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $caption, crmExtractWaMessageId($evoRes));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $caption, null, [], true);
                    throw $e;
                }
            }
        }

        // Alerta interna opcional al dueño cuando entra un pedido web nuevo (útil al omitir redirección wa.me)
        $ownerWa = trim((string)($crmSettings['owner_whatsapp'] ?? ''));
        if (!empty($notifyCfg['new_order_owner_alert']) && $ownerWa !== '' && ($order['seller_id'] ?? '') !== 'ara-crm-bot' && $deliveryMethod !== 'pos') {
            $ownerMsg = crmRenderNotifyTemplate($templates['owner_new_order'], $vars);
            if ($ownerMsg !== '') {
                try {
                    crmSendWhatsAppText($crmSettings, $ownerWa, $ownerMsg);
                } catch (\Throwable $e) {
                }
            }
        }

        // Programar recordatorio automático de presupuesto pendiente (aplica también a presupuestos del bot)
        if (!empty($notifyCfg['pending_reminder_enabled']) && empty($conv['wa_optout'])) {
            $delaySec = max(1, intval($notifyCfg['pending_reminder_hours'] ?? 3)) * 3600;
            crmEnqueueJob(
                $pdo,
                'order_notify',
                ['order_id' => $orderId, 'new_status' => 'pending_reminder'],
                $delaySec,
                $conv['id'],
                "remind:{$orderId}"
            );
        }
        return;
    }

    if ($newStatus === 'pending_reminder') {
        if (empty($notifyCfg['pending_reminder_enabled'])) return;
        // Re-verificar que el pedido siga pendiente al momento de disparar el recordatorio
        if (($order['status'] ?? '') !== 'pending') return;

        $conv = crmUpsertConversation($pdo, '', $phone, (string)($order['customer_name'] ?? ''));
        if (!empty($conv['wa_optout']) || ($conv['status'] ?? '') === 'waiting_payment') return;

        // Verificar si el cliente ya envió capture de pago después de emitir el presupuesto
        $stCap = $pdo->prepare("
            SELECT `id` FROM `crm_order_captures`
            WHERE `order_id` = ? OR (`conversation_id` = ? AND `created_at` >= ?)
            LIMIT 1
        ");
        $stCap->execute([$orderId, $conv['id'], intval($order['date'] ?? 0)]);
        if ($stCap->fetchColumn()) return;

        // Respetar horario de cortesía nocturno (posponer a la mañana siguiente)
        if (crmIsQuietHoursNow($notifyCfg)) {
            crmEnqueueJob(
                $pdo,
                'order_notify',
                ['order_id' => $orderId, 'new_status' => 'pending_reminder'],
                crmSecondsUntilQuietEnd($notifyCfg),
                $conv['id'],
                "remind:{$orderId}"
            );
            return;
        }

        $msg = crmRenderNotifyTemplate($templates['order_pending_remind'], $vars);
        if ($msg === '') return;

        [$oMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg, null, $orderId);
        try {
            $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
            crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, crmExtractWaMessageId($evoRes));
        } catch (\Throwable $e) {
            crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, null, [], true);
            throw $e;
        }
        return;
    }

    if ($newStatus === 'completed') {
        $payStatus = (string)($order['payment_status'] ?? 'paid');
        if (in_array($payStatus, ['credit_unpaid', 'credit_partial'], true)) {
            // Nunca enviar recibo estándar de "PAGADO" para pedidos fiados o con saldo pendiente
            return;
        }
        $sendClientMsg = ($deliveryMethod === 'pos')
            ? !empty($crmSettings['notify_pos_receipt'])
            : !empty($crmSettings['notify_order_completed']);

        $conv = crmUpsertConversation($pdo, '', $phone, (string)($order['customer_name'] ?? ''));

        if ($sendClientMsg) {
            $tplKey = $deliveryMethod === 'pickup'
                ? 'order_completed_pickup'
                : ($deliveryMethod === 'pos' ? 'order_completed_pos' : 'order_completed_delivery');
            $msg = crmRenderNotifyTemplate($templates[$tplKey], $vars);

            $png = !empty($notifyCfg['send_receipt_png_completed'])
                ? crmGenerateBudgetPng($pdo, $order, $storeCtx, 'receipt')
                : null;

            if ($png) {
                [$oMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'image', $msg, $png['url'], $orderId);
                try {
                    $evoRes = crmSendWhatsAppMedia($crmSettings, $conv['remote_jid'], 'image', $png['base64'], $msg, $png['fileName'], 'image/png');
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'image', $msg, crmExtractWaMessageId($evoRes));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'image', $msg, null, [], true);
                    throw $e;
                }
            } else {
                [$oMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg, null, $orderId);
                try {
                    $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, crmExtractWaMessageId($evoRes));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, null, [], true);
                    throw $e;
                }
            }
        }

        // Despacho interno opcional al WhatsApp del dueño/encargado para pickup/delivery
        $ownerWa = trim((string)($crmSettings['owner_whatsapp'] ?? ''));
        if (!empty($notifyCfg['dispatch_owner_alert']) && $ownerWa !== '' && in_array($deliveryMethod, ['delivery', 'pickup'], true)) {
            $dispTxt = crmRenderNotifyTemplate($templates['owner_dispatch'], $vars);
            if ($dispTxt !== '') {
                try {
                    crmSendWhatsAppText($crmSettings, $ownerWa, $dispTxt);
                } catch (\Throwable $e) {
                }
            }
        }

        // Programar seguimiento post-compra amigable
        if (!empty($notifyCfg['post_purchase_enabled']) && empty($conv['wa_optout'])) {
            $postDelay = max(2, intval($notifyCfg['post_purchase_hours'] ?? 24)) * 3600;
            crmEnqueueJob(
                $pdo,
                'order_notify',
                ['order_id' => $orderId, 'new_status' => 'post_purchase'],
                $postDelay,
                $conv['id'],
                "postbuy:{$orderId}"
            );
        }
        return;
    }

    if ($newStatus === 'post_purchase') {
        if (empty($notifyCfg['post_purchase_enabled'])) return;
        if (($order['status'] ?? '') !== 'completed') return;

        $conv = crmUpsertConversation($pdo, '', $phone, (string)($order['customer_name'] ?? ''));
        if (!empty($conv['wa_optout'])) return;

        if (crmIsQuietHoursNow($notifyCfg)) {
            crmEnqueueJob(
                $pdo,
                'order_notify',
                ['order_id' => $orderId, 'new_status' => 'post_purchase'],
                crmSecondsUntilQuietEnd($notifyCfg),
                $conv['id'],
                "postbuy:{$orderId}"
            );
            return;
        }

        $msg = crmRenderNotifyTemplate($templates['post_purchase'], $vars);
        if ($msg === '') return;

        [$oMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg, null, $orderId);
        try {
            $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
            crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, crmExtractWaMessageId($evoRes));
        } catch (\Throwable $e) {
            crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, null, [], true);
            throw $e;
        }
        return;
    }

    if ($newStatus === 'cancelled') {
        if (empty($crmSettings['notify_order_cancelled'])) return;
        $conv = crmUpsertConversation($pdo, '', $phone, (string)($order['customer_name'] ?? ''));
        $msg = crmRenderNotifyTemplate($templates['order_cancelled'], $vars);
        if ($msg === '') return;

        [$oMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg, null, $orderId);
        try {
            $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
            crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, crmExtractWaMessageId($evoRes));
        } catch (\Throwable $e) {
            crmFinalizeOutgoingMessage($pdo, $oMsgId, $conv['id'], 'text', $msg, null, [], true);
            throw $e;
        }
    }
}

function workerHandleWaitlistNotify($pdo, $domain, $job, $crmSettings, $storeCtx)
{
    if (empty($crmSettings['notify_stock_arrival'])) return;
    $payload = json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [];
    $prodId  = trim((string)($payload['product_id'] ?? ''));
    if ($prodId === '') return;

    $notifyCfg = crmGetNotifyConfig($pdo);
    // Respetar horario de cortesía nocturno para avisos de reposición
    if (crmIsQuietHoursNow($notifyCfg)) {
        crmEnqueueJob(
            $pdo,
            'waitlist_notify',
            $payload,
            crmSecondsUntilQuietEnd($notifyCfg),
            null,
            "waitlist_q:{$prodId}"
        );
        return;
    }

    $stProd = $pdo->prepare("SELECT `id`, `title`, `price`, `sale_price`, `variants`, `pricing_type`, `metal_type`, `weight_gram`, `making_cost`, `making_cost_type` FROM `products` WHERE `id` = ? AND `is_visible` = 1 LIMIT 1");
    $stProd->execute([$prodId]);
    $prod = $stProd->fetch(PDO::FETCH_ASSOC);
    if (!$prod) return;

    $stWait = $pdo->prepare("SELECT * FROM `crm_waitlist` WHERE `product_id` = ? AND `notified` = 0 ORDER BY `created_at` ASC LIMIT 1");
    $stWait->execute([$prodId]);
    $row = $stWait->fetch(PDO::FETCH_ASSOC);
    if (!$row) return;

    $phone = crmNormalizePhone($row['customer_phone']);
    $conv = crmUpsertConversation($pdo, '', $phone);
    if (!empty($conv['wa_optout'])) {
        $pdo->prepare("UPDATE `crm_waitlist` SET `notified` = 1, `notified_at` = ? WHERE `id` = ?")->execute([intval(microtime(true) * 1000), $row['id']]);
    } else {
        // Resolver variante si el registro de espera o el restock especifican variant_id
        $variantRow = null;
        $variantSuffix = '';
        $targetVarId = trim((string)($row['variant_id'] ?? ($payload['variant_id'] ?? '')));
        if ($targetVarId !== '' && !empty($prod['variants'])) {
            $vList = json_decode((string)$prod['variants'], true);
            if (is_array($vList)) {
                foreach ($vList as $v) {
                    if ((string)($v['id'] ?? '') === $targetVarId) {
                        $variantRow = $v;
                        $vName = trim((string)($v['name'] ?? ($v['option'] ?? ($v['sku'] ?? ''))));
                        if (!empty($v['options']) && is_array($v['options'])) {
                            $vName = implode(' / ', array_values($v['options']));
                        }
                        if ($vName !== '') $variantSuffix = " ({$vName})";
                        break;
                    }
                }
            }
        }

        $storeName = trim((string)($storeCtx['settings']['storeName'] ?? 'Nuestra tienda')) ?: 'Nuestra tienda';
        $price = crmComputeProductPrice($prod, $variantRow, $storeCtx);
        $sym   = (string)($storeCtx['currencySymbol'] ?? '$');
        $rate  = floatval($storeCtx['activeRate'] ?? 0);
        $priceBs = $rate > 0 ? ('Bs ' . number_format($price * $rate, 2, ',', '.')) : '';
        $slug  = crmSlugify($prod['title'] ?? 'producto');
        $link  = $domain !== ''
            ? ("https://{$domain}/product/" . ($slug !== '' ? "{$slug}--" : '') . rawurlencode((string)$prod['id']))
            : '';

        $msg = crmRenderNotifyTemplate($notifyCfg['templates']['waitlist_restock'], [
            'tienda'          => $storeName,
            'producto'        => trim((string)$prod['title']) . $variantSuffix,
            'precio'          => $sym . number_format($price, 2),
            'precio_bs'       => $priceBs,
            'precio_bs_paren' => $priceBs !== '' ? " ({$priceBs})" : '',
            'link'            => $link,
        ]);

        [$wMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg);
        try {
            $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
            crmFinalizeOutgoingMessage($pdo, $wMsgId, $conv['id'], 'text', $msg, crmExtractWaMessageId($evoRes));
        } catch (\Throwable $e) {
            crmFinalizeOutgoingMessage($pdo, $wMsgId, $conv['id'], 'text', $msg, null, [], true);
            throw $e;
        }
        $pdo->prepare("UPDATE `crm_waitlist` SET `notified` = 1, `notified_at` = ? WHERE `id` = ?")
            ->execute([intval(microtime(true) * 1000), $row['id']]);
    }

    // Si hay más personas esperando, reencolar siguiente con jitter anti-ban (15-45s)
    $more = $pdo->prepare("SELECT COUNT(*) FROM `crm_waitlist` WHERE `product_id` = ? AND `notified` = 0");
    $more->execute([$prodId]);
    if (intval($more->fetchColumn()) > 0) {
        crmEnqueueJob($pdo, 'waitlist_notify', $payload, rand(15, 45), null, null);
    }
}

function workerHandleCampaignMsg($pdo, $job, $crmSettings, $storeCtx)
{
    if (empty($crmSettings['campaigns_enabled']) || ($crmSettings['crm_tier'] ?? 'off') !== 'ai') {
        return;
    }
    $payload = json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [];
    $campId  = trim((string)($payload['campaign_id'] ?? ''));
    if ($campId === '') return;

    $stCamp = $pdo->prepare("SELECT * FROM `crm_campaigns` WHERE `id` = ? LIMIT 1");
    $stCamp->execute([$campId]);
    $camp = $stCamp->fetch(PDO::FETCH_ASSOC);
    if (!$camp || $camp['status'] !== 'running') return;

    // Ventana horaria diurna obligatoria (08:30 a 19:30)
    $hm = date('H:i');
    if ($hm < '08:30' || $hm > '19:30') {
        $nextMorning = strtotime(date('Y-m-d 08:35:00') . ($hm > '19:30' ? ' +1 day' : ''));
        $delay = max(300, $nextMorning - time());
        crmEnqueueJob($pdo, 'campaign_msg', ['campaign_id' => $campId], $delay, null, 'camp:' . $campId);
        return;
    }

    // Tope diario por tienda
    $dailyLim = max(1, intval($crmSettings['campaign_daily_limit'] ?: 100));
    $todayMs  = strtotime(date('Y-m-d 00:00:00')) * 1000;
    $stSentToday = $pdo->prepare("SELECT COUNT(*) FROM `crm_campaign_recipients` WHERE `status` = 'sent' AND `sent_at` >= ?");
    $stSentToday->execute([$todayMs]);
    if (intval($stSentToday->fetchColumn()) >= $dailyLim) {
        $nextMorning = strtotime(date('Y-m-d 08:35:00') . ' +1 day');
        crmEnqueueJob($pdo, 'campaign_msg', ['campaign_id' => $campId], max(300, $nextMorning - time()), null, 'camp:' . $campId);
        return;
    }

    // Tomar el siguiente destinatario en cola
    $stRec = $pdo->prepare("SELECT * FROM `crm_campaign_recipients` WHERE `campaign_id` = ? AND `status` = 'queued' ORDER BY `id` ASC LIMIT 1");
    $stRec->execute([$campId]);
    $rec = $stRec->fetch(PDO::FETCH_ASSOC);
    if (!$rec) {
        $pdo->prepare("UPDATE `crm_campaigns` SET `status` = 'completed' WHERE `id` = ?")->execute([$campId]);
        return;
    }

    $phone = crmNormalizePhone($rec['customer_phone']);
    $canon10 = crmCanonicalPhone10($phone);
    $custName = 'Cliente';
    if ($canon10 !== '') {
        $cRow = $pdo->prepare("SELECT `name` FROM `customers` WHERE RIGHT(REPLACE(REPLACE(`phone`, '+', ''), ' ', ''), 10) = ? LIMIT 1");
        $cRow->execute([$canon10]);
        $dbName = $cRow->fetchColumn();
        if ($dbName) $custName = trim((string)$dbName);
    }

    $conv = crmUpsertConversation($pdo, '', $phone, $custName);
    if (!empty($conv['wa_optout'])) {
        $pdo->prepare("UPDATE `crm_campaign_recipients` SET `status` = 'skipped_optout' WHERE `id` = ?")->execute([$rec['id']]);
    } else {
        // Spintax de saludo + interpolación de variables
        $greetings = [
            "Hola {$custName} 👋",
            "¡Hola {$custName}! ✨",
            "Saludos {$custName},",
            "¡Buen día {$custName}!",
        ];
        $storeName = (string)($storeCtx['settings']['storeName'] ?? 'Nuestra tienda');
        $filterMeta = json_decode((string)($camp['segment_filter'] ?? '{}'), true) ?: [];
        $vars = [
            '{saludo}'   => $greetings[array_rand($greetings)],
            '{nombre}'   => $custName,
            '{tienda}'   => $storeName,
            '{cupon}'    => (string)($camp['coupon_code'] ?? ''),
            '{producto}' => (string)($filterMeta['product_title'] ?? ''),
            '{link}'     => (string)($filterMeta['link'] ?? ''),
        ];
        $body = str_replace(array_keys($vars), array_values($vars), (string)$camp['message_template']);
        if (!empty($filterMeta['include_optout'])) {
            $body .= "\n\n_Responde PARAR si no deseas recibir promociones._";
        }

        $cMsgId = null;
        $cType = 'text';
        try {
            $mediaUrl = trim((string)($camp['media_url'] ?? ''));
            if ($mediaUrl !== '') {
                $cType = 'image';
                $mediaBin = $mediaUrl;
                $mime = 'image/jpeg';
                $ext = 'jpg';
                if (strpos($mediaUrl, '/uploads/') !== false && strpos($mediaUrl, '..') === false && defined('TENANT_ROOT')) {
                    $relPath = parse_url($mediaUrl, PHP_URL_PATH) ?: $mediaUrl;
                    $localFile = TENANT_ROOT . $relPath;
                    if (is_file($localFile)) {
                        $mediaBin = base64_encode(file_get_contents($localFile));
                        $lowP = strtolower($relPath);
                        if (substr($lowP, -4) === '.png') { $mime = 'image/png'; $ext = 'png'; }
                        elseif (substr($lowP, -5) === '.webp') { $mime = 'image/webp'; $ext = 'webp'; }
                    }
                }
                [$cMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'image', $body, $mediaUrl);
                $evoRes = crmSendWhatsAppMedia($crmSettings, $conv['remote_jid'], 'image', $mediaBin, $body, 'promo.' . $ext, $mime);
                crmFinalizeOutgoingMessage($pdo, $cMsgId, $conv['id'], 'image', $body, crmExtractWaMessageId($evoRes));
            } else {
                [$cMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $body);
                $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $body);
                crmFinalizeOutgoingMessage($pdo, $cMsgId, $conv['id'], 'text', $body, crmExtractWaMessageId($evoRes));
            }

            $nowMs = intval(microtime(true) * 1000);
            $pdo->prepare("UPDATE `crm_campaign_recipients` SET `status` = 'sent', `sent_at` = ? WHERE `id` = ?")->execute([$nowMs, $rec['id']]);
            $pdo->prepare("UPDATE `crm_campaigns` SET `sent_count` = `sent_count` + 1 WHERE `id` = ?")->execute([$campId]);
        } catch (\Throwable $sendErr) {
            if ($cMsgId !== null) {
                crmFinalizeOutgoingMessage($pdo, $cMsgId, $conv['id'], $cType, $body, null, [], true);
            }
            $nowMs = intval(microtime(true) * 1000);
            $pdo->prepare("UPDATE `crm_campaign_recipients` SET `status` = 'failed', `sent_at` = ?, `error_msg` = ? WHERE `id` = ?")
                ->execute([$nowMs, substr($sendErr->getMessage(), 0, 240), $rec['id']]);
            $pdo->prepare("UPDATE `crm_campaigns` SET `failed_count` = `failed_count` + 1 WHERE `id` = ?")->execute([$campId]);

            // Cortafuegos Anti-Ban: si los últimos 5 intentos cronológicos fallaron, pausar campaña
            $failCheck = $pdo->query("SELECT status FROM `crm_campaign_recipients` WHERE `campaign_id` = " . $pdo->quote($campId) . " AND `status` IN ('sent','failed') ORDER BY COALESCE(`sent_at`, 0) DESC, `id` DESC LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
            if (count($failCheck) >= 5 && !in_array('sent', $failCheck, true)) {
                $pdo->prepare("UPDATE `crm_campaigns` SET `status` = 'paused' WHERE `id` = ?")->execute([$campId]);
                workerNotifyStaff($pdo, '🛑 Campaña WhatsApp Pausada (Anti-Ban)', "La campaña '{$camp['name']}' se pausó tras múltiples fallos de envío.");
                return;
            }
        }
    }

    // Programar siguiente destinatario con goteo aleatorio 20–45 segundos
    $remStmt = $pdo->prepare("SELECT COUNT(*) FROM `crm_campaign_recipients` WHERE `campaign_id` = ? AND `status` = 'queued'");
    $remStmt->execute([$campId]);
    if (intval($remStmt->fetchColumn()) > 0) {
        crmEnqueueJob($pdo, 'campaign_msg', ['campaign_id' => $campId], rand(20, 45), null, 'camp:' . $campId);
    } else {
        $pdo->prepare("UPDATE `crm_campaigns` SET `status` = 'completed' WHERE `id` = ?")->execute([$campId]);
    }
}

function workerHandleOwnerReport($pdo, $job, $crmSettings, $storeCtx)
{
    $payload = json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [];
    $kind = (string)($payload['kind'] ?? 'shrinkage');
    $storeName = (string)($storeCtx['settings']['storeName'] ?? 'Tienda ARA');

    if ($kind === 'wa_disconnect_alert') {
        workerNotifyStaff(
            $pdo,
            'WhatsApp desconectado',
            'La sesión de WhatsApp se cerró. Ingresa a CRM & Clientes > Configuración para volver a vincular.'
        );
        return;
    }

    $ownerWa = trim((string)($crmSettings['owner_whatsapp'] ?? ''));
    if ($ownerWa === '' || empty($crmSettings['evolution_instance'])) return;

    if ($kind === 'shrinkage') {
        $prodId = (string)($payload['product_id'] ?? '');
        $title = $prodId;
        if ($prodId !== '') {
            $stP = $pdo->prepare("SELECT `title` FROM `products` WHERE `id` = ? LIMIT 1");
            $stP->execute([$prodId]);
            $t = $stP->fetchColumn();
            if ($t) $title = $t;
        }
        $msg = "*Alerta de merma/daño* ({$storeName})\n"
            . "Producto: {$title}\n"
            . "Tipo: " . ($payload['type'] ?? 'merma') . " (-" . intval($payload['amount'] ?? 0) . ")\n"
            . "Stock restante: " . intval($payload['stock_after'] ?? 0) . "\n"
            . "Registrado por: " . ($payload['user_name'] ?? 'Sistema') . "\n"
            . "Motivo: " . ($payload['reference'] ?? '');
        crmSendWhatsAppText($crmSettings, $ownerWa, $msg);
    } elseif ($kind === 'low_stock') {
        $notifyCfg = crmGetNotifyConfig($pdo);
        if (empty($notifyCfg['low_stock_owner_alert'])) return;

        $prodId = trim((string)($payload['product_id'] ?? ''));
        $title  = trim((string)($payload['product_title'] ?? ''));
        $code   = trim((string)($payload['product_code'] ?? ''));
        if ($title === '' && $prodId !== '') {
            $stP = $pdo->prepare("SELECT `title`, `code` FROM `products` WHERE `id` = ? LIMIT 1");
            $stP->execute([$prodId]);
            $pInfo = $stP->fetch(PDO::FETCH_ASSOC);
            if ($pInfo) {
                $title = (string)$pInfo['title'];
                $code  = (string)($pInfo['code'] ?? '');
            }
        }
        $title = $title ?: ($prodId ?: 'Producto');
        $branchId = intval($payload['branch_id'] ?? 1);
        $branchName = 'Sede Principal';
        foreach (($storeCtx['branches'] ?? []) as $b) {
            if (intval($b['id']) === $branchId) {
                $branchName = (string)$b['name'];
                break;
            }
        }
        $stockAfter = intval($payload['stock_after'] ?? 0);
        $minStock   = intval($payload['min_stock'] ?? 5);
        $reason     = trim((string)($payload['reason'] ?? 'Movimiento de inventario'));
        $codePart   = $code !== '' ? " (Cód: {$code})" : '';
        $badge      = $stockAfter <= 0 ? '*AGOTADO*' : '*Stock bajo*';

        $msg = "{$badge} ({$storeName})\n"
            . "- Producto: *{$title}*{$codePart}\n"
            . "- Sede: {$branchName}\n"
            . "- Stock actual: *{$stockAfter} ud.* (Mínimo: {$minStock})\n"
            . "- Origen: {$reason}";
        crmSendWhatsAppText($crmSettings, $ownerWa, $msg);
    } elseif ($kind === 'daily_summary') {
        $todayStartMs = strtotime(date('Y-m-d 00:00:00')) * 1000;
        $st = $pdo->prepare("SELECT `status`, `total`, `payment_method`, `items` FROM `orders` WHERE `date` >= ?");
        $st->execute([$todayStartMs]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $cnt = 0; $tot = 0.0; $pend = 0; $pendTot = 0.0; $canc = 0;
        $byPay = [];
        $topProducts = [];
        foreach ($rows as $r) {
            $stOrd = (string)($r['status'] ?? '');
            $ordTot = floatval($r['total'] ?? 0);
            if ($stOrd === 'completed') {
                $cnt++;
                $tot += $ordTot;
                $pm = trim((string)($r['payment_method'] ?? '')) ?: 'Sin método';
                $byPay[$pm] = ($byPay[$pm] ?? 0.0) + $ordTot;

                $items = json_decode((string)($r['items'] ?? '[]'), true) ?: [];
                foreach ($items as $it) {
                    $pTitle = trim((string)($it['productTitle'] ?? ($it['title'] ?? '')));
                    if ($pTitle === '') continue;
                    $q = max(1, intval($it['quantity'] ?? 1));
                    if (!isset($topProducts[$pTitle])) {
                        $topProducts[$pTitle] = ['qty' => 0, 'rev' => 0.0];
                    }
                    $topProducts[$pTitle]['qty'] += $q;
                    $topProducts[$pTitle]['rev'] += floatval($it['price'] ?? 0) * $q;
                }
            } elseif ($stOrd === 'pending') {
                $pend++;
                $pendTot += $ordTot;
            } elseif ($stOrd === 'cancelled') {
                $canc++;
            }
        }

        $lowStockCount = 0;
        try {
            $lowStockCount = intval($pdo->query("
                SELECT COUNT(*) FROM (
                    SELECT p.id, COALESCE(SUM(i.stock), 0) AS tot_stock, COALESCE(p.min_stock, 5) AS min_s
                    FROM `products` p
                    LEFT JOIN `inventory` i ON i.product_id = p.id
                    WHERE p.track_stock = 1 AND p.is_visible = 1
                    GROUP BY p.id, p.min_stock
                    HAVING tot_stock <= min_s
                ) t
            ")->fetchColumn() ?: 0);
        } catch (\Throwable $e) {
        }

        $sym  = (string)($storeCtx['currencySymbol'] ?? '$');
        $rate = floatval($storeCtx['activeRate'] ?? 0);
        $avg  = $cnt > 0 ? ($tot / $cnt) : 0.0;
        $bsPart = ($rate > 0 && $tot > 0) ? (' (Bs ' . number_format($tot * $rate, 2, ',', '.') . ')') : '';

        $lines = [
            "*Cierre diario de {$storeName}* (" . date('d/m/Y') . ")",
            "",
            "*Ventas completadas:* {$cnt} (*{$sym}" . number_format($tot, 2) . "*{$bsPart})",
            "*Ticket promedio:* {$sym}" . number_format($avg, 2),
            "*Pendientes por cobrar:* {$pend}" . ($pend > 0 ? " ({$sym}" . number_format($pendTot, 2) . ")" : ''),
        ];
        if ($canc > 0) {
            $lines[] = "*Cancelados hoy:* {$canc}";
        }

        if (!empty($byPay)) {
            arsort($byPay);
            $lines[] = "";
            $lines[] = "*Cobrado por método:*";
            foreach (array_slice($byPay, 0, 5, true) as $pmName => $pmAmt) {
                $lines[] = "- {$pmName}: {$sym}" . number_format($pmAmt, 2);
            }
        }

        if (!empty($topProducts)) {
            uasort($topProducts, fn($a, $b) => $b['qty'] <=> $a['qty']);
            $lines[] = "";
            $lines[] = "*Top productos de hoy:*";
            $rank = 1;
            foreach (array_slice($topProducts, 0, 3, true) as $pt => $stats) {
                $lines[] = "{$rank}. {$pt}: {$stats['qty']} ud. ({$sym}" . number_format($stats['rev'], 2) . ")";
                $rank++;
            }
        }

        if ($lowStockCount > 0) {
            $lines[] = "";
            $lines[] = "*Inventario en alerta:* {$lowStockCount} producto(s) en o por debajo de stock mínimo.";
        }

        if (is_file(__DIR__ . '/../lib/credits_ledger.php')) {
            require_once __DIR__ . '/../lib/credits_ledger.php';
            if (creditsHasTables($pdo) && creditsIsPluginEnabled($pdo)) {
                $stCrCol = $pdo->prepare("
                    SELECT COALESCE(SUM(l.amount_usd), 0) AS amt, COUNT(*) AS cnt
                    FROM `credit_ledger` l
                    WHERE l.entry_type IN ('payment', 'down_payment')
                      AND l.created_at >= ?
                      AND NOT EXISTS (SELECT 1 FROM `credit_ledger` rv WHERE rv.reversed_entry_id = l.id)
                ");
                $stCrCol->execute([$todayStartMs]);
                $colRow = $stCrCol->fetch(PDO::FETCH_ASSOC) ?: [];
                $stCrIss = $pdo->prepare("SELECT COALESCE(SUM(`principal_usd`), 0) AS amt, COUNT(*) AS cnt FROM `credit_accounts` WHERE `issued_at` >= ? AND `status` != 'cancelled'");
                $stCrIss->execute([$todayStartMs]);
                $issRow = $stCrIss->fetch(PDO::FETCH_ASSOC) ?: [];
                $portRow = $pdo->query("
                    SELECT
                        COALESCE(SUM(CASE WHEN `status` IN ('active','partial','overdue') THEN `balance_usd` ELSE 0 END), 0) AS open_usd,
                        COALESCE(SUM(CASE WHEN `status` = 'overdue' AND `balance_usd` > 0.009 THEN 1 ELSE 0 END), 0) AS ovd_cnt
                    FROM `credit_accounts`
                ")->fetch(PDO::FETCH_ASSOC) ?: [];
                $lines[] = "";
                $lines[] = "*Cuentas por Cobrar (Fiados):*";
                $lines[] = "- Abonos hoy: {$sym}" . number_format(floatval($colRow['amt'] ?? 0), 2) . " (" . intval($colRow['cnt'] ?? 0) . ")";
                $lines[] = "- Fiados hoy: {$sym}" . number_format(floatval($issRow['amt'] ?? 0), 2) . " (" . intval($issRow['cnt'] ?? 0) . ")";
                $lines[] = "- Cartera por cobrar: {$sym}" . number_format(floatval($portRow['open_usd'] ?? 0), 2) . (intval($portRow['ovd_cnt'] ?? 0) > 0 ? " (" . intval($portRow['ovd_cnt']) . " vencidos)" : "");
            }
        }

        crmSendWhatsAppText($crmSettings, $ownerWa, implode("\n", $lines));
    }
}

$processedTotal = 0;
$masterCfg = crmLoadMasterConfig();

echo "[" . date('Y-m-d H:i:s') . "] Worker CRM ARA iniciado (dir={$tenantsDir}, once=" . ($runOnce ? 'si' : 'no') . ")\n";

while ($running) {
    $didWork = false;
    $activeTenants = 0;

    if (is_dir($tenantsDir)) {
        $entries = @scandir($tenantsDir) ?: [];
        foreach ($entries as $domain) {
            if ($domain === '.' || $domain === '..') continue;
            if ($onlyDomain !== '' && strtolower($domain) !== $onlyDomain) continue;
            $tDir = $tenantsDir . DIRECTORY_SEPARATOR . $domain;
            if (!is_dir($tDir)) continue;
            if (crmIsTenantSuspended($tDir)) continue;

            $pdo = null;
            try {
                $pdo = workerConnectTenant($tDir);
                if (!$pdo || !crmHasTables($pdo)) {
                    $pdo = null;
                    continue;
                }
                $activeTenants++;

                $crmSettings = crmGetSettings($pdo, true);
                if (($crmSettings['crm_tier'] ?? 'off') === 'off') {
                    $pdo = null;
                    continue;
                }

                // Programar resumen nocturno a las 20:30 una sola vez por día si está habilitado
                if (!empty($crmSettings['notify_owner_daily']) && !empty($crmSettings['owner_whatsapp']) && date('H:i') >= '20:30') {
                    $todayStr = date('Y-m-d');
                    $stDaily = $pdo->prepare("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'crm_last_daily_report' LIMIT 1");
                    $stDaily->execute();
                    $lastDaily = trim((string)$stDaily->fetchColumn());
                    if ($lastDaily !== $todayStr) {
                        $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('crm_last_daily_report', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
                            ->execute([$todayStr]);
                        crmEnqueueJob($pdo, 'owner_report', ['kind' => 'daily_summary'], 0, null, 'owner_daily:' . $todayStr);
                    }
                }

                // Barrido de vencimientos y recordatorios de créditos (máx 1 vez cada 15 min)
                if (is_file(__DIR__ . '/../lib/credits_dunning.php')) {
                    require_once __DIR__ . '/../lib/credits_dunning.php';
                    if (creditsHasTables($pdo) && creditsIsPluginEnabled($pdo)) {
                        $stSwp = $pdo->prepare("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'credits_last_sweep_ts' LIMIT 1");
                        $stSwp->execute();
                        $lastSwp = intval($stSwp->fetchColumn() ?: 0);
                        if ((time() - $lastSwp) >= 900) {
                            $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('credits_last_sweep_ts', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
                                ->execute([strval(time())]);
                            creditsWorkerDailySweep($pdo, $crmSettings, crmGetStoreContext($pdo));
                        }
                    }
                }

                $now = time();
                $hasDue = $pdo->prepare("SELECT COUNT(*) FROM `crm_jobs` WHERE `run_after` <= ? AND (`locked` = 0 OR `lock_until` < ?)");
                $hasDue->execute([$now, $now]);
                $dueCount = intval($hasDue->fetchColumn() ?: 0);

                if ($dueCount > 0) {
                    $didWork = true;
                    // Si es el modo single-tenant (--only=...), ejecutar directo en memoria
                    if ($onlyDomain !== '') {
                        if (!defined('TENANT_ROOT')) define('TENANT_ROOT', $tDir);
                        if (!defined('TENANT_DOMAIN')) define('TENANT_DOMAIN', $domain);
                        if (!defined('TENANT_UPLOADS_DIR')) define('TENANT_UPLOADS_DIR', $tDir . '/uploads');

                        $storeCtx = crmGetStoreContext($pdo);
                        $stJobs = $pdo->prepare("
                            SELECT * FROM `crm_jobs`
                            WHERE `run_after` <= ? AND (`locked` = 0 OR `lock_until` < ?)
                            ORDER BY `run_after` ASC
                            LIMIT 5
                        ");
                        $stJobs->execute([$now, $now]);
                        $jobs = $stJobs->fetchAll(PDO::FETCH_ASSOC);

                        foreach ($jobs as $job) {
                            // Liberar dedup_key al tomar el job para permitir que jobs encadenados (ej. campaign_msg) encolen el siguiente paso
                            $lockRes = $pdo->prepare("UPDATE `crm_jobs` SET `locked` = 1, `lock_until` = ?, `dedup_key` = NULL WHERE `id` = ? AND (`locked` = 0 OR `lock_until` < ?)");
                            $lockRes->execute([$now + 90, $job['id'], $now]);
                            if ($lockRes->rowCount() === 0) continue;

                            // Recargar ajustes frescos antes de cada job para respetar cupos actualizados dentro del lote
                            $crmSettings = crmGetSettings($pdo, false);

                            try {
                                switch ($job['job_type']) {
                                    case 'ai_reply':
                                        workerHandleAiReply($pdo, $domain, $job, $crmSettings, $storeCtx, $masterCfg);
                                        break;
                                    case 'order_notify':
                                        workerHandleOrderNotify($pdo, $domain, $job, $crmSettings, $storeCtx);
                                        break;
                                    case 'waitlist_notify':
                                        workerHandleWaitlistNotify($pdo, $domain, $job, $crmSettings, $storeCtx);
                                        break;
                                    case 'campaign_msg':
                                        workerHandleCampaignMsg($pdo, $job, $crmSettings, $storeCtx);
                                        break;
                                    case 'owner_report':
                                        workerHandleOwnerReport($pdo, $job, $crmSettings, $storeCtx);
                                        break;
                                    case 'credit_dunning':
                                        if (is_file(__DIR__ . '/../lib/credits_dunning.php')) {
                                            require_once __DIR__ . '/../lib/credits_dunning.php';
                                            creditsWorkerHandleJob($pdo, $domain, $job, $crmSettings, $storeCtx);
                                        }
                                        break;
                                }
                                $pdo->prepare("DELETE FROM `crm_jobs` WHERE `id` = ?")->execute([$job['id']]);
                                $processedTotal++;
                            } catch (\Throwable $jobErr) {
                                $attempts = intval($job['attempts']) + 1;
                                if ($attempts >= 3) {
                                    $pdo->prepare("DELETE FROM `crm_jobs` WHERE `id` = ?")->execute([$job['id']]);
                                } else {
                                    $pdo->prepare("UPDATE `crm_jobs` SET `locked` = 0, `lock_until` = 0, `attempts` = ?, `run_after` = ?, `last_error` = ? WHERE `id` = ?")
                                        ->execute([$attempts, time() + ($attempts * 15), substr($jobErr->getMessage(), 0, 240), $job['id']]);
                                }
                                error_log("[ARA CRM Worker][{$domain}][{$job['job_type']}] " . $jobErr->getMessage());
                            }
                        }
                    } else {
                        // Aislamiento estricto por tenant vía subproceso ligero PHP cuando hay jobs reales pendientes
                        $phpBin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';
                        $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg(__FILE__)
                            . ' --tenants-dir=' . escapeshellarg($tenantsDir)
                            . ' --only=' . escapeshellarg($domain)
                            . ' --once';
                        $out = [];
                        $code = 0;
                        exec($cmd . ' 2>&1', $out, $code);
                        if ($code !== 0 && !empty($out)) {
                            error_log("[ARA CRM Worker][{$domain}] Subproceso salió con código {$code}: " . substr(implode(' | ', $out), 0, 300));
                        }
                        $processedTotal += $dueCount;
                    }
                }
            } catch (\Throwable $tErr) {
                error_log("[ARA CRM Worker][{$domain}] " . $tErr->getMessage());
            } finally {
                $pdo = null;
            }
        }
    }

    // Solo el proceso maestro actualiza el heartbeat (evita que subprocesos --only sobrescriban PID/conteo)
    if ($onlyDomain === '') {
        workerWriteHeartbeat($processedTotal, $activeTenants);
    }

    if ($runOnce) {
        break;
    }

    if (!$didWork) {
        sleep($sleepSec);
    } else {
        usleep(200000);
    }
}
