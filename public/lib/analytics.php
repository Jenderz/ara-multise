<?php
/**
 * ARA E-COMMERCE MULTISEDE — MOTOR DE INTELIGENCIA DE NEGOCIO (BI SENIOR)
 *
 * Calcula analítica avanzada directamente sobre MySQL sin truncamiento de 500 órdenes:
 * - P&L completo (Venta Bruta, Descuentos, Venta Neta, COGS, Margen Bruto, Comisiones, Ganancia Operativa)
 * - Comparativa exacta contra período anterior + superposición en serie temporal
 * - Proyección mensual (Run Rate / Forecast)
 * - Embudo de conversión y tasa de cancelación
 * - Canales de venta (POS vs Delivery vs Retiro en Tienda)
 * - Mapa de calor Día x Hora pico + rendimiento por día de la semana
 * - Rentabilidad por categoría y por sede
 * - Matriz ABC / Pareto 80-20 de productos + velocidad y días de inventario (DOH)
 * - Inteligencia de clientes: Nuevos vs Recurrentes, LTV, Retención y Segmentación RFM
 * - Rendimiento de cupones y descuentos
 * - Inteligencia de reposición de inventario (GMROI, rotación, alertas de quiebre)
 * - Motor determinístico de insights ejecutivos
 */

function araNormalizeTimestampMs($raw)
{
    $n = intval($raw);
    if ($n <= 0) return 0;
    return ($n < 100000000000) ? ($n * 1000) : $n;
}

function araComputeGrowthPct($current, $previous)
{
    $curr = floatval($current);
    $prev = floatval($previous);
    if (abs($prev) < 0.0001) {
        return $curr > 0 ? 100.0 : ($curr < 0 ? -100.0 : 0.0);
    }
    return round((($curr - $prev) / abs($prev)) * 100, 2);
}

function araParsePaymentBreakdown($paymentMethod, $orderTotal, $orderRow = null)
{
    $methodStr = trim(strval($paymentMethod ?: 'Otros'));
    $total = floatval($orderTotal);
    $result = [];

    if (is_array($orderRow) && (floatval($orderRow['credit_amount_usd'] ?? 0) > 0.009 || !empty($orderRow['credit_account_id']))) {
        $credAmt = min($total, max(0.0, floatval($orderRow['credit_amount_usd'] ?? 0)));
        $cashAmt = min(max(0.0, $total - $credAmt), max(0.0, floatval($orderRow['cash_paid_usd'] ?? 0)));
        $walletRem = round(max(0.0, $total - $credAmt - $cashAmt), 2);
        if ($credAmt > 0.009) {
            $result['Crédito / Fiado'] = round($credAmt, 2);
        }
        if ($cashAmt > 0.009) {
            $initPm = 'Inicial en Caja';
            if (preg_match('/Inicial\s*\(([^)]+)\)/i', $methodStr, $mm) && !empty($mm[1])) {
                $initPm = trim($mm[1]);
            }
            $result[$initPm] = round(($result[$initPm] ?? 0.0) + $cashAmt, 2);
        }
        if ($walletRem > 0.009) {
            $result['Saldo a Favor'] = round(($result['Saldo a Favor'] ?? 0.0) + $walletRem, 2);
        }
        if (!empty($result)) {
            return $result;
        }
    }

    if (strpos($methodStr, '+') !== false) {
        $parts = explode('+', $methodStr);
        $parsedSum = 0.0;
        foreach ($parts as $part) {
            if (preg_match('/\$\s*([0-9,.]+)/', $part, $m, PREG_OFFSET_CAPTURE)) {
                $name = trim(str_replace(['(', ')'], '', substr($part, 0, $m[0][1])));
                if ($name === '') $name = 'Otros';
                $amount = floatval(str_replace(',', '', $m[1][0]));
                if ($amount > 0) {
                    $result[$name] = ($result[$name] ?? 0.0) + $amount;
                    $parsedSum += $amount;
                }
            }
        }
        if (empty($result)) {
            $result['Pago Mixto'] = $total;
        }
    } else {
        $cleanName = trim(explode('(', $methodStr)[0]);
        if ($cleanName === '') $cleanName = 'Otros';
        $result[$cleanName] = $total;
    }

    return $result;
}

function araNormalizeChannel($order)
{
    $dm = strtolower(trim(strval($order['delivery_method'] ?? '')));
    if ($dm === 'pos') return 'pos';
    if ($dm === 'pickup') return 'pickup';
    if ($dm === 'delivery') return 'delivery';

    $sid = strtolower(trim(strval($order['seller_id'] ?? '')));
    if ($sid === '' || $sid === 'web-client' || $sid === 'online') {
        return 'delivery';
    }
    return 'pos';
}

function araClassifyRfm($daysSinceLast, $orderCount, $totalSpent, $medianSpent)
{
    $highValueThreshold = max(50.0, floatval($medianSpent) * 1.5);
    if ($daysSinceLast <= 30 && $orderCount >= 3 && $totalSpent >= $highValueThreshold) {
        return 'champions';
    }
    if ($daysSinceLast <= 45 && $orderCount >= 2) {
        return 'loyal';
    }
    if ($daysSinceLast <= 30 && $orderCount === 1) {
        return 'potential';
    }
    if ($daysSinceLast > 45 && $daysSinceLast <= 90) {
        return 'at_risk';
    }
    if ($daysSinceLast > 90) {
        return 'hibernating';
    }
    return 'potential';
}

