<?php

/**
 * ARA PLUGIN CUENTAS POR COBRAR — MOTOR DE NOTIFICACIONES, RECORDATORIOS Y DUNNING CRM
 *
 * Totalmente compatible con CRM WhatsApp (ara-crm-worker) y Web Push (staff):
 * - Nunca despierta al cliente en horario nocturno (`crmIsQuietHoursNow`).
 * - Respeta `wa_optout` y el opt-in `auto_remind` de cada cliente/cuenta.
 * - Previene envíos duplicados mediante `credit_dunning_log.dedup_key` UNIQUE.
 * - Genera mensajes listos para copiar / `wa.me` cuando el CRM no está activo.
 */

require_once __DIR__ . '/credits_ledger.php';
require_once __DIR__ . '/credits_png.php';

if (!function_exists('creditsBuildNotifyVars')) {
    function creditsBuildNotifyVars($pdo, $phoneOrCanon, $storeCtx = null, $extra = [])
    {
        $ctx = $storeCtx ?: creditsPngLoadStoreInfo($pdo);
        $settings = $ctx['settings'] ?? [];
        $storeName = trim((string)($settings['storeName'] ?? 'Nuestra tienda')) ?: 'Nuestra tienda';

        $canon10 = creditsCanonicalPhone10($phoneOrCanon);
        $cust = creditsFindCustomerByPhone($pdo, $phoneOrCanon);
        $custName = trim((string)($extra['customer_name'] ?? ($cust['name'] ?? 'Cliente'))) ?: 'Cliente';

        $stOpen = $pdo->prepare("
            SELECT * FROM `credit_accounts`
            WHERE `phone_canon10` = ?
              AND `status` IN ('active', 'partial', 'overdue')
              AND `balance_usd` > 0.009
            ORDER BY `issued_at` ASC
        ");
        $stOpen->execute([$canon10]);
        $openAccounts = $stOpen->fetchAll(PDO::FETCH_ASSOC);

        $totalDebt = 0.0;
        $nextDueAt = null;
        $codes = [];
        $ratePolicy = creditsGetConfig($pdo)['default_rate_policy'];

        foreach ($openAccounts as $oa) {
            $totalDebt = round($totalDebt + floatval($oa['balance_usd']), 2);
            $codes[] = $oa['code'];
            if (!empty($oa['rate_policy'])) $ratePolicy = $oa['rate_policy'];
            if (!empty($oa['due_at'])) {
                $d = intval($oa['due_at']);
                if ($nextDueAt === null || $d < $nextDueAt) $nextDueAt = $d;
            }
        }

        if (isset($extra['remaining_usd'])) {
            $totalDebt = round(floatval($extra['remaining_usd']), 2);
        }

        $rates = $ctx['rates'] ?? creditsGetLiveRates();
        $activeRate = floatval($extra['rate_used'] ?? creditsResolveRate($rates, $ratePolicy));
        if ($activeRate <= 0) $activeRate = floatval($ctx['activeRate'] ?? 0);

        $saldoFmt = '$' . number_format($totalDebt, 2);
        $saldoBs = $activeRate > 0 ? ('Bs ' . number_format($totalDebt * $activeRate, 2, ',', '.')) : '';
        $saldoBsParen = $saldoBs !== '' ? " ({$saldoBs})" : '';
        $rateFmt = $activeRate > 0 ? ('Bs ' . number_format($activeRate, 2, ',', '.')) : '';

        $abonoUsd = floatval($extra['paid_usd'] ?? 0);
        $abonoFmt = '$' . number_format($abonoUsd, 2);
        $abonoBs = $activeRate > 0 ? ('Bs ' . number_format($abonoUsd * $activeRate, 2, ',', '.')) : '';
        $abonoBsParen = $abonoBs !== '' ? " ({$abonoBs})" : '';

        $payBlock = '';
        if (is_file(__DIR__ . '/crm_notify.php')) {
            require_once __DIR__ . '/crm_notify.php';
            $ncfg = crmGetNotifyConfig($pdo);
            $instr = trim((string)($ncfg['payment_instructions'] ?? ''));
            if ($instr !== '') {
                $payBlock = "\n*Datos de pago:*\n{$instr}\n";
            }
        }

        $dueStr = ($nextDueAt && $nextDueAt > 0) ? date('d/m/Y', intval($nextDueAt / 1000)) : 'acordada';
        $codigo = trim((string)($extra['codigo'] ?? (!empty($codes) ? implode(', ', array_slice($codes, 0, 3)) : 'Libreta')));

        return [
            'tienda'         => $storeName,
            'cliente'        => $custName,
            'codigo'         => $codigo,
            'recibo'         => (string)($extra['receipt_code'] ?? ''),
            'saldo'          => $saldoFmt,
            'saldo_bs'       => $saldoBs,
            'saldo_bs_paren' => $saldoBsParen,
            'abono'          => $abonoFmt,
            'abono_bs_paren' => $abonoBsParen,
            'tasa'           => $rateFmt,
            'inicial'        => '$' . number_format(floatval($extra['down_payment_usd'] ?? 0), 2),
            'total'          => '$' . number_format(floatval($extra['principal_usd'] ?? $totalDebt), 2),
            'vencimiento'    => $dueStr,
            'metodo_pago'    => (string)($extra['payment_method'] ?? ''),
            'referencia'     => (string)($extra['reference_code'] ?? ''),
            'bloque_pago'    => $payBlock,
        ];
    }
}

if (!function_exists('creditsWorkerHandleJob')) {
    /**
     * Procesa un job `credit_dunning` desde ara-crm-worker.php.
     */
    function creditsWorkerHandleJob($pdo, $domain, $job, $crmSettings, $storeCtx)
    {
        if (!creditsHasTables($pdo) || !creditsIsPluginEnabled($pdo)) return;

        $payload = json_decode((string)($job['payload_json'] ?? '{}'), true) ?: [];
        $kind = trim((string)($payload['kind'] ?? ''));
        if ($kind === '') return;

        require_once __DIR__ . '/crm_common.php';
        require_once __DIR__ . '/crm_notify.php';

        $notifyCfg = crmGetNotifyConfig($pdo);
        $templates = $notifyCfg['templates'] ?? crmDefaultNotifyTemplates();
        $storeName = trim((string)($storeCtx['settings']['storeName'] ?? 'Tienda ARA')) ?: 'Tienda ARA';

        // Alerta de seguridad al dueño por reverso contable
        if ($kind === 'owner_reversal_alert') {
            $ownerWa = trim((string)($crmSettings['owner_whatsapp'] ?? ''));
            if ($ownerWa === '' || empty($crmSettings['evolution_instance'])) return;
            $msg = "*Alerta de Reverso en Cuentas por Cobrar* ({$storeName})\n"
                . "Recibo: " . ($payload['receipt_code'] ?? '-') . "\n"
                . "Monto reversado: $" . number_format(floatval($payload['amount_usd'] ?? 0), 2) . "\n"
                . "Cliente: " . ($payload['customer_phone'] ?? '-') . "\n"
                . "Autorizado por: " . ($payload['actor'] ?? 'Admin') . "\n"
                . "Motivo: " . ($payload['reason'] ?? '-');
            crmSendWhatsAppText($crmSettings, $ownerWa, $msg);
            return;
        }

        // Eventos instantáneos (comprobante de fiado o recibo de abono / cuenta saldada)
        if ($kind === 'credit_originated') {
            $creditId = trim((string)($payload['credit_id'] ?? ''));
            $stAcc = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1");
            $stAcc->execute([$creditId]);
            $acc = $stAcc->fetch(PDO::FETCH_ASSOC);
            if (!$acc || $acc['status'] === 'cancelled') return;

            $phone = trim((string)$acc['customer_phone']);
            $conv = crmUpsertConversation($pdo, '', $phone, (string)$acc['customer_name']);
            if (!empty($conv['wa_optout'])) return;

            $vars = creditsBuildNotifyVars($pdo, $phone, $storeCtx, [
                'codigo'           => $acc['code'],
                'customer_name'    => $acc['customer_name'],
                'principal_usd'    => floatval($acc['principal_usd']),
                'down_payment_usd' => floatval($acc['down_payment_usd']),
                'remaining_usd'    => floatval($acc['balance_usd']),
            ]);
            $msg = crmRenderNotifyTemplate($templates['credit_originated'] ?? '', $vars);
            $png = creditsGenerateStatementPng($pdo, $creditId, $storeCtx, 'originated');

            if ($png) {
                [$mId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'image', $msg, $png['url'], $acc['order_id'] ?: null);
                try {
                    $res = crmSendWhatsAppMedia($crmSettings, $conv['remote_jid'], 'image', $png['base64'], $msg, $png['fileName'], 'image/png');
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'image', $msg, crmExtractWaMessageId($res));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'image', $msg, null, [], true);
                    throw $e;
                }
            } elseif ($msg !== '') {
                [$mId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg, null, $acc['order_id'] ?: null);
                try {
                    $res = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'text', $msg, crmExtractWaMessageId($res));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'text', $msg, null, [], true);
                    throw $e;
                }
            }
            return;
        }

        if ($kind === 'payment_receipt' || $kind === 'paid_off') {
            $recCode = trim((string)($payload['receipt_code'] ?? ''));
            $phone = trim((string)($payload['customer_phone'] ?? ''));
            if ($recCode === '' || $phone === '') return;

            $conv = crmUpsertConversation($pdo, '', $phone);
            if (!empty($conv['wa_optout'])) return;

            $stLed = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `receipt_code` = ? LIMIT 1");
            $stLed->execute([$recCode]);
            $ledRow = $stLed->fetch(PDO::FETCH_ASSOC) ?: [];

            $vars = creditsBuildNotifyVars($pdo, $phone, $storeCtx, [
                'receipt_code'   => $recCode,
                'paid_usd'       => floatval($payload['paid_usd'] ?? 0),
                'remaining_usd'  => floatval($payload['remaining_usd'] ?? 0),
                'payment_method' => $ledRow['payment_method'] ?? '',
                'reference_code' => $ledRow['reference_code'] ?? '',
                'rate_used'      => floatval($ledRow['exchange_rate_used'] ?? 0),
            ]);
            $tplKey = ($kind === 'paid_off') ? 'credit_paid_off' : 'credit_payment_receipt';
            $msg = crmRenderNotifyTemplate($templates[$tplKey] ?? '', $vars);
            $png = creditsGeneratePaymentReceiptPng($pdo, $recCode, $storeCtx);

            if ($png) {
                [$mId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'image', $msg, $png['url']);
                try {
                    $res = crmSendWhatsAppMedia($crmSettings, $conv['remote_jid'], 'image', $png['base64'], $msg, $png['fileName'], 'image/png');
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'image', $msg, crmExtractWaMessageId($res));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'image', $msg, null, [], true);
                    throw $e;
                }
            } elseif ($msg !== '') {
                [$mId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg);
                try {
                    $res = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'text', $msg, crmExtractWaMessageId($res));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'text', $msg, null, [], true);
                    throw $e;
                }
            }
            return;
        }

        // Recordatorios automáticos o manuales (respetando horario nocturno si es automático)
        if (in_array($kind, ['remind_pre', 'due_today', 'overdue', 'manual_remind'], true)) {
            $phone = trim((string)($payload['customer_phone'] ?? ''));
            $creditId = trim((string)($payload['credit_id'] ?? ''));
            $stage = trim((string)($payload['stage'] ?? $kind));
            $dedupKey = trim((string)($payload['dunning_dedup'] ?? ''));

            if ($phone === '') return;

            if ($kind !== 'manual_remind' && crmIsQuietHoursNow($notifyCfg)) {
                crmEnqueueJob($pdo, 'credit_dunning', $payload, crmSecondsUntilQuietEnd($notifyCfg), null, $dedupKey ?: null);
                return;
            }

            // Re-verificar que el cliente aún tenga deuda antes de enviar el recordatorio
            $canon10 = creditsCanonicalPhone10($phone);
            $stBal = $pdo->prepare("SELECT COALESCE(SUM(`balance_usd`), 0) FROM `credit_accounts` WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue')");
            $stBal->execute([$canon10]);
            $debtNow = floatval($stBal->fetchColumn() ?: 0);
            if ($debtNow <= 0.009) return;

            $conv = crmUpsertConversation($pdo, '', $phone);
            if (!empty($conv['wa_optout'])) return;

            if ($dedupKey !== '') {
                $stDup = $pdo->prepare("SELECT `id` FROM `credit_dunning_log` WHERE `dedup_key` = ? LIMIT 1");
                $stDup->execute([$dedupKey]);
                if ($stDup->fetchColumn()) return;
            }

            $vars = creditsBuildNotifyVars($pdo, $phone, $storeCtx, ['remaining_usd' => $debtNow]);
            $tplKey = $kind === 'remind_pre'
                ? 'credit_remind_pre'
                : ($kind === 'due_today' ? 'credit_due_today' : 'credit_overdue');
            $msg = crmRenderNotifyTemplate($templates[$tplKey] ?? '', $vars);
            $png = creditsGenerateStatementPng($pdo, $creditId ?: $phone, $storeCtx, 'statement');

            if ($png) {
                [$mId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'image', $msg, $png['url']);
                try {
                    $res = crmSendWhatsAppMedia($crmSettings, $conv['remote_jid'], 'image', $png['base64'], $msg, $png['fileName'], 'image/png');
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'image', $msg, crmExtractWaMessageId($res));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'image', $msg, null, [], true);
                    throw $e;
                }
            } elseif ($msg !== '') {
                [$mId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'text', $msg);
                try {
                    $res = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $msg);
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'text', $msg, crmExtractWaMessageId($res));
                } catch (\Throwable $e) {
                    crmFinalizeOutgoingMessage($pdo, $mId, $conv['id'], 'text', $msg, null, [], true);
                    throw $e;
                }
            }

            if ($dedupKey !== '') {
                $pdo->prepare("INSERT IGNORE INTO `credit_dunning_log` (`id`, `credit_id`, `stage`, `channel`, `sent_at`, `dedup_key`) VALUES (?, ?, ?, 'whatsapp', ?, ?)")
                    ->execute(['cdl_' . generateUniqueId(), $creditId ?: $canon10, $stage, intval(microtime(true) * 1000), $dedupKey]);
            }
        }
    }
}

