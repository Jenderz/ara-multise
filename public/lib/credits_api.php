<?php

/**
 * ARA PLUGIN CUENTAS POR COBRAR / FIADOS VE — CONTROLADOR REST (`credits_*`)
 */

require_once __DIR__ . '/credits_ledger.php';
require_once __DIR__ . '/credits_png.php';
require_once __DIR__ . '/credits_dunning.php';

function creditsRequireStaff($pdo, $permRequired = 'credits_view')
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
    }
    if (!creditsIsPluginEnabled($pdo)) {
        jsonResponse(['error' => 'El plugin Cuentas por Cobrar está desactivado. Actívalo en Configuración → Finanzas.'], 403);
    }
    if (!creditsHasPerm($authUser, $permRequired)) {
        jsonResponse(['error' => 'No tienes permisos suficientes para esta operación en Cuentas por Cobrar.'], 403);
    }
    return $authUser;
}

function handleCreditsAction($pdo, $action, $input, $branchId)
{
    if (!creditsHasTables($pdo)) {
        jsonResponse(['error' => 'Base de datos pendiente de migración v16.'], 409);
    }

    switch ($action) {
        // 1. Resumen ejecutivo + Libreta consolidada por cliente (estilo Kyte/Fina)
        case 'credits_get_summary': {
            creditsRequireStaff($pdo, 'credits_view');
            creditsSyncOverdueStatuses($pdo);

            $search = trim((string)($_GET['search'] ?? ''));
            $filter = strtolower(trim((string)($_GET['filter'] ?? 'debtors'))); // debtors | overdue | wallet | blocked | paid | all
            $reqBranch = isset($_GET['branch_id']) ? intval($_GET['branch_id']) : intval($branchId);

            // KPIs globales (o por sede cuando no es vista global 0)
            $branchWhere = $reqBranch > 0 ? " AND `branch_id` = " . intval($reqBranch) : "";
            $kpisRow = $pdo->query("
                SELECT
                    COALESCE(SUM(CASE WHEN `status` IN ('active','partial','overdue') THEN `balance_usd` ELSE 0 END), 0) AS total_receivable,
                    COALESCE(SUM(CASE WHEN `status` = 'overdue' THEN `balance_usd` ELSE 0 END), 0) AS total_overdue,
                    COUNT(CASE WHEN `status` = 'overdue' AND `balance_usd` > 0.009 THEN 1 END) AS overdue_accounts_count,
                    COUNT(CASE WHEN `status` IN ('active','partial','overdue') AND `balance_usd` > 0.009 THEN 1 END) AS open_accounts_count
                FROM `credit_accounts`
                WHERE 1=1 {$branchWhere}
            ")->fetch(PDO::FETCH_ASSOC);

            $monthStartMs = strtotime(date('Y-m-01 00:00:00')) * 1000;
            $todayStartMs = strtotime(date('Y-m-d 00:00:00')) * 1000;
            $todayEndMs   = strtotime(date('Y-m-d 23:59:59')) * 1000;

            $colBranchWhere = $reqBranch > 0 ? " AND `branch_id` = " . intval($reqBranch) : "";
            $stMonthCol = $pdo->prepare("
                SELECT
                    COALESCE(SUM(CASE WHEN `direction` IN ('credit','wallet_in') AND `entry_type` IN ('payment','down_payment','overpayment_credit') AND `created_at` >= ? THEN `amount_usd` ELSE 0 END), 0) AS collected_month,
                    COALESCE(SUM(CASE WHEN `direction` IN ('credit','wallet_in') AND `entry_type` IN ('payment','down_payment','overpayment_credit') AND `created_at` >= ? THEN `amount_usd` ELSE 0 END), 0) AS collected_today,
                    COALESCE(SUM(CASE WHEN `entry_type` = 'reversal' AND `direction` IN ('debit','wallet_out') AND `created_at` >= ? THEN `amount_usd` ELSE 0 END), 0) AS reversed_month,
                    COALESCE(SUM(CASE WHEN `entry_type` = 'reversal' AND `direction` IN ('debit','wallet_out') AND `created_at` >= ? THEN `amount_usd` ELSE 0 END), 0) AS reversed_today
                FROM `credit_ledger`
                WHERE 1=1 {$colBranchWhere}
            ");
            $stMonthCol->execute([$monthStartMs, $todayStartMs, $monthStartMs, $todayStartMs]);
            $colRow = $stMonthCol->fetch(PDO::FETCH_ASSOC);

            $dueTodayRow = $pdo->prepare("
                SELECT COUNT(*) AS cnt, COALESCE(SUM(`balance_usd`), 0) AS amt
                FROM `credit_accounts`
                WHERE `status` IN ('active','partial','overdue')
                  AND `balance_usd` > 0.009
                  AND `due_at` IS NOT NULL AND `due_at` <= ? {$branchWhere}
            ");
            $dueTodayRow->execute([$todayEndMs]);
            $dueInfo = $dueTodayRow->fetch(PDO::FETCH_ASSOC);

            $totalWallet = floatval($pdo->query("SELECT COALESCE(SUM(`wallet_balance_usd`), 0) FROM `customers` WHERE `wallet_balance_usd` > 0.009")->fetchColumn() ?: 0);

            $pendingCaptures = 0;
            try {
                $pendingCaptures = intval($pdo->query("SELECT COUNT(*) FROM `crm_order_captures` WHERE `review_status` = 'pending_review' AND (`credit_id` IS NOT NULL OR `order_id` IS NULL)")->fetchColumn() ?: 0);
            } catch (\Throwable $e) {}

            // Agregar cuentas por cliente canónico (respetando filtro de sede cuando aplica)
            $caBranchWhere = $reqBranch > 0 ? " AND ca.branch_id = " . intval($reqBranch) : "";
            $sqlAcc = "
                SELECT
                    ca.phone_canon10,
                    MAX(ca.customer_phone) AS customer_phone,
                    MAX(ca.customer_name) AS customer_name,
                    SUM(CASE WHEN ca.status IN ('active','partial','overdue') THEN ca.balance_usd ELSE 0 END) AS balance_usd,
                    SUM(CASE WHEN ca.status = 'overdue' THEN ca.balance_usd ELSE 0 END) AS overdue_usd,
                    SUM(CASE WHEN ca.status IN ('active','partial','overdue') THEN 1 ELSE 0 END) AS open_count,
                    SUM(CASE WHEN ca.status = 'overdue' THEN 1 ELSE 0 END) AS overdue_count,
                    COUNT(*) AS total_accounts,
                    MIN(CASE WHEN ca.status IN ('active','partial','overdue') AND ca.due_at > 0 THEN ca.due_at END) AS next_due_at,
                    MAX(COALESCE(ca.last_payment_at, ca.issued_at)) AS last_activity_at,
                    MAX(ca.rate_policy) AS rate_policy,
                    MAX(ca.auto_remind) AS any_auto_remind
                FROM `credit_accounts` ca
                WHERE ca.status != 'cancelled' {$caBranchWhere}
                GROUP BY ca.phone_canon10
            ";
            $aggRows = $pdo->query($sqlAcc)->fetchAll(PDO::FETCH_ASSOC);
            $byCanon = [];
            foreach ($aggRows as $ar) {
                $byCanon[$ar['phone_canon10']] = $ar;
            }

            // Fusionar clientes que tengan wallet_balance_usd > 0 o configuración crediticia aunque no tengan deuda activa
            $custMap = [];
            foreach ($pdo->query("SELECT `phone`, `name`, `cedula`, `address`, `credit_limit`, `credit_blocked`, `wallet_balance_usd`, `credit_auto_remind`, `credit_notes`, `last_order_date` FROM `customers`") as $c) {
                $c10 = creditsCanonicalPhone10($c['phone']);
                if ($c10 === '') continue;
                $custMap[$c10] = $c;
                $allowMergeNoBranchAcc = ($reqBranch <= 0) || in_array($filter, ['wallet', 'blocked', 'all'], true);
                if ($allowMergeNoBranchAcc && !isset($byCanon[$c10]) && (floatval($c['wallet_balance_usd'] ?? 0) > 0.009 || !empty($c['credit_blocked']) || ($c['credit_limit'] !== null && floatval($c['credit_limit']) > 0))) {
                    $byCanon[$c10] = [
                        'phone_canon10'    => $c10,
                        'customer_phone'   => $c['phone'],
                        'customer_name'    => $c['name'],
                        'balance_usd'      => 0.0,
                        'overdue_usd'      => 0.0,
                        'open_count'       => 0,
                        'overdue_count'    => 0,
                        'total_accounts'   => 0,
                        'next_due_at'      => null,
                        'last_activity_at' => intval($c['last_order_date'] ?? 0),
                        'rate_policy'      => 'bcv',
                        'any_auto_remind'  => intval($c['credit_auto_remind'] ?? 0),
                    ];
                }
            }

            $list = [];
            $searchLow = mb_strtolower($search, 'UTF-8');
            $searchDigits = preg_replace('/\D+/', '', $search);

            foreach ($byCanon as $c10 => $row) {
                $cust = $custMap[$c10] ?? null;
                $name = trim((string)($cust['name'] ?? $row['customer_name'] ?? 'Cliente'));
                $phone = trim((string)($cust['phone'] ?? $row['customer_phone'] ?? ''));
                $cedula = trim((string)($cust['cedula'] ?? ''));
                $bal = round(floatval($row['balance_usd'] ?? 0), 2);
                $ovd = round(floatval($row['overdue_usd'] ?? 0), 2);
                $wallet = round(floatval($cust['wallet_balance_usd'] ?? 0), 2);
                $blocked = !empty($cust['credit_blocked']);
                $limit = ($cust && $cust['credit_limit'] !== null) ? floatval($cust['credit_limit']) : null;

                if ($filter === 'debtors' && $bal <= 0.009) continue;
                if ($filter === 'overdue' && $ovd <= 0.009) continue;
                if ($filter === 'wallet' && $wallet <= 0.009) continue;
                if ($filter === 'blocked' && !$blocked) continue;
                if ($filter === 'paid' && ($bal > 0.009 || intval($row['total_accounts']) === 0)) continue;

                if ($searchLow !== '') {
                    $hitName = mb_strpos(mb_strtolower($name, 'UTF-8'), $searchLow) !== false;
                    $hitCed  = $cedula !== '' && mb_strpos(mb_strtolower($cedula, 'UTF-8'), $searchLow) !== false;
                    $hitPh   = $searchDigits !== '' && strpos(preg_replace('/\D+/', '', $phone), $searchDigits) !== false;
                    if (!$hitName && !$hitCed && !$hitPh) continue;
                }

                $list[] = [
                    'phoneCanon10'     => $c10,
                    'customerPhone'    => $phone,
                    'customerName'     => $name,
                    'customerCedula'   => $cedula,
                    'balanceUsd'       => $bal,
                    'overdueUsd'       => $ovd,
                    'walletBalanceUsd' => $wallet,
                    'openCount'        => intval($row['open_count'] ?? 0),
                    'overdueCount'     => intval($row['overdue_count'] ?? 0),
                    'totalAccounts'    => intval($row['total_accounts'] ?? 0),
                    'nextDueAt'        => !empty($row['next_due_at']) ? intval($row['next_due_at']) : null,
                    'lastActivityAt'   => intval($row['last_activity_at'] ?? 0),
                    'ratePolicy'       => (string)($row['rate_policy'] ?: 'bcv'),
                    'creditLimit'      => $limit,
                    'creditBlocked'    => $blocked,
                    'autoRemind'       => !empty($cust['credit_auto_remind']) || !empty($row['any_auto_remind']),
                    'creditNotes'      => (string)($cust['credit_notes'] ?? ''),
                ];
            }

            // Ordenar: vencidos primero, luego mayor deuda, luego actividad reciente
            usort($list, function ($a, $b) {
                if (($a['overdueUsd'] > 0) !== ($b['overdueUsd'] > 0)) {
                    return ($b['overdueUsd'] > 0) <=> ($a['overdueUsd'] > 0);
                }
                if (abs($a['balanceUsd'] - $b['balanceUsd']) > 0.01) {
                    return $b['balanceUsd'] <=> $a['balanceUsd'];
                }
                return $b['lastActivityAt'] <=> $a['lastActivityAt'];
            });

            jsonResponse([
                'ok'     => true,
                'config' => creditsGetConfig($pdo),
                'rates'  => creditsGetLiveRates(),
                'kpis'   => [
                    'totalReceivableUsd'   => round(floatval($kpisRow['total_receivable'] ?? 0), 2),
                    'totalOverdueUsd'      => round(floatval($kpisRow['total_overdue'] ?? 0), 2),
                    'overdueAccountsCount' => intval($kpisRow['overdue_accounts_count'] ?? 0),
                    'openAccountsCount'    => intval($kpisRow['open_accounts_count'] ?? 0),
                    'dueTodayOrPastCount'  => intval($dueInfo['cnt'] ?? 0),
                    'dueTodayOrPastUsd'    => round(floatval($dueInfo['amt'] ?? 0), 2),
                    'collectedTodayUsd'    => round(max(0, floatval($colRow['collected_today'] ?? 0) - floatval($colRow['reversed_today'] ?? 0)), 2),
                    'collectedMonthUsd'    => round(max(0, floatval($colRow['collected_month'] ?? 0) - floatval($colRow['reversed_month'] ?? 0)), 2),
                    'totalWalletUsd'       => round($totalWallet, 2),
                    'pendingCapturesCount' => $pendingCaptures,
                ],
                'customers' => $list,
            ]);
            break;
        }

        // 2. Detalle completo de libreta de un cliente (cuentas, cuotas, movimientos, resumen)
        case 'credits_get_customer_ledger': {
            creditsRequireStaff($pdo, 'credits_view');
            creditsSyncOverdueStatuses($pdo);

            $phone = trim((string)($_GET['phone'] ?? ''));
            $canon10 = creditsCanonicalPhone10($phone);
            if ($canon10 === '') jsonResponse(['error' => 'Teléfono de cliente requerido'], 400);

            $cust = creditsFindCustomerByPhone($pdo, $phone);

            $stAcc = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `phone_canon10` = ? ORDER BY `issued_at` DESC");
            $stAcc->execute([$canon10]);
            $accounts = $stAcc->fetchAll(PDO::FETCH_ASSOC);

            $accIds = array_column($accounts, 'id');
            $installmentsByAcc = [];
            if (!empty($accIds)) {
                $ph = implode(',', array_fill(0, count($accIds), '?'));
                $stInst = $pdo->prepare("SELECT * FROM `credit_installments` WHERE `credit_id` IN ($ph) ORDER BY `installment_no` ASC");
                $stInst->execute($accIds);
                foreach ($stInst->fetchAll(PDO::FETCH_ASSOC) as $inst) {
                    $installmentsByAcc[$inst['credit_id']][] = $inst;
                }
            }
            foreach ($accounts as &$a) {
                $a['installments'] = $installmentsByAcc[$a['id']] ?? [];
            }
            unset($a);

            $stLed = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `phone_canon10` = ? ORDER BY `created_at` DESC LIMIT 200");
            $stLed->execute([$canon10]);
            $ledger = $stLed->fetchAll(PDO::FETCH_ASSOC);

            $stRev = $pdo->prepare("SELECT `reversed_entry_id` FROM `credit_ledger` WHERE `phone_canon10` = ? AND `entry_type` = 'reversal' AND `reversed_entry_id` IS NOT NULL");
            $stRev->execute([$canon10]);
            $reversedSet = array_flip($stRev->fetchAll(PDO::FETCH_COLUMN));
            foreach ($ledger as &$le) {
                $le['is_reversed'] = isset($reversedSet[$le['id']]);
            }
            unset($le);

            $totalDebt = 0.0;
            foreach ($accounts as $a) {
                if (in_array($a['status'], ['active', 'partial', 'overdue'], true)) {
                    $totalDebt = round($totalDebt + floatval($a['balance_usd']), 2);
                }
            }

            jsonResponse([
                'ok'          => true,
                'customer'    => $cust ? mapCustomer($cust) : null,
                'balance_usd' => $totalDebt,
                'accounts'    => $accounts,
                'ledger'      => $ledger,
                'rates'       => creditsGetLiveRates(),
            ]);
            break;
        }

        // 3. Crear fiado manual / saldo inicial de cuaderno
        case 'credits_create_manual': {
            $authUser = creditsRequireStaff($pdo, 'credits_issue');
            try {
                $res = creditsCreateManualAccount($pdo, $input, $authUser, $branchId);
                jsonResponse($res);
            } catch (\Throwable $e) {
                jsonResponse(['error' => $e->getMessage()], 400);
            }
            break;
        }

        // 4. Registrar abono (USD / Bs / Mixto, FIFO o específico)
        case 'credits_record_payment': {
            $authUser = creditsRequireStaff($pdo, 'credits_collect');
            try {
                $res = creditsRecordPayment($pdo, $input, $authUser, $branchId);
                jsonResponse($res);
            } catch (\Throwable $e) {
                $code = ($e->getCode() === 409) ? 409 : 400;
                jsonResponse(['error' => $e->getMessage(), 'ref_duplicate' => ($code === 409)], $code);
            }
            break;
        }

        // 5. Guardar vuelto / recargar saldo a favor
        case 'credits_add_wallet': {
            $authUser = creditsRequireStaff($pdo, 'credits_collect');
            try {
                $res = creditsAddWalletBalance($pdo, $input, $authUser, $branchId);
                jsonResponse($res);
            } catch (\Throwable $e) {
                jsonResponse(['error' => $e->getMessage()], 400);
            }
            break;
        }

        // 6. Reverso contable auditado (solo admin / credits_manage)
        case 'credits_reverse_entry': {
            $authUser = creditsRequireStaff($pdo, 'credits_manage');
            try {
                $res = creditsReverseEntry($pdo, $input, $authUser);
                jsonResponse($res);
            } catch (\Throwable $e) {
                jsonResponse(['error' => $e->getMessage()], 400);
            }
            break;
        }

        // 7. Guardar límite / bloqueo / auto-recordatorio por cliente
        case 'credits_save_profile': {
            $authUser = creditsRequireStaff($pdo, 'credits_manage');
            try {
                $res = creditsSaveCustomerProfile($pdo, $input, $authUser);
                jsonResponse($res);
            } catch (\Throwable $e) {
                jsonResponse(['error' => $e->getMessage()], 400);
            }
            break;
        }

        // 8. Activar/desactivar recordatorio automático en una cuenta específica
        case 'credits_toggle_account_remind': {
            creditsRequireStaff($pdo, 'credits_collect');
            $cid = trim((string)($input['credit_id'] ?? ''));
            $enabled = !empty($input['auto_remind']) ? 1 : 0;
            if ($cid === '') jsonResponse(['error' => 'credit_id requerido'], 400);
            $pdo->prepare("UPDATE `credit_accounts` SET `auto_remind` = ? WHERE `id` = ?")->execute([$enabled, $cid]);
            jsonResponse(['ok' => true, 'auto_remind' => (bool)$enabled]);
            break;
        }

        // 9. Arqueo de Cobros y Abonos (Tesorería por fecha, sede, cajero y método)
        case 'credits_get_collections': {
            creditsRequireStaff($pdo, 'credits_view');
            $startDate = trim((string)($_GET['startDate'] ?? date('Y-m-d', strtotime('-30 days'))));
            $endDate   = trim((string)($_GET['endDate'] ?? date('Y-m-d')));
            $reqBranch = isset($_GET['branch_id']) ? intval($_GET['branch_id']) : intval($branchId);
            $method    = trim((string)($_GET['method'] ?? 'all'));

            $startMs = strtotime($startDate . ' 00:00:00') * 1000;
            $endMs   = strtotime($endDate . ' 23:59:59') * 1000;

            $where = [
                "l.created_at >= :s",
                "l.created_at <= :e",
                "l.entry_type IN ('payment', 'down_payment', 'overpayment_credit', 'early_discount', 'reversal')"
            ];
            $params = [':s' => $startMs, ':e' => $endMs];
            if ($reqBranch > 0) {
                $where[] = "l.branch_id = :bid";
                $params[':bid'] = $reqBranch;
            }
            if ($method !== '' && $method !== 'all') {
                $where[] = "l.payment_method LIKE :pm";
                $params[':pm'] = '%' . $method . '%';
            }

            $sql = "
                SELECT l.*,
                       COALESCE(c.name, (SELECT MAX(ca.customer_name) FROM `credit_accounts` ca WHERE ca.phone_canon10 = l.phone_canon10), 'Cliente') AS customer_name,
                       (SELECT ca2.code FROM `credit_accounts` ca2 WHERE ca2.id = l.credit_id LIMIT 1) AS credit_code,
                       EXISTS(SELECT 1 FROM `credit_ledger` r WHERE r.reversed_entry_id = l.id) AS is_reversed,
                       (SELECT orig.currency_paid FROM `credit_ledger` orig WHERE orig.id = l.reversed_entry_id LIMIT 1) AS orig_currency_paid,
                       (SELECT orig.amount_native FROM `credit_ledger` orig WHERE orig.id = l.reversed_entry_id LIMIT 1) AS orig_amount_native,
                       (SELECT orig.payment_method FROM `credit_ledger` orig WHERE orig.id = l.reversed_entry_id LIMIT 1) AS orig_payment_method
                FROM `credit_ledger` l
                LEFT JOIN `customers` c ON RIGHT(REPLACE(REPLACE(REPLACE(c.phone, '+', ''), ' ', ''), '-', ''), 10) = l.phone_canon10
                WHERE " . implode(' AND ', $where) . "
                ORDER BY l.created_at DESC
                LIMIT 500
            ";
            $st = $pdo->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            $netTotalUsd = 0.0;
            $totalCashVes = 0.0;
            $byMethod = [];
            foreach ($rows as $r) {
                $amt = floatval($r['amount_usd']);
                if (in_array($r['entry_type'], ['payment', 'down_payment', 'overpayment_credit'], true)) {
                    $netTotalUsd += $amt;
                    if (($r['currency_paid'] ?? '') === 'VES') {
                        $totalCashVes += floatval($r['amount_native'] ?? 0);
                    }
                    $pmName = trim((string)($r['payment_method'] ?: 'Otro'));
                    $shortPm = trim(explode('(', explode('+', $pmName)[0])[0]);
                    if ($shortPm === '') $shortPm = 'Otro';
                    $byMethod[$shortPm] = round(($byMethod[$shortPm] ?? 0.0) + $amt, 2);
                } elseif ($r['entry_type'] === 'reversal' && in_array($r['direction'], ['debit', 'wallet_out'], true)) {
                    $netTotalUsd -= $amt;
                    if (($r['orig_currency_paid'] ?? '') === 'VES') {
                        $totalCashVes -= floatval($r['orig_amount_native'] ?? 0);
                    }
                    $origPmName = trim((string)($r['orig_payment_method'] ?: $r['payment_method'] ?: 'Otro'));
                    $origShortPm = trim(explode('(', explode('+', $origPmName)[0])[0]);
                    if ($origShortPm === '') $origShortPm = 'Otro';
                    $byMethod[$origShortPm] = round(($byMethod[$origShortPm] ?? 0.0) - $amt, 2);
                }
            }
            $byMethod = array_filter($byMethod, function ($v) {
                return floatval($v) > 0.009;
            });

            jsonResponse([
                'ok'           => true,
                'entries'      => $rows,
                'netTotalUsd'  => round(max(0, $netTotalUsd), 2),
                'totalCashVes' => round(max(0, $totalCashVes), 2),
                'byMethod'     => $byMethod,
            ]);
            break;
        }

        // 10. Captures de pago enviados por WhatsApp CRM pendientes para cuentas fiadas
        case 'credits_get_pending_captures': {
            creditsRequireStaff($pdo, 'credits_collect');
            $captures = [];
            try {
                if ($pdo->query("SHOW TABLES LIKE 'crm_order_captures'")->fetchColumn()) {
                    $sql = "
                        SELECT cap.*,
                               conv.customer_phone,
                               conv.customer_name,
                               (SELECT COALESCE(SUM(ca.balance_usd), 0)
                                FROM `credit_accounts` ca
                                WHERE ca.phone_canon10 = RIGHT(REPLACE(REPLACE(REPLACE(conv.customer_phone, '+', ''), ' ', ''), '-', ''), 10)
                                  AND ca.status IN ('active','partial','overdue')) AS customer_debt_usd
                        FROM `crm_order_captures` cap
                        INNER JOIN `crm_conversations` conv ON conv.id = cap.conversation_id
                        WHERE cap.review_status = 'pending_review'
                          AND (cap.credit_id IS NOT NULL OR EXISTS (
                              SELECT 1 FROM `credit_accounts` ca2
                              WHERE ca2.phone_canon10 = RIGHT(REPLACE(REPLACE(REPLACE(conv.customer_phone, '+', ''), ' ', ''), '-', ''), 10)
                                AND ca2.status IN ('active','partial','overdue')
                                AND ca2.balance_usd > 0.009
                          ))
                        ORDER BY cap.created_at DESC
                        LIMIT 50
                    ";
                    $captures = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
                }
            } catch (\Throwable $e) {}
            jsonResponse(['ok' => true, 'captures' => $captures]);
            break;
        }

        // 11. Enviar recordatorio por WhatsApp CRM o generar texto pre-llenado para wa.me
        case 'credits_send_reminder': {
            creditsRequireStaff($pdo, 'credits_collect');
            $phone = trim((string)($input['customer_phone'] ?? ''));
            $creditId = trim((string)($input['credit_id'] ?? ''));
            $sendCrm = !empty($input['send_via_crm']);
            if ($phone === '') jsonResponse(['error' => 'Teléfono requerido'], 400);

            $storeCtx = creditsPngLoadStoreInfo($pdo);
            $vars = creditsBuildNotifyVars($pdo, $phone, $storeCtx);
            $tpl = "Hola {cliente}, te compartimos el resumen de tu cuenta en *{tienda}*:\n\n"
                . "*Saldo pendiente:* {saldo}{saldo_bs_paren}\n"
                . "*Tasa del día:* {tasa}\n"
                . "{bloque_pago}\n"
                . "Cuando realices el abono, pásanos el capture por aquí para registrarlo.";

            if (is_file(__DIR__ . '/crm_notify.php')) {
                require_once __DIR__ . '/crm_notify.php';
                $ncfg = crmGetNotifyConfig($pdo);
                $tpl = (string)($ncfg['templates']['credit_due_today'] ?? $tpl);
                $rendered = crmRenderNotifyTemplate($tpl, $vars);
            } else {
                $rendered = $tpl;
                foreach ($vars as $k => $v) $rendered = str_replace('{' . $k . '}', (string)$v, $rendered);
            }

            $crmQueued = false;
            if ($sendCrm) {
                $crmQueued = creditsEnqueueCrmJob($pdo, [
                    'kind'           => 'manual_remind',
                    'credit_id'      => $creditId,
                    'customer_phone' => $phone,
                    'stage'          => 'manual',
                ], 0, null);
            }

            jsonResponse([
                'ok'         => true,
                'crm_queued' => $crmQueued,
                'message'    => $rendered,
                'wa_phone'   => creditsFormatPhoneWa($phone),
            ]);
            break;
        }

        // 12. Generar PNG de Recibo o Estado de Cuenta bajo demanda (para compartir / ver)
        case 'credits_generate_png': {
            creditsRequireStaff($pdo, 'credits_view');
            $type = (string)($input['type'] ?? 'statement'); // statement | receipt
            $target = trim((string)($input['target'] ?? ''));
            if ($target === '') jsonResponse(['error' => 'Objetivo requerido'], 400);

            $png = ($type === 'receipt')
                ? creditsGeneratePaymentReceiptPng($pdo, $target)
                : creditsGenerateStatementPng($pdo, $target);
            if (!$png) jsonResponse(['error' => 'No se pudo generar la imagen PNG (verifica PHP GD o si existen datos).'], 500);
            jsonResponse(['ok' => true, 'url' => $png['url'], 'base64' => 'data:image/png;base64,' . $png['base64'], 'fileName' => $png['fileName']]);
            break;
        }

        // 13. Obtener recibo detallado por receipt_code (para reimpresión térmica)
        case 'credits_get_receipt': {
            creditsRequireStaff($pdo, 'credits_view');
            $code = trim((string)($_GET['receipt_code'] ?? ''));
            if ($code === '') jsonResponse(['error' => 'Código de recibo requerido'], 400);
            $st = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `receipt_code` = ? ORDER BY `created_at` ASC");
            $st->execute([$code]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            if (empty($rows)) jsonResponse(['error' => 'Recibo no encontrado'], 404);
            $cust = creditsFindCustomerByPhone($pdo, $rows[0]['customer_phone']);
            $canon10 = $rows[0]['phone_canon10'];
            $stRem = $pdo->prepare("SELECT COALESCE(SUM(`balance_usd`), 0) FROM `credit_accounts` WHERE `phone_canon10` = ? AND `status` IN ('active','partial','overdue')");
            $stRem->execute([$canon10]);
            $remDebt = round(floatval($stRem->fetchColumn() ?: 0), 2);

            jsonResponse([
                'ok'                 => true,
                'receipt_code'       => $code,
                'entries'            => $rows,
                'customer'           => $cust ? mapCustomer($cust) : null,
                'remaining_debt_usd' => $remDebt,
            ]);
            break;
        }

        // 14. Guardar configuración del plugin
        case 'credits_save_config': {
            creditsRequireStaff($pdo, 'credits_manage');
            $saved = creditsSaveConfig($pdo, $input);
            jsonResponse(['ok' => true, 'config' => $saved]);
            break;
        }

        default:
            jsonResponse(['error' => 'Acción de Cuentas por Cobrar desconocida'], 404);
    }
}