function handleGetAdvancedStats($pdo, $branchId)
{
    $authUser = getAuthUser($pdo);
    $role = $authUser['role'] ?? '';
    $isStaff = ($authUser && in_array($role, ['admin', 'master', 'seller', 'cashier'], true));
    if (!$isStaff) {
        jsonResponse(['error' => 'No autorizado para consultar analítica avanzada.'], 403);
    }

    $isAdmin = in_array($role, ['admin', 'master'], true);
    $tz = new DateTimeZone('America/Caracas');
    $nowDt = new DateTime('now', $tz);
    $nowMs = intval(microtime(true) * 1000);

    // 1. Resolver parámetros de filtrado
    $range = strtolower(trim(strval($_GET['range'] ?? '30d')));
    if (!in_array($range, ['today', '7d', '30d', '90d', 'year', 'all', 'custom'], true)) {
        $range = '30d';
    }

    $effectiveBranchId = isset($_GET['branch_id']) ? intval($_GET['branch_id']) : intval($branchId);
    if ($effectiveBranchId < 0) $effectiveBranchId = 0;
    if (!$isAdmin && !empty($authUser['branchId']) && intval($authUser['branchId']) > 0) {
        $effectiveBranchId = intval($authUser['branchId']);
    }

    $sellerFilter = trim(strval($_GET['seller'] ?? 'all'));
    if (!$isAdmin) {
        $sellerFilter = strval($authUser['id'] ?? 'all');
    }

    $channelFilter = strtolower(trim(strval($_GET['channel'] ?? 'all')));
    if (!in_array($channelFilter, ['all', 'pos', 'delivery', 'pickup'], true)) {
        $channelFilter = 'all';
    }

    // 2. Calcular límites temporales en zona horaria America/Caracas
    $endDt = clone $nowDt;
    $endDt->setTime(23, 59, 59);
    $startDt = clone $nowDt;
    $startDt->setTime(0, 0, 0);

    if ($range === 'today') {
        $daysCount = 1;
    } elseif ($range === '7d') {
        $startDt->modify('-6 days');
        $daysCount = 7;
    } elseif ($range === '30d') {
        $startDt->modify('-29 days');
        $daysCount = 30;
    } elseif ($range === '90d') {
        $startDt->modify('-89 days');
        $daysCount = 90;
    } elseif ($range === 'year') {
        // Últimos 12 meses calendario (1º del mes hace 11 meses hasta hoy) para gráfico mensual limpio
        $startDt = new DateTime($nowDt->format('Y-m-01 00:00:00'), $tz);
        $startDt->modify('-11 months');
        $daysCount = max(1, intval($startDt->diff($endDt)->format('%a')) + 1);
    } elseif ($range === 'custom') {
        $rawStart = trim(strval($_GET['startDate'] ?? ''));
        $rawEnd = trim(strval($_GET['endDate'] ?? ''));
        $parsedStart = DateTime::createFromFormat('Y-m-d', $rawStart, $tz);
        $parsedEnd = DateTime::createFromFormat('Y-m-d', $rawEnd, $tz);
        if ($parsedStart && $parsedEnd) {
            $parsedStart->setTime(0, 0, 0);
            $parsedEnd->setTime(23, 59, 59);
            if ($parsedStart > $parsedEnd) {
                $tmp = $parsedStart;
                $parsedStart = $parsedEnd;
                $parsedEnd = $tmp;
                $parsedStart->setTime(0, 0, 0);
                $parsedEnd->setTime(23, 59, 59);
            }
            $startDt = $parsedStart;
            $endDt = $parsedEnd;
            $diffDays = intval($startDt->diff($endDt)->format('%a')) + 1;
            $daysCount = max(1, $diffDays);
        } else {
            $startDt->modify('-29 days');
            $daysCount = 30;
            $range = '30d';
        }
    } else {
        // range === 'all'
        $minDateRow = $pdo->query("SELECT MIN(`date`) FROM `orders` WHERE `date` > 0")->fetchColumn();
        $minMs = araNormalizeTimestampMs($minDateRow);
        if ($minMs > 0) {
            $startDt = (new DateTime('@' . intval($minMs / 1000)))->setTimezone($tz);
            $startDt->setTime(0, 0, 0);
        } else {
            $startDt->modify('-29 days');
        }
        $daysCount = max(1, intval($startDt->diff($endDt)->format('%a')) + 1);
    }

    $currentStartMs = $startDt->getTimestamp() * 1000;
    $currentEndMs = ($endDt->getTimestamp() * 1000) + 999;

    // Período anterior equivalente inmediatamente previo (o mismo rango 1 año atrás para vista anual)
    if ($range === 'year') {
        $prevStartDt = (clone $startDt)->modify('-1 year');
        $prevEndDt = (clone $endDt)->modify('-1 year');
    } else {
        $prevEndDt = clone $startDt;
        $prevEndDt->modify('-1 second');
        $prevStartDt = clone $startDt;
        $prevStartDt->modify('-' . $daysCount . ' days');
    }
    $prevStartMs = $prevStartDt->getTimestamp() * 1000;
    $prevEndMs = ($prevEndDt->getTimestamp() * 1000) + 999;

    // 3. Cargar catálogo maestro de productos e inventario actual (rápido, sin imágenes pesadas)
    $productCatalog = [];
    $variantToParent = [];
    $hasVariantsMap = [];
    $pStmt = $pdo->query("SELECT id, code, title, category, cost, price, sale_price, min_stock, track_stock, variants FROM `products`");
    while ($pr = $pStmt->fetch(PDO::FETCH_ASSOC)) {
        $pid = strval($pr['id']);
        $productCatalog[$pid] = [
            'id' => $pid,
            'code' => strval($pr['code'] ?? ''),
            'title' => strval($pr['title'] ?? 'Producto'),
            'category' => strval($pr['category'] ?: 'General'),
            'cost' => floatval($pr['cost'] ?? 0),
            'price' => floatval($pr['price'] ?? 0),
            'salePrice' => floatval($pr['sale_price'] ?? 0),
            'minStock' => intval($pr['min_stock'] ?? 5),
            'trackStock' => isset($pr['track_stock']) ? (bool)$pr['track_stock'] : true,
            'stock' => 0
        ];
        if (!empty($pr['variants'])) {
            $vars = safeJsonDecode($pr['variants']);
            if (is_array($vars) && !empty($vars)) {
                $hasVariantsMap[$pid] = true;
                foreach ($vars as $v) {
                    if (!empty($v['id'])) {
                        $variantToParent[strval($v['id'])] = $pid;
                    }
                    if (!empty($v['sku'])) {
                        $variantToParent['sku:' . strtolower(strval($v['sku']))] = $pid;
                    }
                }
            }
        }
    }

    // Inyectar stock actual por sede o global
    if ($effectiveBranchId > 0) {
        $invStmt = $pdo->prepare("SELECT product_id, SUM(stock) as stk FROM `inventory` WHERE branch_id = ? GROUP BY product_id");
        $invStmt->execute([$effectiveBranchId]);
    } else {
        $invStmt = $pdo->query("SELECT i.product_id, SUM(i.stock) as stk FROM `inventory` i JOIN `branches` b ON b.id = i.branch_id AND b.is_active = 1 WHERE i.branch_id > 0 GROUP BY i.product_id");
    }
    $rawStockMap = [];
    while ($ir = $invStmt->fetch(PDO::FETCH_ASSOC)) {
        $rawStockMap[strval($ir['product_id'])] = intval($ir['stk'] ?? 0);
    }
    // Calcular stock consolidado (sumar variantes si el padre tiene variantes)
    $parentVariantStockSum = [];
    foreach ($variantToParent as $key => $parentId) {
        if (strpos($key, 'sku:') === 0) continue;
        if (isset($rawStockMap[$key])) {
            $parentVariantStockSum[$parentId] = ($parentVariantStockSum[$parentId] ?? 0) + max(0, $rawStockMap[$key]);
        }
    }
    $totalInventoryCostValue = 0.0;
    foreach ($productCatalog as $pid => &$pc) {
        if (!empty($hasVariantsMap[$pid])) {
            $pc['stock'] = $parentVariantStockSum[$pid] ?? 0;
        } else {
            $pc['stock'] = max(0, intval($rawStockMap[$pid] ?? 0));
        }
        $totalInventoryCostValue += ($pc['stock'] * $pc['cost']);
    }
    unset($pc);

    // Mapa de sedes
    $branchesMap = [];
    $bStmt = $pdo->query("SELECT id, name, is_active FROM `branches`");
    while ($br = $bStmt->fetch(PDO::FETCH_ASSOC)) {
        $branchesMap[intval($br['id'])] = strval($br['name']);
    }

    // 4. Consultar órdenes del período actual + anterior (una sola consulta indexada)
    $where = ["`date` >= :minDate AND `date` <= :maxDate"];
    $params = [
        ':minDate' => ($range === 'all') ? $currentStartMs : $prevStartMs,
        ':maxDate' => $currentEndMs
    ];

    if ($effectiveBranchId > 0) {
        $where[] = "`branch_id` = :branchId";
        $params[':branchId'] = $effectiveBranchId;
    }
    if ($sellerFilter !== 'all' && $sellerFilter !== '') {
        if ($sellerFilter === 'web') {
            $where[] = "(`seller_id` IS NULL OR `seller_id` = '' OR `seller_id` = 'web-client' OR `seller_id` = 'online')";
        } else {
            $where[] = "(`seller_id` = :seller OR `advisor_id` = :seller)";
            $params[':seller'] = $sellerFilter;
        }
    }

    $whereSql = implode(' AND ', $where);
    $ordSql = "SELECT id, branch_id, customer_name, customer_phone, items, subtotal, discount, total, `status`, `date`, payment_method, payment_status, credit_account_id, cash_paid_usd, credit_amount_usd, seller_id, seller_name, seller_commission, advisor_id, advisor_name, advisor_commission, delivery_method, coupon_code
               FROM `orders`
               WHERE $whereSql
               ORDER BY `date` ASC";
    $ordStmt = $pdo->prepare($ordSql);
    $ordStmt->execute($params);
    $allFetchedOrders = $ordStmt->fetchAll(PDO::FETCH_ASSOC);

    // Separar órdenes actuales y anteriores (y aplicar filtro de canal normalizado)
    $currentAllOrders = [];
    $currentCompleted = [];
    $prevCompleted = [];

    foreach ($allFetchedOrders as $ord) {
        $ch = araNormalizeChannel($ord);
        if ($channelFilter !== 'all' && $ch !== $channelFilter) {
            continue;
        }
        $ord['_channel'] = $ch;
        $ord['_dateMs'] = araNormalizeTimestampMs($ord['date']);
        $ord['_status'] = strtolower(trim(strval($ord['status'] ?? 'pending')));

        if ($ord['_dateMs'] >= $currentStartMs && $ord['_dateMs'] <= $currentEndMs) {
            $currentAllOrders[] = $ord;
            if ($ord['_status'] === 'completed') {
                $currentCompleted[] = $ord;
            }
        } elseif ($range !== 'all' && $ord['_dateMs'] >= $prevStartMs && $ord['_dateMs'] <= $prevEndMs) {
            if ($ord['_status'] === 'completed') {
                $prevCompleted[] = $ord;
            }
        }
    }

    // Helper interno para resolver producto desde un item
    $resolveProduct = function ($item) use (&$productCatalog, &$variantToParent) {
        $pid = strval($item['productId'] ?? '');
        if ($pid !== '' && isset($productCatalog[$pid])) {
            return $productCatalog[$pid];
        }
        $vid = strval($item['variantId'] ?? '');
        if ($vid !== '' && isset($variantToParent[$vid]) && isset($productCatalog[$variantToParent[$vid]])) {
            return $productCatalog[$variantToParent[$vid]];
        }
        $sku = strtolower(strval($item['variantSku'] ?? ''));
        if ($sku !== '' && isset($variantToParent['sku:' . $sku]) && isset($productCatalog[$variantToParent['sku:' . $sku]])) {
            return $productCatalog[$variantToParent['sku:' . $sku]];
        }
        return null;
    };

    // Helper para resumir costos y finanzas de una lista de órdenes completadas
    $summarizeOrderList = function ($ordersList) use ($resolveProduct) {
        $grossSales = 0.0;
        $discounts = 0.0;
        $revenue = 0.0;
        $cogs = 0.0;
        $commissions = 0.0;
        $units = 0;
        $totalItemLines = 0;
        $costedItemLines = 0;
        $uncostedItems = 0;

        foreach ($ordersList as $o) {
            $tot = floatval($o['total'] ?? 0);
            $disc = max(0.0, floatval($o['discount'] ?? 0));
            $sub = floatval($o['subtotal'] ?? 0);
            if ($sub <= 0) $sub = $tot + $disc;

            $grossSales += $sub;
            $discounts += $disc;
            $revenue += $tot;
            $commissions += max(0.0, floatval($o['advisor_commission'] ?? 0)) + max(0.0, floatval($o['seller_commission'] ?? 0));

            $items = safeJsonDecode($o['items'] ?? '[]');
            if (is_array($items)) {
                foreach ($items as $it) {
                    $qty = max(1, intval($it['quantity'] ?? 1));
                    $units += $qty;
                    $totalItemLines++;
                    $prod = $resolveProduct($it);
                    $unitCost = $prod ? floatval($prod['cost']) : 0.0;
                    if ($unitCost > 0) {
                        $costedItemLines++;
                        $cogs += ($unitCost * $qty);
                    } else {
                        $uncostedItems++;
                    }
                }
            }
        }

        $grossProfit = $revenue - $cogs;
        $operatingProfit = $grossProfit - $commissions;
        $grossMargin = $revenue > 0 ? ($grossProfit / $revenue) * 100 : 0.0;
        $operatingMargin = $revenue > 0 ? ($operatingProfit / $revenue) * 100 : 0.0;
        $count = count($ordersList);
        $aov = $count > 0 ? ($revenue / $count) : 0.0;
        $upt = $count > 0 ? ($units / $count) : 0.0;
        $costCoveragePct = $totalItemLines > 0 ? ($costedItemLines / $totalItemLines) * 100 : 100.0;

        return [
            'grossSales' => round($grossSales, 2),
            'discounts' => round($discounts, 2),
            'discountRate' => $grossSales > 0 ? round(($discounts / $grossSales) * 100, 2) : 0.0,
            'revenue' => round($revenue, 2),
            'cogs' => round($cogs, 2),
            'costCoveragePct' => round($costCoveragePct, 1),
            'uncostedItemsCount' => $uncostedItems,
            'grossProfit' => round($grossProfit, 2),
            'grossMargin' => round($grossMargin, 2),
            'commissions' => round($commissions, 2),
            'operatingProfit' => round($operatingProfit, 2),
            'operatingMargin' => round($operatingMargin, 2),
            'orders' => $count,
            'units' => $units,
            'aov' => round($aov, 2),
            'upt' => round($upt, 2)
        ];
    };

    $curSum = $summarizeOrderList($currentCompleted);
    $prevSum = $summarizeOrderList($prevCompleted);

    // Embudo de estados en período actual
    $pendingOrders = 0;
    $pendingAmount = 0.0;
    $cancelledOrders = 0;
    $cancelledAmount = 0.0;
    foreach ($currentAllOrders as $o) {
        if ($o['_status'] === 'pending') {
            $pendingOrders++;
            $pendingAmount += floatval($o['total'] ?? 0);
        } elseif ($o['_status'] === 'cancelled') {
            $cancelledOrders++;
            $cancelledAmount += floatval($o['total'] ?? 0);
        }
    }
    $totalOrdersPeriod = count($currentAllOrders);
    $completionRate = $totalOrdersPeriod > 0 ? round(($curSum['orders'] / $totalOrdersPeriod) * 100, 1) : 0.0;
    $cancellationRate = $totalOrdersPeriod > 0 ? round(($cancelledOrders / $totalOrdersPeriod) * 100, 1) : 0.0;

    // Proyección del mes actual (Month-to-Date Run Rate)
    $monthStartDt = new DateTime($nowDt->format('Y-m-01 00:00:00'), $tz);
    $monthStartMs = $monthStartDt->getTimestamp() * 1000;
    $daysInCurrentMonth = intval($nowDt->format('t'));
    $currentDayOfMonth = max(1, intval($nowDt->format('j')));
    $daysRemainingInMonth = max(0, $daysInCurrentMonth - $currentDayOfMonth);

    $mtdWhere = ["`status` = 'completed'", "`date` >= :mStart", "`date` <= :mEnd"];
    $mtdParams = [':mStart' => $monthStartMs, ':mEnd' => $nowMs];
    if ($effectiveBranchId > 0) {
        $mtdWhere[] = "`branch_id` = :mBid";
        $mtdParams[':mBid'] = $effectiveBranchId;
    }
    if ($sellerFilter !== 'all' && $sellerFilter !== '') {
        if ($sellerFilter === 'web') {
            $mtdWhere[] = "(`seller_id` IS NULL OR `seller_id` = '' OR `seller_id` = 'web-client' OR `seller_id` = 'online')";
        } else {
            $mtdWhere[] = "(`seller_id` = :mSeller OR `advisor_id` = :mSeller)";
            $mtdParams[':mSeller'] = $sellerFilter;
        }
    }
    $mtdStmt = $pdo->prepare("SELECT total, delivery_method, seller_id FROM `orders` WHERE " . implode(' AND ', $mtdWhere));
    $mtdStmt->execute($mtdParams);
    $monthToDateRevenue = 0.0;
    while ($mRow = $mtdStmt->fetch(PDO::FETCH_ASSOC)) {
        if ($channelFilter !== 'all' && araNormalizeChannel($mRow) !== $channelFilter) {
            continue;
        }
        $monthToDateRevenue += floatval($mRow['total'] ?? 0);
    }
    $mtdDailyRate = $monthToDateRevenue / $currentDayOfMonth;
    $monthlyForecast = round($mtdDailyRate * $daysInCurrentMonth, 2);
    $dailyRunRate = $daysCount > 0 ? round($curSum['revenue'] / $daysCount, 2) : 0.0;

    // 5. Construcción de Serie Temporal con superposición de período anterior
    $monthsEs = [1 => 'ene', 2 => 'feb', 3 => 'mar', 4 => 'abr', 5 => 'may', 6 => 'jun', 7 => 'jul', 8 => 'ago', 9 => 'sep', 10 => 'oct', 11 => 'nov', 12 => 'dic'];
    $granularity = ($daysCount <= 1) ? 'hour' : (($daysCount <= 120) ? 'day' : 'month');
    $seriesBuckets = [];
    $bucketIndexMap = [];

    if ($granularity === 'hour') {
        for ($h = 0; $h < 24; $h += 2) {
            $k = str_pad(strval($h), 2, '0', STR_PAD_LEFT) . ':00';
            $bucketIndexMap[$k] = count($seriesBuckets);
            $seriesBuckets[] = [
                'key' => $k, 'label' => $k,
                'sales' => 0.0, 'prevSales' => 0.0, 'profit' => 0.0,
                'operatingProfit' => 0.0, 'cost' => 0.0, 'discounts' => 0.0,
                'orders' => 0, 'units' => 0, 'aov' => 0.0
            ];
        }
    } elseif ($granularity === 'day') {
        $cursor = clone $startDt;
        for ($i = 0; $i < $daysCount; $i++) {
            $k = $cursor->format('Y-m-d');
            $lbl = $cursor->format('d') . ' ' . $monthsEs[intval($cursor->format('n'))];
            $bucketIndexMap[$k] = count($seriesBuckets);
            $seriesBuckets[] = [
                'key' => $k, 'label' => $lbl,
                'sales' => 0.0, 'prevSales' => 0.0, 'profit' => 0.0,
                'operatingProfit' => 0.0, 'cost' => 0.0, 'discounts' => 0.0,
                'orders' => 0, 'units' => 0, 'aov' => 0.0
            ];
            $cursor->modify('+1 day');
        }
    } else {
        $cursor = new DateTime($startDt->format('Y-m-01 00:00:00'), $tz);
        $limitMonth = new DateTime($endDt->format('Y-m-01 00:00:00'), $tz);
        $guard = 0;
        while ($cursor <= $limitMonth && $guard < 60) {
            $k = $cursor->format('Y-m');
            $lbl = $monthsEs[intval($cursor->format('n'))] . ' ' . $cursor->format('y');
            $bucketIndexMap[$k] = count($seriesBuckets);
            $seriesBuckets[] = [
                'key' => $k, 'label' => $lbl,
                'sales' => 0.0, 'prevSales' => 0.0, 'profit' => 0.0,
                'operatingProfit' => 0.0, 'cost' => 0.0, 'discounts' => 0.0,
                'orders' => 0, 'units' => 0, 'aov' => 0.0
            ];
            $cursor->modify('+1 month');
            $guard++;
        }
    }

    // Estructuras para desgloses adicionales del período actual
    $channelMap = [
        'pos' => ['id' => 'pos', 'name' => 'Tienda Física (POS)', 'revenue' => 0.0, 'orders' => 0],
        'delivery' => ['id' => 'delivery', 'name' => 'Delivery Web', 'revenue' => 0.0, 'orders' => 0],
        'pickup' => ['id' => 'pickup', 'name' => 'Retiro en Tienda', 'revenue' => 0.0, 'orders' => 0],
    ];
    $paymentMap = [];
    $categoryMap = [];
    $branchStatsMap = [];
    $productPerfMap = [];
    $couponMap = [];
    $sellerBannerMap = [];
    $assistedTotal = 0.0;
    $assistedCount = 0;

    // Día de la semana (1=Lun .. 7=Dom) y Mapa de Calor (día x bloque 2h desde 08h hasta 22h)
    $dayNames = [1 => 'Lun', 2 => 'Mar', 3 => 'Mié', 4 => 'Jue', 5 => 'Vie', 6 => 'Sáb', 7 => 'Dom'];
    $weekdayMap = [];
    $heatmapGrid = [];
    $hourTotals = [];
    $hourSlots = [8, 10, 12, 14, 16, 18, 20, 22];
    foreach ($dayNames as $dIdx => $dLbl) {
        $weekdayMap[$dIdx] = ['dayIndex' => $dIdx, 'label' => $dLbl, 'revenue' => 0.0, 'orders' => 0];
        foreach ($hourSlots as $hs) {
            $heatmapGrid["{$dIdx}_{$hs}"] = [
                'dayIndex' => $dIdx,
                'dayLabel' => $dLbl,
                'hourSlot' => $hs,
                'hourLabel' => str_pad(strval($hs), 2, '0', STR_PAD_LEFT) . 'h',
                'revenue' => 0.0,
                'orders' => 0
            ];
        }
    }

    // Procesar cada orden completada del período actual
    $periodBuyerStats = [];
    foreach ($currentCompleted as $o) {
        $dt = (new DateTime('@' . intval($o['_dateMs'] / 1000)))->setTimezone($tz);
        $tot = floatval($o['total'] ?? 0);
        $disc = max(0.0, floatval($o['discount'] ?? 0));
        $comm = max(0.0, floatval($o['advisor_commission'] ?? 0)) + max(0.0, floatval($o['seller_commission'] ?? 0));

        // Calcular costo y unidades de la orden
        $orderCost = 0.0;
        $orderUnits = 0;
        $items = safeJsonDecode($o['items'] ?? '[]');
        if (is_array($items)) {
            foreach ($items as $it) {
                $qty = max(1, intval($it['quantity'] ?? 1));
                $price = floatval($it['price'] ?? 0);
                $lineRev = $price * $qty;
                $prod = $resolveProduct($it);
                $unitCost = $prod ? floatval($prod['cost']) : 0.0;
                $lineCost = $unitCost * $qty;
                $lineProfit = $lineRev - $lineCost;

                $orderCost += $lineCost;
                $orderUnits += $qty;

                // Categoría
                $catName = $prod ? $prod['category'] : 'General';
                if (!isset($categoryMap[$catName])) {
                    $categoryMap[$catName] = ['name' => $catName, 'revenue' => 0.0, 'cost' => 0.0, 'profit' => 0.0, 'units' => 0];
                }
                $categoryMap[$catName]['revenue'] += $lineRev;
                $categoryMap[$catName]['cost'] += $lineCost;
                $categoryMap[$catName]['profit'] += $lineProfit;
                $categoryMap[$catName]['units'] += $qty;

                // Producto ABC
                $rawPid = strval($it['productId'] ?? '');
                $perfKey = ($rawPid === '' || $rawPid === 'custom' || strpos($rawPid, 'manual-') === 0)
                    ? 'custom:' . strval($it['productTitle'] ?? 'Ítem Manual')
                    : ($prod ? $prod['id'] : $rawPid);

                if (!isset($productPerfMap[$perfKey])) {
                    $productPerfMap[$perfKey] = [
                        'productId' => $prod ? $prod['id'] : $rawPid,
                        'code' => $prod ? $prod['code'] : strval($it['variantSku'] ?? 'MANUAL'),
                        'name' => $prod ? $prod['title'] : strval($it['productTitle'] ?? 'Producto'),
                        'category' => $catName,
                        'qty' => 0,
                        'revenue' => 0.0,
                        'cost' => 0.0,
                        'profit' => 0.0,
                        'currentStock' => $prod ? intval($prod['stock']) : 0
                    ];
                }
                $productPerfMap[$perfKey]['qty'] += $qty;
                $productPerfMap[$perfKey]['revenue'] += $lineRev;
                $productPerfMap[$perfKey]['cost'] += $lineCost;
                $productPerfMap[$perfKey]['profit'] += $lineProfit;
            }
        }

        $orderProfit = $tot - $orderCost;
        $orderOpProfit = $orderProfit - $comm;

        // Bucket temporal
        $bKey = '';
        if ($granularity === 'hour') {
            $bHour = intval(floor(intval($dt->format('G')) / 2) * 2);
            $bKey = str_pad(strval($bHour), 2, '0', STR_PAD_LEFT) . ':00';
        } elseif ($granularity === 'day') {
            $bKey = $dt->format('Y-m-d');
        } else {
            $bKey = $dt->format('Y-m');
        }
        if (isset($bucketIndexMap[$bKey])) {
            $idx = $bucketIndexMap[$bKey];
            $seriesBuckets[$idx]['sales'] += $tot;
            $seriesBuckets[$idx]['cost'] += $orderCost;
            $seriesBuckets[$idx]['profit'] += $orderProfit;
            $seriesBuckets[$idx]['operatingProfit'] += $orderOpProfit;
            $seriesBuckets[$idx]['discounts'] += $disc;
            $seriesBuckets[$idx]['orders'] += 1;
            $seriesBuckets[$idx]['units'] += $orderUnits;
        }

        // Canal
        $ch = $o['_channel'];
        if (isset($channelMap[$ch])) {
            $channelMap[$ch]['revenue'] += $tot;
            $channelMap[$ch]['orders'] += 1;
        }

        // Métodos de pago
        $pmParts = araParsePaymentBreakdown($o['payment_method'] ?? '', $tot, $o);
        foreach ($pmParts as $pmName => $pmVal) {
            if (!isset($paymentMap[$pmName])) {
                $paymentMap[$pmName] = ['name' => $pmName, 'total' => 0.0, 'count' => 0];
            }
            $paymentMap[$pmName]['total'] += $pmVal;
            $paymentMap[$pmName]['count'] += 1;
        }

        // Sede
        $bid = intval($o['branch_id'] ?: 1);
        if (!isset($branchStatsMap[$bid])) {
            $branchStatsMap[$bid] = [
                'branchId' => $bid,
                'name' => $branchesMap[$bid] ?? "Sede #{$bid}",
                'revenue' => 0.0,
                'profit' => 0.0,
                'orders' => 0
            ];
        }
        $branchStatsMap[$bid]['revenue'] += $tot;
        $branchStatsMap[$bid]['profit'] += $orderProfit;
        $branchStatsMap[$bid]['orders'] += 1;

        // Día de semana y Heatmap
        $dIdx = intval($dt->format('N')); // 1..7
        $hour = intval($dt->format('G')); // 0..23
        if (isset($weekdayMap[$dIdx])) {
            $weekdayMap[$dIdx]['revenue'] += $tot;
            $weekdayMap[$dIdx]['orders'] += 1;
        }
        $slot = max(8, min(22, intval(floor($hour / 2) * 2)));
        $hKey = "{$dIdx}_{$slot}";
        if (isset($heatmapGrid[$hKey])) {
            $heatmapGrid[$hKey]['revenue'] += $tot;
            $heatmapGrid[$hKey]['orders'] += 1;
        }
        $hourTotals[$slot] = ($hourTotals[$slot] ?? 0.0) + $tot;

        // Cupones
        $cCode = strtoupper(trim(strval($o['coupon_code'] ?? '')));
        if ($cCode !== '') {
            if (!isset($couponMap[$cCode])) {
                $couponMap[$cCode] = ['code' => $cCode, 'uses' => 0, 'discountTotal' => 0.0, 'revenueGenerated' => 0.0];
            }
            $couponMap[$cCode]['uses'] += 1;
            $couponMap[$cCode]['discountTotal'] += $disc;
            $couponMap[$cCode]['revenueGenerated'] += $tot;
        }

        // Banner mejor vendedor/asesor
        $advId = trim(strval($o['advisor_id'] ?? ''));
        $advName = trim(strval($o['advisor_name'] ?? ''));
        $hasAdv = ($advId !== '' && strtolower($advId) !== 'direct' && strtolower($advId) !== 'venta directa')
               || ($advName !== '' && strtolower($advName) !== 'direct' && strtolower($advName) !== 'venta directa');
        if ($hasAdv) {
            $assistedTotal += $tot;
            $assistedCount++;
            $sKey = $advId !== '' ? $advId : ('adv_' . strtolower($advName));
            if (!isset($sellerBannerMap[$sKey])) {
                $sellerBannerMap[$sKey] = ['name' => ($advName ?: 'Asesor') . ' (Asesor)', 'total' => 0.0, 'count' => 0, 'isAdvisor' => true];
            }
            $sellerBannerMap[$sKey]['total'] += $tot;
            $sellerBannerMap[$sKey]['count'] += 1;
        } else {
            $sid = trim(strval($o['seller_id'] ?? ''));
            if ($sid !== '' && $sid !== 'web-client' && $sid !== 'online') {
                if (!isset($sellerBannerMap[$sid])) {
                    $sellerBannerMap[$sid] = ['name' => strval($o['seller_name'] ?: 'Caja Mostrador'), 'total' => 0.0, 'count' => 0, 'isAdvisor' => false];
                }
                $sellerBannerMap[$sid]['total'] += $tot;
                $sellerBannerMap[$sid]['count'] += 1;
            }
        }

        // Compradores en el período (normalizando teléfono)
        $phoneClean = preg_replace('/\s+/', '', trim(strval($o['customer_phone'] ?? '')));
        if ($phoneClean !== '' && strlen($phoneClean) >= 5) {
            if (!isset($periodBuyerStats[$phoneClean])) {
                $periodBuyerStats[$phoneClean] = [
                    'phone' => trim(strval($o['customer_phone'])),
                    'name' => trim(strval($o['customer_name'] ?: 'Cliente')),
                    'orders' => 0,
                    'spent' => 0.0
                ];
            }
            $periodBuyerStats[$phoneClean]['orders'] += 1;
            $periodBuyerStats[$phoneClean]['spent'] += $tot;
        }
    }

    // Superponer serie del período anterior en los mismos índices
    if ($range !== 'all' && !empty($prevCompleted) && !empty($seriesBuckets)) {
        $bucketCount = count($seriesBuckets);
        foreach ($prevCompleted as $po) {
            $pDt = (new DateTime('@' . intval($po['_dateMs'] / 1000)))->setTimezone($tz);
            $idx = -1;
            if ($granularity === 'hour') {
                $bHour = intval(floor(intval($pDt->format('G')) / 2) * 2);
                $bKey = str_pad(strval($bHour), 2, '0', STR_PAD_LEFT) . ':00';
                $idx = $bucketIndexMap[$bKey] ?? -1;
            } elseif ($granularity === 'day') {
                $offsetDays = intval(floor(($po['_dateMs'] - $prevStartMs) / 86400000));
                if ($offsetDays >= 0 && $offsetDays < $bucketCount) {
                    $idx = $offsetDays;
                }
            } elseif ($range === 'year') {
                // Alineación exacta mes a mes contra el mismo mes del año anterior (+1 año)
                $nextYearKey = (intval($pDt->format('Y')) + 1) . '-' . $pDt->format('m');
                $idx = $bucketIndexMap[$nextYearKey] ?? -1;
            } else {
                $spanMs = max(1, $prevEndMs - $prevStartMs);
                $ratio = ($po['_dateMs'] - $prevStartMs) / $spanMs;
                $idx = min($bucketCount - 1, max(0, intval(floor($ratio * $bucketCount))));
            }
            if ($idx >= 0 && $idx < $bucketCount) {
                $seriesBuckets[$idx]['prevSales'] += floatval($po['total'] ?? 0);
            }
        }
    }

    // Redondear serie temporal y calcular AOV por punto
    foreach ($seriesBuckets as &$sb) {
        $sb['sales'] = round($sb['sales'], 2);
        $sb['prevSales'] = round($sb['prevSales'], 2);
        $sb['profit'] = round($sb['profit'], 2);
        $sb['operatingProfit'] = round($sb['operatingProfit'], 2);
        $sb['cost'] = round($sb['cost'], 2);
        $sb['discounts'] = round($sb['discounts'], 2);
        $sb['aov'] = $sb['orders'] > 0 ? round($sb['sales'] / $sb['orders'], 2) : 0.0;
    }
    unset($sb);

    // 6. Finalizar Canales, Pagos, Categorías, Sedes, Cupones
    $totalRev = $curSum['revenue'];
    $channelsOut = [];
    foreach ($channelMap as $c) {
        $channelsOut[] = [
            'id' => $c['id'],
            'name' => $c['name'],
            'revenue' => round($c['revenue'], 2),
            'orders' => $c['orders'],
            'aov' => $c['orders'] > 0 ? round($c['revenue'] / $c['orders'], 2) : 0.0,
            'share' => $totalRev > 0 ? round(($c['revenue'] / $totalRev) * 100, 1) : 0.0
        ];
    }
    usort($channelsOut, fn($a, $b) => $b['revenue'] <=> $a['revenue']);

    $totalPaymentSum = array_sum(array_column($paymentMap, 'total'));
    $paymentsOut = [];
    foreach ($paymentMap as $pm) {
        $paymentsOut[] = [
            'name' => $pm['name'],
            'total' => round($pm['total'], 2),
            'count' => $pm['count'],
            'share' => $totalPaymentSum > 0 ? round(($pm['total'] / $totalPaymentSum) * 100, 1) : 0.0
        ];
    }
    usort($paymentsOut, fn($a, $b) => $b['total'] <=> $a['total']);

    $totalCatRev = array_sum(array_column($categoryMap, 'revenue'));
    $categoriesOut = [];
    foreach ($categoryMap as $cat) {
        $rev = $cat['revenue'];
        $prof = $cat['profit'];
        $categoriesOut[] = [
            'name' => $cat['name'],
            'revenue' => round($rev, 2),
            'cost' => round($cat['cost'], 2),
            'profit' => round($prof, 2),
            'margin' => $rev > 0 ? round(($prof / $rev) * 100, 1) : 0.0,
            'units' => $cat['units'],
            'share' => $totalCatRev > 0 ? round(($rev / $totalCatRev) * 100, 1) : 0.0
        ];
    }
    usort($categoriesOut, fn($a, $b) => $b['revenue'] <=> $a['revenue']);

    $branchesOut = [];
    foreach ($branchStatsMap as $bs) {
        $rev = $bs['revenue'];
        $branchesOut[] = [
            'branchId' => $bs['branchId'],
            'name' => $bs['name'],
            'revenue' => round($rev, 2),
            'profit' => round($bs['profit'], 2),
            'margin' => $rev > 0 ? round(($bs['profit'] / $rev) * 100, 1) : 0.0,
            'orders' => $bs['orders'],
            'aov' => $bs['orders'] > 0 ? round($rev / $bs['orders'], 2) : 0.0,
            'share' => $totalRev > 0 ? round(($rev / $totalRev) * 100, 1) : 0.0
        ];
    }
    usort($branchesOut, fn($a, $b) => $b['revenue'] <=> $a['revenue']);

    $couponsOut = [];
    foreach ($couponMap as $cp) {
        $couponsOut[] = [
            'code' => $cp['code'],
            'uses' => $cp['uses'],
            'discountTotal' => round($cp['discountTotal'], 2),
            'revenueGenerated' => round($cp['revenueGenerated'], 2),
            'avgTicket' => $cp['uses'] > 0 ? round($cp['revenueGenerated'] / $cp['uses'], 2) : 0.0
        ];
    }
    usort($couponsOut, fn($a, $b) => $b['revenueGenerated'] <=> $a['revenueGenerated']);

    // 7. Matriz ABC / Pareto 80-20 de Productos
    $prodList = array_values($productPerfMap);
    usort($prodList, fn($a, $b) => $b['revenue'] <=> $a['revenue']);
    $totalProdRev = array_sum(array_column($prodList, 'revenue'));
    $cumShare = 0.0;
    $abcSummary = [
        'A' => ['count' => 0, 'revenue' => 0.0, 'share' => 0.0],
        'B' => ['count' => 0, 'revenue' => 0.0, 'share' => 0.0],
        'C' => ['count' => 0, 'revenue' => 0.0, 'share' => 0.0]
    ];
    $abcClassByProductId = [];

    foreach ($prodList as &$prItem) {
        $share = $totalProdRev > 0 ? ($prItem['revenue'] / $totalProdRev) * 100 : 0.0;
        $prevCum = $cumShare;
        $cumShare += $share;

        if ($prevCum < 80.0 || $abcSummary['A']['count'] === 0) {
            $cls = 'A';
        } elseif ($prevCum < 95.0) {
            $cls = 'B';
        } else {
            $cls = 'C';
        }
        $abcSummary[$cls]['count']++;
        $abcSummary[$cls]['revenue'] += $prItem['revenue'];
        if (!empty($prItem['productId'])) {
            $abcClassByProductId[$prItem['productId']] = $cls;
        }

        $dailyVel = $daysCount > 0 ? ($prItem['qty'] / $daysCount) : 0.0;
        $daysOfStock = ($dailyVel > 0) ? intval(floor($prItem['currentStock'] / $dailyVel)) : null;

        $prItem['revenue'] = round($prItem['revenue'], 2);
        $prItem['cost'] = round($prItem['cost'], 2);
        $prItem['profit'] = round($prItem['profit'], 2);
        $prItem['margin'] = $prItem['revenue'] > 0 ? round(($prItem['profit'] / $prItem['revenue']) * 100, 1) : 0.0;
        $prItem['revenueShare'] = round($share, 2);
        $prItem['cumulativeShare'] = round(min(100.0, $cumShare), 1);
        $prItem['abcClass'] = $cls;
        $prItem['dailyVelocity'] = round($dailyVel, 2);
        $prItem['daysOfStock'] = $daysOfStock;
    }
    unset($prItem);

    foreach ($abcSummary as $k => &$as) {
        $as['revenue'] = round($as['revenue'], 2);
        $as['share'] = $totalProdRev > 0 ? round(($as['revenue'] / $totalProdRev) * 100, 1) : 0.0;
    }
    unset($as);

    // 8. Día de la semana y Horas pico
    $weekdayOut = [];
    $bestDay = null;
    foreach ($weekdayMap as $wd) {
        $row = [
            'dayIndex' => $wd['dayIndex'],
            'label' => $wd['label'],
            'revenue' => round($wd['revenue'], 2),
            'orders' => $wd['orders'],
            'aov' => $wd['orders'] > 0 ? round($wd['revenue'] / $wd['orders'], 2) : 0.0,
            'share' => $totalRev > 0 ? round(($wd['revenue'] / $totalRev) * 100, 1) : 0.0
        ];
        $weekdayOut[] = $row;
        if ($bestDay === null || $row['revenue'] > $bestDay['revenue']) {
            $bestDay = $row;
        }
    }

    $bestHourSlot = 12;
    $bestHourRev = -1.0;
    foreach ($hourTotals as $hs => $hRev) {
        if ($hRev > $bestHourRev) {
            $bestHourRev = $hRev;
            $bestHourSlot = $hs;
        }
    }
    $peakMoment = [
        'bestDay' => ($bestDay && $bestDay['revenue'] > 0) ? $bestDay['label'] : '-',
        'bestDayRevenue' => ($bestDay && $bestDay['revenue'] > 0) ? $bestDay['revenue'] : 0.0,
        'bestHourLabel' => $bestHourRev > 0
            ? (str_pad(strval($bestHourSlot), 2, '0', STR_PAD_LEFT) . ':00 - ' . str_pad(strval($bestHourSlot + 2), 2, '0', STR_PAD_LEFT) . ':00')
            : '-',
        'bestHourRevenue' => $bestHourRev > 0 ? round($bestHourRev, 2) : 0.0
    ];

    $heatmapOut = [];
    foreach ($heatmapGrid as $cell) {
        $cell['revenue'] = round($cell['revenue'], 2);
        $heatmapOut[] = $cell;
    }

    // 9. Inteligencia de Clientes (RFM + Nuevos vs Recurrentes) con 1 sola query agregada SQL
    $custWhere = ["`status` = 'completed'", "`customer_phone` IS NOT NULL", "TRIM(`customer_phone`) != ''"];
    $custParams = [];
    if ($effectiveBranchId > 0) {
        $custWhere[] = "`branch_id` = :cBid";
        $custParams[':cBid'] = $effectiveBranchId;
    }
    $custSql = "SELECT
                    REPLACE(TRIM(`customer_phone`), ' ', '') AS phone_key,
                    MAX(`customer_phone`) AS phone,
                    MAX(`customer_name`) AS name,
                    COUNT(*) AS lifetime_orders,
                    COALESCE(SUM(`total`), 0) AS lifetime_spent,
                    MIN(`date`) AS first_date,
                    MAX(`date`) AS last_date
                FROM `orders`
                WHERE " . implode(' AND ', $custWhere) . "
                GROUP BY REPLACE(TRIM(`customer_phone`), ' ', '')";
    $custStmt = $pdo->prepare($custSql);
    $custStmt->execute($custParams);
    $allCustomerAggs = $custStmt->fetchAll(PDO::FETCH_ASSOC);

    $lifetimeSpents = array_map(fn($r) => floatval($r['lifetime_spent']), $allCustomerAggs);
    sort($lifetimeSpents);
    $custTotalCount = count($lifetimeSpents);
    $medianSpent = $custTotalCount > 0 ? $lifetimeSpents[intval(floor($custTotalCount / 2))] : 50.0;

    $rfmMeta = [
        'champions' => ['id' => 'champions', 'label' => 'Campeones', 'count' => 0, 'revenue' => 0.0, 'description' => 'Recientes, frecuentes y mayor ticket'],
        'loyal' => ['id' => 'loyal', 'label' => 'Leales', 'count' => 0, 'revenue' => 0.0, 'description' => 'Compran con regularidad (≥2 pedidos)'],
        'potential' => ['id' => 'potential', 'label' => 'Prometedores', 'count' => 0, 'revenue' => 0.0, 'description' => 'Compradores recientes con potencial de fidelizar'],
        'at_risk' => ['id' => 'at_risk', 'label' => 'En Riesgo', 'count' => 0, 'revenue' => 0.0, 'description' => 'Entre 45 y 90 días sin volver a comprar'],
        'hibernating' => ['id' => 'hibernating', 'label' => 'Hibernando', 'count' => 0, 'revenue' => 0.0, 'description' => 'Más de 90 días de inactividad']
    ];

    $newCustomers = 0;
    $returningCustomers = 0;
    $newRevenue = 0.0;
    $returningRevenue = 0.0;
    $sumLifetimeSpent = 0.0;
    $sumLifetimeOrders = 0;
    $enrichedCustomers = [];
    $atRiskList = [];

    foreach ($allCustomerAggs as $ca) {
        $pKey = strval($ca['phone_key']);
        $lOrders = intval($ca['lifetime_orders']);
        $lSpent = floatval($ca['lifetime_spent']);
        $firstMs = araNormalizeTimestampMs($ca['first_date']);
        $lastMs = araNormalizeTimestampMs($ca['last_date']);
        $daysSince = max(0, intval(floor(($nowMs - $lastMs) / 86400000)));

        $sumLifetimeSpent += $lSpent;
        $sumLifetimeOrders += $lOrders;

        $seg = araClassifyRfm($daysSince, $lOrders, $lSpent, $medianSpent);
        $rfmMeta[$seg]['count']++;
        $rfmMeta[$seg]['revenue'] += $lSpent;

        $inPeriod = $periodBuyerStats[$pKey] ?? null;
        if ($inPeriod) {
            if ($firstMs >= $currentStartMs) {
                $newCustomers++;
                $newRevenue += $inPeriod['spent'];
            } else {
                $returningCustomers++;
                $returningRevenue += $inPeriod['spent'];
            }
        }

        $rowCust = [
            'phone' => strval($ca['phone']),
            'name' => strval($ca['name'] ?: 'Cliente'),
            'ordersInPeriod' => $inPeriod ? $inPeriod['orders'] : 0,
            'spentInPeriod' => $inPeriod ? round($inPeriod['spent'], 2) : 0.0,
            'lifetimeOrders' => $lOrders,
            'lifetimeSpent' => round($lSpent, 2),
            'avgTicket' => $lOrders > 0 ? round($lSpent / $lOrders, 2) : 0.0,
            'lastOrderDate' => $lastMs,
            'daysSinceLastOrder' => $daysSince,
            'segment' => $seg
        ];
        $enrichedCustomers[] = $rowCust;

        if (($seg === 'at_risk' || $seg === 'hibernating') && ($lOrders >= 2 || $lSpent >= $medianSpent)) {
            $atRiskList[] = $rowCust;
        }
    }

    // Concentración Pareto clientes (Top 20% clientes -> % de ingresos lifetime)
    usort($enrichedCustomers, fn($a, $b) => $b['lifetimeSpent'] <=> $a['lifetimeSpent']);
    $top20Count = max(1, intval(ceil($custTotalCount * 0.20)));
    $top20Rev = 0.0;
    for ($i = 0; $i < min($top20Count, $custTotalCount); $i++) {
        $top20Rev += $enrichedCustomers[$i]['lifetimeSpent'];
    }
    $top20RevenueShare = $sumLifetimeSpent > 0 ? round(($top20Rev / $sumLifetimeSpent) * 100, 1) : 0.0;

    usort($atRiskList, fn($a, $b) => $b['lifetimeSpent'] <=> $a['lifetimeSpent']);

    $rfmSegmentsOut = [];
    foreach ($rfmMeta as $seg) {
        $rfmSegmentsOut[] = [
            'id' => $seg['id'],
            'label' => $seg['label'],
            'count' => $seg['count'],
            'revenue' => round($seg['revenue'], 2),
            'avgSpent' => $seg['count'] > 0 ? round($seg['revenue'] / $seg['count'], 2) : 0.0,
            'description' => $seg['description']
        ];
    }

    $uniqueBuyers = $newCustomers + $returningCustomers;
    $repeatRate = $uniqueBuyers > 0 ? round(($returningCustomers / $uniqueBuyers) * 100, 1) : 0.0;

    // 10. Inteligencia de Reposición de Inventario (velocidad últimos 30 días + GMROI + Rotación)
    $since30dMs = $nowMs - (30 * 86400 * 1000);
    $sales30dMap = [];
    $cogs30d = 0.0;
    $grossProfit30d = 0.0;

    if ($range === '30d' && $channelFilter === 'all' && $sellerFilter === 'all') {
        foreach ($prodList as $pl) {
            if (!empty($pl['productId'])) {
                $sales30dMap[$pl['productId']] = [
                    'qty' => $pl['qty'],
                    'revenue' => $pl['revenue'],
                    'profit' => $pl['profit']
                ];
            }
        }
        $cogs30d = $curSum['cogs'];
        $grossProfit30d = $curSum['grossProfit'];
    } else {
        $inv30Where = ["`status` = 'completed'", "`date` >= :s30"];
        $inv30Params = [':s30' => $since30dMs];
        if ($effectiveBranchId > 0) {
            $inv30Where[] = "`branch_id` = :b30";
            $inv30Params[':b30'] = $effectiveBranchId;
        }
        $s30Stmt = $pdo->prepare("SELECT items, total FROM `orders` WHERE " . implode(' AND ', $inv30Where));
        $s30Stmt->execute($inv30Params);
        while ($o30 = $s30Stmt->fetch(PDO::FETCH_ASSOC)) {
            $items30 = safeJsonDecode($o30['items'] ?? '[]');
            $orderCost30 = 0.0;
            if (is_array($items30)) {
                foreach ($items30 as $it30) {
                    $prod = $resolveProduct($it30);
                    if (!$prod) continue;
                    $pid = $prod['id'];
                    $qty = max(1, intval($it30['quantity'] ?? 1));
                    $rev = floatval($it30['price'] ?? 0) * $qty;
                    $cst = floatval($prod['cost']) * $qty;
                    $orderCost30 += $cst;
                    if (!isset($sales30dMap[$pid])) {
                        $sales30dMap[$pid] = ['qty' => 0, 'revenue' => 0.0, 'profit' => 0.0];
                    }
                    $sales30dMap[$pid]['qty'] += $qty;
                    $sales30dMap[$pid]['revenue'] += $rev;
                    $sales30dMap[$pid]['profit'] += ($rev - $cst);
                }
            }
            $cogs30d += $orderCost30;
            $grossProfit30d += (floatval($o30['total'] ?? 0) - $orderCost30);
        }
    }

    $annualizedGrossProfit = $grossProfit30d * 12.0;
    $annualizedCogs = $cogs30d * 12.0;
    $gmroi = $totalInventoryCostValue > 0 ? round($annualizedGrossProfit / $totalInventoryCostValue, 2) : 0.0;
    $annualizedTurnover = $totalInventoryCostValue > 0 ? round($annualizedCogs / $totalInventoryCostValue, 2) : 0.0;

    $restockItems = [];
    $criticalRestockCount = 0;
    $warningRestockCount = 0;

    foreach ($productCatalog as $pid => $pc) {
        if (!$pc['trackStock']) continue;
        $s30 = $sales30dMap[$pid] ?? ['qty' => 0, 'revenue' => 0.0, 'profit' => 0.0];
        $sold30 = intval($s30['qty']);
        $vel = $sold30 / 30.0;
        $daysCov = $vel > 0 ? intval(floor($pc['stock'] / $vel)) : null;

        // Incluir productos con ventas activas y cobertura <= 30d, o agotados con ventas recientes
        if ($sold30 > 0 && ($daysCov !== null && $daysCov <= 30)) {
            $urgency = 'healthy';
            if ($pc['stock'] <= 0 || $daysCov <= 7) {
                $urgency = 'critical';
                $criticalRestockCount++;
            } elseif ($daysCov <= 15) {
                $urgency = 'warning';
                $warningRestockCount++;
            }

            // Sugerir reposición para cubrir 30 días + margen mínimo
            $targetStock = max($pc['minStock'], intval(ceil($vel * 30)));
            $suggestedQty = max(0, $targetStock - $pc['stock']);

            $restockItems[] = [
                'productId' => $pid,
                'code' => $pc['code'],
                'title' => $pc['title'],
                'category' => $pc['category'],
                'stock' => $pc['stock'],
                'minStock' => $pc['minStock'],
                'cost' => round($pc['cost'], 2),
                'price' => round($pc['price'], 2),
                'sold30d' => $sold30,
                'dailyVelocity' => round($vel, 2),
                'daysOfStock' => $daysCov,
                'suggestedReorderQty' => $suggestedQty,
                'estimatedReorderCost' => round($suggestedQty * $pc['cost'], 2),
                'revenue30d' => round($s30['revenue'], 2),
                'profit30d' => round($s30['profit'], 2),
                'abcClass' => $abcClassByProductId[$pid] ?? 'C',
                'urgency' => $urgency
            ];
        }
    }
    usort($restockItems, function ($a, $b) {
        $prio = ['critical' => 0, 'warning' => 1, 'healthy' => 2];
        $pa = $prio[$a['urgency']] ?? 3;
        $pb = $prio[$b['urgency']] ?? 3;
        if ($pa !== $pb) return $pa <=> $pb;
        return $b['revenue30d'] <=> $a['revenue30d'];
    });

    // 11. Banner mejor vendedor/asesor
    $sellerBannerList = array_values($sellerBannerMap);
    usort($sellerBannerList, fn($a, $b) => $b['total'] <=> $a['total']);
    $bestSellerBanner = (!empty($sellerBannerList) && $sellerBannerList[0]['total'] > 0) ? [
        'name' => $sellerBannerList[0]['name'],
        'total' => round($sellerBannerList[0]['total'], 2),
        'count' => $sellerBannerList[0]['count'],
        'isAdvisor' => $sellerBannerList[0]['isAdvisor'],
        'assistedSalesTotal' => round($assistedTotal, 2),
        'assistedCount' => $assistedCount
    ] : null;

    // 12. Motor Determinístico de Insights Ejecutivos
    $insights = [];
    $revGrowth = araComputeGrowthPct($curSum['revenue'], $prevSum['revenue']);
    if ($range !== 'all' && $prevSum['revenue'] > 0) {
        if ($revGrowth >= 10) {
            $insights[] = [
                'type' => 'positive',
                'category' => 'growth',
                'title' => "Crecimiento acelerado (+{$revGrowth}%)",
                'detail' => "La facturación superó al período anterior en $" . number_format($curSum['revenue'] - $prevSum['revenue'], 2) . " con un ticket promedio de $" . number_format($curSum['aov'], 2) . "."
            ];
        } elseif ($revGrowth <= -10) {
            $insights[] = [
                'type' => 'warning',
                'category' => 'growth',
                'title' => "Contracción de ventas ({$revGrowth}%)",
                'detail' => "Se facturaron $" . number_format(abs($curSum['revenue'] - $prevSum['revenue']), 2) . " menos que el período previo. Revisa promociones y clientes en riesgo."
            ];
        }
    }

    if ($curSum['uncostedItemsCount'] > 0 && $curSum['costCoveragePct'] < 90) {
        $insights[] = [
            'type' => 'warning',
            'category' => 'margin',
            'title' => "Cobertura de costos incompleta ({$curSum['costCoveragePct']}%)",
            'detail' => "{$curSum['uncostedItemsCount']} líneas vendidas no tienen costo unitario registrado ($0), lo que puede sobreestimar la ganancia real."
        ];
    }

    if ($cancellationRate >= 10 && $cancelledOrders >= 3) {
        $insights[] = [
            'type' => 'danger',
            'category' => 'funnel',
            'title' => "Tasa de cancelación elevada ({$cancellationRate}%)",
            'detail' => "{$cancelledOrders} pedidos cancelados representan $" . number_format($cancelledAmount, 2) . " en ventas no concretadas en este período."
        ];
    }

    if ($peakMoment['bestDay'] !== '-' && $peakMoment['bestHourLabel'] !== '-') {
        $insights[] = [
            'type' => 'info',
            'category' => 'timing',
            'title' => "Ventana pico: {$peakMoment['bestDay']} ({$peakMoment['bestHourLabel']})",
            'detail' => "Los {$peakMoment['bestDay']} concentran $" . number_format($peakMoment['bestDayRevenue'], 2) . " en ventas. Ideal para reforzar personal en piso y campañas flash."
        ];
    }

    if ($criticalRestockCount > 0) {
        $insights[] = [
            'type' => 'danger',
            'category' => 'inventory',
            'title' => "{$criticalRestockCount} productos en riesgo de quiebre (≤7 días)",
            'detail' => "Artículos con ventas activas se quedarán sin stock en menos de una semana. Revisa la pestaña Stock → Reposición ABC."
        ];
    }

    if (count($atRiskList) >= 3) {
        $atRiskValue = array_sum(array_column(array_slice($atRiskList, 0, 10), 'lifetimeSpent'));
        $insights[] = [
            'type' => 'info',
            'category' => 'retention',
            'title' => count($atRiskList) . " clientes valiosos en riesgo de fuga",
            'detail' => "Tienen más de 45 días sin comprar (Top 10 suma $" . number_format($atRiskValue, 2) . " histórico). Puedes reactivarlos con WhatsApp desde la pestaña Clientes."
        ];
    }

    if ($curSum['discountRate'] >= 12) {
        $insights[] = [
            'type' => 'warning',
            'category' => 'pricing',
            'title' => "Descuentos absorben {$curSum['discountRate']}% de la venta bruta",
            'detail' => "Se otorgaron $" . number_format($curSum['discounts'], 2) . " en descuentos y cupones. Evalúa si el volumen compensa la erosión del margen."
        ];
    }

    $treasuryOut = null;
    if (is_file(__DIR__ . '/credits_ledger.php')) {
        try {
            require_once __DIR__ . '/credits_ledger.php';
            if (creditsHasTables($pdo) && creditsIsPluginEnabled($pdo)) {
                creditsSyncOverdueStatuses($pdo);
                $bFilterSql = ($effectiveBranchId > 0) ? " AND `branch_id` = " . intval($effectiveBranchId) : "";
                $bFilterSqlCa = ($effectiveBranchId > 0) ? " AND ca.branch_id = " . intval($effectiveBranchId) : "";

                // Ventas de contado puras dentro de la muestra filtrada (respetando sede, vendedor y canal)
                $directCashSalesUsd = 0.0;
                foreach ($currentCompleted as $co) {
                    if (empty($co['credit_account_id']) && floatval($co['credit_amount_usd'] ?? 0) <= 0.009) {
                        $directCashSalesUsd += floatval($co['total'] ?? 0);
                    }
                }
                $directCashSalesUsd = round($directCashSalesUsd, 2);

                // Buckets temporales para comparar Fiado otorgado vs Cobrado
                $creditBuckets = [];
                foreach ($seriesBuckets as $sb) {
                    $creditBuckets[] = [
                        'key'           => $sb['key'],
                        'label'         => $sb['label'],
                        'originatedUsd' => 0.0,
                        'collectedUsd'  => 0.0,
                    ];
                }
                $resolveCreditBucketKey = function ($tsMs) use ($tz, $granularity) {
                    $sec = intval(intval($tsMs) / 1000);
                    if ($sec <= 0) return '';
                    $dtB = (new DateTime('@' . $sec))->setTimezone($tz);
                    if ($granularity === 'hour') {
                        $bHour = intval(floor(intval($dtB->format('G')) / 2) * 2);
                        return str_pad(strval($bHour), 2, '0', STR_PAD_LEFT) . ':00';
                    } elseif ($granularity === 'day') {
                        return $dtB->format('Y-m-d');
                    }
                    return $dtB->format('Y-m');
                };

                // Originación de crédito en el período
                $origWhere = "`status` != 'cancelled' AND `issued_at` >= ? AND `issued_at` <= ? {$bFilterSql}";
                $origParams = [$currentStartMs, $currentEndMs];
                if ($sellerFilter !== 'all' && $sellerFilter !== '' && $sellerFilter !== 'web') {
                    $origWhere .= " AND `seller_id` = ?";
                    $origParams[] = $sellerFilter;
                }
                $stOrig = $pdo->prepare("SELECT `issued_at`, `financed_amount_usd` FROM `credit_accounts` WHERE {$origWhere}");
                $stOrig->execute($origParams);
                $creditOriginatedUsd = 0.0;
                $creditOriginatedCount = 0;
                foreach ($stOrig->fetchAll(PDO::FETCH_ASSOC) as $or) {
                    $fin = floatval($or['financed_amount_usd'] ?? 0);
                    $creditOriginatedUsd += $fin;
                    $creditOriginatedCount++;
                    $bKey = $resolveCreditBucketKey($or['issued_at'] ?? 0);
                    if ($bKey !== '' && isset($bucketIndexMap[$bKey])) {
                        $creditBuckets[$bucketIndexMap[$bKey]]['originatedUsd'] += $fin;
                    }
                }
                $creditOriginatedUsd = round($creditOriginatedUsd, 2);

                // Cobranza neta del período (abonos, iniciales, descuentos pronto pago y reversos)
                $ledBranchWhere = ($effectiveBranchId > 0) ? " AND l.branch_id = " . intval($effectiveBranchId) : "";
                $stLed = $pdo->prepare("
                    SELECT l.id, l.entry_type, l.direction, l.currency_paid, l.amount_usd, l.amount_native, l.created_at,
                           COALESCE(l.payment_method, 'Efectivo') AS pm,
                           (SELECT orig.entry_type FROM `credit_ledger` orig WHERE orig.id = l.reversed_entry_id LIMIT 1) AS orig_type,
                           (SELECT orig.currency_paid FROM `credit_ledger` orig WHERE orig.id = l.reversed_entry_id LIMIT 1) AS orig_currency,
                           (SELECT orig.amount_native FROM `credit_ledger` orig WHERE orig.id = l.reversed_entry_id LIMIT 1) AS orig_native,
                           (SELECT orig.payment_method FROM `credit_ledger` orig WHERE orig.id = l.reversed_entry_id LIMIT 1) AS orig_pm
                    FROM `credit_ledger` l
                    WHERE l.entry_type IN ('down_payment', 'payment', 'early_discount', 'reversal')
                      AND l.created_at >= ? AND l.created_at <= ?
                      {$ledBranchWhere}
                ");
                $stLed->execute([$currentStartMs, $currentEndMs]);
                $downPaymentsUsd = 0.0;
                $collectionsUsd = 0.0;
                $collectionsCount = 0;
                $earlyDiscountsUsd = 0.0;
                $reversalsUsd = 0.0;
                $usdDirectUsd = 0.0;
                $vesEquivUsd = 0.0;
                $vesNativeTotal = 0.0;
                $colByMethod = [];

                foreach ($stLed->fetchAll(PDO::FETCH_ASSOC) as $lr) {
                    $amt = floatval($lr['amount_usd'] ?? 0);
                    $etype = (string)($lr['entry_type'] ?? '');
                    $dir = (string)($lr['direction'] ?? '');
                    $bKey = $resolveCreditBucketKey($lr['created_at'] ?? 0);

                    if ($etype === 'down_payment') {
                        $downPaymentsUsd += $amt;
                        if ($bKey !== '' && isset($bucketIndexMap[$bKey])) {
                            $creditBuckets[$bucketIndexMap[$bKey]]['collectedUsd'] += $amt;
                        }
                    } elseif ($etype === 'payment') {
                        $collectionsUsd += $amt;
                        $collectionsCount++;
                        if ($bKey !== '' && isset($bucketIndexMap[$bKey])) {
                            $creditBuckets[$bucketIndexMap[$bKey]]['collectedUsd'] += $amt;
                        }
                        if (strtoupper((string)($lr['currency_paid'] ?? 'USD')) === 'VES') {
                            $vesEquivUsd += $amt;
                            $vesNativeTotal += floatval($lr['amount_native'] ?? 0);
                        } else {
                            $usdDirectUsd += $amt;
                        }
                        $pmKey = trim(explode('(', explode('+', (string)$lr['pm'])[0])[0]);
                        if ($pmKey === '') $pmKey = 'Efectivo';
                        if (!isset($colByMethod[$pmKey])) {
                            $colByMethod[$pmKey] = ['method' => $pmKey, 'amountUsd' => 0.0, 'count' => 0];
                        }
                        $colByMethod[$pmKey]['amountUsd'] += $amt;
                        $colByMethod[$pmKey]['count']++;
                    } elseif ($etype === 'early_discount') {
                        $earlyDiscountsUsd += $amt;
                    } elseif ($etype === 'reversal' && in_array($dir, ['debit', 'wallet_out'], true)) {
                        $reversalsUsd += $amt;
                        $oType = (string)($lr['orig_type'] ?? '');
                        if ($oType === 'down_payment') {
                            $downPaymentsUsd -= $amt;
                            if ($bKey !== '' && isset($bucketIndexMap[$bKey])) {
                                $creditBuckets[$bucketIndexMap[$bKey]]['collectedUsd'] -= $amt;
                            }
                        } elseif ($oType === 'payment') {
                            $collectionsUsd -= $amt;
                            $collectionsCount = max(0, $collectionsCount - 1);
                            if ($bKey !== '' && isset($bucketIndexMap[$bKey])) {
                                $creditBuckets[$bucketIndexMap[$bKey]]['collectedUsd'] -= $amt;
                            }
                            if (strtoupper((string)($lr['orig_currency'] ?? 'USD')) === 'VES') {
                                $vesEquivUsd -= $amt;
                                $vesNativeTotal -= floatval($lr['orig_native'] ?? 0);
                            } else {
                                $usdDirectUsd -= $amt;
                            }
                            $oPm = trim(explode('(', explode('+', (string)($lr['orig_pm'] ?: $lr['pm']))[0])[0]);
                            if ($oPm === '') $oPm = 'Efectivo';
                            if (isset($colByMethod[$oPm])) {
                                $colByMethod[$oPm]['amountUsd'] -= $amt;
                                $colByMethod[$oPm]['count'] = max(0, $colByMethod[$oPm]['count'] - 1);
                            }
                        } elseif ($oType === 'early_discount') {
                            $earlyDiscountsUsd -= $amt;
                        }
                    }
                }

                $downPaymentsUsd = round(max(0.0, $downPaymentsUsd), 2);
                $collectionsUsd = round(max(0.0, $collectionsUsd), 2);
                $earlyDiscountsUsd = round(max(0.0, $earlyDiscountsUsd), 2);
                $reversalsUsd = round(max(0.0, $reversalsUsd), 2);
                $usdDirectUsd = round(max(0.0, $usdDirectUsd), 2);
                $vesEquivUsd = round(max(0.0, $vesEquivUsd), 2);
                $vesNativeTotal = round(max(0.0, $vesNativeTotal), 2);

                foreach ($creditBuckets as &$cb) {
                    $cb['originatedUsd'] = round(max(0.0, $cb['originatedUsd']), 2);
                    $cb['collectedUsd'] = round(max(0.0, $cb['collectedUsd']), 2);
                }
                unset($cb);

                $cleanMethods = [];
                foreach ($colByMethod as $mRow) {
                    if ($mRow['amountUsd'] > 0.009) {
                        $mRow['amountUsd'] = round($mRow['amountUsd'], 2);
                        $cleanMethods[] = $mRow;
                    }
                }
                usort($cleanMethods, fn($a, $b) => $b['amountUsd'] <=> $a['amountUsd']);

                $cashAtSaleUsd = round($directCashSalesUsd + $downPaymentsUsd, 2);
                $realCashFlowUsd = round($cashAtSaleUsd + $collectionsUsd, 2);
                $billedRevenue = round(floatval($curSum['revenue'] ?? 0), 2);
                $creditSharePct = $billedRevenue > 0 ? round(min(100.0, ($creditOriginatedUsd / $billedRevenue) * 100), 1) : 0.0;

                // Eficiencia histórica de recuperación y DSO (días promedio en cancelar)
                $stHist = $pdo->query("
                    SELECT
                        COALESCE(SUM(`principal_usd`), 0) AS hist_principal,
                        COALESCE(SUM(`total_paid_usd` + `discount_usd`), 0) AS hist_settled,
                        AVG(CASE WHEN `status` = 'paid' AND COALESCE(`paid_at`, `last_payment_at`, 0) > `issued_at` THEN (COALESCE(`paid_at`, `last_payment_at`) - `issued_at`) / 86400000.0 END) AS avg_days_to_pay,
                        COUNT(CASE WHEN `status` = 'paid' THEN 1 END) AS paid_accounts_cnt
                    FROM `credit_accounts`
                    WHERE `status` != 'cancelled' {$bFilterSql}
                ")->fetch(PDO::FETCH_ASSOC) ?: [];
                $histPrincipal = floatval($stHist['hist_principal'] ?? 0);
                $histSettled = floatval($stHist['hist_settled'] ?? 0);
                $historicalRecoveryPct = $histPrincipal > 0 ? round(min(100.0, ($histSettled / $histPrincipal) * 100), 1) : 0.0;
                $paidAccountsCnt = intval($stHist['paid_accounts_cnt'] ?? 0);
                $avgCollectionDays = ($paidAccountsCnt > 0 && $stHist['avg_days_to_pay'] !== null)
                    ? round(max(0.0, floatval($stHist['avg_days_to_pay'])), 1)
                    : null;

                // Antigüedad de saldos (Aging), exposición cambiaria, modalidad y top deudores
                $openRows = $pdo->query("
                    SELECT ca.id, ca.code, ca.phone_canon10, ca.customer_phone, ca.customer_name,
                           ca.credit_type, ca.rate_policy, ca.principal_usd, ca.balance_usd,
                           ca.status, ca.issued_at, ca.due_at, ca.last_payment_at,
                           c.name AS reg_name, c.credit_limit
                    FROM `credit_accounts` ca
                    LEFT JOIN `customers` c ON RIGHT(REPLACE(REPLACE(REPLACE(c.phone, '+', ''), ' ', ''), '-', ''), 10) = ca.phone_canon10
                    WHERE ca.status IN ('active', 'partial', 'overdue')
                      AND ca.balance_usd > 0.009
                      {$bFilterSqlCa}
                ")->fetchAll(PDO::FETCH_ASSOC);

                $agingDef = [
                    'current'  => ['id' => 'current',  'label' => 'Al día / Por vencer', 'count' => 0, 'amountUsd' => 0.0],
                    'd1_15'    => ['id' => 'd1_15',    'label' => '1 a 15 días',         'count' => 0, 'amountUsd' => 0.0],
                    'd16_30'   => ['id' => 'd16_30',   'label' => '16 a 30 días',        'count' => 0, 'amountUsd' => 0.0],
                    'd31_60'   => ['id' => 'd31_60',   'label' => '31 a 60 días',        'count' => 0, 'amountUsd' => 0.0],
                    'd60_plus' => ['id' => 'd60_plus', 'label' => 'Más de 60 días',      'count' => 0, 'amountUsd' => 0.0],
                ];
                $policyMap = [
                    'bcv'      => ['policy' => 'bcv',      'label' => 'Dólar BCV',   'count' => 0, 'balanceUsd' => 0.0],
                    'euro_bcv' => ['policy' => 'euro_bcv', 'label' => 'Euro BCV',    'count' => 0, 'balanceUsd' => 0.0],
                    'paralelo' => ['policy' => 'paralelo', 'label' => 'Binance P2P', 'count' => 0, 'balanceUsd' => 0.0],
                ];
                $typeMap = [
                    'open_account' => ['type' => 'open_account', 'label' => 'Cuenta abierta', 'count' => 0, 'balanceUsd' => 0.0],
                    'installments' => ['type' => 'installments', 'label' => 'En cuotas',      'count' => 0, 'balanceUsd' => 0.0],
                    'layaway'      => ['type' => 'layaway',      'label' => 'Apartado',       'count' => 0, 'balanceUsd' => 0.0],
                ];

                $receivableBalanceUsd = 0.0;
                $overdueBalanceUsd = 0.0;
                $openAccountsCount = 0;
                $overdueCount = 0;
                $debtorAgg = [];

                foreach ($openRows as $ca) {
                    $bal = floatval($ca['balance_usd'] ?? 0);
                    if ($bal <= 0.009) continue;
                    $openAccountsCount++;
                    $receivableBalanceUsd += $bal;

                    $dueAt = !empty($ca['due_at']) ? intval($ca['due_at']) : 0;
                    $daysOverdue = ($dueAt > 0 && $nowMs > $dueAt) ? max(1, intval(ceil(($nowMs - $dueAt) / 86400000))) : 0;
                    if ($daysOverdue === 0 && (($ca['status'] ?? '') === 'overdue')) {
                        $daysOverdue = 1;
                    }

                    if ($daysOverdue > 0) {
                        $overdueCount++;
                        $overdueBalanceUsd += $bal;
                    }

                    if ($daysOverdue <= 0) {
                        $bId = 'current';
                    } elseif ($daysOverdue <= 15) {
                        $bId = 'd1_15';
                    } elseif ($daysOverdue <= 30) {
                        $bId = 'd16_30';
                    } elseif ($daysOverdue <= 60) {
                        $bId = 'd31_60';
                    } else {
                        $bId = 'd60_plus';
                    }
                    $agingDef[$bId]['count']++;
                    $agingDef[$bId]['amountUsd'] += $bal;

                    $rp = (string)($ca['rate_policy'] ?: 'bcv');
                    if (!isset($policyMap[$rp])) $rp = 'bcv';
                    $policyMap[$rp]['count']++;
                    $policyMap[$rp]['balanceUsd'] += $bal;

                    $ct = (string)($ca['credit_type'] ?: 'open_account');
                    if (!isset($typeMap[$ct])) $ct = 'open_account';
                    $typeMap[$ct]['count']++;
                    $typeMap[$ct]['balanceUsd'] += $bal;

                    $c10 = (string)($ca['phone_canon10'] ?: $ca['customer_phone']);
                    if (!isset($debtorAgg[$c10])) {
                        $lim = ($ca['credit_limit'] !== null && floatval($ca['credit_limit']) > 0)
                            ? round(floatval($ca['credit_limit']), 2)
                            : null;
                        $debtorAgg[$c10] = [
                            'phone'          => (string)($ca['customer_phone'] ?: $c10),
                            'name'           => trim((string)($ca['reg_name'] ?: $ca['customer_name'] ?: 'Cliente')),
                            'balanceUsd'     => 0.0,
                            'overdueUsd'     => 0.0,
                            'openAccounts'   => 0,
                            'maxDaysOverdue' => 0,
                            'lastPaymentAt'  => null,
                            'creditLimit'    => $lim,
                            'utilizationPct' => null,
                        ];
                    }
                    $debtorAgg[$c10]['balanceUsd'] += $bal;
                    if ($daysOverdue > 0) {
                        $debtorAgg[$c10]['overdueUsd'] += $bal;
                        if ($daysOverdue > $debtorAgg[$c10]['maxDaysOverdue']) {
                            $debtorAgg[$c10]['maxDaysOverdue'] = $daysOverdue;
                        }
                    }
                    $debtorAgg[$c10]['openAccounts']++;
                    $lp = !empty($ca['last_payment_at']) ? intval($ca['last_payment_at']) : 0;
                    if ($lp > 0 && ($debtorAgg[$c10]['lastPaymentAt'] === null || $lp > $debtorAgg[$c10]['lastPaymentAt'])) {
                        $debtorAgg[$c10]['lastPaymentAt'] = $lp;
                    }
                }

                $receivableBalanceUsd = round($receivableBalanceUsd, 2);
                $overdueBalanceUsd = round($overdueBalanceUsd, 2);
                $defaultRatePct = $receivableBalanceUsd > 0 ? round(($overdueBalanceUsd / $receivableBalanceUsd) * 100, 1) : 0.0;

                $par15Usd = round($agingDef['d16_30']['amountUsd'] + $agingDef['d31_60']['amountUsd'] + $agingDef['d60_plus']['amountUsd'], 2);
                $par15Pct = $receivableBalanceUsd > 0 ? round(($par15Usd / $receivableBalanceUsd) * 100, 1) : 0.0;

                $agingOut = [];
                foreach ($agingDef as $ab) {
                    $amtAb = round($ab['amountUsd'], 2);
                    $agingOut[] = [
                        'id'        => $ab['id'],
                        'label'     => $ab['label'],
                        'count'     => $ab['count'],
                        'amountUsd' => $amtAb,
                        'sharePct'  => $receivableBalanceUsd > 0 ? round(($amtAb / $receivableBalanceUsd) * 100, 1) : 0.0,
                    ];
                }

                $byPolicyOut = [];
                foreach ($policyMap as $pmItem) {
                    $bVal = round($pmItem['balanceUsd'], 2);
                    $byPolicyOut[] = [
                        'policy'     => $pmItem['policy'],
                        'label'      => $pmItem['label'],
                        'count'      => $pmItem['count'],
                        'balanceUsd' => $bVal,
                        'sharePct'   => $receivableBalanceUsd > 0 ? round(($bVal / $receivableBalanceUsd) * 100, 1) : 0.0,
                    ];
                }

                $byTypeOut = [];
                foreach ($typeMap as $tmItem) {
                    $bVal = round($tmItem['balanceUsd'], 2);
                    $byTypeOut[] = [
                        'type'       => $tmItem['type'],
                        'label'      => $tmItem['label'],
                        'count'      => $tmItem['count'],
                        'balanceUsd' => $bVal,
                        'sharePct'   => $receivableBalanceUsd > 0 ? round(($bVal / $receivableBalanceUsd) * 100, 1) : 0.0,
                    ];
                }

                foreach ($debtorAgg as &$dbRow) {
                    $dbRow['balanceUsd'] = round($dbRow['balanceUsd'], 2);
                    $dbRow['overdueUsd'] = round($dbRow['overdueUsd'], 2);
                    if ($dbRow['creditLimit'] !== null && $dbRow['creditLimit'] > 0) {
                        $dbRow['utilizationPct'] = round(($dbRow['balanceUsd'] / $dbRow['creditLimit']) * 100, 1);
                    }
                }
                unset($dbRow);
                $topDebtors = array_values($debtorAgg);
                usort($topDebtors, function ($a, $b) {
                    if (abs($a['overdueUsd'] - $b['overdueUsd']) > 0.009) {
                        return $b['overdueUsd'] <=> $a['overdueUsd'];
                    }
                    return $b['balanceUsd'] <=> $a['balanceUsd'];
                });
                $topDebtors = array_slice($topDebtors, 0, 12);

                $walletTotalUsd = round(floatval($pdo->query("SELECT COALESCE(SUM(`wallet_balance_usd`), 0) FROM `customers`")->fetchColumn() ?: 0), 2);

                // Insights automáticos de cartera
                if ($overdueBalanceUsd > 0 && $defaultRatePct >= 20) {
                    $insights[] = [
                        'type'     => 'danger',
                        'category' => 'credit',
                        'title'    => "Mora en cartera ({$defaultRatePct}%)",
                        'detail'   => "Hay $" . number_format($overdueBalanceUsd, 2) . " vencidos en {$overdueCount} cuenta(s). Revisa la pestaña Cobranza para priorizar gestión."
                    ];
                }
                if ($creditSharePct >= 40 && $creditOriginatedUsd >= 50) {
                    $insights[] = [
                        'type'     => 'warning',
                        'category' => 'credit',
                        'title'    => "Ventas a crédito representan {$creditSharePct}% del período",
                        'detail'   => "Se financiaron $" . number_format($creditOriginatedUsd, 2) . " frente a $" . number_format($cashAtSaleUsd, 2) . " cobrados al contado. Vigila el flujo de reposición."
                    ];
                }
                if ($collectionsUsd > $creditOriginatedUsd && $collectionsUsd >= 20) {
                    $insights[] = [
                        'type'     => 'positive',
                        'category' => 'credit',
                        'title'    => "Recuperación neta positiva en cartera",
                        'detail'   => "Se cobraron $" . number_format($collectionsUsd, 2) . " en abonos frente a $" . number_format($creditOriginatedUsd, 2) . " fiados nuevos en el período."
                    ];
                }

                $treasuryOut = [
                    'billedRevenue'         => $billedRevenue,
                    'cashAtSaleUsd'         => $cashAtSaleUsd,
                    'creditOriginatedUsd'   => $creditOriginatedUsd,
                    'creditOriginatedCount' => $creditOriginatedCount,
                    'collectionsUsd'        => $collectionsUsd,
                    'collectionsCount'      => $collectionsCount,
                    'earlyDiscountsUsd'     => $earlyDiscountsUsd,
                    'reversalsUsd'          => $reversalsUsd,
                    'realCashFlowUsd'       => $realCashFlowUsd,
                    'creditSharePct'        => $creditSharePct,
                    'historicalRecoveryPct' => $historicalRecoveryPct,
                    'avgCollectionDays'     => $avgCollectionDays,
                    'receivableBalanceUsd'  => $receivableBalanceUsd,
                    'overdueBalanceUsd'     => $overdueBalanceUsd,
                    'openAccountsCount'     => $openAccountsCount,
                    'overdueCount'          => $overdueCount,
                    'defaultRatePct'        => $defaultRatePct,
                    'par15Usd'              => $par15Usd,
                    'par15Pct'              => $par15Pct,
                    'walletTotalUsd'        => $walletTotalUsd,
                    'collectionsCurrency'   => [
                        'usdDirectUsd'   => $usdDirectUsd,
                        'vesEquivUsd'    => $vesEquivUsd,
                        'vesNativeTotal' => $vesNativeTotal,
                    ],
                    'collectionsByMethod'   => $cleanMethods,
                    'agingBuckets'          => $agingOut,
                    'byRatePolicy'          => $byPolicyOut,
                    'byCreditType'          => $byTypeOut,
                    'creditTimeline'        => $creditBuckets,
                    'topDebtors'            => $topDebtors,
                ];
            }
        } catch (\Throwable $e) {
        }
    }

    $responseOut = [
        'meta' => [
            'source' => 'server',
            'range' => $range,
            'startDate' => $startDt->format('Y-m-d'),
            'endDate' => $endDt->format('Y-m-d'),
            'prevStartDate' => $prevStartDt->format('Y-m-d'),
            'prevEndDate' => $prevEndDt->format('Y-m-d'),
            'daysCount' => $daysCount,
            'branchId' => $effectiveBranchId,
            'ordersAnalyzed' => $totalOrdersPeriod,
            'generatedAt' => $nowMs
        ],
        'kpis' => [
            'grossSales' => $curSum['grossSales'],
            'discounts' => $curSum['discounts'],
            'discountRate' => $curSum['discountRate'],
            'revenue' => $curSum['revenue'],
            'prevRevenue' => $prevSum['revenue'],
            'revenueGrowth' => $revGrowth,
            'cogs' => $curSum['cogs'],
            'costCoveragePct' => $curSum['costCoveragePct'],
            'uncostedItemsCount' => $curSum['uncostedItemsCount'],
            'grossProfit' => $curSum['grossProfit'],
            'prevGrossProfit' => $prevSum['grossProfit'],
            'grossProfitGrowth' => araComputeGrowthPct($curSum['grossProfit'], $prevSum['grossProfit']),
            'grossMargin' => $curSum['grossMargin'],
            'prevGrossMargin' => $prevSum['grossMargin'],
            'commissions' => $curSum['commissions'],
            'operatingProfit' => $curSum['operatingProfit'],
            'prevOperatingProfit' => $prevSum['operatingProfit'],
            'operatingProfitGrowth' => araComputeGrowthPct($curSum['operatingProfit'], $prevSum['operatingProfit']),
            'operatingMargin' => $curSum['operatingMargin'],
            'completedOrders' => $curSum['orders'],
            'prevCompletedOrders' => $prevSum['orders'],
            'ordersGrowth' => araComputeGrowthPct($curSum['orders'], $prevSum['orders']),
            'pendingOrders' => $pendingOrders,
            'pendingAmount' => round($pendingAmount, 2),
            'cancelledOrders' => $cancelledOrders,
            'cancelledAmount' => round($cancelledAmount, 2),
            'totalOrders' => $totalOrdersPeriod,
            'completionRate' => $completionRate,
            'cancellationRate' => $cancellationRate,
            'avgTicket' => $curSum['aov'],
            'prevAvgTicket' => $prevSum['aov'],
            'avgTicketGrowth' => araComputeGrowthPct($curSum['aov'], $prevSum['aov']),
            'unitsSold' => $curSum['units'],
            'prevUnitsSold' => $prevSum['units'],
            'unitsGrowth' => araComputeGrowthPct($curSum['units'], $prevSum['units']),
            'unitsPerOrder' => $curSum['upt'],
            'dailyRunRate' => $dailyRunRate,
            'monthlyForecast' => $monthlyForecast,
            'daysRemainingInMonth' => $daysRemainingInMonth,
            'monthToDateRevenue' => round($monthToDateRevenue, 2)
        ],
        'timeSeries' => $seriesBuckets,
        'channels' => $channelsOut,
        'payments' => $paymentsOut,
        'categories' => $categoriesOut,
        'branches' => $branchesOut,
        'productsAbc' => array_slice($prodList, 0, 50),
        'abcSummary' => $abcSummary,
        'weekdayStats' => $weekdayOut,
        'heatmap' => $heatmapOut,
        'peakMoment' => $peakMoment,
        'coupons' => $couponsOut,
        'customers' => [
            'uniqueBuyers' => $uniqueBuyers,
            'totalRegisteredBuyers' => $custTotalCount,
            'newCustomers' => $newCustomers,
            'returningCustomers' => $returningCustomers,
            'newRevenue' => round($newRevenue, 2),
            'returningRevenue' => round($returningRevenue, 2),
            'repeatRate' => $repeatRate,
            'avgLtv' => $custTotalCount > 0 ? round($sumLifetimeSpent / $custTotalCount, 2) : 0.0,
            'avgOrdersPerCustomer' => $custTotalCount > 0 ? round($sumLifetimeOrders / $custTotalCount, 2) : 0.0,
            'top20RevenueShare' => $top20RevenueShare,
            'rfmSegments' => $rfmSegmentsOut,
            'topCustomers' => array_slice($enrichedCustomers, 0, 30),
            'atRiskCustomers' => array_slice($atRiskList, 0, 20)
        ],
        'bestSellerBanner' => $bestSellerBanner,
        'inventoryIntelligence' => [
            'gmroi' => $gmroi,
            'annualizedTurnover' => $annualizedTurnover,
            'criticalRestockCount' => $criticalRestockCount,
            'warningRestockCount' => $warningRestockCount,
            'totalInventoryCostValue' => round($totalInventoryCostValue, 2),
            'restockItems' => array_slice($restockItems, 0, 60)
        ],
        'insights' => array_slice($insights, 0, 6)
    ];
    if ($treasuryOut !== null) {
        $responseOut['treasury'] = $treasuryOut;
    }
    jsonResponse($responseOut);
}
?>
