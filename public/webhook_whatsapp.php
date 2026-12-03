<?php

/**
 * ARA CRM — WEBHOOK ULTRA-RÁPIDO DE EVOLUTION API (< 20 ms)
 *
 * Regla crítica de rendimiento:
 * NUNCA descarga audios/imágenes ni llama a Whisper u OpenRouter aquí.
 * Valida secreto, guarda el mensaje en MySQL y encola trabajo en `crm_jobs`
 * para que `ara-crm-worker` lo procese fuera de PHP-FPM.
 */

ignore_user_abort(true);
header('Content-Type: application/json; charset=UTF-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['health'])) {
    http_response_code(200);
    echo json_encode(['ok' => true, 'service' => 'ara-crm-webhook']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method Not Allowed']);
    exit;
}

require_once __DIR__ . '/lib/tenant.php';
require_once __DIR__ . '/lib/crm_common.php';

if (crmIsTenantSuspended(TENANT_ROOT)) {
    http_response_code(200);
    echo json_encode(['ok' => true, 'skipped' => 'suspended']);
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid JSON payload']);
    exit;
}

try {
    $pdo = getDBConnection();
    if (!crmHasTables($pdo)) {
        http_response_code(200);
        echo json_encode(['ok' => true, 'skipped' => 'not_migrated']);
        exit;
    }

    $crmSettings = crmGetSettings($pdo, false);

    // 1. Verificar firma/secreto del webhook (fail-closed)
    $expectedSecret = trim((string)($crmSettings['webhook_secret'] ?? ''));
    if ($expectedSecret === '' || ($crmSettings['crm_tier'] ?? 'off') === 'off') {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden: CRM webhook not active or secret not configured']);
        exit;
    }
    $providedSecret = trim((string)(
        $_SERVER['HTTP_X_CRM_SECRET']
        ?? $_SERVER['HTTP_X_WEBHOOK_SECRET']
        ?? ($_GET['secret'] ?? '')
    ));
    if ($providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden: Invalid CRM secret']);
        exit;
    }

    // 2. Validar pertenencia de instancia al tenant
    $payloadInst = trim((string)($payload['instance'] ?? ($payload['instanceName'] ?? '')));
    $tenantInst  = trim((string)($crmSettings['evolution_instance'] ?? ''));
    if ($tenantInst !== '' && $payloadInst !== '' && $payloadInst !== $tenantInst) {
        http_response_code(403);
        echo json_encode(['error' => 'Forbidden: Instance mismatch']);
        exit;
    }

    $rawEvent = (string)($payload['event'] ?? '');
    $event = strtoupper(str_replace('.', '_', trim($rawEvent)));
    $data = $payload['data'] ?? [];

    // 3. Eventos de conexión y QR
    if ($event === 'QRCODE_UPDATED') {
        $pdo->prepare("UPDATE `crm_settings` SET `evolution_status` = 'connecting' WHERE `id` = 1")->execute();
        echo json_encode(['ok' => true, 'event' => $event]);
        exit;
    }

    if ($event === 'CONNECTION_UPDATE') {
        $state = strtolower(trim((string)($data['state'] ?? ($data['status'] ?? ''))));
        $reason = intval($data['statusReason'] ?? 0);
        if ($state === 'open') {
            $pdo->prepare("UPDATE `crm_settings` SET `evolution_status` = 'open' WHERE `id` = 1")->execute();
        } elseif ($state === 'connecting') {
            $pdo->prepare("UPDATE `crm_settings` SET `evolution_status` = 'connecting' WHERE `id` = 1")->execute();
        } elseif ($state === 'close' || $state === 'loggedout' || $state === 'refused' || $reason === 401) {
            $pdo->prepare("UPDATE `crm_settings` SET `evolution_status` = 'disconnected' WHERE `id` = 1")->execute();
            // Encolar alerta interna asíncrona para el worker (mantiene el webhook < 20ms sin HTTP saliente)
            $discBucket = intval(floor(time() / 300));
            crmEnqueueJob(
                $pdo,
                'owner_report',
                [
                    'kind'   => 'wa_disconnect_alert',
                    'state'  => $state,
                    'reason' => $reason,
                ],
                0,
                null,
                'wa_disc:' . $discBucket
            );
        }
        echo json_encode(['ok' => true, 'event' => $event, 'state' => $state]);
        exit;
    }

    // 4. Mensajes entrantes / salientes desde móvil
    if ($event !== 'MESSAGES_UPSERT') {
        echo json_encode(['ok' => true, 'ignored_event' => $event]);
        exit;
    }

    $messagesList = [];
    if (isset($data['key'])) {
        $messagesList = [$data];
    } elseif (isset($data['messages']) && is_array($data['messages'])) {
        $messagesList = $data['messages'];
    } elseif (is_array($data) && isset($data[0]['key'])) {
        $messagesList = $data;
    }

    $processed = 0;
    $nowSec = time();
    $nowMs  = intval(microtime(true) * 1000);
    $takeoverSec = max(60, intval($crmSettings['human_takeover_minutes'] ?? 30) * 60);

    foreach ($messagesList as $msgItem) {
        if (!is_array($msgItem)) continue;
        $key = $msgItem['key'] ?? [];
        $remoteJid = trim((string)($key['remoteJid'] ?? ''));
        $waMsgId   = trim((string)($key['id'] ?? ''));

        if ($remoteJid === '' || $waMsgId === '') continue;
        // Filtrar ruido: grupos, estados, newsletters
        if (
            strpos($remoteJid, '@g.us') !== false
            || $remoteJid === 'status@broadcast'
            || strpos($remoteJid, '@newsletter') !== false
        ) {
            continue;
        }

        // Desenvolver mensajes efímeros / viewOnce
        $msgContent = $msgItem['message'] ?? [];
        if (isset($msgContent['ephemeralMessage']['message'])) {
            $msgContent = $msgContent['ephemeralMessage']['message'];
        }
        if (isset($msgContent['viewOnceMessage']['message'])) {
            $msgContent = $msgContent['viewOnceMessage']['message'];
        }
        if (isset($msgContent['viewOnceMessageV2']['message'])) {
            $msgContent = $msgContent['viewOnceMessageV2']['message'];
        }
        if (isset($msgContent['documentWithCaptionMessage']['message'])) {
            $msgContent = $msgContent['documentWithCaptionMessage']['message'];
        }
        if (!is_array($msgContent) || empty($msgContent)) continue;

        // Ignorar reacciones, encuestas y mensajes de protocolo
        if (
            isset($msgContent['reactionMessage'])
            || isset($msgContent['protocolMessage'])
            || isset($msgContent['pollCreationMessage'])
            || isset($msgContent['pollCreationMessageV3'])
            || isset($msgContent['pollUpdateMessage'])
            || (isset($msgContent['senderKeyDistributionMessage']) && count($msgContent) === 1)
        ) {
            continue;
        }

        // Deduplicación estricta por wa_message_id
        $dupStmt = $pdo->prepare("SELECT `id` FROM `crm_messages` WHERE `wa_message_id` = ? LIMIT 1");
        $dupStmt->execute([$waMsgId]);
        if ($dupStmt->fetchColumn()) {
            continue;
        }

        // Extraer teléfono normalizado (soporte @lid usando remoteJidAlt / senderPn sin contaminar con IDs @lid puros)
        $isLidJid = (strpos($remoteJid, '@lid') !== false);
        $altPhoneSource = $key['remoteJidAlt'] ?? ($msgItem['senderPn'] ?? ($key['participant'] ?? ''));
        $altIsRealPhone = ($altPhoneSource !== '' && strpos((string)$altPhoneSource, '@lid') === false);
        $customerPhone = $altIsRealPhone
            ? crmNormalizePhone($altPhoneSource)
            : ($isLidJid ? '' : crmNormalizePhone($remoteJid));
        $effectiveJid = ($isLidJid && !empty($key['remoteJidAlt']))
            ? (string)$key['remoteJidAlt']
            : $remoteJid;

        $fromMe   = !empty($key['fromMe']);
        $pushName = $fromMe ? '' : trim((string)($msgItem['pushName'] ?? ''));

        // Determinar tipo y contenido
        $msgType = 'text';
        $textBody = '';
        $mediaMeta = null;

        if (isset($msgContent['conversation'])) {
            $textBody = trim((string)$msgContent['conversation']);
        } elseif (isset($msgContent['extendedTextMessage']['text'])) {
            $textBody = trim((string)$msgContent['extendedTextMessage']['text']);
        } elseif (isset($msgContent['imageMessage'])) {
            $msgType = 'image';
            $textBody = trim((string)($msgContent['imageMessage']['caption'] ?? ''));
            $mediaMeta = 'evo_pending://' . base64_encode(json_encode([
                'key'      => $key,
                'mimetype' => $msgContent['imageMessage']['mimetype'] ?? 'image/jpeg',
                'type'     => 'image',
            ], JSON_UNESCAPED_SLASHES));
        } elseif (isset($msgContent['audioMessage'])) {
            $msgType = 'audio';
            $textBody = '';
            $mediaMeta = 'evo_pending://' . base64_encode(json_encode([
                'key'      => $key,
                'mimetype' => $msgContent['audioMessage']['mimetype'] ?? 'audio/ogg',
                'type'     => 'audio',
                'seconds'  => intval($msgContent['audioMessage']['seconds'] ?? 0),
            ], JSON_UNESCAPED_SLASHES));
        } elseif (isset($msgContent['documentMessage'])) {
            $msgType = 'document';
            $docName = trim((string)($msgContent['documentMessage']['fileName'] ?? 'documento'));
            $docCap  = trim((string)($msgContent['documentMessage']['caption'] ?? ''));
            $textBody = $docCap !== '' ? "{$docName}: {$docCap}" : $docName;
            $mediaMeta = 'evo_pending://' . base64_encode(json_encode([
                'key'      => $key,
                'mimetype' => $msgContent['documentMessage']['mimetype'] ?? 'application/pdf',
                'fileName' => $docName,
                'type'     => 'document',
            ], JSON_UNESCAPED_SLASHES));
        } elseif (isset($msgContent['locationMessage'])) {
            $msgType = 'location';
            $lat = floatval($msgContent['locationMessage']['degreesLatitude'] ?? 0);
            $lng = floatval($msgContent['locationMessage']['degreesLongitude'] ?? 0);
            $locName = trim((string)($msgContent['locationMessage']['name'] ?? ''));
            $locAddr = trim((string)($msgContent['locationMessage']['address'] ?? ''));
            $textBody = trim("Ubicación GPS: {$lat},{$lng}" . ($locName !== '' ? " ({$locName})" : '') . ($locAddr !== '' ? " - {$locAddr}" : ''));
        } elseif (isset($msgContent['stickerMessage'])) {
            $msgType = 'sticker';
            $textBody = '[Sticker]';
        } elseif (isset($msgContent['buttonsResponseMessage']['selectedDisplayText'])) {
            $textBody = trim((string)$msgContent['buttonsResponseMessage']['selectedDisplayText']);
        } elseif (isset($msgContent['listResponseMessage']['title'])) {
            $textBody = trim((string)$msgContent['listResponseMessage']['title']);
        } else {
            continue;
        }

        if ($msgType === 'text' && $textBody === '') {
            continue;
        }

        $conv = crmUpsertConversation($pdo, $effectiveJid, $customerPhone, $pushName);
        $convId = $conv['id'];

        $preview = $textBody !== '' ? $textBody : ($msgType === 'image' ? '📷 Imagen recibida' : ($msgType === 'audio' ? '🎤 Nota de voz' : '📎 Archivo'));
        $previewShort = function_exists('mb_substr') ? mb_substr($preview, 0, 140, 'UTF-8') : substr($preview, 0, 140);

        if ($fromMe) {
            // Conciliar eco de mensajes enviados por nuestro propio bot/CRM (evita falsos silenciamientos por race condition)
            $pendingStmt = $pdo->prepare("
                SELECT `id`, `sender`, `type`, `content`
                FROM `crm_messages`
                WHERE `conversation_id` = ?
                  AND `sender` IN ('bot', 'agent')
                  AND `status` = 'pending'
                  AND `wa_message_id` IS NULL
                  AND `created_at` >= ?
                ORDER BY `created_at` ASC
                LIMIT 5
            ");
            $pendingStmt->execute([$convId, $nowMs - 25000]);
            $pendingRows = $pendingStmt->fetchAll(PDO::FETCH_ASSOC);
            $matchedPendingId = null;
            foreach ($pendingRows as $pr) {
                if ($pr['type'] !== $msgType) continue;
                if ($msgType !== 'text' || trim((string)$pr['content']) === $textBody) {
                    $matchedPendingId = (string)$pr['id'];
                    break;
                }
            }
            if ($matchedPendingId !== null) {
                try {
                    $pdo->prepare("UPDATE `crm_messages` SET `wa_message_id` = ?, `status` = 'sent' WHERE `id` = ?")
                        ->execute([$waMsgId, $matchedPendingId]);
                } catch (\Throwable $e) {
                }
                $processed++;
                continue;
            }

            // Mensaje enviado por el dueño/vendedor desde el teléfono físico -> silenciar bot
            $msgId = 'msg_' . bin2hex(random_bytes(10));
            $pdo->prepare("
                INSERT IGNORE INTO `crm_messages` (`id`, `conversation_id`, `sender`, `type`, `content`, `media_url`, `wa_message_id`, `status`, `created_at`)
                VALUES (?, ?, 'agent', ?, ?, ?, ?, 'sent', ?)
            ")->execute([$msgId, $convId, $msgType, $textBody, $mediaMeta, $waMsgId, $nowMs]);

            $silencedUntil = crmComputeTakeoverSilenceUntil($pdo, $crmSettings, $nowSec);
            $pdo->prepare("
                UPDATE `crm_conversations`
                SET `status` = 'human', `silenced_until` = ?, `unread_count` = 0, `bot_draft` = NULL, `last_message` = ?, `last_message_at` = ?
                WHERE `id` = ?
            ")->execute([$silencedUntil, $previewShort, $nowMs, $convId]);

            $processed++;
            continue;
        }

        // Mensaje entrante del cliente
        $msgId = 'msg_' . bin2hex(random_bytes(10));
        $pdo->prepare("
            INSERT INTO `crm_messages` (`id`, `conversation_id`, `sender`, `type`, `content`, `media_url`, `wa_message_id`, `status`, `created_at`)
            VALUES (?, ?, 'customer', ?, ?, ?, ?, 'delivered', ?)
        ")->execute([$msgId, $convId, $msgType, $textBody, $mediaMeta, $waMsgId, $nowMs]);

        // Detección automática de Opt-Out de campañas
        $upperTxt = strtoupper(trim($textBody));
        $isOptOut = in_array($upperTxt, ['PARAR', 'STOP', 'BAJA', 'NO MAS', 'CANCELAR PROMOS'], true);
        if (!$isOptOut && $upperTxt === 'NO') {
            $canon10 = crmCanonicalPhone10($customerPhone);
            if ($canon10 !== '') {
                $campCheck = $pdo->prepare("
                    SELECT `id` FROM `crm_campaign_recipients`
                    WHERE RIGHT(REPLACE(REPLACE(`customer_phone`, '+', ''), ' ', ''), 10) = ?
                      AND `status` = 'sent'
                      AND `sent_at` >= ?
                    LIMIT 1
                ");
                $campCheck->execute([$canon10, ($nowSec - 259200) * 1000]);
                if ($campCheck->fetchColumn()) {
                    $isOptOut = true;
                }
            }
        }

        if ($isOptOut) {
            $pdo->prepare("UPDATE `crm_conversations` SET `wa_optout` = 1, `unread_count` = `unread_count` + 1, `last_message` = ?, `last_message_at` = ?, `last_customer_msg_at` = ? WHERE `id` = ?")
                ->execute([$previewShort, $nowMs, $nowMs, $convId]);
        } else {
            $pdo->prepare("UPDATE `crm_conversations` SET `unread_count` = `unread_count` + 1, `last_message` = ?, `last_message_at` = ?, `last_customer_msg_at` = ? WHERE `id` = ?")
                ->execute([$previewShort, $nowMs, $nowMs, $convId]);
        }

        // Atribución de respuestas a campañas enviadas en las últimas 48h
        $canon10 = crmCanonicalPhone10($customerPhone);
        if ($canon10 !== '') {
            try {
                $recStmt = $pdo->prepare("
                    SELECT `id`, `campaign_id` FROM `crm_campaign_recipients`
                    WHERE RIGHT(REPLACE(REPLACE(`customer_phone`, '+', ''), ' ', ''), 10) = ?
                      AND `status` = 'sent'
                      AND `sent_at` >= ?
                    ORDER BY `sent_at` DESC
                    LIMIT 1
                ");
                $recStmt->execute([$canon10, ($nowSec - 172800) * 1000]);
                $rec = $recStmt->fetch(PDO::FETCH_ASSOC);
                if ($rec) {
                    $nextRecStatus = $isOptOut ? 'skipped_optout' : 'replied';
                    $pdo->prepare("UPDATE `crm_campaign_recipients` SET `status` = ?, `replied_at` = ? WHERE `id` = ?")
                        ->execute([$nextRecStatus, $nowMs, $rec['id']]);
                    if (!$isOptOut) {
                        $pdo->prepare("UPDATE `crm_campaigns` SET `replied_count` = `replied_count` + 1 WHERE `id` = ?")
                            ->execute([$rec['campaign_id']]);
                    }
                }
            } catch (\Throwable $e) {
            }
        }

        // Evitar sobre-responder como bot a cierres simples de cortesía justo después de que ya contestamos
        $isCourtesyClosing = false;
        if ($msgType === 'text' && intval($conv['last_message_at'] ?? 0) >= ($nowMs - 900000)) {
            $cleanLower = mb_strtolower(trim((string)preg_replace('/[!.,¡¿\s]+/u', ' ', $textBody)), 'UTF-8');
            $courtesyList = ['👍', '👌', '🙏', '❤️', 'gracias', 'muchas gracias', 'mil gracias', 'ok gracias', 'okey gracias', 'perfecto gracias', 'excelente gracias', 'vale gracias'];
            if (in_array($cleanLower, $courtesyList, true) || in_array(trim($textBody), ['👍', '👌', '🙏', '❤️'], true)) {
                $stLastOut = $pdo->prepare("SELECT `sender` FROM `crm_messages` WHERE `conversation_id` = ? AND `id` != ? ORDER BY `created_at` DESC LIMIT 1");
                $stLastOut->execute([$convId, $msgId]);
                $prevSender = (string)$stLastOut->fetchColumn();
                if (in_array($prevSender, ['bot', 'agent'], true)) {
                    $isCourtesyClosing = true;
                }
            }
        }

        // Encolar job `ai_reply` con debounce de 4s (excepto stickers, cortesías finales o opt-out)
        if (!$isOptOut && !$isCourtesyClosing && $msgType !== 'sticker' && ($crmSettings['crm_tier'] ?? 'off') !== 'off' && ($crmSettings['mode'] ?? 'off') !== 'off') {
            crmEnqueueJob(
                $pdo,
                'ai_reply',
                ['conversation_id' => $convId, 'last_msg_id' => $msgId, 'has_media' => ($mediaMeta !== null)],
                4,
                $convId,
                'ai_reply:' . $convId
            );
        }

        $processed++;
    }

    echo json_encode(['ok' => true, 'processed' => $processed]);
} catch (\Throwable $e) {
    error_log('[ARA Webhook Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Webhook processing error']);
}
