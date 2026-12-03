
<?php
function handleAdjustStock($pdo, $input, $branchId)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Se requiere sesión activa para ajustar inventario.'], 401);
    }

    $p = $input;
    $targetBid = intval($p['targetBranchId'] ?? $branchId);
    if ($targetBid <= 0) $targetBid = 1;

    $targetProdId = strval($p['productId'] ?? '');
    if (empty($targetProdId)) {
        jsonResponse(['error' => 'ID de producto requerido'], 400);
    }

    // BLINDAJE DE INVENTARIO: Validar tipo de movimiento en lista blanca
    $allowedTypes = ['entry', 'exit', 'adjustment', 'sale', 'return', 'shrinkage', 'damage', 'transfer_in', 'transfer_out'];
    $reqType = strval($p['type'] ?? '');
    if (!in_array($reqType, $allowedTypes, true)) {
        jsonResponse(['error' => 'Tipo de movimiento de inventario inválido: ' . $reqType], 400);
    }

    $rawAmount = intval($p['amount'] ?? 0);
    if ($reqType !== 'adjustment' && $rawAmount <= 0) {
        jsonResponse(['error' => 'La cantidad debe ser mayor a cero.'], 400);
    }
    if ($reqType === 'adjustment' && $rawAmount < 0) {
        jsonResponse(['error' => 'El conteo físico no puede ser negativo.'], 400);
    }
    if (empty(trim(strval($p['reference'] ?? '')))) {
        jsonResponse(['error' => 'El motivo o referencia del ajuste/merma es obligatorio.'], 400);
    }

    // Consultar si se permite stock negativo en configuración
    $allowNegativeStock = false;
    try {
        $stmtSet = $pdo->prepare("SELECT setting_value FROM `settings` WHERE setting_key = 'allowNegativeStock' OR setting_key = 'allow_negative_stock' LIMIT 1");
        $stmtSet->execute();
        $val = $stmtSet->fetchColumn();
        if ($val !== false) {
            $allowNegativeStock = filter_var($val, FILTER_VALIDATE_BOOLEAN);
        }
    } catch (Exception $ignore) {}

    $pdo->beginTransaction();
    try {
        // Prevención de doble clic / reintentos duplicados (ventana de 8 segundos para el mismo producto, sede, tipo, monto y referencia)
        $recentCutoff = (time() - 8) * 1000;
        $dupStmt = $pdo->prepare("SELECT id, stock_after FROM `product_movements` WHERE product_id = ? AND branch_id = ? AND type = ? AND amount = ? AND reference LIKE ? AND date >= ? LIMIT 1");
        $dupStmt->execute([$targetProdId, $targetBid, $reqType, $rawAmount, strval($p['reference'] ?? '') . '%', $recentCutoff]);
        $dupRow = $dupStmt->fetch(PDO::FETCH_ASSOC);
        if ($dupRow && $reqType !== 'adjustment') { // el conteo físico es idempotente por naturaleza (fija un valor absoluto)
            $pdo->rollBack();
            jsonResponse(['status' => 'success', 'stock' => intval($dupRow['stock_after']), 'deduplicated' => true]);
        }

        $pdo->prepare("INSERT IGNORE INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, 0, ?)")
            ->execute([$targetProdId, $targetBid, time()]);

        $stmtCur = $pdo->prepare("SELECT `stock` FROM `inventory` WHERE `product_id` = ? AND `branch_id` = ? FOR UPDATE");
        $stmtCur->execute([$targetProdId, $targetBid]);
        $before = intval($stmtCur->fetchColumn() ?: 0);

        if ($reqType === 'adjustment') {
            // Ajuste por conteo físico directo: fija el stock exactamente a la cantidad contada
            $newStock = max(0, $rawAmount);
            $diff = $newStock - $before;

            $pdo->prepare("UPDATE `inventory` SET `stock` = ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ?")
                ->execute([$newStock, time(), $targetProdId, $targetBid]);

            $after = $newStock;
            $loggedAmount = abs($diff);
            $refStr = $p['reference'] . " (Conteo Físico: $before -> $newStock)";
            $movType = 'adjustment';
        } else {
            $isEntry = in_array($reqType, ['entry', 'transfer_in', 'return'], true);
            $mod = $isEntry ? $rawAmount : -$rawAmount;

            if (!$isEntry && !$allowNegativeStock && $before < $rawAmount) {
                throw new Exception("Stock insuficiente para registrar la salida/merma. Disponible: {$before}, Solicitado: {$rawAmount}");
            }

            $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` + ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ?")
                ->execute([$mod, time(), $targetProdId, $targetBid]);

            $after = $before + $mod;
            $loggedAmount = $rawAmount;
            $refStr = $p['reference'] . " (Stock: $before -> $after)";
            $movType = $reqType;
        }

        // --- SINCRONIZACIÓN ATÓMICA PADRE-VARIANTE ---
        $parentId = null;
        $parentVariants = null;

        // 1. Buscar si targetProdId es una variante dentro de algún producto padre
        $stmtVarSearch = $pdo->prepare("SELECT id, variants FROM `products` WHERE variants LIKE ? LIMIT 10");
        $stmtVarSearch->execute(['%' . $targetProdId . '%']);
        while ($pRow = $stmtVarSearch->fetch(PDO::FETCH_ASSOC)) {
            if (!empty($pRow['variants'])) {
                $vars = safeJsonDecode($pRow['variants']);
                if (is_array($vars)) {
                    foreach ($vars as $v) {
                        if (isset($v['id']) && strval($v['id']) === $targetProdId) {
                            $parentId = strval($pRow['id']);
                            $parentVariants = $vars;
                            break 2;
                        }
                    }
                }
            }
        }

        // 2. Si es una variante, recalcular la suma consolidada de todas las variantes del padre en esta sede
        if ($parentId && $parentId !== $targetProdId && !empty($parentVariants)) {
            $varIds = array_filter(array_column($parentVariants, 'id'));
            if (!empty($varIds)) {
                $placeholders = implode(',', array_fill(0, count($varIds), '?'));
                $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE branch_id = ? AND product_id IN ($placeholders)");
                $sumParams = array_merge([$targetBid], array_values($varIds));
                $sumStmt->execute($sumParams);
                $consolidatedStock = intval($sumStmt->fetchColumn() ?: 0);

                // Actualizar la fila del producto padre consolidado en inventory
                $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `stock` = VALUES(`stock`), `updated_at` = VALUES(`updated_at`)")
                    ->execute([$parentId, $targetBid, $consolidatedStock, time()]);
            }
        }

        // Registrar movimiento
        $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([generateUniqueId(), $targetProdId, $targetBid, $p['userId'] ?? 'system', $p['userName'] ?? 'Sistema', $movType, $loggedAmount, $after, $refStr, time() * 1000]);

        $pdo->commit();
        // Hooks asíncronos CRM: avisos de lista de espera (reposición) y alertas de merma al dueño
        try {
            require_once __DIR__ . '/crm_common.php';
            if (crmHasTables($pdo) && !crmIsTenantSuspended()) {
                $crmSt = crmGetSettings($pdo, false);
                if (($crmSt['crm_tier'] ?? 'off') !== 'off' && ($crmSt['mode'] ?? 'off') !== 'off') {
                    if ($after > 0 && (in_array($reqType, ['entry', 'transfer_in', 'return'], true) || ($reqType === 'adjustment' && isset($diff) && $diff > 0))) {
                        $bucket = intval(floor(time() / 60));
                        crmEnqueueJob(
                            $pdo,
                            'waitlist_notify',
                            [
                                'product_id' => $parentId ?: $targetProdId,
                                'variant_id' => $parentId ? $targetProdId : null,
                                'branch_id'  => $targetBid,
                                'stock'      => $after,
                            ],
                            2,
                            null,
                            "waitlist:{$targetProdId}:{$bucket}"
                        );
                    } elseif (in_array($reqType, ['shrinkage', 'damage'], true)) {
                        crmEnqueueJob(
                            $pdo,
                            'owner_report',
                            [
                                'kind'        => 'shrinkage',
                                'product_id'  => $targetProdId,
                                'branch_id'   => $targetBid,
                                'type'        => $reqType,
                                'amount'      => $loggedAmount,
                                'stock_after' => $after,
                                'reference'   => $refStr,
                                'user_name'   => $p['userName'] ?? ($authUser['name'] ?? 'Sistema'),
                            ],
                            1,
                            null,
                            null
                        );
                    } elseif (!empty($crmSt['owner_whatsapp']) && (in_array($reqType, ['exit', 'sale', 'transfer_out'], true) || ($reqType === 'adjustment' && isset($diff) && $diff < 0))) {
                        require_once __DIR__ . '/crm_notify.php';
                        $notifyCfg = crmGetNotifyConfig($pdo);
                        if (!empty($notifyCfg['low_stock_owner_alert'])) {
                            $checkProdId = $parentId ?: $targetProdId;
                            $stMin = $pdo->prepare("SELECT `title`, `code`, `track_stock`, `min_stock` FROM `products` WHERE `id` = ? LIMIT 1");
                            $stMin->execute([$checkProdId]);
                            $pMin = $stMin->fetch(PDO::FETCH_ASSOC);
                            if ($pMin && !empty($pMin['track_stock'])) {
                                $minLimit = max(0, intval($pMin['min_stock'] ?? 5));
                                $stockCheckVal = ($parentId && isset($consolidatedStock)) ? intval($consolidatedStock) : intval($after);
                                if ($stockCheckVal <= $minLimit) {
                                    crmEnqueueJob(
                                        $pdo,
                                        'owner_report',
                                        [
                                            'kind'          => 'low_stock',
                                            'product_id'    => $checkProdId,
                                            'product_title' => (string)$pMin['title'],
                                            'product_code'  => (string)($pMin['code'] ?? ''),
                                            'branch_id'     => $targetBid,
                                            'stock_after'   => $stockCheckVal,
                                            'min_stock'     => $minLimit,
                                            'reason'        => $refStr,
                                        ],
                                        2,
                                        null,
                                        "lowstk:{$checkProdId}:{$targetBid}:" . date('Y-m-d')
                                    );
                                }
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $crmInvErr) {
            error_log('[ARA CRM Inventory Hook] ' . $crmInvErr->getMessage());
        }

        jsonResponse(['status' => 'success', 'stock' => $after]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        jsonResponse(['error' => 'Error al ajustar stock: ' . $e->getMessage()], 500);
    }
}

function handleTransferStock($pdo, $input)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Se requiere sesión activa para transferir inventario.'], 401);
    }

    $p = $input;

    // Validaciones Básicas
    if ($p['amount'] <= 0) jsonResponse(['error' => 'Cantidad inválida'], 400);
    if ($p['fromBranchId'] == $p['toBranchId']) jsonResponse(['error' => 'La sede destino debe ser diferente'], 400);
    $originalParentId = strval($p['productId'] ?? '');

    // --- FIX: RESOLUCIÓN DE ID DE VARIANTE ---
    // El frontend envía el ID del Padre + Nombre de Variante.
    // Debemos encontrar el ID REAL de la variante para afectar el inventario correcto.
    if ((!empty($p['variantName']) || !empty($p['variantSku'])) && !empty($p['productId'])) {
        $stmtV = $pdo->prepare("SELECT variants FROM products WHERE id = ?");
        $stmtV->execute([$p['productId']]);
        $prodRow = $stmtV->fetch();

        if ($prodRow && !empty($prodRow['variants'])) {
            $vars = json_decode($prodRow['variants'], true);
            if (is_array($vars)) {
                foreach ($vars as $v) {
                    // Criterios de coincidencia: ID explícito (si viniera), SKU o Nombre/Opción
                    $match = false;
                    if (isset($p['variantId']) && $v['id'] == $p['variantId']) $match = true;
                    elseif (isset($p['variantSku']) && isset($v['sku']) && $v['sku'] == $p['variantSku']) $match = true;
                    elseif (isset($p['variantName']) && isset($v['name']) && $v['name'] == $p['variantName']) $match = true; // Legacy "name"
                    elseif (isset($p['variantName']) && isset($v['option']) && $v['option'] == $p['variantName']) $match = true; // New "option"

                    if ($match && isset($v['id'])) {
                        $p['productId'] = $v['id']; // <--- SWAP ID
                        break;
                    }
                }
            }
        }
    }

    $pdo->beginTransaction();
    try {
        // 1. Verificar Stock en Origen con Bloqueo de Fila
        $stmtCheck = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ? FOR UPDATE");
        $stmtCheck->execute([$p['productId'], $p['fromBranchId']]);
        $currentStock = $stmtCheck->fetchColumn();

        if ($currentStock === false) {
            $currentStock = 0;
        }

        if (intval($currentStock) < intval($p['amount'])) {
            throw new Exception("Stock insuficiente en la sede de origen. Disponible: " . ($currentStock ?: 0));
        }

        // 3. Descontar de Origen de forma atómica
        $normId = (string)$p['productId'];
        $updStmt = $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` - ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ? AND `stock` >= ?");
        $updStmt->execute([$p['amount'], time(), $normId, $p['fromBranchId'], $p['amount']]);

        if ($updStmt->rowCount() === 0) {
            throw new Exception("Error crítico: El stock de origen cambió concurrentemente durante el traspaso.");
        }

        // Si es una variante, recalcular el stock consolidado real del padre en la sede origen y destino
        $parentVarIds = [];
        if (!empty($originalParentId) && $originalParentId !== $normId) {
            $stmtPV = $pdo->prepare("SELECT variants FROM `products` WHERE id = ? LIMIT 1");
            $stmtPV->execute([$originalParentId]);
            $rawPV = $stmtPV->fetchColumn();
            if ($rawPV) {
                $arrPV = safeJsonDecode($rawPV);
                if (is_array($arrPV)) {
                    $parentVarIds = array_values(array_filter(array_column($arrPV, 'id')));
                }
            }
            if (!empty($parentVarIds)) {
                $ph = implode(',', array_fill(0, count($parentVarIds), '?'));
                $sumOriginStmt = $pdo->prepare("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE branch_id = ? AND product_id IN ($ph)");
                $sumOriginStmt->execute(array_merge([$p['fromBranchId']], $parentVarIds));
                $originParentSum = intval($sumOriginStmt->fetchColumn() ?: 0);
                $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `stock` = VALUES(`stock`), `updated_at` = VALUES(`updated_at`)")
                    ->execute([$originalParentId, $p['fromBranchId'], $originParentSum, time()]);
            } else {
                $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` - ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ?")
                    ->execute([$p['amount'], time(), $originalParentId, $p['fromBranchId']]);
            }
        }

        // 2. Construir Referencia Detallada (Incluyendo Variante)
        $variantInfo = "";
        if (!empty($p['variantSku']) && $p['variantSku'] !== $p['productId']) {
            $variantInfo = " [" . ($p['variantName'] ?? $p['variantSku']) . "]";
        }

        $stockAfterOrigin = $currentStock - $p['amount'];

        // 4. Registrar Movimiento Salida
        $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([generateUniqueId(), (string)$p['productId'], $p['fromBranchId'], $p['userId'], $p['userName'], 'transfer_out', $p['amount'], $stockAfterOrigin, "Traspaso a Sede #" . $p['toBranchId'] . $variantInfo, time() * 1000]);

        // 5. Sumar a Destino (Crear fila si no existe o incrementar)
        $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `stock` = `stock` + VALUES(`stock`), `updated_at` = VALUES(`updated_at`)")
            ->execute([(string)$p['productId'], $p['toBranchId'], $p['amount'], time()]);

        // Si es una variante, recalcular también el consolidado real del padre en la sede destino
        if (!empty($originalParentId) && $originalParentId !== $normId) {
            if (!empty($parentVarIds)) {
                $ph = implode(',', array_fill(0, count($parentVarIds), '?'));
                $sumDestStmt = $pdo->prepare("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE branch_id = ? AND product_id IN ($ph)");
                $sumDestStmt->execute(array_merge([$p['toBranchId']], $parentVarIds));
                $destParentSum = intval($sumDestStmt->fetchColumn() ?: 0);
                $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `stock` = VALUES(`stock`), `updated_at` = VALUES(`updated_at`)")
                    ->execute([(string)$originalParentId, $p['toBranchId'], $destParentSum, time()]);
            } else {
                $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `stock` = `stock` + VALUES(`stock`), `updated_at` = VALUES(`updated_at`)")
                    ->execute([(string)$originalParentId, $p['toBranchId'], $p['amount'], time()]);
            }
        }

        // Obtener stock final destino para el log
        $stmtDest = $pdo->prepare("SELECT `stock` FROM `inventory` WHERE `product_id` = ? AND `branch_id` = ?");
        $stmtDest->execute([(string)$p['productId'], $p['toBranchId']]);
        $stockAfterDest = $stmtDest->fetchColumn() ?: 0;

        // 6. Registrar Movimiento Entrada en Destino
        $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
            ->execute([generateUniqueId(), $p['productId'], $p['toBranchId'], $p['userId'], $p['userName'], 'transfer_in', $p['amount'], $stockAfterDest, "Recibido de Sede #" . $p['fromBranchId'] . $variantInfo, time() * 1000]);

        $pdo->commit();
        jsonResponse(['status' => 'success']);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonResponse(['error' => $e->getMessage()], 500);
    }
}

function handleGetMovements($pdo)
{
    // Parámetros de paginación
    $page = intval($_GET['page'] ?? 1);
    $limit = intval($_GET['limit'] ?? 50);
    $offset = ($page - 1) * $limit;
    
    // Parámetros de filtrado
    $productId = $_GET['product_id'] ?? '';
    $movementType = $_GET['type'] ?? '';
    $searchText = $_GET['search'] ?? '';
    $branchId = $_GET['branch_id'] ?? '';
    
    // Construir query con filtros
    $whereConditions = [];
    $params = [];
    
    if (!empty($branchId) && $branchId !== 'all') {
        $whereConditions[] = "m.branch_id = ?";
        $params[] = intval($branchId);
    }

    if (!empty($productId)) {
        // Buscar si el producto tiene variantes para incluir sus movimientos
        $stmtParent = $pdo->prepare("SELECT variants FROM `products` WHERE id = ?");
        $stmtParent->execute([$productId]);
        $rowParent = $stmtParent->fetch(PDO::FETCH_ASSOC);

        $idsToMatch = [strval($productId)];
        if ($rowParent && !empty($rowParent['variants'])) {
            $vars = safeJsonDecode($rowParent['variants']);
            if (is_array($vars)) {
                foreach ($vars as $v) {
                    if (!empty($v['id'])) {
                        $idsToMatch[] = strval($v['id']);
                    }
                }
            }
        }

        if (count($idsToMatch) === 1) {
            $whereConditions[] = "m.product_id = ?";
            $params[] = $idsToMatch[0];
        } else {
            $inQ = implode(',', array_fill(0, count($idsToMatch), '?'));
            $whereConditions[] = "m.product_id IN ($inQ)";
            foreach ($idsToMatch as $idm) {
                $params[] = $idm;
            }
        }
    }
    
    if (!empty($movementType) && $movementType !== 'all') {
        $whereConditions[] = "m.type = ?";
        $params[] = $movementType;
    }
    
    if (!empty($searchText)) {
        $searchParam = '%' . $searchText . '%';
        // Encontrar productos o variantes que coincidan por nombre, código o atributos de variante
        $stmtMatch = $pdo->prepare("SELECT id, variants FROM `products` WHERE title LIKE ? OR code LIKE ? OR variants LIKE ? LIMIT 50");
        $stmtMatch->execute([$searchParam, $searchParam, $searchParam]);
        $matchedIds = [];
        while ($mp = $stmtMatch->fetch(PDO::FETCH_ASSOC)) {
            $matchedIds[] = strval($mp['id']);
            if (!empty($mp['variants'])) {
                $vars = safeJsonDecode($mp['variants']);
                if (is_array($vars)) {
                    foreach ($vars as $v) {
                        if (!empty($v['id'])) {
                            $matchedIds[] = strval($v['id']);
                        }
                    }
                }
            }
        }

        if (!empty($matchedIds)) {
            $inIds = implode(',', array_fill(0, count($matchedIds), '?'));
            $whereConditions[] = "(m.reference LIKE ? OR m.user_name LIKE ? OR p.title LIKE ? OR p.code LIKE ? OR m.product_id IN ($inIds))";
            $params[] = $searchParam;
            $params[] = $searchParam;
            $params[] = $searchParam;
            $params[] = $searchParam;
            foreach ($matchedIds as $mid) {
                $params[] = $mid;
            }
        } else {
            $whereConditions[] = "(m.reference LIKE ? OR m.user_name LIKE ? OR p.title LIKE ? OR p.code LIKE ?)";
            $params[] = $searchParam;
            $params[] = $searchParam;
            $params[] = $searchParam;
            $params[] = $searchParam;
        }
    }
    
    $whereClause = !empty($whereConditions) ? 'WHERE ' . implode(' AND ', $whereConditions) : '';
    
    // Query para contar total de registros (para paginación)
    $countSql = "SELECT COUNT(*) as total FROM `product_movements` m LEFT JOIN `products` p ON m.product_id = p.id $whereClause";
    $countStmt = $pdo->prepare($countSql);
    $countStmt->execute($params);
    $totalRecords = intval($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    
    // Query principal con paginación y alias camelCase para frontend
    $sql = "SELECT m.*, m.user_name as `userName`, m.branch_id as `branchId`, p.title as `product_title`, p.code as `product_code` 
            FROM `product_movements` m 
            LEFT JOIN `products` p ON m.product_id = p.id 
            $whereClause 
            ORDER BY m.date DESC 
            LIMIT ? OFFSET ?";
    
    $stmt = $pdo->prepare($sql);
    
    // Bindear parámetros de filtros
    $paramIndex = 1;
    foreach ($params as $param) {
        $stmt->bindValue($paramIndex++, $param);
    }
    
    // Bindear LIMIT y OFFSET como enteros
    $stmt->bindValue($paramIndex++, $limit, PDO::PARAM_INT);
    $stmt->bindValue($paramIndex, $offset, PDO::PARAM_INT);
    
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // POST-PROCESSING: Resolver títulos y detalles específicos de variantes
    $parentCache = [];
    foreach ($rows as &$r) {
        $pId = strval($r['product_id']);
        
        // Si no trajo título del JOIN directo, o si p.id != product_id (es una variante)
        if (empty($r['product_title'])) {
            if (!isset($parentCache[$pId])) {
                $stmtV = $pdo->prepare("SELECT id, title, code, variants FROM `products` WHERE variants LIKE ? LIMIT 1");
                $stmtV->execute(['%' . $pId . '%']);
                $parentCache[$pId] = $stmtV->fetch(PDO::FETCH_ASSOC) ?: false;
            }
            $parent = $parentCache[$pId];

            if ($parent) {
                $r['product_title'] = $parent['title'];
                $r['product_code'] = $parent['code'] ?: 'S/C';
                $r['parent_id'] = $parent['id'];

                if (!empty($parent['variants'])) {
                    $vars = safeJsonDecode($parent['variants']);
                    if (is_array($vars)) {
                        foreach ($vars as $v) {
                            if (isset($v['id']) && strval($v['id']) === $pId) {
                                $r['variant_id'] = $v['id'];
                                if (!empty($v['sku'])) {
                                    $r['product_code'] = $v['sku'];
                                }
                                if (!empty($v['selections']) && is_array($v['selections'])) {
                                    $selParts = [];
                                    foreach ($v['selections'] as $k => $val) {
                                        $selParts[] = "$k: $val";
                                    }
                                    $r['variant_details'] = implode(' / ', $selParts);
                                } elseif (!empty($v['name'])) {
                                    $r['variant_details'] = $v['name'];
                                }
                                break;
                            }
                        }
                    }
                }
            } else {
                $r['product_title'] = "Producto o Variante Eliminada";
                $r['product_code'] = "S/C";
            }
        }
    }

    jsonResponse([
        'movements' => $rows,
        'pagination' => [
            'page' => $page,
            'limit' => $limit,
            'total' => $totalRecords,
            'totalPages' => max(1, (int)ceil($totalRecords / $limit))
        ]
    ]);
}

function handleStockBreakdown($pdo)
{
    $pid = strval($_GET['product_id'] ?? '');
    if (empty($pid)) {
        jsonResponse([]);
    }

    // Comprobar si es un producto padre con variantes en la base de datos
    $stmtP = $pdo->prepare("SELECT variants FROM `products` WHERE id = ?");
    $stmtP->execute([$pid]);
    $rowP = $stmtP->fetch(PDO::FETCH_ASSOC);

    $idsToMatch = [$pid];
    if ($rowP && !empty($rowP['variants'])) {
        $vars = safeJsonDecode($rowP['variants']);
        if (!empty($vars)) {
            $varIds = array_column($vars, 'id');
            if (!empty($varIds)) {
                $idsToMatch = $varIds;
            }
        }
    }

    $placeholders = implode(',', array_fill(0, count($idsToMatch), '?'));
    $sql = "SELECT b.id as `branchId`, b.name as `branchName`, COALESCE(SUM(i.stock), 0) as `stock` 
            FROM `branches` b 
            LEFT JOIN `inventory` i ON b.id = i.branch_id AND i.product_id IN ($placeholders) 
            WHERE b.is_active = 1 
            GROUP BY b.id, b.name 
            ORDER BY b.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($idsToMatch);
    jsonResponse($stmt->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * AUDITORÍA DE SALUD DE INVENTARIO (Diagnóstico Senior):
 * 1. Detecta órdenes completadas donde stock_deducted = 0 (y desglosa exactamente qué productos y cuántas unidades no se descontaron).
 * 2. Detecta padres con variantes cuyo stock consolidado en `inventory` no coincide con la suma de sus variantes.
 * 3. Permite reparar automáticamente el stock consolidado de los padres sin alterar las variantes.
 */
function handleGetInventoryAudit($pdo, $branchId)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado.'], 401);
    }

    // 1. Órdenes completadas sin descuento de stock (stock_deducted = 0)
    $sqlOrders = "SELECT id, branch_id, customer_name, total, delivery_method, seller_name, `date`, items 
                  FROM `orders` 
                  WHERE `status` = 'completed' AND `stock_deducted` = 0 
                  ORDER BY `date` DESC LIMIT 200";
    $stmtOrd = $pdo->query($sqlOrders);
    $undeductedOrders = [];
    $affectedProductsMap = [];

    while ($ord = $stmtOrd->fetch(PDO::FETCH_ASSOC)) {
        $items = safeJsonDecode($ord['items'] ?? '[]');
        $parsedItems = [];
        if (is_array($items)) {
            foreach ($items as $it) {
                $pid = strval($it['productId'] ?? '');
                if (empty($pid) || str_starts_with($pid, 'manual-') || str_starts_with($pid, 'custom')) continue;
                $vid = !empty($it['variantId']) ? strval($it['variantId']) : '';
                $targetId = $vid !== '' ? $vid : $pid;
                $qty = max(1, intval($it['quantity'] ?? 1));
                $title = $it['productTitle'] ?? $pid;
                $sku = $it['variantSku'] ?? '';
                $bid = intval($ord['branch_id'] ?: 1);

                $parsedItems[] = [
                    'productId' => $pid,
                    'variantId' => $vid,
                    'targetId' => $targetId,
                    'title' => $title,
                    'sku' => $sku,
                    'quantity' => $qty
                ];

                $key = $targetId . '_' . $bid;
                if (!isset($affectedProductsMap[$key])) {
                    $affectedProductsMap[$key] = [
                        'targetId' => $targetId,
                        'productId' => $pid,
                        'variantId' => $vid,
                        'branchId' => $bid,
                        'title' => $title,
                        'sku' => $sku,
                        'undeductedUnits' => 0,
                        'orderIds' => []
                    ];
                }
                $affectedProductsMap[$key]['undeductedUnits'] += $qty;
                $affectedProductsMap[$key]['orderIds'][] = $ord['id'];
            }
        }

        $undeductedOrders[] = [
            'id' => $ord['id'],
            'branchId' => intval($ord['branch_id'] ?: 1),
            'customerName' => $ord['customer_name'],
            'total' => floatval($ord['total']),
            'deliveryMethod' => $ord['delivery_method'],
            'sellerName' => $ord['seller_name'],
            'date' => intval($ord['date']),
            'items' => $parsedItems
        ];
    }

    // Enriquecer con el stock actual en BD para cada producto afectado
    $stmtStk = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ?");
    foreach ($affectedProductsMap as &$ap) {
        $stmtStk->execute([$ap['targetId'], $ap['branchId']]);
        $cur = $stmtStk->fetchColumn();
        $ap['currentStockInDb'] = $cur !== false ? intval($cur) : 0;
    }
    unset($ap);

    // 2. Verificar y auto-sincronizar coherencia Padre = Suma de Variantes en sedes activas
    $parentMismatchesFixed = 0;
    // La auditoría es de SOLO LECTURA por defecto; la reparación requiere ?repair=1 y rol admin/master
    $doRepair = (($_GET['repair'] ?? '') === '1') && in_array($authUser['role'] ?? '', ['admin', 'master'], true);
    $branchesActive = $pdo->query("SELECT id FROM `branches` WHERE is_active = 1")->fetchAll(PDO::FETCH_COLUMN);
    if (!empty($branchesActive)) {
        $prodsWithVars = $pdo->query("SELECT id, variants FROM `products` WHERE variants IS NOT NULL AND variants != '' AND variants != '[]'")->fetchAll(PDO::FETCH_ASSOC);
        $upsertParentStmt = $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `stock` = VALUES(`stock`), `updated_at` = VALUES(`updated_at`)");

        foreach ($prodsWithVars as $pwv) {
            $vars = safeJsonDecode($pwv['variants']);
            if (!is_array($vars) || empty($vars)) continue;
            $vIds = array_values(array_filter(array_column($vars, 'id')));
            if (empty($vIds)) continue;

            $ph = implode(',', array_fill(0, count($vIds), '?'));
            $sumVarStmt = $pdo->prepare("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE branch_id = ? AND product_id IN ($ph)");

            foreach ($branchesActive as $bid) {
                $bid = intval($bid);
                $sumVarStmt->execute(array_merge([$bid], $vIds));
                $realVarSum = intval($sumVarStmt->fetchColumn() ?: 0);

                $stmtStk->execute([$pwv['id'], $bid]);
                $parentCur = $stmtStk->fetchColumn();
                if ($parentCur === false || intval($parentCur) !== $realVarSum) {
                    if ($doRepair) { $upsertParentStmt->execute([$pwv['id'], $bid, $realVarSum, time()]); }
                    $parentMismatchesFixed++;
                }
            }
        }
    }

    jsonResponse([
        'undeductedOrdersCount' => count($undeductedOrders),
        'undeductedOrders' => $undeductedOrders,
        'affectedProducts' => array_values($affectedProductsMap),
        'parentMismatchesFixed' => $parentMismatchesFixed,
        'parentRepaired' => $doRepair
    ]);
}

/**
 * Permite marcar una orden histórica (o varias) con stock_deducted = 1 una vez que el administrador
 * ya verificó y ajustó el conteo físico en tienda, sin volver a restar stock doblemente.
 */
function handleAcknowledgeAuditOrder($pdo, $input)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado.'], 401);
    }

    $orderIds = [];
    if (!in_array($authUser['role'] ?? '', ['admin', 'master'], true)) {
        jsonResponse(['error' => 'Solo un administrador puede conciliar pedidos de auditoría.'], 403);
    }
    if (!empty($input['orderIds']) && is_array($input['orderIds'])) {
        $orderIds = array_values(array_filter(array_map('strval', $input['orderIds'])));
    } elseif (!empty($input['orderId'])) {
        $orderIds = [strval($input['orderId'])];
    }

    if (empty($orderIds)) {
        jsonResponse(['error' => 'ID de orden requerido'], 400);
    }

    $ph = implode(',', array_fill(0, count($orderIds), '?'));
    $stmt = $pdo->prepare("UPDATE `orders` SET `stock_deducted` = 1 WHERE `status` = 'completed' AND `stock_deducted` = 0 AND `id` IN ($ph)");
    $stmt->execute($orderIds);
    $updated = $stmt->rowCount();

    jsonResponse(['status' => 'success', 'acknowledged' => $updated]);
}
?>