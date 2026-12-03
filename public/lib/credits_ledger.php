<?php

/**
 * ARA PLUGIN: CUENTAS POR COBRAR / FIADOS VE — MOTOR LEDGER INMUTABLE ACID
 *
 * Principios de ingeniería fintech aplicados al comercio venezolano:
 * 1. Libro mayor append-only (`credit_ledger`): jamás se borran ni editan abonos; las correcciones se realizan por reverso compensatorio.
 * 2. Transacciones InnoDB + bloqueos `SELECT ... FOR UPDATE` + `idempotency_key` UNIQUE contra doble cobro.
 * 3. Identificación canónica de clientes por últimos 10 dígitos de teléfono (`4121234567`) para unir POS, Libreta y WhatsApp CRM.
 * 4. Anclaje en divisa (`bcv`, `euro_bcv`, `paralelo`) con snapshot exacto de tasa, banco, referencia y monto nativo en cada cobro.
 * 5. Soporte nativo de Saldo a Favor (`wallet_balance_usd`) para vueltos en divisa o pagos en exceso.
 */

if (!function_exists('creditsHasTables')) {
    function creditsHasTables($pdo)
    {
        static $cache = [];
        $oid = is_object($pdo) ? spl_object_id($pdo) : 0;
        if ($oid > 0 && array_key_exists($oid, $cache)) {
            return $cache[$oid];
        }
        try {
            $found = (bool)$pdo->query("SHOW TABLES LIKE 'credit_accounts'")->fetchColumn();
            if ($oid > 0) $cache[$oid] = $found;
            return $found;
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('creditsIsPluginEnabled')) {
    function creditsIsPluginEnabled($pdo)
    {
        try {
            $raw = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'plugin_credits_enabled' LIMIT 1")->fetchColumn();
            if ($raw === false || $raw === null) return false;
            $low = strtolower(trim((string)$raw));
            return ($low === 'true' || $low === '1');
        } catch (\Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('creditsDefaultConfig')) {
    function creditsDefaultConfig()
    {
        return [
            'default_rate_policy'          => 'bcv',     // 'bcv' | 'euro_bcv' | 'paralelo'
            'default_term_days'            => 15,        // Días sugeridos para pago
            'default_auto_remind'          => false,     // Privado por defecto; se activa por tienda/cliente
            'auto_dunning_enabled'         => false,     // Barrido automático en worker CRM
            'notify_on_credit_created'     => true,      // Enviar comprobante PNG al crear fiado si CRM está conectado
            'notify_on_payment'            => true,      // Enviar recibo PNG al registrar abono si CRM está conectado
            'remind_pre_days'              => 2,         // Días antes del vencimiento
            'remind_overdue_interval_days' => 3,         // Cada cuántos días recordar cuenta vencida
            'allow_over_limit_admin'       => true,      // Admin puede aprobar sobregiro
            'require_cedula'               => false,     // Opcional estilo Kyte/Fina
            'ticket_disclaimer'            => 'Me comprometo a cancelar el saldo pendiente en la fecha acordada.',
        ];
    }
}

if (!function_exists('creditsGetConfig')) {
    function creditsGetConfig($pdo)
    {
        $def = creditsDefaultConfig();
        try {
            $raw = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'credits_config' LIMIT 1")->fetchColumn();
            if (is_string($raw) && trim($raw) !== '') {
                $parsed = json_decode($raw, true);
                if (is_array($parsed)) {
                    $merged = array_merge($def, $parsed);
                    if (!in_array($merged['default_rate_policy'], ['bcv', 'euro_bcv', 'paralelo'], true)) {
                        $merged['default_rate_policy'] = 'bcv';
                    }
                    $merged['default_term_days'] = max(1, min(365, intval($merged['default_term_days'])));
                    $merged['remind_pre_days'] = max(0, min(15, intval($merged['remind_pre_days'])));
                    $merged['remind_overdue_interval_days'] = max(1, min(30, intval($merged['remind_overdue_interval_days'])));
                    $merged['default_auto_remind'] = !empty($merged['default_auto_remind']);
                    $merged['auto_dunning_enabled'] = !empty($merged['auto_dunning_enabled']);
                    $merged['notify_on_credit_created'] = !empty($merged['notify_on_credit_created']);
                    $merged['notify_on_payment'] = !empty($merged['notify_on_payment']);
                    $merged['allow_over_limit_admin'] = !empty($merged['allow_over_limit_admin']);
                    $merged['require_cedula'] = !empty($merged['require_cedula']);
                    $merged['ticket_disclaimer'] = mb_substr(trim((string)$merged['ticket_disclaimer']), 0, 240, 'UTF-8');
                    return $merged;
                }
            }
        } catch (\Throwable $e) {
        }
        return $def;
    }
}

if (!function_exists('creditsSaveConfig')) {
    function creditsSaveConfig($pdo, $inputCfg)
    {
        $cur = creditsGetConfig($pdo);
        $in = is_array($inputCfg) ? $inputCfg : [];
        $next = array_merge($cur, $in);

        if (!in_array($next['default_rate_policy'], ['bcv', 'euro_bcv', 'paralelo'], true)) {
            $next['default_rate_policy'] = 'bcv';
        }
        $next['default_term_days'] = max(1, min(365, intval($next['default_term_days'])));
        $next['remind_pre_days'] = max(0, min(15, intval($next['remind_pre_days'])));
        $next['remind_overdue_interval_days'] = max(1, min(30, intval($next['remind_overdue_interval_days'])));
        foreach (['default_auto_remind', 'auto_dunning_enabled', 'notify_on_credit_created', 'notify_on_payment', 'allow_over_limit_admin', 'require_cedula'] as $bk) {
            $next[$bk] = !empty($next[$bk]);
        }
        $next['ticket_disclaimer'] = mb_substr(trim((string)($next['ticket_disclaimer'] ?? '')), 0, 240, 'UTF-8');

        $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('credits_config', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)")
            ->execute([$json]);

        return creditsGetConfig($pdo);
    }
}

if (!function_exists('creditsNormalizePhoneDigits')) {
    function creditsNormalizePhoneDigits($raw)
    {
        $str = trim((string)$raw);
        if ($str === '') return '';
        if (strpos($str, '@') !== false) $str = substr($str, 0, strpos($str, '@'));
        if (strpos($str, ':') !== false) $str = substr($str, 0, strpos($str, ':'));
        return preg_replace('/\D+/', '', $str) ?: '';
    }
}

if (!function_exists('creditsCanonicalPhone10')) {
    function creditsCanonicalPhone10($raw)
    {
        $digits = creditsNormalizePhoneDigits($raw);
        if ($digits === '') return '';
        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }
}

if (!function_exists('creditsFormatPhoneWa')) {
    function creditsFormatPhoneWa($raw, $defaultPrefix = '58')
    {
        $digits = creditsNormalizePhoneDigits($raw);
        if ($digits === '') return '';
        $prefixZero = $defaultPrefix . '0';
        if (strlen($digits) === strlen($defaultPrefix) + 11 && strpos($digits, $prefixZero) === 0) {
            return $defaultPrefix . substr($digits, strlen($prefixZero));
        }
        if (strlen($digits) === 11 && $digits[0] === '0') {
            return $defaultPrefix . substr($digits, 1);
        }
        if (strlen($digits) === 10 && $digits[0] === '4') {
            return $defaultPrefix . $digits;
        }
        return $digits;
    }
}

if (!function_exists('creditsGetLiveRates')) {
    function creditsGetLiveRates()
    {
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
        return $rates;
    }
}

if (!function_exists('creditsResolveRate')) {
    function creditsResolveRate($rates, $policy = 'bcv')
    {
        if ($policy === 'paralelo') {
            return floatval($rates['binance'] ?: $rates['bcv'] ?: 0);
        }
        if ($policy === 'euro_bcv') {
            return floatval($rates['euro'] ?: $rates['bcv'] ?: 0);
        }
        return floatval($rates['bcv'] ?: 0);
    }
}

if (!function_exists('creditsHasPerm')) {
    function creditsHasPerm($authUser, $perm)
    {
        if (!$authUser) return false;
        $role = strtolower((string)($authUser['role'] ?? ''));
        if (in_array($role, ['admin', 'master'], true)) return true;
        $perms = is_array($authUser['permissions'] ?? null) ? $authUser['permissions'] : [];
        if (in_array('all', $perms, true) || in_array('credits_manage', $perms, true)) return true;
        if ($perm === 'credits_view') {
            return in_array('credits_view', $perms, true)
                || in_array('credits_issue', $perms, true)
                || in_array('credits_collect', $perms, true);
        }
        return in_array($perm, $perms, true);
    }
}

if (!function_exists('creditsNextCode')) {
    function creditsNextCode($pdo, $table, $column, $prefix)
    {
        $like = $prefix . '-%';
        $st = $pdo->prepare("SELECT `$column` FROM `$table` WHERE `$column` LIKE ? ORDER BY LENGTH(`$column`) DESC, `$column` DESC LIMIT 1 FOR UPDATE");
        $st->execute([$like]);
        $last = $st->fetchColumn();
        $nextNum = 1;
        if ($last && preg_match('/-(\d+)$/', (string)$last, $m)) {
            $nextNum = intval($m[1]) + 1;
        }
        return $prefix . '-' . str_pad((string)$nextNum, 5, '0', STR_PAD_LEFT);
    }
}

if (!function_exists('creditsFindCustomerByPhone')) {
    function creditsFindCustomerByPhone($pdo, $phone, $forUpdate = false)
    {
        $canon10 = creditsCanonicalPhone10($phone);
        if ($canon10 === '') return null;
        $lock = $forUpdate ? ' FOR UPDATE' : '';
        $st = $pdo->prepare("SELECT * FROM `customers` WHERE RIGHT(REPLACE(REPLACE(REPLACE(`phone`, '+', ''), ' ', ''), '-', ''), 10) = ? LIMIT 1{$lock}");
        $st->execute([$canon10]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}

if (!function_exists('creditsEnsureCustomer')) {
    function creditsEnsureCustomer($pdo, $phone, $name = '', $cedula = '', $address = '')
    {
        $cleanPhone = trim((string)$phone);
        $canon10 = creditsCanonicalPhone10($cleanPhone);
        if ($canon10 === '' || strlen($canon10) < 7) {
            throw new \RuntimeException('El teléfono WhatsApp del cliente es obligatorio y debe ser válido.');
        }

        $existing = creditsFindCustomerByPhone($pdo, $cleanPhone, true);
        $cleanCedula = strtoupper(trim(str_replace(['.', ' '], '', (string)$cedula)));
        $cleanName = trim((string)$name) ?: ($existing['name'] ?? 'Cliente');
        $cleanAddr = trim((string)$address);

        if ($existing) {
            $updCedula = $cleanCedula !== '' ? $cleanCedula : ($existing['cedula'] ?? '');
            $updName = ($cleanName !== '' && $cleanName !== 'Cliente') ? $cleanName : ($existing['name'] ?? 'Cliente');
            $updAddr = $cleanAddr !== '' ? $cleanAddr : ($existing['address'] ?? '');
            if ($updCedula !== ($existing['cedula'] ?? '') || $updName !== ($existing['name'] ?? '')) {
                $pdo->prepare("UPDATE `customers` SET `name` = ?, `cedula` = ?, `address` = ? WHERE `phone` = ?")
                    ->execute([$updName, $updCedula, $updAddr, $existing['phone']]);
                $existing['name'] = $updName;
                $existing['cedula'] = $updCedula;
                $existing['address'] = $updAddr;
            }
            return $existing;
        }

        $formattedPhone = strpos($cleanPhone, '+') === 0 ? $cleanPhone : ('+' . creditsFormatPhoneWa($cleanPhone));
        $nowMs = intval(microtime(true) * 1000);
        $pdo->prepare("
            INSERT INTO `customers` (`phone`, `name`, `cedula`, `email`, `notes`, `category`, `address`, `total_spent`, `order_count`, `last_order_date`, `order_ids`, `created_at`, `wallet_balance_usd`, `credit_blocked`, `credit_auto_remind`)
            VALUES (?, ?, ?, '', '', 'regular', ?, 0, 0, ?, '[]', ?, 0, 0, 0)
        ")->execute([$formattedPhone, $cleanName, $cleanCedula, $cleanAddr, $nowMs, $nowMs]);

        return creditsFindCustomerByPhone($pdo, $formattedPhone, true);
    }
}

if (!function_exists('creditsSyncOverdueStatuses')) {
    function creditsSyncOverdueStatuses($pdo)
    {
        if (!creditsHasTables($pdo)) return;
        $nowMs = intval(microtime(true) * 1000);
        try {
            $pdo->prepare("
                UPDATE `credit_installments`
                SET `status` = 'overdue'
                WHERE `status` IN ('pending', 'partial')
                  AND `due_date` > 0
                  AND `due_date` < ?
            ")->execute([$nowMs]);

            $pdo->prepare("
                UPDATE `credit_accounts`
                SET `status` = 'overdue'
                WHERE `status` IN ('active', 'partial')
                  AND `balance_usd` > 0.009
                  AND `due_at` IS NOT NULL
                  AND `due_at` > 0
                  AND `due_at` < ?
            ")->execute([$nowMs]);
        } catch (\Throwable $e) {
            // No bloquear flujos de lectura si falla actualización oportunista
        }
    }
}

if (!function_exists('creditsComputeAccountStatus')) {
    function creditsComputeAccountStatus($balanceUsd, $totalPaidUsd, $dueAtMs = null, $nowMs = null)
    {
        $bal = round(floatval($balanceUsd), 2);
        $paid = round(floatval($totalPaidUsd), 2);
        $now = $nowMs ?: intval(microtime(true) * 1000);

        if ($bal <= 0.009) return 'paid';
        if ($dueAtMs !== null && intval($dueAtMs) > 0 && intval($dueAtMs) < $now) {
            return 'overdue';
        }
        if ($paid > 0.009) return 'partial';
        return 'active';
    }
}

if (!function_exists('creditsRecalcAccountStateInTx')) {
    /**
     * Recalcula el estado de una cuenta por cobrar a partir de las filas inmutables de `credit_ledger`.
     * Garantiza coherencia absoluta tras abonos, ajustes de pedido o reversos contables.
     */
    function creditsRecalcAccountStateInTx($pdo, $creditId, $nowMs = null)
    {
        $now = $nowMs ?: intval(microtime(true) * 1000);
        $stAcc = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1 FOR UPDATE");
        $stAcc->execute([$creditId]);
        $acc = $stAcc->fetch(PDO::FETCH_ASSOC);
        if (!$acc) return null;

        if ($acc['status'] === 'cancelled') {
            return $acc;
        }

        $debitSum = 0.0;
        $creditSum = 0.0;
        $paidSum = 0.0; // Pagos efectivos (payment + down_payment + wallet_redemption) menos sus reversos
        $discountSum = 0.0;
        $lastPaymentAt = null;

        // Mapa rápido de IDs reversados
        $stRev = $pdo->prepare("SELECT `reversed_entry_id` FROM `credit_ledger` WHERE `credit_id` = ? AND `entry_type` = 'reversal' AND `reversed_entry_id` IS NOT NULL");
        $stRev->execute([$creditId]);
        $reversedIds = array_flip($stRev->fetchAll(PDO::FETCH_COLUMN));

        $stFull = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `credit_id` = ? ORDER BY `created_at` ASC");
        $stFull->execute([$creditId]);
        $fullEntries = $stFull->fetchAll(PDO::FETCH_ASSOC);

        foreach ($fullEntries as $e) {
            $amt = floatval($e['amount_usd']);
            $dir = (string)$e['direction'];
            $type = (string)$e['entry_type'];
            if ($dir === 'debit') {
                $debitSum += $amt;
            } elseif ($dir === 'credit') {
                $creditSum += $amt;
            }
            if (in_array($type, ['payment', 'down_payment', 'wallet_redemption'], true) && !isset($reversedIds[$e['id']])) {
                $paidSum += $amt;
                $lastPaymentAt = max($lastPaymentAt ?? 0, intval($e['created_at']));
            }
            if ($type === 'early_discount' && !isset($reversedIds[$e['id']])) {
                $discountSum += $amt;
            }
        }

        $newBalance = round(max(0.0, $debitSum - $creditSum), 2);
        $paidSum = round(max(0.0, $paidSum), 2);
        $discountSum = round(max(0.0, $discountSum), 2);
        $dueAt = !empty($acc['due_at']) ? intval($acc['due_at']) : null;
        $newStatus = creditsComputeAccountStatus($newBalance, $paidSum - floatval($acc['down_payment_usd'] ?? 0), $dueAt, $now);
        // Nota: para estatus 'partial', si down_payment > 0 o algún abono posterior redujo balance, considerar partial si paidSum > 0 y newBalance > 0
        if ($newBalance > 0.009 && $paidSum > 0.009 && $newStatus === 'active') {
            $newStatus = 'partial';
        }
        $paidAt = ($newStatus === 'paid') ? ($acc['paid_at'] ?: $now) : null;

        $pdo->prepare("
            UPDATE `credit_accounts`
            SET `balance_usd` = ?,
                `total_paid_usd` = ?,
                `discount_usd` = ?,
                `status` = ?,
                `paid_at` = ?,
                `last_payment_at` = ?
            WHERE `id` = ?
        ")->execute([$newBalance, $paidSum, $discountSum, $newStatus, $paidAt, $lastPaymentAt, $creditId]);

        // Sincronizar estado de cuotas (si existen) contra el total pagado después de la inicial + descuentos
        $stInst = $pdo->prepare("SELECT * FROM `credit_installments` WHERE `credit_id` = ? ORDER BY `installment_no` ASC FOR UPDATE");
        $stInst->execute([$creditId]);
        $insts = $stInst->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($insts)) {
            $pool = max(0.0, round(($paidSum - floatval($acc['down_payment_usd'] ?? 0)) + $discountSum, 2));
            foreach ($insts as $inst) {
                $dueAmt = round(floatval($inst['amount_due_usd']), 2);
                $applied = round(min($dueAmt, $pool), 2);
                $pool = round(max(0.0, $pool - $applied), 2);
                $iStatus = 'pending';
                $iPaidAt = null;
                if ($applied >= ($dueAmt - 0.009)) {
                    $iStatus = 'paid';
                    $iPaidAt = $inst['paid_at'] ?: ($lastPaymentAt ?: $now);
                } elseif ($applied > 0.009) {
                    $iStatus = (intval($inst['due_date']) > 0 && intval($inst['due_date']) < $now) ? 'overdue' : 'partial';
                } elseif (intval($inst['due_date']) > 0 && intval($inst['due_date']) < $now) {
                    $iStatus = 'overdue';
                }
                $pdo->prepare("UPDATE `credit_installments` SET `paid_usd` = ?, `status` = ?, `paid_at` = ? WHERE `id` = ?")
                    ->execute([$applied, $iStatus, $iPaidAt, $inst['id']]);
            }
        }

        // Sincronizar orden vinculada si existe
        if (!empty($acc['order_id'])) {
            $ordPayStatus = ($newStatus === 'paid') ? 'credit_paid' : (($paidSum > 0.009) ? 'credit_partial' : 'credit_unpaid');
            $pdo->prepare("UPDATE `orders` SET `payment_status` = ?, `cash_paid_usd` = ?, `credit_amount_usd` = ? WHERE `id` = ?")
                ->execute([$ordPayStatus, $paidSum, $newBalance, $acc['order_id']]);
        }

        $stAcc->execute([$creditId]);
        return $stAcc->fetch(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('creditsEnqueueCrmJob')) {
    function creditsEnqueueCrmJob($pdo, $payload, $delaySec = 0, $dedupKey = null)
    {
        try {
            $crmCommon = __DIR__ . '/crm_common.php';
            if (!is_file($crmCommon)) return false;
            require_once $crmCommon;
            if (!function_exists('crmHasTables') || !crmHasTables($pdo) || crmIsTenantSuspended()) {
                return false;
            }
            $crmSt = crmGetSettings($pdo, false);
            if (($crmSt['crm_tier'] ?? 'off') === 'off' || ($crmSt['mode'] ?? 'off') === 'off') {
                return false;
            }
            if (empty($crmSt['evolution_instance']) || strtolower((string)($crmSt['evolution_status'] ?? '')) !== 'open') {
                return false;
            }
            return crmEnqueueJob($pdo, 'credit_dunning', $payload, $delaySec, null, $dedupKey);
        } catch (\Throwable $e) {
            error_log('[ARA Credits CRM Enqueue] ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('creditsSyncOrderCreditInTx')) {
    /**
     * Hook transaccional llamado dentro de `handleSaveOrder` (write.php).
     * Maneja: emisión de fiado desde POS/Pedido, uso de Saldo a Favor, anulación y edición de ítems en órdenes fiadas.
     */
    function creditsSyncOrderCreditInTx($pdo, $orderInput, $orderDateMs, $activeBranchId, $existingOrder, $authUser)
    {
        if (!creditsHasTables($pdo)) {
            return null;
        }

        $orderId = (string)($orderInput['id'] ?? '');
        $newStatus = (string)($orderInput['status'] ?? 'pending');
        $oldStatus = $existingOrder['status'] ?? null;
        $existingCreditId = trim((string)($existingOrder['credit_account_id'] ?? ''));
        $creditPlan = isset($orderInput['creditPlan']) && is_array($orderInput['creditPlan']) ? $orderInput['creditPlan'] : null;
        $walletUsedReq = round(max(0.0, floatval($orderInput['walletUsedUsd'] ?? ($creditPlan['walletUsedUsd'] ?? 0))), 2);
        $nowMs = intval(microtime(true) * 1000);

        // 1. Anulación o retorno a pendiente de una orden que ya tenía crédito asociado
        if ($existingCreditId !== '' && in_array($newStatus, ['cancelled', 'pending'], true) && $oldStatus === 'completed') {
            $stAcc = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1 FOR UPDATE");
            $stAcc->execute([$existingCreditId]);
            $acc = $stAcc->fetch(PDO::FETCH_ASSOC);

            if ($acc && $acc['status'] !== 'cancelled') {
                $paidPrev = round(floatval($acc['total_paid_usd'] ?? 0), 2);
                $balPrev  = round(floatval($acc['balance_usd'] ?? 0), 2);
                if ($paidPrev > 0.009 && !creditsHasPerm($authUser, 'credits_manage')) {
                    throw new \RuntimeException("Esta venta fiada ya tiene abonos por $" . number_format($paidPrev, 2) . ". Solo un administrador o supervisor de créditos puede anularla.");
                }

                // Nota de crédito que extingue el saldo pendiente
                if ($balPrev > 0.009) {
                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `currency_paid`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, 'credit_note', 'credit', ?, 0, 0, 'USD', ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $existingCreditId,
                        $acc['customer_phone'],
                        $acc['phone_canon10'],
                        $activeBranchId,
                        $balPrev,
                        $authUser['id'] ?? 'system',
                        $authUser['name'] ?? 'Sistema',
                        'Anulación de Venta #' . substr($orderId, 0, 8),
                        $nowMs,
                    ]);
                }

                // Si hubo abonos previos y el supervisor eligió acreditarlos a Saldo a Favor del cliente
                $refundAction = (string)($orderInput['creditRefundAction'] ?? 'wallet');
                if ($paidPrev > 0.009 && $refundAction === 'wallet') {
                    $cust = creditsFindCustomerByPhone($pdo, $acc['customer_phone'], true);
                    if ($cust) {
                        $newWallet = round(floatval($cust['wallet_balance_usd'] ?? 0) + $paidPrev, 2);
                        $pdo->prepare("UPDATE `customers` SET `wallet_balance_usd` = ? WHERE `phone` = ?")->execute([$newWallet, $cust['phone']]);
                        $recCode = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
                        $pdo->prepare("
                            INSERT INTO `credit_ledger`
                                (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                            VALUES (?, ?, ?, ?, ?, ?, 'overpayment_credit', 'wallet_in', ?, 0, ?, 'Saldo a Favor', 'USD', ?, ?, ?, ?)
                        ")->execute([
                            'cld_' . generateUniqueId(),
                            $recCode,
                            $existingCreditId,
                            $acc['customer_phone'],
                            $acc['phone_canon10'],
                            $activeBranchId,
                            $paidPrev,
                            $newWallet,
                            $authUser['id'] ?? 'system',
                            $authUser['name'] ?? 'Admin',
                            'Saldo a favor por anulación de venta fiada #' . substr($orderId, 0, 8),
                            $nowMs,
                        ]);
                    }
                }

                $pdo->prepare("UPDATE `credit_accounts` SET `status` = 'cancelled', `balance_usd` = 0 WHERE `id` = ?")->execute([$existingCreditId]);
                $pdo->prepare("UPDATE `credit_installments` SET `status` = 'paid' WHERE `credit_id` = ? AND `status` != 'paid'")->execute([$existingCreditId]);
                return [
                    'payment_status'    => 'paid',
                    'credit_account_id' => $existingCreditId,
                    'cash_paid_usd'     => 0.0,
                    'credit_amount_usd' => 0.0,
                ];
            }
        }

        // 2. Edición de ítems/monto en una orden fiada ya completada
        if ($existingCreditId !== '' && $oldStatus === 'completed' && $newStatus === 'completed') {
            $stAcc = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1 FOR UPDATE");
            $stAcc->execute([$existingCreditId]);
            $acc = $stAcc->fetch(PDO::FETCH_ASSOC);
            if ($acc && $acc['status'] !== 'cancelled') {
                $newOrderTotal = round(floatval($orderInput['total'] ?? 0), 2);
                $oldPrincipal  = round(floatval($acc['principal_usd'] ?? 0), 2);
                $diff = round($newOrderTotal - $oldPrincipal, 2);

                if (abs($diff) >= 0.01) {
                    $dir = $diff > 0 ? 'debit' : 'credit';
                    $absDiff = abs($diff);
                    $curBal = round(floatval($acc['balance_usd'] ?? 0), 2);
                    $balAfter = $dir === 'debit' ? round($curBal + $absDiff, 2) : round(max(0.0, $curBal - $absDiff), 2);

                    $pdo->prepare("UPDATE `credit_accounts` SET `principal_usd` = ?, `financed_amount_usd` = GREATEST(0, ? - `down_payment_usd`) WHERE `id` = ?")
                        ->execute([$newOrderTotal, $newOrderTotal, $existingCreditId]);

                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `currency_paid`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, 'order_adjustment', ?, ?, ?, 0, 'USD', ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $existingCreditId,
                        $acc['customer_phone'],
                        $acc['phone_canon10'],
                        $activeBranchId,
                        $dir,
                        $absDiff,
                        $balAfter,
                        $authUser['id'] ?? 'system',
                        $authUser['name'] ?? 'Sistema',
                        $diff > 0 ? 'Ajuste (+): adición en venta #' . substr($orderId, 0, 8) : 'Ajuste (-): devolución/descuento en venta #' . substr($orderId, 0, 8),
                        $nowMs,
                    ]);

                    // Si devolvió más de lo que debía sobre lo ya pagado, pasar excedente a saldo a favor
                    if ($dir === 'credit' && $absDiff > $curBal) {
                        $excess = round($absDiff - $curBal, 2);
                        $cust = creditsFindCustomerByPhone($pdo, $acc['customer_phone'], true);
                        if ($cust && $excess > 0.009) {
                            $newWallet = round(floatval($cust['wallet_balance_usd'] ?? 0) + $excess, 2);
                            $pdo->prepare("UPDATE `customers` SET `wallet_balance_usd` = ? WHERE `phone` = ?")->execute([$newWallet, $cust['phone']]);
                            $recCode = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
                            $pdo->prepare("
                                INSERT INTO `credit_ledger`
                                    (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                                VALUES (?, ?, ?, ?, ?, ?, 'overpayment_credit', 'wallet_in', ?, 0, ?, 'Saldo a Favor', 'USD', ?, ?, ?, ?)
                            ")->execute([
                                'cld_' . generateUniqueId(),
                                $recCode,
                                $existingCreditId,
                                $acc['customer_phone'],
                                $acc['phone_canon10'],
                                $activeBranchId,
                                $excess,
                                $newWallet,
                                $authUser['id'] ?? 'system',
                                $authUser['name'] ?? 'Sistema',
                                'Excedente por devolución en pedido #' . substr($orderId, 0, 8),
                                $nowMs + 1,
                            ]);
                        }
                    }

                    $acc = creditsRecalcAccountStateInTx($pdo, $existingCreditId, $nowMs);
                }

                $balNow = round(floatval($acc['balance_usd'] ?? 0), 2);
                $paidNow = round(floatval($acc['total_paid_usd'] ?? 0), 2);
                return [
                    'payment_status'    => ($balNow <= 0.009) ? 'credit_paid' : ($paidNow > 0.009 ? 'credit_partial' : 'credit_unpaid'),
                    'credit_account_id' => $existingCreditId,
                    'cash_paid_usd'     => $paidNow,
                    'credit_amount_usd' => $balNow,
                ];
            }
        }

        // 3. Emisión nueva de venta a crédito o consumo de Saldo a Favor (cuando la orden llega a 'completed')
        if ($newStatus === 'completed' && ($creditPlan || $walletUsedReq > 0) && $existingCreditId === '') {
            if (!creditsIsPluginEnabled($pdo)) {
                throw new \RuntimeException('El módulo plugin de Cuentas por Cobrar está desactivado.');
            }

            $custPhoneRaw = (string)($orderInput['customerPhone'] ?? '');
            $custNameRaw  = (string)($orderInput['customerName'] ?? '');
            $custCedula   = (string)($orderInput['customerCedula'] ?? '');
            $custAddr     = (string)($orderInput['customerAddress'] ?? '');

            // Si viene con creditPlan o walletUsed, debe tener teléfono válido y cliente asegurado
            $cust = creditsEnsureCustomer($pdo, $custPhoneRaw, $custNameRaw, $custCedula, $custAddr);
            $canon10 = creditsCanonicalPhone10($cust['phone']);
            $orderTotal = round(floatval($orderInput['total'] ?? 0), 2);

            // Consumo de Saldo a Favor (Wallet)
            $walletApplied = 0.0;
            $curWallet = round(floatval($cust['wallet_balance_usd'] ?? 0), 2);
            if ($walletUsedReq > 0) {
                if ($curWallet + 0.009 < $walletUsedReq) {
                    throw new \RuntimeException("El cliente solo tiene $" . number_format($curWallet, 2) . " de saldo a favor disponible.");
                }
                $walletApplied = round(min($orderTotal, min($curWallet, $walletUsedReq)), 2);
                $newWallet = round($curWallet - $walletApplied, 2);
                $pdo->prepare("UPDATE `customers` SET `wallet_balance_usd` = ? WHERE `phone` = ?")->execute([$newWallet, $cust['phone']]);
            }

            if (!$creditPlan || !empty($creditPlan['cashOnly'])) {
                // Solo usó saldo a favor en una compra de contado
                if ($walletApplied > 0.009) {
                    $recCode = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, NULL, ?, ?, ?, 'wallet_redemption', 'wallet_out', ?, 0, ?, 'Saldo a Favor', 'USD', ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $recCode,
                        $cust['phone'],
                        $canon10,
                        $activeBranchId,
                        $walletApplied,
                        round($curWallet - $walletApplied, 2),
                        $authUser['id'] ?? 'system',
                        $authUser['name'] ?? 'Caja',
                        'Uso de saldo a favor en Venta #' . substr($orderId, 0, 8),
                        $nowMs,
                    ]);
                }
                return [
                    'payment_status'    => 'paid',
                    'credit_account_id' => null,
                    'cash_paid_usd'     => $orderTotal,
                    'credit_amount_usd' => 0.0,
                ];
            }

            // Validar permiso para fiar
            if (!creditsHasPerm($authUser, 'credits_issue')) {
                throw new \RuntimeException('No tienes permisos para otorgar fiados o créditos.');
            }

            $cfg = creditsGetConfig($pdo);
            if ($cfg['require_cedula'] && trim((string)($cust['cedula'] ?? '')) === '') {
                throw new \RuntimeException('La configuración requiere registrar la Cédula / RIF del cliente antes de fiar.');
            }

            $downPayment = round(max(0.0, floatval($creditPlan['downPaymentUsd'] ?? 0)), 2);
            if ($downPayment + $walletApplied > $orderTotal) {
                $downPayment = round(max(0.0, $orderTotal - $walletApplied), 2);
            }
            $financed = round(max(0.0, $orderTotal - $downPayment - $walletApplied), 2);

            if ($financed <= 0.009) {
                // La inicial + saldo a favor cubrieron el 100%
                if ($walletApplied > 0.009) {
                    $recCode = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, NULL, ?, ?, ?, 'wallet_redemption', 'wallet_out', ?, 0, ?, 'Saldo a Favor', 'USD', ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $recCode,
                        $cust['phone'],
                        $canon10,
                        $activeBranchId,
                        $walletApplied,
                        round($curWallet - $walletApplied, 2),
                        $authUser['id'] ?? 'system',
                        $authUser['name'] ?? 'Caja',
                        'Uso de saldo a favor en Venta #' . substr($orderId, 0, 8),
                        $nowMs,
                    ]);
                }
                return [
                    'payment_status'    => 'paid',
                    'credit_account_id' => null,
                    'cash_paid_usd'     => $orderTotal,
                    'credit_amount_usd' => 0.0,
                ];
            }

            // Verificar bloqueo y cupo opcional del cliente
            $override = !empty($creditPlan['overrideLimit']) && creditsHasPerm($authUser, 'credits_manage');
            if (!empty($cust['credit_blocked']) && !$override) {
                throw new \RuntimeException("Este cliente tiene el fiado bloqueado. Un supervisor debe desbloquearlo o autorizar la excepción.");
            }
            if ($cust['credit_limit'] !== null && floatval($cust['credit_limit']) > 0 && !$override) {
                $stDebt = $pdo->prepare("SELECT COALESCE(SUM(`balance_usd`), 0) FROM `credit_accounts` WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue')");
                $stDebt->execute([$canon10]);
                $curDebt = floatval($stDebt->fetchColumn() ?: 0);
                $limit = floatval($cust['credit_limit']);
                if (($curDebt + $financed) > ($limit + 0.01)) {
                    throw new \RuntimeException("Supera el límite del cliente ($" . number_format($limit, 2) . "). Saldo actual: $" . number_format($curDebt, 2) . ", Nuevo fiado: $" . number_format($financed, 2) . ".");
                }
            }

            $creditId   = 'crd_' . generateUniqueId();
            $creditCode = creditsNextCode($pdo, 'credit_accounts', 'code', 'FIA');
            $creditType = in_array(($creditPlan['creditType'] ?? ''), ['open_account', 'installments', 'layaway'], true)
                ? $creditPlan['creditType']
                : 'open_account';
            $ratePolicy = in_array(($creditPlan['ratePolicy'] ?? ''), ['bcv', 'euro_bcv', 'paralelo'], true)
                ? $creditPlan['ratePolicy']
                : $cfg['default_rate_policy'];
            $rates = creditsGetLiveRates();
            $origRate = floatval($creditPlan['originationRate'] ?? creditsResolveRate($rates, $ratePolicy));
            $dueAt = !empty($creditPlan['dueAt']) ? intval($creditPlan['dueAt']) : null;
            $autoRemind = isset($creditPlan['autoRemind'])
                ? (!empty($creditPlan['autoRemind']) ? 1 : 0)
                : (!empty($cust['credit_auto_remind']) || !empty($cfg['default_auto_remind']) ? 1 : 0);

            $installmentsInput = (!empty($creditPlan['installments']) && is_array($creditPlan['installments']))
                ? $creditPlan['installments']
                : [];
            if ($dueAt === null && !empty($installmentsInput)) {
                $lastInst = end($installmentsInput);
                if (!empty($lastInst['dueDate'])) {
                    $dueAt = intval($lastInst['dueDate']);
                }
            }

            $totalPaidInit = round($downPayment + $walletApplied, 2);
            $initStatus = ($totalPaidInit > 0.009) ? 'partial' : 'active';
            $notes = trim((string)($creditPlan['notes'] ?? ''));

            $pdo->prepare("
                INSERT INTO `credit_accounts`
                    (`id`, `code`, `order_id`, `branch_id`, `customer_phone`, `phone_canon10`, `customer_name`, `credit_type`, `currency_anchor`, `rate_policy`, `origination_rate`, `principal_usd`, `down_payment_usd`, `financed_amount_usd`, `balance_usd`, `total_paid_usd`, `discount_usd`, `status`, `auto_remind`, `issued_at`, `due_at`, `last_payment_at`, `seller_id`, `seller_name`, `notes`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $creditId,
                $creditCode,
                $orderId,
                $activeBranchId,
                $cust['phone'],
                $canon10,
                $cust['name'],
                $creditType,
                $ratePolicy === 'euro_bcv' ? 'eur' : 'usd',
                $ratePolicy,
                $origRate,
                $orderTotal,
                $downPayment,
                $financed,
                $financed,
                $totalPaidInit,
                $initStatus,
                $autoRemind,
                $orderDateMs,
                $dueAt,
                $totalPaidInit > 0.009 ? $nowMs : null,
                $authUser['id'] ?? ($orderInput['sellerId'] ?? 'system'),
                $authUser['name'] ?? ($orderInput['sellerName'] ?? 'Caja'),
                $notes,
            ]);

            // Asiento 1: Originación de la deuda por el total de la factura
            $idemBase = trim((string)($creditPlan['idempotencyKey'] ?? ($orderInput['id'] . '_orig')));
            $pdo->prepare("
                INSERT INTO `credit_ledger`
                    (`id`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `currency_paid`, `exchange_rate_used`, `rate_mode`, `idempotency_key`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                VALUES (?, ?, ?, ?, ?, 'origination', 'debit', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                'cld_' . generateUniqueId(),
                $creditId,
                $cust['phone'],
                $canon10,
                $activeBranchId,
                $orderTotal,
                $orderTotal,
                round($curWallet - $walletApplied, 2),
                $ratePolicy === 'euro_bcv' ? 'EUR' : 'USD',
                $origRate,
                $ratePolicy,
                $idemBase . ':orig',
                $authUser['id'] ?? 'system',
                $authUser['name'] ?? 'Caja',
                'Venta Fiada #' . substr($orderId, 0, 8) . ($creditType === 'layaway' ? ' (Apartado)' : ''),
                $nowMs,
            ]);

            $runningBal = $orderTotal;

            // Asiento 2 (si aplicó saldo a favor)
            if ($walletApplied > 0.009) {
                $runningBal = round(max(0.0, $runningBal - $walletApplied), 2);
                $recCodeW = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
                $pdo->prepare("
                    INSERT INTO `credit_ledger`
                        (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `idempotency_key`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                    VALUES (?, ?, ?, ?, ?, ?, 'wallet_redemption', 'credit', ?, ?, ?, 'Saldo a Favor', 'USD', ?, ?, ?, ?, ?)
                ")->execute([
                    'cld_' . generateUniqueId(),
                    $recCodeW,
                    $creditId,
                    $cust['phone'],
                    $canon10,
                    $activeBranchId,
                    $walletApplied,
                    $runningBal,
                    round($curWallet - $walletApplied, 2),
                    $idemBase . ':wallet',
                    $authUser['id'] ?? 'system',
                    $authUser['name'] ?? 'Caja',
                    'Aplicación de saldo a favor en Venta #' . substr($orderId, 0, 8),
                    $nowMs + 1,
                ]);
            }

            // Asiento 3 (si dejó inicial en caja)
            if ($downPayment > 0.009) {
                $runningBal = round(max(0.0, $runningBal - $downPayment), 2);
                $recCodeD = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
                $downMethod = trim((string)($creditPlan['downPaymentMethod'] ?? ($orderInput['paymentMethod'] ?? 'Efectivo Divisa')));
                $downCurr   = strtoupper(trim((string)($creditPlan['downPaymentCurrency'] ?? 'USD')));
                $downRate   = floatval($creditPlan['downPaymentRate'] ?? $origRate);
                $downNative = floatval($creditPlan['downPaymentNative'] ?? ($downCurr === 'VES' && $downRate > 0 ? round($downPayment * $downRate, 2) : $downPayment));
                $downRef    = trim((string)($creditPlan['downPaymentRef'] ?? ''));
                $downBank   = trim((string)($creditPlan['downPaymentBank'] ?? ''));

                $pdo->prepare("
                    INSERT INTO `credit_ledger`
                        (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `bank_name`, `currency_paid`, `amount_native`, `exchange_rate_used`, `rate_mode`, `reference_code`, `idempotency_key`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                    VALUES (?, ?, ?, ?, ?, ?, 'down_payment', 'credit', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    'cld_' . generateUniqueId(),
                    $recCodeD,
                    $creditId,
                    $cust['phone'],
                    $canon10,
                    $activeBranchId,
                    $downPayment,
                    $runningBal,
                    round($curWallet - $walletApplied, 2),
                    $downMethod,
                    $downBank ?: null,
                    $downCurr,
                    $downNative,
                    $downRate,
                    $ratePolicy,
                    $downRef ?: null,
                    $idemBase . ':down',
                    $authUser['id'] ?? 'system',
                    $authUser['name'] ?? 'Caja',
                    'Inicial en Venta #' . substr($orderId, 0, 8),
                    $nowMs + 2,
                ]);
            }

            // Cuotas opcionales (si se dividió en cuotas)
            if ($creditType === 'installments' && !empty($installmentsInput)) {
                $insInst = $pdo->prepare("
                    INSERT INTO `credit_installments` (`id`, `credit_id`, `installment_no`, `due_date`, `amount_due_usd`, `paid_usd`, `status`)
                    VALUES (?, ?, ?, ?, ?, 0, 'pending')
                ");
                $instNo = 1;
                foreach ($installmentsInput as $inst) {
                    $amt = round(floatval($inst['amountUsd'] ?? 0), 2);
                    $dDate = intval($inst['dueDate'] ?? ($nowMs + ($instNo * 15 * 86400000)));
                    if ($amt <= 0) continue;
                    $insInst->execute(['ci_' . generateUniqueId(), $creditId, $instNo, $dDate, $amt]);
                    $instNo++;
                }
            }

            return [
                'payment_status'    => ($downPayment + $walletApplied) > 0.009 ? 'credit_partial' : 'credit_unpaid',
                'credit_account_id' => $creditId,
                'credit_code'       => $creditCode,
                'cash_paid_usd'     => $downPayment,
                'credit_amount_usd' => $financed,
            ];
        }

        return null;
    }
}

if (!function_exists('creditsCreateManualAccount')) {
    /**
     * Registra un fiado directo / saldo inicial ("del cuaderno") sin pasar por inventario ni crear pedido falso.
     */
    function creditsCreateManualAccount($pdo, $input, $authUser, $branchId)
    {
        if (!creditsIsPluginEnabled($pdo)) {
            throw new \RuntimeException('El plugin de Cuentas por Cobrar está desactivado.');
        }
        if (!creditsHasPerm($authUser, 'credits_issue')) {
            throw new \RuntimeException('No tienes permisos para anotar fiados.');
        }

        $amountUsd = round(floatval($input['amount_usd'] ?? ($input['amountUsd'] ?? 0)), 2);
        $downUsd   = round(max(0.0, floatval($input['down_payment_usd'] ?? ($input['downPaymentUsd'] ?? 0))), 2);
        if ($amountUsd <= 0.009) {
            throw new \RuntimeException('El monto del fiado debe ser mayor a $0.00.');
        }
        if ($downUsd >= $amountUsd) {
            throw new \RuntimeException('La inicial no puede ser igual o mayor al monto total fiado.');
        }

        $idemKey = trim((string)($input['idempotency_key'] ?? ('man_' . generateUniqueId())));
        $chkIdem = $pdo->prepare("SELECT `credit_id` FROM `credit_ledger` WHERE `idempotency_key` = ? LIMIT 1");
        $chkIdem->execute([$idemKey]);
        $prevCreditId = $chkIdem->fetchColumn();
        if ($prevCreditId) {
            $stAcc = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1");
            $stAcc->execute([$prevCreditId]);
            return ['ok' => true, 'idempotent' => true, 'account' => $stAcc->fetch(PDO::FETCH_ASSOC)];
        }

        $cfg = creditsGetConfig($pdo);
        $pdo->beginTransaction();
        try {
            $cust = creditsEnsureCustomer(
                $pdo,
                $input['customer_phone'] ?? ($input['customerPhone'] ?? ''),
                $input['customer_name'] ?? ($input['customerName'] ?? ''),
                $input['customer_cedula'] ?? ($input['customerCedula'] ?? ''),
                $input['customer_address'] ?? ($input['customerAddress'] ?? '')
            );
            $canon10 = creditsCanonicalPhone10($cust['phone']);

            if ($cfg['require_cedula'] && trim((string)($cust['cedula'] ?? '')) === '') {
                throw new \RuntimeException('Se requiere la Cédula / RIF del cliente según la configuración de la tienda.');
            }

            $financed = round($amountUsd - $downUsd, 2);
            $override = !empty($input['override_limit']) && creditsHasPerm($authUser, 'credits_manage');
            if (!empty($cust['credit_blocked']) && !$override) {
                throw new \RuntimeException('Este cliente tiene la línea bloqueada.');
            }
            if ($cust['credit_limit'] !== null && floatval($cust['credit_limit']) > 0 && !$override) {
                $stDebt = $pdo->prepare("SELECT COALESCE(SUM(`balance_usd`), 0) FROM `credit_accounts` WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue')");
                $stDebt->execute([$canon10]);
                $curDebt = floatval($stDebt->fetchColumn() ?: 0);
                if (($curDebt + $financed) > (floatval($cust['credit_limit']) + 0.01)) {
                    throw new \RuntimeException('Supera el límite configurado para este cliente.');
                }
            }

            $nowMs = intval(microtime(true) * 1000);
            $creditId = 'crd_' . generateUniqueId();
            $creditCode = creditsNextCode($pdo, 'credit_accounts', 'code', 'FIA');
            $isOpening = !empty($input['is_opening_balance']);
            $creditType = in_array(($input['credit_type'] ?? ''), ['open_account', 'installments', 'layaway'], true)
                ? $input['credit_type'] : 'open_account';
            $ratePolicy = in_array(($input['rate_policy'] ?? ''), ['bcv', 'euro_bcv', 'paralelo'], true)
                ? $input['rate_policy'] : $cfg['default_rate_policy'];
            $rates = creditsGetLiveRates();
            $origRate = floatval($input['origination_rate'] ?? creditsResolveRate($rates, $ratePolicy));
            $dueAt = !empty($input['due_at']) ? intval($input['due_at']) : null;
            $autoRemind = array_key_exists('auto_remind', $input)
                ? (!empty($input['auto_remind']) ? 1 : 0)
                : (!empty($cust['credit_auto_remind']) || !empty($cfg['default_auto_remind']) ? 1 : 0);
            $notes = trim((string)($input['notes'] ?? ($isOpening ? 'Saldo inicial migrado de cuaderno' : 'Fiado manual')));
            $effBranch = $branchId > 0 ? $branchId : 1;

            $pdo->prepare("
                INSERT INTO `credit_accounts`
                    (`id`, `code`, `order_id`, `branch_id`, `customer_phone`, `phone_canon10`, `customer_name`, `credit_type`, `currency_anchor`, `rate_policy`, `origination_rate`, `principal_usd`, `down_payment_usd`, `financed_amount_usd`, `balance_usd`, `total_paid_usd`, `discount_usd`, `status`, `auto_remind`, `issued_at`, `due_at`, `last_payment_at`, `seller_id`, `seller_name`, `notes`)
                VALUES (?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                $creditId,
                $creditCode,
                $effBranch,
                $cust['phone'],
                $canon10,
                $cust['name'],
                $creditType,
                $ratePolicy === 'euro_bcv' ? 'eur' : 'usd',
                $ratePolicy,
                $origRate,
                $amountUsd,
                $downUsd,
                $financed,
                $financed,
                $downUsd,
                $downUsd > 0.009 ? 'partial' : 'active',
                $autoRemind,
                $nowMs,
                $dueAt,
                $downUsd > 0.009 ? $nowMs : null,
                $authUser['id'] ?? 'system',
                $authUser['name'] ?? 'Admin',
                $notes,
            ]);

            $pdo->prepare("
                INSERT INTO `credit_ledger`
                    (`id`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `currency_paid`, `exchange_rate_used`, `rate_mode`, `idempotency_key`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                VALUES (?, ?, ?, ?, ?, ?, 'debit', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                'cld_' . generateUniqueId(),
                $creditId,
                $cust['phone'],
                $canon10,
                $effBranch,
                $isOpening ? 'opening_balance' : 'origination',
                $amountUsd,
                $amountUsd,
                floatval($cust['wallet_balance_usd'] ?? 0),
                $ratePolicy === 'euro_bcv' ? 'EUR' : 'USD',
                $origRate,
                $ratePolicy,
                $idemKey,
                $authUser['id'] ?? 'system',
                $authUser['name'] ?? 'Admin',
                $notes,
                $nowMs,
            ]);

            if ($downUsd > 0.009) {
                $recCodeD = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
                $pdo->prepare("
                    INSERT INTO `credit_ledger`
                        (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `exchange_rate_used`, `rate_mode`, `idempotency_key`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                    VALUES (?, ?, ?, ?, ?, ?, 'down_payment', 'credit', ?, ?, ?, ?, 'USD', ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    'cld_' . generateUniqueId(),
                    $recCodeD,
                    $creditId,
                    $cust['phone'],
                    $canon10,
                    $effBranch,
                    $downUsd,
                    $financed,
                    floatval($cust['wallet_balance_usd'] ?? 0),
                    trim((string)($input['down_payment_method'] ?? 'Efectivo Divisa')),
                    $origRate,
                    $ratePolicy,
                    $idemKey . ':down',
                    $authUser['id'] ?? 'system',
                    $authUser['name'] ?? 'Admin',
                    'Inicial al registrar cuenta ' . $creditCode,
                    $nowMs + 1,
                ]);
            }

            if ($creditType === 'installments' && !empty($input['installments']) && is_array($input['installments'])) {
                $insInst = $pdo->prepare("
                    INSERT INTO `credit_installments` (`id`, `credit_id`, `installment_no`, `due_date`, `amount_due_usd`, `paid_usd`, `status`)
                    VALUES (?, ?, ?, ?, ?, 0, 'pending')
                ");
                $no = 1;
                foreach ($input['installments'] as $inst) {
                    $amt = round(floatval($inst['amountUsd'] ?? ($inst['amount_usd'] ?? 0)), 2);
                    $dDate = intval($inst['dueDate'] ?? ($inst['due_date'] ?? ($nowMs + $no * 15 * 86400000)));
                    if ($amt <= 0) continue;
                    $insInst->execute(['ci_' . generateUniqueId(), $creditId, $no, $dDate, $amt]);
                    $no++;
                }
            }

            $pdo->commit();

            // Notificar comprobante al cliente si aplica (saldos migrados de cuaderno solo notifican si se marca explícitamente)
            $shouldNotifyManual = array_key_exists('send_wa_notify', $input)
                ? !empty($input['send_wa_notify'])
                : (!$isOpening && !empty($cfg['notify_on_credit_created']));
            if ($shouldNotifyManual) {
                creditsEnqueueCrmJob($pdo, ['kind' => 'credit_originated', 'credit_id' => $creditId], 1, "crd_orig:{$creditId}");
            }

            $stAcc = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1");
            $stAcc->execute([$creditId]);
            return ['ok' => true, 'account' => $stAcc->fetch(PDO::FETCH_ASSOC)];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

if (!function_exists('creditsRecordPayment')) {
    /**
     * Registra un abono (simple o mixto, USD o Bs a tasa vigente) por FIFO o cuenta específica,
     * con control anti-referencia duplicada, pronto pago y excedente a Saldo a Favor.
     */
    function creditsRecordPayment($pdo, $input, $authUser, $branchId)
    {
        if (!creditsIsPluginEnabled($pdo)) {
            throw new \RuntimeException('El plugin de Cuentas por Cobrar está desactivado.');
        }
        if (!creditsHasPerm($authUser, 'credits_collect')) {
            throw new \RuntimeException('No tienes permisos para registrar abonos.');
        }

        $phoneInput = trim((string)($input['customer_phone'] ?? ($input['customerPhone'] ?? '')));
        $targetCreditId = trim((string)($input['credit_id'] ?? ($input['creditId'] ?? '')));
        $idemKey = trim((string)($input['idempotency_key'] ?? ('pay_' . generateUniqueId())));

        // 1. Retorno idempotente si ya se procesó exactamente este envío
        $stIdem = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `idempotency_key` = ? OR `idempotency_key` LIKE ? LIMIT 1");
        $stIdem->execute([$idemKey, $idemKey . ':%']);
        $prevEntry = $stIdem->fetch(PDO::FETCH_ASSOC);
        if ($prevEntry) {
            return [
                'ok'           => true,
                'idempotent'   => true,
                'receipt_code' => $prevEntry['receipt_code'],
                'batch_id'     => $prevEntry['batch_group_id'],
                'entry'        => $prevEntry,
            ];
        }

        // Normalizar lista de pagos (soporta pago simple o mixto en 1 operación)
        $rawPayments = (!empty($input['payments']) && is_array($input['payments'])) ? $input['payments'] : null;
        if (!$rawPayments) {
            $rawPayments = [[
                'method'        => $input['payment_method'] ?? 'Efectivo Divisa',
                'bank'          => $input['bank_name'] ?? '',
                'currency'      => $input['currency_paid'] ?? 'USD',
                'amount_native' => floatval($input['amount_native'] ?? ($input['amount_usd'] ?? 0)),
                'amount_usd'    => floatval($input['amount_usd'] ?? 0),
                'rate_used'     => floatval($input['exchange_rate_used'] ?? 0),
                'rate_mode'     => $input['rate_mode'] ?? 'bcv',
                'reference'     => $input['reference_code'] ?? '',
            ]];
        }

        $rates = creditsGetLiveRates();
        $totalPaidUsd = 0.0;
        $totalNativeVes = 0.0;
        $methodsUsed = [];
        $refsToCheck = [];
        $primaryCurrency = 'USD';
        $primaryRateUsed = 0.0;
        $primaryRateMode = (string)($input['rate_mode'] ?? 'bcv');
        $primaryBank = trim((string)($input['bank_name'] ?? ''));

        $cleanPayments = [];
        foreach ($rawPayments as $p) {
            $method = trim((string)($p['method'] ?? 'Efectivo Divisa'));
            $bank   = trim((string)($p['bank'] ?? $primaryBank));
            $curr   = strtoupper(trim((string)($p['currency'] ?? 'USD')));
            $rMode  = (string)($p['rate_mode'] ?? $primaryRateMode);
            $rate   = floatval($p['rate_used'] ?? 0);
            if ($rate <= 0 && $curr === 'VES') {
                $rate = creditsResolveRate($rates, $rMode);
            }
            $amtNative = round(max(0.0, floatval($p['amount_native'] ?? 0)), 2);
            $amtUsd    = round(max(0.0, floatval($p['amount_usd'] ?? 0)), 2);

            if ($amtUsd <= 0 && $amtNative > 0) {
                if ($curr === 'VES' && $rate > 0) {
                    $amtUsd = round($amtNative / $rate, 2);
                } elseif ($curr !== 'VES') {
                    $amtUsd = $amtNative;
                }
            }
            if ($amtNative <= 0 && $amtUsd > 0) {
                $amtNative = ($curr === 'VES' && $rate > 0) ? round($amtUsd * $rate, 2) : $amtUsd;
            }
            if ($amtUsd <= 0.009) continue;

            $ref = strtoupper(trim((string)($p['reference'] ?? '')));
            if ($ref !== '') {
                $refsToCheck[] = ['ref' => $ref, 'method' => $method, 'bank' => $bank];
            }
            $totalPaidUsd = round($totalPaidUsd + $amtUsd, 2);
            if ($curr === 'VES') {
                $totalNativeVes = round($totalNativeVes + $amtNative, 2);
                $primaryCurrency = 'VES';
                if ($rate > 0) $primaryRateUsed = $rate;
            } elseif ($primaryRateUsed <= 0 && $rate > 0) {
                $primaryRateUsed = $rate;
            }
            $methodsUsed[] = count($rawPayments) > 1
                ? ($method . ' ($' . number_format($amtUsd, 2) . ($curr === 'VES' ? ' / Bs ' . number_format($amtNative, 2, ',', '.') : '') . ')')
                : $method;

            $cleanPayments[] = [
                'method'        => $method,
                'bank'          => $bank,
                'currency'      => $curr,
                'amount_native' => $amtNative,
                'amount_usd'    => $amtUsd,
                'rate_used'     => $rate,
                'rate_mode'     => $rMode,
                'reference'     => $ref,
            ];
        }

        $earlyDiscountUsd = round(max(0.0, floatval($input['discount_usd'] ?? 0)), 2);
        if ($totalPaidUsd <= 0.009 && $earlyDiscountUsd <= 0.009) {
            throw new \RuntimeException('Ingresa un monto válido para registrar el abono.');
        }

        // 2. Escudo Anti-Fraude: verificar referencias bancarias repetidas
        $allowDuplicateRef = !empty($input['allow_duplicate_ref']) && creditsHasPerm($authUser, 'credits_manage');
        if (!$allowDuplicateRef && !empty($refsToCheck)) {
            $stRefDup = $pdo->prepare("
                SELECT l.receipt_code, l.customer_phone, l.amount_usd, l.payment_method, l.created_at
                FROM `credit_ledger` l
                WHERE l.reference_code = ?
                  AND l.entry_type IN ('payment', 'down_payment', 'overpayment_credit')
                  AND NOT EXISTS (SELECT 1 FROM `credit_ledger` r WHERE r.reversed_entry_id = l.id)
                LIMIT 1
            ");
            foreach ($refsToCheck as $rc) {
                if (strlen($rc['ref']) < 4) continue;
                $stRefDup->execute([$rc['ref']]);
                $dup = $stRefDup->fetch(PDO::FETCH_ASSOC);
                if ($dup) {
                    $dtLabel = date('d/m/Y h:i A', intval($dup['created_at'] / 1000));
                    $err = new \RuntimeException("La referencia bancaria '{$rc['ref']}' ya fue utilizada en el recibo {$dup['receipt_code']} el {$dtLabel} ($" . number_format(floatval($dup['amount_usd']), 2) . ").");
                    throw new \RuntimeException($err->getMessage(), 409);
                }
            }
        }

        $methodSummary = implode(' + ', $methodsUsed) ?: 'Abono';
        $refSummary = implode(', ', array_values(array_unique(array_column($refsToCheck, 'ref'))));
        $receiptImg = trim((string)($input['receipt_image_url'] ?? ''));
        $notes = trim((string)($input['notes'] ?? ''));
        $effBranch = $branchId > 0 ? $branchId : 1;
        $captureId = trim((string)($input['capture_id'] ?? ''));
        $excessPolicy = ($input['excess_policy'] ?? 'wallet') === 'reject' ? 'reject' : 'wallet';

        $pdo->beginTransaction();
        try {
            // Resolver cliente y cuentas abiertas con bloqueo FOR UPDATE
            if ($targetCreditId !== '') {
                $stTarget = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1 FOR UPDATE");
                $stTarget->execute([$targetCreditId]);
                $targetAcc = $stTarget->fetch(PDO::FETCH_ASSOC);
                if (!$targetAcc) throw new \RuntimeException('Cuenta por cobrar no encontrada.');
                if ($targetAcc['status'] === 'cancelled') throw new \RuntimeException('Esta cuenta está anulada.');
                if (floatval($targetAcc['balance_usd']) <= 0.009) throw new \RuntimeException('Esta cuenta ya se encuentra saldada.');
                $phoneInput = $targetAcc['customer_phone'];
                $accountsToPay = [$targetAcc];
            } else {
                $canon10 = creditsCanonicalPhone10($phoneInput);
                if ($canon10 === '') throw new \RuntimeException('Teléfono del cliente requerido.');
                $stOpen = $pdo->prepare("
                    SELECT * FROM `credit_accounts`
                    WHERE `phone_canon10` = ?
                      AND `status` IN ('active', 'partial', 'overdue')
                      AND `balance_usd` > 0.009
                    ORDER BY `issued_at` ASC
                    FOR UPDATE
                ");
                $stOpen->execute([$canon10]);
                $accountsToPay = $stOpen->fetchAll(PDO::FETCH_ASSOC);
                if (empty($accountsToPay)) {
                    throw new \RuntimeException('Este cliente no tiene deudas abiertas en este momento.');
                }
            }

            $cust = creditsFindCustomerByPhone($pdo, $phoneInput, true);
            $canon10 = creditsCanonicalPhone10($phoneInput);
            $custPhone = $cust['phone'] ?? $phoneInput;
            $curWallet = round(floatval($cust['wallet_balance_usd'] ?? 0), 2);

            $totalOpenDebt = 0.0;
            foreach ($accountsToPay as $a) {
                $totalOpenDebt = round($totalOpenDebt + floatval($a['balance_usd']), 2);
            }

            if ($excessPolicy === 'reject' && ($totalPaidUsd + $earlyDiscountUsd) > ($totalOpenDebt + 0.01)) {
                throw new \RuntimeException("El monto ($" . number_format($totalPaidUsd, 2) . ") supera el saldo pendiente ($" . number_format($totalOpenDebt, 2) . ").");
            }

            $nowMs = intval(microtime(true) * 1000);
            $receiptCode = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
            $batchGroupId = 'bat_' . generateUniqueId();

            $remDiscount = $earlyDiscountUsd;
            $remCash = $totalPaidUsd;
            $stepIdx = 0;
            $affectedCredits = [];

            foreach ($accountsToPay as $acc) {
                $bal = round(floatval($acc['balance_usd']), 2);
                if ($bal <= 0.009) continue;

                // Aplicar primero descuento por pronto pago si existe
                if ($remDiscount > 0.009) {
                    $discApplied = round(min($bal, $remDiscount), 2);
                    $bal = round($bal - $discApplied, 2);
                    $remDiscount = round($remDiscount - $discApplied, 2);
                    $stepIdx++;
                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `exchange_rate_used`, `rate_mode`, `idempotency_key`, `batch_group_id`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, 'early_discount', 'credit', ?, ?, ?, 'Descuento Pronto Pago', 'USD', ?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $receiptCode,
                        $acc['id'],
                        $custPhone,
                        $canon10,
                        $effBranch,
                        $discApplied,
                        $bal,
                        $curWallet,
                        $primaryRateUsed,
                        $primaryRateMode,
                        $idemKey . ':d' . $stepIdx,
                        $batchGroupId,
                        $authUser['id'] ?? 'system',
                        $authUser['name'] ?? 'Caja',
                        'Descuento por pronto pago / divisas' . ($notes !== '' ? " ({$notes})" : ''),
                        $nowMs,
                    ]);
                }

                // Aplicar pago efectivo
                if ($bal > 0.009 && $remCash > 0.009) {
                    $payApplied = round(min($bal, $remCash), 2);
                    $balAfter = round($bal - $payApplied, 2);
                    $remCash = round($remCash - $payApplied, 2);
                    $stepIdx++;

                    $nativeProp = ($primaryCurrency === 'VES' && $totalPaidUsd > 0)
                        ? round($totalNativeVes * ($payApplied / $totalPaidUsd), 2)
                        : $payApplied;

                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `bank_name`, `currency_paid`, `amount_native`, `exchange_rate_used`, `rate_mode`, `reference_code`, `receipt_image_url`, `idempotency_key`, `batch_group_id`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, 'payment', 'credit', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $receiptCode,
                        $acc['id'],
                        $custPhone,
                        $canon10,
                        $effBranch,
                        $payApplied,
                        $balAfter,
                        $curWallet,
                        $methodSummary,
                        $primaryBank ?: null,
                        $primaryCurrency,
                        $nativeProp,
                        $primaryRateUsed,
                        $primaryRateMode,
                        $refSummary ?: null,
                        $receiptImg ?: null,
                        $idemKey . ':p' . $stepIdx,
                        $batchGroupId,
                        $authUser['id'] ?? 'system',
                        $authUser['name'] ?? 'Caja',
                        $notes ?: ('Abono a ' . $acc['code']),
                        $nowMs + $stepIdx,
                    ]);
                }

                $updatedAcc = creditsRecalcAccountStateInTx($pdo, $acc['id'], $nowMs);
                $affectedCredits[] = $updatedAcc;
            }

            // 3. Si sobró efectivo después de liquidar todas las cuentas → Saldo a Favor (Wallet)
            $excessWalletUsd = 0.0;
            if ($remCash > 0.009 && $cust) {
                $excessWalletUsd = round($remCash, 2);
                $curWallet = round($curWallet + $excessWalletUsd, 2);
                $pdo->prepare("UPDATE `customers` SET `wallet_balance_usd` = ? WHERE `phone` = ?")->execute([$curWallet, $cust['phone']]);
                $stepIdx++;
                $nativeEx = ($primaryCurrency === 'VES' && $totalPaidUsd > 0)
                    ? round($totalNativeVes * ($excessWalletUsd / $totalPaidUsd), 2)
                    : $excessWalletUsd;

                $pdo->prepare("
                    INSERT INTO `credit_ledger`
                        (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `bank_name`, `currency_paid`, `amount_native`, `exchange_rate_used`, `rate_mode`, `reference_code`, `receipt_image_url`, `idempotency_key`, `batch_group_id`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                    VALUES (?, ?, NULL, ?, ?, ?, 'overpayment_credit', 'wallet_in', ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ")->execute([
                    'cld_' . generateUniqueId(),
                    $receiptCode,
                    $custPhone,
                    $canon10,
                    $effBranch,
                    $excessWalletUsd,
                    $curWallet,
                    $methodSummary,
                    $primaryBank ?: null,
                    $primaryCurrency,
                    $nativeEx,
                    $primaryRateUsed,
                    $primaryRateMode,
                    $refSummary ?: null,
                    $receiptImg ?: null,
                    $idemKey . ':w' . $stepIdx,
                    $batchGroupId,
                    $authUser['id'] ?? 'system',
                    $authUser['name'] ?? 'Caja',
                    'Excedente de abono guardado como Saldo a Favor',
                    $nowMs + $stepIdx,
                ]);
            }

            // 4. Si viene desde un capture pendiente del CRM Inbox, marcarlo como aprobado
            if ($captureId !== '') {
                $firstAccId = !empty($affectedCredits[0]['id']) ? $affectedCredits[0]['id'] : ($targetCreditId ?: null);
                $stCap = $pdo->prepare("SELECT `conversation_id` FROM `crm_order_captures` WHERE `id` = ? LIMIT 1");
                $stCap->execute([$captureId]);
                $convIdCap = $stCap->fetchColumn();
                $pdo->prepare("UPDATE `crm_order_captures` SET `review_status` = 'approved_by_human', `reviewed_by` = ?, `credit_id` = COALESCE(?, `credit_id`) WHERE `id` = ?")
                    ->execute([(string)($authUser['name'] ?? 'Caja'), $firstAccId, $captureId]);
                if ($convIdCap) {
                    $pdo->prepare("UPDATE `crm_conversations` SET `status` = 'bot', `silenced_until` = 0 WHERE `id` = ?")
                        ->execute([$convIdCap]);
                }
            }

            // Calcular saldo restante total del cliente tras el abono
            $stRemTotal = $pdo->prepare("SELECT COALESCE(SUM(`balance_usd`), 0) FROM `credit_accounts` WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue')");
            $stRemTotal->execute([$canon10]);
            $totalRemainingDebt = round(floatval($stRemTotal->fetchColumn() ?: 0), 2);

            $pdo->commit();

            // 5. Encolar recibo por WhatsApp CRM (0 latencia para caja) si la tienda lo tiene habilitado
            $cfg = creditsGetConfig($pdo);
            if (array_key_exists('send_wa_notify', $input)) {
                $sendWa = !empty($input['send_wa_notify']);
            } elseif (array_key_exists('notify_whatsapp', $input)) {
                $sendWa = !empty($input['notify_whatsapp']);
            } else {
                $sendWa = !empty($cfg['notify_on_payment']);
            }
            if ($sendWa) {
                creditsEnqueueCrmJob($pdo, [
                    'kind'           => ($totalRemainingDebt <= 0.009) ? 'paid_off' : 'payment_receipt',
                    'receipt_code'   => $receiptCode,
                    'batch_group_id' => $batchGroupId,
                    'phone_canon10'  => $canon10,
                    'customer_phone' => $custPhone,
                    'paid_usd'       => $totalPaidUsd,
                    'remaining_usd'  => $totalRemainingDebt,
                    'wallet_usd'     => $curWallet,
                ], 0, "pay_rec:{$receiptCode}");
            }

            return [
                'ok'                  => true,
                'paid_off'            => ($totalRemainingDebt <= 0.009),
                'receipt_code'        => $receiptCode,
                'batch_group_id'      => $batchGroupId,
                'paid_usd'            => $totalPaidUsd,
                'discount_usd'        => $earlyDiscountUsd,
                'excess_wallet_usd'   => $excessWalletUsd,
                'remaining_debt_usd'  => $totalRemainingDebt,
                'wallet_balance_usd'  => $curWallet,
                'affected_credits'    => $affectedCredits,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

if (!function_exists('creditsAddWalletBalance')) {
    /**
     * Guarda vuelto en divisa o saldo a favor manual en la libreta del cliente.
     */
    function creditsAddWalletBalance($pdo, $input, $authUser, $branchId)
    {
        if (!creditsIsPluginEnabled($pdo)) {
            throw new \RuntimeException('El plugin de Cuentas por Cobrar está desactivado.');
        }
        if (!creditsHasPerm($authUser, 'credits_collect') && !creditsHasPerm($authUser, 'credits_issue')) {
            throw new \RuntimeException('No tienes permisos para acreditar saldo a favor.');
        }

        $amountUsd = round(floatval($input['amount_usd'] ?? ($input['amountUsd'] ?? 0)), 2);
        if ($amountUsd <= 0.009) {
            throw new \RuntimeException('El monto a guardar a favor debe ser mayor a $0.00.');
        }
        $idemKey = trim((string)($input['idempotency_key'] ?? ('wal_' . generateUniqueId())));
        $chk = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `idempotency_key` = ? LIMIT 1");
        $chk->execute([$idemKey]);
        $prev = $chk->fetch(PDO::FETCH_ASSOC);
        if ($prev) {
            return ['ok' => true, 'idempotent' => true, 'receipt_code' => $prev['receipt_code'], 'wallet_balance_usd' => floatval($prev['wallet_after_usd'])];
        }

        $pdo->beginTransaction();
        try {
            $cust = creditsEnsureCustomer(
                $pdo,
                $input['customer_phone'] ?? ($input['customerPhone'] ?? ''),
                $input['customer_name'] ?? ($input['customerName'] ?? ''),
                $input['customer_cedula'] ?? ''
            );
            $canon10 = creditsCanonicalPhone10($cust['phone']);
            $newWallet = round(floatval($cust['wallet_balance_usd'] ?? 0) + $amountUsd, 2);
            $pdo->prepare("UPDATE `customers` SET `wallet_balance_usd` = ? WHERE `phone` = ?")->execute([$newWallet, $cust['phone']]);

            $nowMs = intval(microtime(true) * 1000);
            $recCode = creditsNextCode($pdo, 'credit_ledger', 'receipt_code', 'ABO');
            $effBranch = $branchId > 0 ? $branchId : 1;
            $notes = trim((string)($input['notes'] ?? 'Vuelto guardado como Saldo a Favor'));

            $pdo->prepare("
                INSERT INTO `credit_ledger`
                    (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `payment_method`, `currency_paid`, `amount_native`, `exchange_rate_used`, `rate_mode`, `idempotency_key`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                VALUES (?, ?, NULL, ?, ?, ?, 'overpayment_credit', 'wallet_in', ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ")->execute([
                'cld_' . generateUniqueId(),
                $recCode,
                $cust['phone'],
                $canon10,
                $effBranch,
                $amountUsd,
                $newWallet,
                trim((string)($input['payment_method'] ?? 'Vuelto en Caja')),
                strtoupper(trim((string)($input['currency_paid'] ?? 'USD'))),
                floatval($input['amount_native'] ?? $amountUsd),
                floatval($input['exchange_rate_used'] ?? 0),
                (string)($input['rate_mode'] ?? 'bcv'),
                $idemKey,
                $authUser['id'] ?? 'system',
                $authUser['name'] ?? 'Caja',
                $notes,
                $nowMs,
            ]);

            $pdo->commit();
            return [
                'ok'                 => true,
                'receipt_code'       => $recCode,
                'wallet_balance_usd' => $newWallet,
            ];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

if (!function_exists('creditsReverseEntry')) {
    /**
     * Reversa un asiento específico (o recibo completo por batch_group_id) dejando rastro inmutable.
     */
    function creditsReverseEntry($pdo, $input, $authUser)
    {
        if (!creditsHasPerm($authUser, 'credits_manage')) {
            throw new \RuntimeException('Solo un administrador o supervisor de créditos puede reversar movimientos.');
        }
        $entryId = trim((string)($input['entry_id'] ?? ''));
        $receiptCode = trim((string)($input['receipt_code'] ?? ''));
        $reason = trim((string)($input['reason'] ?? ''));
        if ($reason === '' || strlen($reason) < 4) {
            throw new \RuntimeException('Debes indicar el motivo del reverso (mínimo 4 caracteres).');
        }
        if ($entryId === '' && $receiptCode === '') {
            throw new \RuntimeException('Se requiere ID de movimiento o código de recibo.');
        }

        $pdo->beginTransaction();
        try {
            if ($receiptCode !== '') {
                $stRows = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `receipt_code` = ? AND `entry_type` != 'reversal' FOR UPDATE");
                $stRows->execute([$receiptCode]);
            } else {
                $stRows = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `id` = ? AND `entry_type` != 'reversal' FOR UPDATE");
                $stRows->execute([$entryId]);
            }
            $targets = $stRows->fetchAll(PDO::FETCH_ASSOC);
            if (empty($targets)) {
                throw new \RuntimeException('Movimiento no encontrado para reversar.');
            }

            $nowMs = intval(microtime(true) * 1000);
            $reversedCredits = [];
            $totalReversedUsd = 0.0;
            $custPhone = $targets[0]['customer_phone'];
            $canon10 = $targets[0]['phone_canon10'];

            foreach ($targets as $t) {
                if (!in_array($t['entry_type'], ['payment', 'early_discount', 'down_payment', 'overpayment_credit'], true)) {
                    continue;
                }
                // Verificar si ya fue reversado
                $chkRev = $pdo->prepare("SELECT `id` FROM `credit_ledger` WHERE `reversed_entry_id` = ? LIMIT 1");
                $chkRev->execute([$t['id']]);
                if ($chkRev->fetchColumn()) {
                    throw new \RuntimeException("El movimiento {$t['id']} ya fue reversado anteriormente.");
                }

                $amt = round(floatval($t['amount_usd']), 2);
                $totalReversedUsd = round($totalReversedUsd + $amt, 2);

                if ($t['direction'] === 'wallet_in') {
                    $cust = creditsFindCustomerByPhone($pdo, $t['customer_phone'], true);
                    if (!$cust) throw new \RuntimeException('Cliente no encontrado.');
                    $curW = round(floatval($cust['wallet_balance_usd'] ?? 0), 2);
                    if ($curW + 0.009 < $amt) {
                        throw new \RuntimeException("No se puede reversar: el cliente ya utilizó parte de su saldo a favor (actual: $" . number_format($curW, 2) . ").");
                    }
                    $newW = round($curW - $amt, 2);
                    $pdo->prepare("UPDATE `customers` SET `wallet_balance_usd` = ? WHERE `phone` = ?")->execute([$newW, $cust['phone']]);
                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `currency_paid`, `reversed_entry_id`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, NULL, ?, ?, ?, 'reversal', 'wallet_out', ?, 0, ?, 'USD', ?, ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $t['receipt_code'],
                        $t['customer_phone'],
                        $t['phone_canon10'],
                        intval($t['branch_id'] ?: 1),
                        $amt,
                        $newW,
                        $t['id'],
                        $authUser['id'] ?? 'admin',
                        $authUser['name'] ?? 'Admin',
                        'REVERSO: ' . $reason,
                        $nowMs,
                    ]);
                } else {
                    $revDir = ($t['direction'] === 'credit') ? 'debit' : 'credit';
                    $pdo->prepare("
                        INSERT INTO `credit_ledger`
                            (`id`, `receipt_code`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `currency_paid`, `reversed_entry_id`, `created_by_id`, `created_by_name`, `notes`, `created_at`)
                        VALUES (?, ?, ?, ?, ?, ?, 'reversal', ?, ?, 0, 0, 'USD', ?, ?, ?, ?, ?)
                    ")->execute([
                        'cld_' . generateUniqueId(),
                        $t['receipt_code'],
                        $t['credit_id'],
                        $t['customer_phone'],
                        $t['phone_canon10'],
                        intval($t['branch_id'] ?: 1),
                        $revDir,
                        $amt,
                        $t['id'],
                        $authUser['id'] ?? 'admin',
                        $authUser['name'] ?? 'Admin',
                        'REVERSO: ' . $reason,
                        $nowMs,
                    ]);
                    if (!empty($t['credit_id'])) {
                        $reversedCredits[$t['credit_id']] = true;
                    }
                }
            }

            foreach (array_keys($reversedCredits) as $cid) {
                creditsRecalcAccountStateInTx($pdo, $cid, $nowMs);
            }

            $pdo->commit();

            // Alerta de seguridad al dueño por WhatsApp CRM si aplica
            creditsEnqueueCrmJob($pdo, [
                'kind'           => 'owner_reversal_alert',
                'receipt_code'   => $receiptCode ?: ($targets[0]['receipt_code'] ?? ''),
                'amount_usd'     => $totalReversedUsd,
                'customer_phone' => $custPhone,
                'reason'         => $reason,
                'actor'          => $authUser['name'] ?? 'Admin',
            ], 0, null);

            return ['ok' => true, 'reversed_usd' => $totalReversedUsd];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }
}

if (!function_exists('creditsSaveCustomerProfile')) {
    function creditsSaveCustomerProfile($pdo, $input, $authUser)
    {
        if (!creditsHasPerm($authUser, 'credits_manage')) {
            throw new \RuntimeException('Solo administradores o supervisores pueden modificar límites o bloqueos.');
        }
        $phone = trim((string)($input['customer_phone'] ?? ($input['phone'] ?? '')));
        $cust = creditsEnsureCustomer($pdo, $phone, $input['customer_name'] ?? '');

        $limit = (isset($input['credit_limit']) && $input['credit_limit'] !== '' && $input['credit_limit'] !== null)
            ? max(0.0, round(floatval($input['credit_limit']), 2))
            : null;
        $blocked = !empty($input['credit_blocked']) ? 1 : 0;
        $autoRemind = !empty($input['credit_auto_remind']) ? 1 : 0;
        $cNotes = trim((string)($input['credit_notes'] ?? ''));

        $pdo->prepare("
            UPDATE `customers`
            SET `credit_limit` = ?, `credit_blocked` = ?, `credit_auto_remind` = ?, `credit_notes` = ?
            WHERE `phone` = ?
        ")->execute([$limit, $blocked, $autoRemind, $cNotes, $cust['phone']]);

        // Opcionalmente propagar auto_remind a las cuentas abiertas del cliente si se solicita
        if (!empty($input['apply_remind_to_open'])) {
            $canon10 = creditsCanonicalPhone10($cust['phone']);
            $pdo->prepare("UPDATE `credit_accounts` SET `auto_remind` = ? WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue')")
                ->execute([$autoRemind, $canon10]);
        }

        return ['ok' => true, 'customer' => mapCustomer(creditsFindCustomerByPhone($pdo, $cust['phone']))];
    }
}