if (!function_exists('creditsWorkerDailySweep')) {
    /**
     * Barrido diario ejecutado por ara-crm-worker (en horario diurno, 1 vez al día)
     * para actualizar estados vencidos y programar recordatorios respetuosos solo a cuentas con `auto_remind = 1`.
     */
    function creditsWorkerDailySweep($pdo, $crmSettings, $storeCtx)
    {
        if (!creditsHasTables($pdo) || !creditsIsPluginEnabled($pdo)) return;
        creditsSyncOverdueStatuses($pdo);

        $cfg = creditsGetConfig($pdo);
        if (empty($cfg['auto_dunning_enabled'])) return;
        if (($crmSettings['crm_tier'] ?? 'off') === 'off' || ($crmSettings['mode'] ?? 'off') === 'off') return;
        if (empty($crmSettings['evolution_instance']) || strtolower((string)($crmSettings['evolution_status'] ?? '')) !== 'open') return;

        // Ventana diurna segura (09:00 a 19:00 VET)
        $hm = date('H:i');
        if ($hm < '09:00' || $hm > '19:00') return;

        $todayStr = date('Y-m-d');
        $todayStartMs = strtotime($todayStr . ' 00:00:00') * 1000;
        $todayEndMs   = strtotime($todayStr . ' 23:59:59') * 1000;
        $preDays = max(0, intval($cfg['remind_pre_days']));
        $overdueInterval = max(1, intval($cfg['remind_overdue_interval_days']));

        $stOpen = $pdo->query("
            SELECT ca.*, COALESCE(c.credit_auto_remind, 0) AS cust_auto_remind
            FROM `credit_accounts` ca
            LEFT JOIN `customers` c ON RIGHT(REPLACE(REPLACE(REPLACE(c.phone, '+', ''), ' ', ''), '-', ''), 10) = ca.phone_canon10
            WHERE ca.status IN ('active', 'partial', 'overdue')
              AND ca.balance_usd > 0.009
              AND ca.due_at IS NOT NULL
              AND ca.due_at > 0
              AND (ca.auto_remind = 1 OR COALESCE(c.credit_auto_remind, 0) = 1)
            ORDER BY ca.due_at ASC
            LIMIT 120
        ");

        $queuedPerPhoneToday = [];
        foreach ($stOpen->fetchAll(PDO::FETCH_ASSOC) as $acc) {
            $canon10 = $acc['phone_canon10'];
            // Máximo 1 recordatorio al día por teléfono aunque tenga múltiples cuentas abiertas
            if (isset($queuedPerPhoneToday[$canon10])) continue;

            $dueMs = intval($acc['due_at']);
            $diffDays = intval(floor(($dueMs - $todayStartMs) / 86400000));

            $kind = null;
            $stage = '';
            $dedup = '';

            if ($preDays > 0 && $diffDays === $preDays) {
                $kind = 'remind_pre';
                $stage = "pre_{$preDays}d";
                $dedup = "pre:{$canon10}:{$todayStr}";
            } elseif ($dueMs >= $todayStartMs && $dueMs <= $todayEndMs) {
                $kind = 'due_today';
                $stage = 'due_today';
                $dedup = "due:{$canon10}:{$todayStr}";
            } elseif ($dueMs < $todayStartMs) {
                $daysPast = max(1, intval(floor(($todayStartMs - $dueMs) / 86400000)));
                if ($daysPast === 1 || ($daysPast % $overdueInterval === 0)) {
                    $kind = 'overdue';
                    $stage = "ovd_{$daysPast}d";
                    $dedup = "ovd:{$canon10}:{$todayStr}";
                }
            }

            if ($kind !== null) {
                $queuedPerPhoneToday[$canon10] = true;
                // Verificar que no exista ya envío hoy para este teléfono
                $stChk = $pdo->prepare("SELECT `id` FROM `credit_dunning_log` WHERE `dedup_key` = ? LIMIT 1");
                $stChk->execute([$dedup]);
                if (!$stChk->fetchColumn()) {
                    $delay = count($queuedPerPhoneToday) * rand(12, 28);
                    creditsEnqueueCrmJob($pdo, [
                        'kind'           => $kind,
                        'credit_id'      => $acc['id'],
                        'customer_phone' => $acc['customer_phone'],
                        'stage'          => $stage,
                        'dunning_dedup'  => $dedup,
                    ], $delay, $dedup);
                }
            }
        }
    }
}
