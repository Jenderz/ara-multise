
<?php
if (!function_exists('recalcParentVariantStock')) {
    function recalcParentVariantStock($pdo, $parentId, $branchId)
    {
        $parentId = strval($parentId);
        $branchId = intval($branchId);
        if ($parentId === '' || $branchId <= 0) return null;

        $stmtP = $pdo->prepare("SELECT variants FROM `products` WHERE id = ? LIMIT 1");
        $stmtP->execute([$parentId]);
        $rawVars = $stmtP->fetchColumn();
        if (!$rawVars) return null;

        $vars = safeJsonDecode($rawVars);
        if (!is_array($vars) || empty($vars)) return null;

        $varIds = array_values(array_filter(array_map(function ($v) {
            return isset($v['id']) ? strval($v['id']) : '';
        }, $vars)));

        if (empty($varIds)) return null;

        $placeholders = implode(',', array_fill(0, count($varIds), '?'));
        $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE branch_id = ? AND product_id IN ($placeholders)");
        $sumStmt->execute(array_merge([$branchId], $varIds));
        $consolidated = intval($sumStmt->fetchColumn() ?: 0);

        $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `stock` = VALUES(`stock`), `updated_at` = VALUES(`updated_at`)")
            ->execute([$parentId, $branchId, $consolidated, time()]);

        return $consolidated;
    }
}

function handleSaveProduct($pdo, $input, $branchId)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Se requiere sesión activa.'], 401);
    }
    $role = $authUser['role'] ?? '';
    $perms = is_array($authUser['permissions'] ?? null) ? $authUser['permissions'] : [];
    if ($role !== 'admin' && $role !== 'master' && !in_array('products_manage', $perms) && !in_array('all', $perms)) {
        jsonResponse(['error' => 'No autorizado para gestionar productos.'], 403);
    }

    $p = $input;
    $prevStock = 0;
    $prevSalePrice = 0;
    $isNew = true;

    $pdo->beginTransaction();
    try {
        // Verificar stock y oferta anterior (Padre)
        if (!empty($p['id'])) {
            $stmtCheck = $pdo->prepare("SELECT i.stock, pr.sale_price FROM products pr LEFT JOIN inventory i ON (pr.id = i.product_id AND i.branch_id = ?) WHERE pr.id = ? FOR UPDATE");
            $stmtCheck->execute([$branchId, $p['id']]);
            $res = $stmtCheck->fetch(PDO::FETCH_ASSOC);
            if ($res) {
                $prevStock = (int)($res['stock'] ?? 0);
                $prevSalePrice = floatval($res['sale_price'] ?? 0);
                $isNew = false;
            }
        }

        // Detectar y limpiar registros de variantes eliminadas en la base de datos
        if (!empty($p['id'])) {
            try {
                $stmtPrevVar = $pdo->prepare("SELECT `variants` FROM `products` WHERE `id` = ? LIMIT 1");
                $stmtPrevVar->execute([$p['id']]);
                $rawPrevVar = $stmtPrevVar->fetchColumn();
                if ($rawPrevVar) {
                    $prevList = safeJsonDecode($rawPrevVar);
                    if (is_array($prevList) && !empty($prevList)) {
                        $prevIds = [];
                        foreach ($prevList as $pv) {
                            if (!empty($pv['id'])) $prevIds[] = (string)$pv['id'];
                        }
                        $currentIds = [];
                        if (!empty($p['variants']) && is_array($p['variants'])) {
                            foreach ($p['variants'] as $cv) {
                                if (!empty($cv['id'])) $currentIds[] = (string)$cv['id'];
                            }
                        }
                        $deletedIds = array_diff($prevIds, $currentIds);
                        if (!empty($deletedIds)) {
                            $inQ = implode(',', array_fill(0, count($deletedIds), '?'));
                            $pdo->prepare("DELETE FROM `inventory` WHERE `product_id` IN ($inQ)")->execute(array_values($deletedIds));
                            // NOTA AUDITORÍA: No eliminar product_movements para preservar el Kardex histórico inmutable.
                        }
                    }
                }
            } catch (\Throwable $e) {}
        }

        // Sanitizar coherencia: si no hay variantes activas, variant_options debe ser []
        $cleanVariants = (!empty($p['variants']) && is_array($p['variants'])) ? array_values($p['variants']) : [];
        $cleanVariantOptions = (!empty($cleanVariants) && !empty($p['variantOptions']) && is_array($p['variantOptions'])) ? array_values($p['variantOptions']) : [];

        // IMPORTANTE (Fase 1.4): Dejar de persistir stock y branchStock dentro del JSON variants de products.
        // El JSON guarda metadata de variantes; la tabla inventory guarda las cantidades.
        $variantsForJson = array_map(function ($v) {
            unset($v['stock'], $v['branchStock']);
            return $v;
        }, $cleanVariants);

        // 1. Guardar Datos Maestros del Producto
        $stmt = $pdo->prepare("INSERT INTO `products` 
            (id, code, title, description, cost, price, sale_price, images, category, extra_categories, is_visible, is_featured, variant_options, variants, created_at, track_stock, min_stock, barcode_ean, pricing_type, metal_type, weight_gram, making_cost, making_cost_type) 
            VALUES (:id, :code, :title, :description, :cost, :price, :sale_price, :images, :category, :extra_categories, :is_visible, :is_featured, :variant_options, :variants, :created_at, :track_stock, :min_stock, :barcode_ean, :pricing_type, :metal_type, :weight_gram, :making_cost, :making_cost_type) 
            ON DUPLICATE KEY UPDATE 
            code=VALUES(code), title=VALUES(title), description=VALUES(description), cost=VALUES(cost), price=VALUES(price), sale_price=VALUES(sale_price), 
            images=VALUES(images), category=VALUES(category), extra_categories=VALUES(extra_categories), is_visible=VALUES(is_visible), is_featured=VALUES(is_featured), 
            variant_options=VALUES(variant_options), variants=VALUES(variants), track_stock=VALUES(track_stock), min_stock=VALUES(min_stock), barcode_ean=VALUES(barcode_ean),
            pricing_type=VALUES(pricing_type), metal_type=VALUES(metal_type), weight_gram=VALUES(weight_gram), making_cost=VALUES(making_cost), making_cost_type=VALUES(making_cost_type)");

        $stmt->execute([
            ':id'               => $p['id'],
            ':code'             => $p['code'] ?? '',
            ':title'            => $p['title'] ?? '',
            ':description'      => $p['description'] ?? '',
            ':cost'             => floatval($p['cost'] ?? 0),
            ':price'            => floatval($p['price'] ?? 0),
            ':sale_price'       => floatval($p['salePrice'] ?? 0),
            ':images'           => safeJsonEncode($p['images'] ?? []),
            ':category'         => $p['category'] ?? 'General',
            ':extra_categories' => safeJsonEncode(
                array_values(array_filter(
                    array_map('strval', $p['extraCategories'] ?? []),
                    fn($c) => $c !== ''
                ))
            ),
            ':is_visible'       => ($p['isVisible'] ?? true) ? 1 : 0,
            ':is_featured'      => ($p['isFeatured'] ?? false) ? 1 : 0,
            ':variant_options'  => safeJsonEncode($cleanVariantOptions),
            ':variants'         => safeJsonEncode($variantsForJson),
            ':created_at'       => time() * 1000, // FORCE SERVER TIME
            ':track_stock'      => ($p['trackStock'] ?? true) ? 1 : 0,
            ':min_stock'        => intval($p['minStock'] ?? 5),
            ':barcode_ean'      => $p['barcodeEan'] ?? ($p['barcode_ean'] ?? ''),
            ':pricing_type'     => $p['pricingType'] ?? ($p['pricing_type'] ?? 'fixed'),
            ':metal_type'       => !empty($p['metalType']) ? $p['metalType'] : (!empty($p['metal_type']) ? $p['metal_type'] : null),
            ':weight_gram'      => floatval($p['weightGram'] ?? ($p['weight_gram'] ?? 0)),
            ':making_cost'      => floatval($p['makingCost'] ?? ($p['making_cost'] ?? 0)),
            ':making_cost_type' => $p['makingCostType'] ?? ($p['making_cost_type'] ?? 'fixed')
        ]);

        // 2. Gestión de Inventario MULTISEDE (PADRE y VARIANTES)
        // Fase 1.1: En vista Global (branchId <= 0) NO se toca inventario predeterminado en sede 1.
        $effectiveBranchId = $branchId > 0 ? $branchId : 0;
        $hasVariants = !empty($cleanVariants);

        // Bloqueo optimista si se envió expectedStock (aplica tanto a simples como a variantes mediante expectedVariantStocks)
        $hasExpectedStock = array_key_exists('expectedStock', $p);
        $expectedStockVal = $hasExpectedStock ? intval($p['expectedStock']) : null;
        $expectedVariantStocks = (!empty($p['expectedVariantStocks']) && (is_array($p['expectedVariantStocks']) || is_object($p['expectedVariantStocks'])))
            ? (array)$p['expectedVariantStocks']
            : [];

        if ($effectiveBranchId > 0 && $hasExpectedStock && !$isNew && !$hasVariants) {
            $newStockReq = max(0, intval($p['stock'] ?? 0));
            // Solo bloquear si el usuario realmente intentó cambiar el stock respecto a lo que vio al abrir
            if ($newStockReq !== $expectedStockVal) {
                $stmtCheckCur = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ? FOR UPDATE");
                $stmtCheckCur->execute([$p['id'], $effectiveBranchId]);
                $currentDbStock = $stmtCheckCur->fetchColumn();
                if ($currentDbStock !== false && intval($currentDbStock) !== $expectedStockVal) {
                    throw new Exception("El stock de este producto cambió en el servidor (actual: {$currentDbStock}, esperado: {$expectedStockVal}). Recarga antes de guardar.", 409);
                }
            }
        }

        // Si es producto nuevo, se inserta el stock inicial.
        // Si es producto existente, NO se sobrescribe el stock de las filas existentes sin expectedStock explícito.
        $insertInitialStmt = $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE stock = stock");
        $overwriteStmt = $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE stock = VALUES(stock), updated_at = VALUES(updated_at)");

        if ($hasVariants) {
            $parentBranchSums = [];

            foreach ($cleanVariants as $variant) {
                if (empty($variant['id'])) continue;
                $vId = (string)$variant['id'];

                if (!empty($variant['branchStock']) && (is_array($variant['branchStock']) || is_object($variant['branchStock']))) {
                    foreach ((array)$variant['branchStock'] as $bId => $bStock) {
                        $bId = intval($bId);
                        if ($bId <= 0) continue;
                        $stkVal = max(0, intval($bStock));
                        $vLabel = '';
                        if (!empty($variant['selections']) && is_array($variant['selections'])) {
                            $vLabel = ' (' . implode(' / ', $variant['selections']) . ')';
                        } elseif (!empty($variant['name'])) {
                            $vLabel = ' (' . $variant['name'] . ')';
                        }

                        if ($isNew) {
                            $overwriteStmt->execute([$vId, $bId, $stkVal, time()]);
                            if ($stkVal > 0) {
                                $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
                                    ->execute([generateUniqueId(), $vId, $bId, $p['userId'] ?? 'system', $p['userName'] ?? 'Creador', 'entry', $stkVal, $stkVal, 'Stock Inicial Variante' . $vLabel, time() * 1000]);
                            }
                        } else {
                            $stmtCheckVar = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ? FOR UPDATE");
                            $stmtCheckVar->execute([$vId, $bId]);
                            $cVarStk = $stmtCheckVar->fetchColumn();
                            if ($cVarStk === false) {
                                $overwriteStmt->execute([$vId, $bId, $stkVal, time()]);
                                if ($stkVal > 0) {
                                    $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
                                        ->execute([generateUniqueId(), $vId, $bId, $p['userId'] ?? 'system', $p['userName'] ?? 'Editor', 'entry', $stkVal, $stkVal, 'Stock Inicial Variante' . $vLabel, time() * 1000]);
                                }
                            } else if (array_key_exists($vId, $expectedVariantStocks) && intval($expectedVariantStocks[$vId]) !== $stkVal) {
                                if (intval($cVarStk) !== intval($expectedVariantStocks[$vId])) {
                                    throw new Exception("El stock de la variante{$vLabel} cambió por una venta o ajuste mientras editabas (actual: {$cVarStk}, esperado: {$expectedVariantStocks[$vId]}). Recarga antes de guardar.", 409);
                                }
                                $overwriteStmt->execute([$vId, $bId, $stkVal, time()]);
                                $diff = $stkVal - intval($cVarStk);
                                if ($diff !== 0) {
                                    $mType = $diff > 0 ? 'entry' : 'exit';
                                    $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
                                        ->execute([generateUniqueId(), $vId, $bId, $p['userId'] ?? 'system', $p['userName'] ?? 'Editor', $mType, abs($diff), $stkVal, 'Ajuste Directo Variante' . $vLabel, time() * 1000]);
                                }
                            }
                        }
                    }
                } else if ($effectiveBranchId > 0) {
                    $vStock = max(0, intval($variant['stock'] ?? 0));
                    $vLabel = '';
                    if (!empty($variant['selections']) && is_array($variant['selections'])) {
                        $vLabel = ' (' . implode(' / ', $variant['selections']) . ')';
                    } elseif (!empty($variant['name'])) {
                        $vLabel = ' (' . $variant['name'] . ')';
                    }

                    if ($isNew) {
                        $overwriteStmt->execute([$vId, $effectiveBranchId, $vStock, time()]);
                        if ($vStock > 0) {
                            $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
                                ->execute([generateUniqueId(), $vId, $effectiveBranchId, $p['userId'] ?? 'system', $p['userName'] ?? 'Creador', 'entry', $vStock, $vStock, 'Stock Inicial Variante' . $vLabel, time() * 1000]);
                        }
                    } else {
                        $stmtCheckVar = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ? FOR UPDATE");
                        $stmtCheckVar->execute([$vId, $effectiveBranchId]);
                        $cVarStk = $stmtCheckVar->fetchColumn();
                        if ($cVarStk === false) {
                            $overwriteStmt->execute([$vId, $effectiveBranchId, $vStock, time()]);
                            if ($vStock > 0) {
                                $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
                                    ->execute([generateUniqueId(), $vId, $effectiveBranchId, $p['userId'] ?? 'system', $p['userName'] ?? 'Editor', 'entry', $vStock, $vStock, 'Stock Inicial Variante' . $vLabel, time() * 1000]);
                            }
                        } else if (array_key_exists($vId, $expectedVariantStocks) && intval($expectedVariantStocks[$vId]) !== $vStock) {
                            if (intval($cVarStk) !== intval($expectedVariantStocks[$vId])) {
                                throw new Exception("El stock de la variante{$vLabel} cambió por una venta o ajuste mientras editabas (actual: {$cVarStk}, esperado: {$expectedVariantStocks[$vId]}). Recarga antes de guardar.", 409);
                            }
                            $overwriteStmt->execute([$vId, $effectiveBranchId, $vStock, time()]);
                            $diff = $vStock - intval($cVarStk);
                            if ($diff !== 0) {
                                $mType = $diff > 0 ? 'entry' : 'exit';
                                $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
                                    ->execute([generateUniqueId(), $vId, $effectiveBranchId, $p['userId'] ?? 'system', $p['userName'] ?? 'Editor', $mType, abs($diff), $vStock, 'Ajuste Directo Variante' . $vLabel, time() * 1000]);
                            }
                        }
                    }
                }
            }

            // Sincronizar stock consolidado del producto padre en sedes activas calculando SUM de variantes reales
            if ($effectiveBranchId > 0) {
                $varIds = array_filter(array_column($cleanVariants, 'id'));
                if (!empty($varIds)) {
                    $placeholders = implode(',', array_fill(0, count($varIds), '?'));
                    $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE branch_id = ? AND product_id IN ($placeholders)");
                    $sumStmt->execute(array_merge([$effectiveBranchId], $varIds));
                    $realSum = intval($sumStmt->fetchColumn() ?: 0);
                    $overwriteStmt->execute([$p['id'], $effectiveBranchId, $realSum, time()]);
                }
            }
        } else {
            // Producto simple sin variantes
            if (!empty($p['branchStock']) && (is_array($p['branchStock']) || is_object($p['branchStock']))) {
                foreach ((array)$p['branchStock'] as $bId => $bStock) {
                    $bId = intval($bId);
                    if ($bId <= 0) continue;
                    $stkVal = max(0, intval($bStock));
                    if ($isNew) {
                        $overwriteStmt->execute([$p['id'], $bId, $stkVal, time()]);
                    } else if ($hasExpectedStock && $stkVal !== $expectedStockVal) {
                        $overwriteStmt->execute([$p['id'], $bId, $stkVal, time()]);
                    } else {
                        $insertInitialStmt->execute([$p['id'], $bId, $stkVal, time()]);
                    }
                }
            } else if ($effectiveBranchId > 0) {
                $newStockParent = max(0, intval($p['stock'] ?? 0));
                if ($isNew) {
                    $overwriteStmt->execute([$p['id'], $effectiveBranchId, $newStockParent, time()]);
                } else if ($hasExpectedStock && $newStockParent !== $expectedStockVal) {
                    // El usuario sí cambió el stock en el formulario y ya pasó el bloqueo optimista
                    $overwriteStmt->execute([$p['id'], $effectiveBranchId, $newStockParent, time()]);
                } else {
                    // No cambió el stock (o no envió expectedStock): asegurar que exista la fila pero NO pisar el stock actual
                    $insertInitialStmt->execute([$p['id'], $effectiveBranchId, $newStockParent, time()]);
                }
            }
        }

        // Auditoría para la sede efectiva
        if ($effectiveBranchId > 0) {
            $stmtAfterCheck = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ?");
            $stmtAfterCheck->execute([$p['id'], $effectiveBranchId]);
            $currentParentStock = intval($stmtAfterCheck->fetchColumn() ?: 0);

            if ($currentParentStock !== $prevStock) {
                $diff = $currentParentStock - $prevStock;
                $type = $diff > 0 ? 'entry' : 'exit';
                $userId = $p['userId'] ?? 'system';
                $userName = $p['userName'] ?? ($isNew ? 'Creador' : 'Editor');
                $ref = $isNew ? "Stock Inicial" : "Ajuste Manual";

                $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)")
                    ->execute([generateUniqueId(), $p['id'], $effectiveBranchId, $userId, $userName, $type, abs($diff), $currentParentStock, $ref, time() * 1000]);
            }
        }

        $pdo->commit();

        // Disparo de Web Push automático si el producto entra en oferta
        $currentSalePrice = floatval($p['salePrice'] ?? 0);
        $currentPrice = floatval($p['price'] ?? 0);
        $isVisible = ($p['isVisible'] ?? true);

        if ($isVisible && $currentSalePrice > 0 && $currentSalePrice < $currentPrice && abs($currentSalePrice - $prevSalePrice) > 0.01) {
            try {
                require_once __DIR__ . '/push_sender.php';
                $pushBranchId = $effectiveBranchId > 0 ? $effectiveBranchId : null;
                WebPushSender::notifyNewOffer($pdo, $p['title'] ?? 'Producto en Oferta', $currentSalePrice, $currentPrice, $p['id'], $pushBranchId);
            } catch (Exception $e) {
                error_log("[WebPush Offer Error] " . $e->getMessage());
            }
        }

        jsonResponse(['status' => 'success']);
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $code = ($e->getCode() === 409) ? 409 : 500;
        jsonResponse(['error' => $e->getMessage()], $code);
    }
}

function handleBulkUpdatePrices($pdo, $input)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Se requiere sesión activa.'], 401);
    }
    $role = $authUser['role'] ?? '';
    $perms = is_array($authUser['permissions'] ?? null) ? $authUser['permissions'] : [];
    if ($role !== 'admin' && $role !== 'master' && !in_array('products_manage', $perms) && !in_array('all', $perms)) {
        jsonResponse(['error' => 'No autorizado para modificar precios.'], 403);
    }

    $updates = $input['updates'] ?? $input;
    if (!is_array($updates)) {
        jsonResponse(['error' => 'Lista de actualizaciones requerida'], 400);
    }

    $pdo->beginTransaction();
    try {
        $stmtSel = $pdo->prepare("SELECT id, variants FROM `products` WHERE id = ? FOR UPDATE");
        $stmtUpd = $pdo->prepare("UPDATE `products` SET price = :price, sale_price = :sale_price, variants = :variants WHERE id = :id");

        $updatedCount = 0;
        foreach ($updates as $u) {
            $pId = strval($u['id'] ?? '');
            if (empty($pId)) continue;

            $stmtSel->execute([$pId]);
            $existing = $stmtSel->fetch(PDO::FETCH_ASSOC);
            if (!$existing) continue;

            $newPrice = floatval($u['price'] ?? 0);
            $newSalePrice = floatval($u['salePrice'] ?? ($u['sale_price'] ?? 0));

            $existingVariants = safeJsonDecode($existing['variants']);
            if (is_array($existingVariants) && !empty($existingVariants) && !empty($u['variants']) && is_array($u['variants'])) {
                $variantMap = [];
                foreach ($u['variants'] as $uv) {
                    if (!empty($uv['id'])) {
                        $variantMap[strval($uv['id'])] = $uv;
                    }
                }

                foreach ($existingVariants as &$ev) {
                    $evId = strval($ev['id'] ?? '');
                    if (isset($variantMap[$evId])) {
                        if (isset($variantMap[$evId]['price'])) {
                            $ev['price'] = floatval($variantMap[$evId]['price']);
                        }
                        if (isset($variantMap[$evId]['salePrice']) || isset($variantMap[$evId]['sale_price'])) {
                            $ev['salePrice'] = floatval($variantMap[$evId]['salePrice'] ?? $variantMap[$evId]['sale_price']);
                        }
                    }
                }
                unset($ev);
            }

            $stmtUpd->execute([
                ':price'      => $newPrice,
                ':sale_price' => $newSalePrice,
                ':variants'   => safeJsonEncode($existingVariants),
                ':id'         => $pId
            ]);
            $updatedCount++;
        }

        $pdo->commit();
        jsonResponse(['status' => 'success', 'updated' => $updatedCount]);
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonResponse(['error' => 'Error al actualizar precios: ' . $e->getMessage()], 500);
    }
}

function handleSaveOrder($pdo, $input, $branchId)
{
    $o = $input;
    $itemsJson = safeJsonEncode($o['items'] ?? []);

    $pdo->beginTransaction();
    try {
        // 1. Verificar orden existente y su estado de stock previo con bloqueo de fila
        $stmtCheck = $pdo->prepare("SELECT status, items, stock_deducted, branch_id, date, credit_account_id, payment_status, cash_paid_usd, credit_amount_usd FROM `orders` WHERE id = ? FOR UPDATE");
        $stmtCheck->execute([strval($o['id'])]);
        $existingOrder = $stmtCheck->fetch(PDO::FETCH_ASSOC);

        // Identificar si la orden proviene del Staff autenticado (POS/Admin) o de un cliente web público
        $authUser = getAuthUser($pdo);
        $isStaff = ($authUser && in_array($authUser['role'] ?? '', ['admin', 'master', 'seller', 'cashier']));

        // LÓGICA DE ASIGNACIÓN DE SEDE INTELIGENTE (por prioridad):
        // P1: pickup/pos con sede explícita → siempre usar esa sede
        // P2: Orden ya existente (edición) → preservar sede original
        // P3: branchId directo enviado desde el frontend → usarlo directamente
        // P4: Delivery Web sin sede → búsqueda inteligente entre sedes activas
        $activeBranchId = intval($o['branchId'] ?? ($o['branch_id'] ?? 0));
        $deliveryMethod = $o['deliveryMethod'] ?? ($o['delivery_method'] ?? 'pos');
        $pickupBranch = intval($o['pickupBranchId'] ?? ($o['pickup_branch_id'] ?? 0));

        if (($deliveryMethod === 'pickup' || $deliveryMethod === 'pos') && $pickupBranch > 0) {
            // P1: Retiro en tienda con sede seleccionada explícitamente
            $activeBranchId = $pickupBranch;

            // Si es un cliente web solicitando retiro en tienda, validar que dicha sede tenga existencias reales
            if (!$isStaff && $deliveryMethod === 'pickup') {
                $itemsArrCheck = safeJsonDecode($itemsJson);
                if (is_array($itemsArrCheck)) {
                    foreach ($itemsArrCheck as $it) {
                        if (!empty($it['productId']) && !str_starts_with($it['productId'], 'manual-') && !str_starts_with($it['productId'], 'custom')) {
                            $tId = !empty($it['variantId']) ? strval($it['variantId']) : strval($it['productId']);
                            $reqQty = max(1, intval($it['quantity'] ?? 1));

                            $pCheck = $pdo->prepare("SELECT track_stock, title FROM `products` WHERE `id` = ? OR variants LIKE ? LIMIT 1");
                            $pCheck->execute([$tId, '%' . $tId . '%']);
                            $pRow = $pCheck->fetch(PDO::FETCH_ASSOC);
                            $tracks = $pRow ? (bool)($pRow['track_stock'] ?? 1) : true;

                            if ($tracks) {
                                $stkCheck = $pdo->prepare("SELECT `stock` FROM `inventory` WHERE `product_id` = ? AND `branch_id` = ?");
                                $stkCheck->execute([$tId, $pickupBranch]);
                                $curAvail = intval($stkCheck->fetchColumn() ?: 0);
                                if ($curAvail < $reqQty) {
                                    $pName = $it['productTitle'] ?? ($pRow['title'] ?? 'el producto seleccionado');
                                    throw new Exception("Lo sentimos, no hay existencias disponibles de '{$pName}' en la sede seleccionada para retiro en tienda.");
                                }
                            }
                        }
                    }
                }
            }
        } elseif ($activeBranchId > 0) {
            // P3: Sede enviada directamente por el frontend (POS, staff, etc.) — ya está asignada
        } elseif ($existingOrder && !empty($existingOrder['branch_id']) && intval($existingOrder['branch_id']) > 0) {
            // P2: Preservar sede original de la orden si ya existe en BD
            $activeBranchId = intval($existingOrder['branch_id']);
        } else {
            // P4: Asignación Inteligente de Sede para Pedidos Web / Delivery (activeBranchId == 0):
            // Buscar la primera sede activa que cuente con existencias suficientes para todos los ítems
            $itemsArrForBranch = safeJsonDecode($itemsJson);
            $requiredItems = [];
            if (is_array($itemsArrForBranch)) {
                foreach ($itemsArrForBranch as $it) {
                    if (!empty($it['productId']) && !str_starts_with($it['productId'], 'manual-') && !str_starts_with($it['productId'], 'custom')) {
                        $tId = !empty($it['variantId']) ? strval($it['variantId']) : strval($it['productId']);
                        $requiredItems[$tId] = ($requiredItems[$tId] ?? 0) + intval($it['quantity'] ?? 1);
                    }
                }
            }

            $activeBranchList = $pdo->query("SELECT id FROM `branches` WHERE is_active = 1 ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
            $selectedCandidate = 0;

            if (!empty($requiredItems) && !empty($activeBranchList)) {
                foreach ($activeBranchList as $candidateBid) {
                    $candidateBid = intval($candidateBid);
                    $hasAllStock = true;

                    foreach ($requiredItems as $itemProdId => $reqQty) {
                        $stkCheckStmt = $pdo->prepare("SELECT `stock` FROM `inventory` WHERE `product_id` = ? AND `branch_id` = ?");
                        $stkCheckStmt->execute([$itemProdId, $candidateBid]);
                        $avail = $stkCheckStmt->fetchColumn();
                        if ($avail === false || intval($avail) < $reqQty) {
                            $hasAllStock = false;
                            break;
                        }
                    }

                    if ($hasAllStock) {
                        $selectedCandidate = $candidateBid;
                        break;
                    }
                }
            }

            if ($selectedCandidate > 0) {
                $activeBranchId = $selectedCandidate;
            } else {
                // Si ninguna sede individual cuenta con todo el pedido para delivery web, verificar si los productos están totalmente agotados
                if (!$isStaff && !empty($requiredItems)) {
                    foreach ($requiredItems as $itemProdId => $reqQty) {
                        $checkParentStmt = $pdo->prepare("SELECT track_stock, title FROM `products` WHERE `id` = ? OR variants LIKE ? LIMIT 1");
                        $checkParentStmt->execute([$itemProdId, '%' . $itemProdId . '%']);
                        $pRow = $checkParentStmt->fetch(PDO::FETCH_ASSOC);
                        $trackStock = $pRow ? (bool)($pRow['track_stock'] ?? 1) : true;
                        if ($trackStock) {
                            $branchIdsSafe = array_map('intval', $activeBranchList ?: [1]);
                            $inClause = implode(',', $branchIdsSafe);
                            $sumStockStmt = $pdo->query("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE `product_id` = " . $pdo->quote($itemProdId) . " AND `branch_id` IN ({$inClause})");
                            $totalAvailable = intval($sumStockStmt ? $sumStockStmt->fetchColumn() : 0);

                            if ($totalAvailable < $reqQty) {
                                $title = $pRow['title'] ?? "el producto solicitado";
                                throw new Exception("Lo sentimos, '{$title}' no cuenta con existencias suficientes en nuestras sedes (Disponible: {$totalAvailable}, Solicitado: {$reqQty}).");
                            }
                        }
                    }
                }

                // Fallback: sede del header o primera sede activa disponible
                $activeBranchId = intval($branchId > 0 ? $branchId : ($activeBranchList[0] ?? 1));
            }
        }

        $newStatus = $o['status'] ?? 'pending';
        $oldStatus = $existingOrder ? $existingOrder['status'] : null;
        $isDeducted = $existingOrder ? intval($existingOrder['stock_deducted'] ?? 0) : 0;
        $oldBranchId = $existingOrder ? intval($existingOrder['branch_id'] ?: $activeBranchId) : $activeBranchId;

        // 1.1 VALIDACIÓN DE PRECIOS DEL SERVIDOR (PROTECCIÓN CONTRA MANIPULACIÓN DE TOTALES)
        $itemsArr = safeJsonDecode($itemsJson);

        if (!$isStaff && !empty($itemsArr)) {
            $expectedSubtotal = 0;
            $stmtProdPrice = $pdo->prepare("SELECT price, sale_price, variants FROM `products` WHERE id = ?");

            foreach ($itemsArr as $item) {
                $pid = strval($item['productId'] ?? '');
                if (empty($pid) || str_starts_with($pid, 'manual-') || str_starts_with($pid, 'custom')) {
                    throw new Exception("Ítems personalizados no autorizados en pedidos web.");
                }

                $stmtProdPrice->execute([$pid]);
                $pRow = $stmtProdPrice->fetch(PDO::FETCH_ASSOC);
                if (!$pRow) {
                    throw new Exception("Producto no encontrado en el catálogo oficial: " . ($item['productTitle'] ?? $pid));
                }

                $officialPrice = floatval($pRow['price'] ?? 0);
                if (floatval($pRow['sale_price'] ?? 0) > 0 && floatval($pRow['sale_price']) < $officialPrice) {
                    $officialPrice = floatval($pRow['sale_price']);
                }

                if (!empty($item['variantId']) && !empty($pRow['variants'])) {
                    $variants = safeJsonDecode($pRow['variants']);
                    foreach ($variants as $v) {
                        if (isset($v['id']) && strval($v['id']) === strval($item['variantId']) && isset($v['price']) && floatval($v['price']) > 0) {
                            $officialPrice = floatval($v['price']);
                            if (isset($v['salePrice']) && floatval($v['salePrice']) > 0 && floatval($v['salePrice']) < $officialPrice) {
                                $officialPrice = floatval($v['salePrice']);
                            }
                            break;
                        }
                    }
                }

                $qty = max(1, intval($item['quantity'] ?? 1));
                $expectedSubtotal += ($officialPrice * $qty);
            }

            // Validar descuento si se envió
            $expectedDiscount = 0;
            $clientDiscount = floatval($o['discount'] ?? 0);
            if ($clientDiscount > 0) {
                $couponCode = strtoupper(trim(preg_replace('/\s+/', '', strval($o['couponCode'] ?? ($o['coupon'] ?? '')))));
                if (!empty($couponCode)) {
                    $stmtCoup = $pdo->prepare("SELECT discount_type, value, active FROM `coupons` WHERE code = ? AND active = 1");
                    $stmtCoup->execute([$couponCode]);
                    $coup = $stmtCoup->fetch(PDO::FETCH_ASSOC);
                    if ($coup) {
                        if ($coup['discount_type'] === 'fixed') {
                            $expectedDiscount = min($expectedSubtotal, floatval($coup['value']));
                        } else {
                            $expectedDiscount = min($expectedSubtotal, ($expectedSubtotal * (floatval($coup['value']) / 100)));
                        }
                    }
                }
            }

            $expectedTotal = max(0, $expectedSubtotal - $expectedDiscount);
            $clientTotal = floatval($o['total'] ?? 0);

            // Tolerancia de 0.15 para diferencias menores de redondeo de centavos
            if (abs($clientTotal - $expectedTotal) > 0.15) {
                throw new Exception("Discrepancia en el total de la orden. Total calculado: $" . number_format($expectedTotal, 2) . ", recibido: $" . number_format($clientTotal, 2));
            }
        }

        $ensureRowForOrder = $pdo->prepare("INSERT IGNORE INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, 0, ?)");
        $stockRestore = $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` + ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ?");
        $movementInsert = $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)");
        $stockFetch = $pdo->prepare("SELECT `stock` FROM `inventory` WHERE `product_id` = ? AND `branch_id` = ?");
        $trackStmt = $pdo->prepare("SELECT track_stock, title FROM `products` WHERE `id` = ?");
        $stockAfterMap = [];

        // Soporte de configuración para permitir stock negativo (sobregiro en POS)
        $allowNegativeStock = false;
        try {
            $stmtSet = $pdo->prepare("SELECT setting_value FROM `settings` WHERE setting_key = 'allowNegativeStock' OR setting_key = 'allow_negative_stock' LIMIT 1");
            $stmtSet->execute();
            $val = $stmtSet->fetchColumn();
            if ($val !== false) {
                $allowNegativeStock = filter_var($val, FILTER_VALIDATE_BOOLEAN);
            }
        } catch (Exception $ignore) {}

        // 2. RESTAURAR STOCK AL CANCELAR O VOLVER A PENDIENTE (Solo si fue descontado previamente)
        $branchToRestore = (!empty($existingOrder['branch_id']) && intval($existingOrder['branch_id']) > 0) ? intval($existingOrder['branch_id']) : $activeBranchId;

        if ($isDeducted === 1 && ($newStatus === 'cancelled' || $newStatus === 'pending')) {
            $itemsArr = safeJsonDecode($existingOrder['items']);
            foreach ($itemsArr as $item) {
                if (!empty($item['productId']) && !str_starts_with($item['productId'], 'manual-') && !str_starts_with($item['productId'], 'custom')) {
                    $qty = intval($item['quantity'] ?? 1);
                    $prodId = $item['productId'];
                    $targetId = !empty($item['variantId']) ? $item['variantId'] : $prodId;

                    $ensureRowForOrder->execute([$targetId, $branchToRestore, time()]);
                    $stockRestore->execute([$qty, time(), $targetId, $branchToRestore]);
                    if ($targetId !== $prodId) {
                        recalcParentVariantStock($pdo, $prodId, $branchToRestore);
                    }

                    $stockFetch->execute([$targetId, $branchToRestore]);
                    $currentStock = $stockFetch->fetchColumn() ?: 0;

                    $vDetail = '';
                    if (!empty($item['selectedOptions']) && is_array($item['selectedOptions'])) {
                        $vDetail = ' (' . implode(' / ', $item['selectedOptions']) . ')';
                    } elseif (!empty($item['variantSku'])) {
                        $vDetail = " ({$item['variantSku']})";
                    }

                    $refAction = $newStatus === 'cancelled' ? 'Anulación' : 'Retorno a Pendiente';
                    $movementInsert->execute([generateUniqueId(), $targetId, $branchToRestore, $o['sellerId'] ?? 'system', $o['sellerName'] ?? 'POS', 'entry', $qty, intval($currentStock), "$refAction Venta #" . $o['id'] . $vDetail, time() * 1000]);
                }
            }
            $isDeducted = 0;
        }

        // 3. AJUSTAR STOCK AL EDITAR PEDIDO YA DESCONTADO (O TRASLADO DE SEDE)
        $oldItemsJson = $existingOrder ? $existingOrder['items'] : '[]';
        $itemsChanged = ($oldItemsJson !== $itemsJson);
        $branchChanged = ($oldBranchId !== $activeBranchId);

        if ($isDeducted === 1 && $oldStatus === 'completed' && $newStatus === 'completed' && ($itemsChanged || $branchChanged)) {
            // A. Revertir items anteriores usando la sede de la orden original
            $itemsArrOld = safeJsonDecode($oldItemsJson);
            foreach ($itemsArrOld as $item) {
                if (!empty($item['productId']) && !str_starts_with($item['productId'], 'manual-') && !str_starts_with($item['productId'], 'custom')) {
                    $qty = intval($item['quantity'] ?? 1);
                    $prodId = $item['productId'];
                    $targetId = !empty($item['variantId']) ? $item['variantId'] : $prodId;

                    $ensureRowForOrder->execute([$targetId, $oldBranchId, time()]);
                    $stockRestore->execute([$qty, time(), $targetId, $oldBranchId]);
                    if ($targetId !== $prodId) {
                        recalcParentVariantStock($pdo, $prodId, $oldBranchId);
                    }

                    $stockFetch->execute([$targetId, $oldBranchId]);
                    $currentStock = $stockFetch->fetchColumn() ?: 0;

                    $vDetail = '';
                    if (!empty($item['selectedOptions']) && is_array($item['selectedOptions'])) {
                        $vDetail = ' (' . implode(' / ', $item['selectedOptions']) . ')';
                    } elseif (!empty($item['variantSku'])) {
                        $vDetail = " ({$item['variantSku']})";
                    }

                    $refReason = $branchChanged ? "Reversión por Cambio de Sede (#{$oldBranchId} -> #{$activeBranchId})" : "Reversión por Edición";
                    $movementInsert->execute([generateUniqueId(), $targetId, $oldBranchId, $o['sellerId'] ?? 'system', $o['sellerName'] ?? 'POS', 'entry', $qty, intval($currentStock), "$refReason Venta #" . $o['id'] . $vDetail, time() * 1000]);
                }
            }

            // B. Descontar nuevos items con chequeo atómico en la nueva sede
            $itemsArrNew = safeJsonDecode($itemsJson);
            $ensureRowStmt = $pdo->prepare("INSERT IGNORE INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, 0, ?)");
            $stockUpdateAtomic = $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` - ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ? AND `stock` >= ?");
            $stockUpdateNoLimit = $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` - ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ?");

            foreach ($itemsArrNew as $item) {
                if (!empty($item['productId']) && !str_starts_with($item['productId'], 'manual-') && !str_starts_with($item['productId'], 'custom')) {
                    $qty = intval($item['quantity'] ?? 1);
                    $prodId = $item['productId'];
                    $targetId = !empty($item['variantId']) ? $item['variantId'] : $prodId;

                    $trackStmt->execute([$prodId]);
                    $pData = $trackStmt->fetch(PDO::FETCH_ASSOC);
                    $trackStock = $pData ? (bool)($pData['track_stock'] ?? 1) : true;
                    $title = $item['productTitle'] ?? ($pData['title'] ?? $prodId);

                    if ($trackStock) {
                        if ($allowNegativeStock) {
                            $ensureRowStmt->execute([$targetId, $activeBranchId, time()]);
                            $stockUpdateNoLimit->execute([$qty, time(), $targetId, $activeBranchId]);
                        } else {
                            $stockUpdateAtomic->execute([$qty, time(), $targetId, $activeBranchId, $qty]);
                            if ($stockUpdateAtomic->rowCount() === 0) {
                                throw new Exception("Stock insuficiente para '{$title}' en la edición.");
                            }
                        }
                        if ($targetId !== $prodId) {
                            recalcParentVariantStock($pdo, $prodId, $activeBranchId);
                        }
                    } else {
                        $ensureRowStmt->execute([$targetId, $activeBranchId, time()]);
                        $stockUpdateNoLimit->execute([$qty, time(), $targetId, $activeBranchId]);
                        if ($targetId !== $prodId) {
                            recalcParentVariantStock($pdo, $prodId, $activeBranchId);
                        }
                    }

                    $stockFetch->execute([$targetId, $activeBranchId]);
                    $currentStock = $stockFetch->fetchColumn() ?: 0;

                    $vDetail = '';
                    if (!empty($item['selectedOptions']) && is_array($item['selectedOptions'])) {
                        $vDetail = ' (' . implode(' / ', $item['selectedOptions']) . ')';
                    } elseif (!empty($item['variantSku'])) {
                        $vDetail = " ({$item['variantSku']})";
                    }

                    $movementInsert->execute([generateUniqueId(), $targetId, $activeBranchId, $o['sellerId'] ?? 'system', $o['sellerName'] ?? 'POS', 'sale', $qty, intval($currentStock), "Re-Descuento Edición Venta #" . $o['id'] . $vDetail, time() * 1000]);
                }
            }
            $o['processStock'] = false;
        }

        // 4. DESCONTAR STOCK EN COMPLETADO NUEVO O TRANSICIÓN A COMPLETED
        // HOTFIX inventario: el servidor decide el descuento, NO la bandera `processStock` del cliente.
        // Se descuenta siempre que la orden TRANSITE a 'completed' (nueva, pendiente o reactivada) y aún no esté descontada.
        // Las órdenes ya 'completed' con stock_deducted=0 (legado) NO se re-descuentan al editarlas,
        // para evitar doble descuento sobre stock que ya fue corregido con conteos físicos.
        $shouldProcessStock = ($oldStatus !== 'completed');

        if ($isDeducted === 0 && $newStatus === 'completed' && $shouldProcessStock) {
            $itemsArr = safeJsonDecode($itemsJson);
            $checkStmt = $pdo->prepare("SELECT `stock` FROM `inventory` WHERE `product_id` = ? AND `branch_id` = ? FOR UPDATE");

            // Fase 1: Agregación de demandas para validación de stock consolidada
            $demands = [];
            foreach ($itemsArr as $item) {
                if (!empty($item['productId']) && !str_starts_with($item['productId'], 'manual-') && !str_starts_with($item['productId'], 'custom')) {
                    $qty = intval($item['quantity'] ?? 1);
                    $prodId = $item['productId'];
                    $targetId = !empty($item['variantId']) ? $item['variantId'] : $prodId;
                    $title = $item['productTitle'] ?? $prodId;

                    if (!isset($demands[$targetId])) {
                        $demands[$targetId] = ['qty' => 0, 'prodId' => $prodId, 'title' => $title];
                    }
                    $demands[$targetId]['qty'] += $qty;
                }
            }

            foreach ($demands as $targetId => $d) {
                $prodId = $d['prodId'];
                $totQty = $d['qty'];
                $title = $d['title'];

                $trackStmt->execute([$prodId]);
                $pData = $trackStmt->fetch(PDO::FETCH_ASSOC);
                $trackStock = $pData ? (bool)($pData['track_stock'] ?? 1) : true;

                if ($trackStock) {
                    $checkStmt->execute([$targetId, $activeBranchId]);
                    $curStock = $checkStmt->fetchColumn();

                    // STRICT (Fase 1.4): Si no existe el registro en la sede, el stock es 0.
                    // Eliminado auto-healing erróneo desde JSON viejo de variants.
                    if ($curStock === false) {
                        $curStock = 0;
                    }

                    if (!$allowNegativeStock && intval($curStock) < $totQty) {
                        throw new Exception("Stock insuficiente para '{$title}'. Disponible: {$curStock}, Requerido: {$totQty}");
                    }
                }
            }

            // Fase 2: Descuento atómico y registro de movimientos
            $ensureRowStmt = $pdo->prepare("INSERT IGNORE INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, 0, ?)");
            $stockUpdateAtomic = $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` - ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ? AND `stock` >= ?");
            $stockUpdateNoLimit = $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` - ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ?");

            $stockAfterMap = [];
            foreach ($itemsArr as $item) {
                if (!empty($item['productId']) && !str_starts_with($item['productId'], 'manual-') && !str_starts_with($item['productId'], 'custom')) {
                    $qty = intval($item['quantity'] ?? 1);
                    $prodId = (string)$item['productId'];
                    $targetId = !empty($item['variantId']) ? (string)$item['variantId'] : $prodId;

                    $trackStmt->execute([$prodId]);
                    $pData = $trackStmt->fetch(PDO::FETCH_ASSOC);
                    $trackStock = $pData ? (bool)($pData['track_stock'] ?? 1) : true;
                    $title = $item['productTitle'] ?? ($pData['title'] ?? $prodId);

                    if ($trackStock) {
                        if ($allowNegativeStock) {
                            $ensureRowStmt->execute([$targetId, $activeBranchId, time()]);
                            $stockUpdateNoLimit->execute([$qty, time(), $targetId, $activeBranchId]);
                        } else {
                            $stockUpdateAtomic->execute([$qty, time(), $targetId, $activeBranchId, $qty]);
                            if ($stockUpdateAtomic->rowCount() === 0) {
                                throw new Exception("Conflicto de concurrencia: El stock de '{$title}' cambió durante la venta.");
                            }
                        }
                        if ($targetId !== $prodId) {
                            recalcParentVariantStock($pdo, $prodId, $activeBranchId);
                        }
                    } else {
                        $ensureRowStmt->execute([$targetId, $activeBranchId, time()]);
                        $stockUpdateNoLimit->execute([$qty, time(), $targetId, $activeBranchId]);
                        if ($targetId !== $prodId) {
                            recalcParentVariantStock($pdo, $prodId, $activeBranchId);
                        }
                    }

                    $stockFetch->execute([$targetId, $activeBranchId]);
                    $currentStock = $stockFetch->fetchColumn() ?: 0;
                    $stockAfterMap[$targetId] = intval($currentStock);

                    if ($targetId !== $prodId) {
                        $stockFetch->execute([$prodId, $activeBranchId]);
                        $currentParentStock = $stockFetch->fetchColumn() ?: 0;
                        $stockAfterMap[$prodId] = intval($currentParentStock);
                    }

                    $saleType = (!empty($o['deliveryMethod']) && $o['deliveryMethod'] === 'pos') ? 'POS' : 'Web';
                    $vDetail = '';
                    if (!empty($item['selectedOptions']) && is_array($item['selectedOptions'])) {
                        $vDetail = ' (' . implode(' / ', $item['selectedOptions']) . ')';
                    } elseif (!empty($item['variantSku'])) {
                        $vDetail = " ({$item['variantSku']})";
                    }
                    $refStr = "Venta $saleType #" . $o['id'] . $vDetail;
                    $movementInsert->execute([generateUniqueId(), $targetId, $activeBranchId, $o['sellerId'] ?? 'system', $o['sellerName'] ?? 'Sistema', 'sale', $qty, intval($currentStock), $refStr, time() * 1000]);
                }
            }
            $isDeducted = 1;
        }

        // INVARIANTE DE INTEGRIDAD (Fase 1.2): Ninguna orden nueva o que transite a 'completed' puede guardarse sin stock_deducted = 1
        if ($newStatus === 'completed' && $oldStatus !== 'completed' && intval($isDeducted) !== 1) {
            throw new Exception("Error de integridad: No se pudo confirmar el descuento de inventario para completar la orden.");
        }

        // Determinar fecha autoritativa del servidor (Fase 4.1)
        // Si la orden ya existía, preservar su fecha de creación original. Si es nueva, time()*1000 del servidor.
        $orderDate = intval(microtime(true) * 1000);
        if ($existingOrder && !empty($existingOrder['date'])) {
            $orderDate = intval($existingOrder['date']);
        } else {
            $checkDateStmt = $pdo->prepare("SELECT `date` FROM `orders` WHERE id = ?");
            $checkDateStmt->execute([strval($o['id'])]);
            $existingDateVal = $checkDateStmt->fetchColumn();
            if ($existingDateVal) {
                $orderDate = intval($existingDateVal);
            }
        }

        // 4.5 Sincronización transaccional de Cuentas por Cobrar / Fiados y Saldo a Favor (si aplica)
        $creditMeta = null;
        if (is_file(__DIR__ . '/credits_ledger.php')) {
            require_once __DIR__ . '/credits_ledger.php';
            $creditMeta = creditsSyncOrderCreditInTx($pdo, $o, $orderDate, $activeBranchId, $existingOrder, $authUser);
        }
        $ordPayStatus = $creditMeta['payment_status'] ?? ($existingOrder['payment_status'] ?? ($o['paymentStatus'] ?? 'paid'));
        $ordCreditAccId = $creditMeta ? ($creditMeta['credit_account_id'] ?? null) : ($existingOrder['credit_account_id'] ?? null);
        $ordCashPaid = $creditMeta ? floatval($creditMeta['cash_paid_usd'] ?? 0) : ($existingOrder ? floatval($existingOrder['cash_paid_usd'] ?? 0) : ($newStatus === 'completed' ? floatval($o['total'] ?? 0) : 0.0));
        $ordCreditAmt = $creditMeta ? floatval($creditMeta['credit_amount_usd'] ?? 0) : ($existingOrder ? floatval($existingOrder['credit_amount_usd'] ?? 0) : 0.0);

        // 5. Guardar Orden con estado de stock_deducted actualizado, código de cupón y enlace a crédito
        $smtInsert = "INSERT INTO `orders` (id, branch_id, customer_name, customer_phone, customer_address, items, subtotal, discount, total, `status`, `date`, payment_method, payment_status, credit_account_id, cash_paid_usd, credit_amount_usd, seller_id, seller_name, seller_commission, commission_rate, advisor_id, advisor_name, advisor_commission, advisor_rate, delivery_method, pickup_branch_id, stock_deducted, coupon_code, client_date) 
        VALUES (:id, :branch_id, :customer_name, :customer_phone, :customer_address, :items, :subtotal, :discount, :total, :status, :date, :payment_method, :payment_status, :credit_account_id, :cash_paid_usd, :credit_amount_usd, :seller_id, :seller_name, :seller_commission, :commission_rate, :advisor_id, :advisor_name, :advisor_commission, :advisor_rate, :delivery_method, :pickup_branch_id, :stock_deducted, :coupon_code, :client_date) 
        ON DUPLICATE KEY UPDATE 
        `status`=VALUES(`status`), 
        `branch_id`=VALUES(`branch_id`), 
        customer_name=VALUES(customer_name), customer_phone=VALUES(customer_phone), customer_address=VALUES(customer_address), items=VALUES(items), subtotal=VALUES(subtotal), discount=VALUES(discount), total=VALUES(total), payment_method=VALUES(payment_method), payment_status=VALUES(payment_status), credit_account_id=VALUES(credit_account_id), cash_paid_usd=VALUES(cash_paid_usd), credit_amount_usd=VALUES(credit_amount_usd), seller_id=VALUES(seller_id), seller_name=VALUES(seller_name), seller_commission=VALUES(seller_commission), commission_rate=VALUES(commission_rate), advisor_id=VALUES(advisor_id), advisor_name=VALUES(advisor_name), advisor_commission=VALUES(advisor_commission), advisor_rate=VALUES(advisor_rate), delivery_method=VALUES(delivery_method), pickup_branch_id=VALUES(pickup_branch_id), stock_deducted=VALUES(stock_deducted), coupon_code=VALUES(coupon_code)";

        $stmt = $pdo->prepare($smtInsert);
        $stmt->execute([
            ':id' => strval($o['id']),
            ':branch_id' => $activeBranchId,
            ':customer_name' => $o['customerName'] ?? '',
            ':customer_phone' => $o['customerPhone'] ?? '',
            ':customer_address' => $o['customerAddress'] ?? '',
            ':items' => $itemsJson,
            ':subtotal' => floatval($o['subtotal'] ?? 0),
            ':discount' => floatval($o['discount'] ?? 0),
            ':total' => floatval($o['total'] ?? 0),
            ':status' => $newStatus,
            ':date' => $orderDate,
            ':payment_method' => $o['paymentMethod'] ?? '',
            ':payment_status' => $ordPayStatus,
            ':credit_account_id' => $ordCreditAccId,
            ':cash_paid_usd' => $ordCashPaid,
            ':credit_amount_usd' => $ordCreditAmt,
            ':seller_id' => $o['sellerId'] ?? '',
            ':seller_name' => $o['sellerName'] ?? '',
            ':seller_commission' => floatval($o['sellerCommission'] ?? ($o['seller_commission'] ?? 0)),
            ':commission_rate' => floatval($o['commissionRate'] ?? ($o['commission_rate'] ?? 0)),
            ':advisor_id' => !empty($o['advisorId']) ? strval($o['advisorId']) : (!empty($o['advisor_id']) ? strval($o['advisor_id']) : null),
            ':advisor_name' => !empty($o['advisorName']) ? strval($o['advisorName']) : (!empty($o['advisor_name']) ? strval($o['advisor_name']) : null),
            ':advisor_commission' => floatval($o['advisorCommission'] ?? ($o['advisor_commission'] ?? 0)),
            ':advisor_rate' => floatval($o['advisorRate'] ?? ($o['advisor_rate'] ?? 0)),
            ':delivery_method' => $o['deliveryMethod'] ?? (
                (empty($o['sellerId']) || $o['sellerId'] === 'web-client' || $o['sellerId'] === 'online') ? 'delivery' : 'pos'
            ),
            ':pickup_branch_id' => intval($o['pickupBranchId'] ?? ($o['pickup_branch_id'] ?? 0)),
            ':stock_deducted' => $isDeducted,
            ':coupon_code' => !empty($o['couponCode']) ? strtoupper(trim(strval($o['couponCode']))) : (!empty($o['coupon']) ? strtoupper(trim(strval($o['coupon']))) : null),
            ':client_date' => isset($o['date']) ? intval($o['date']) : null
        ]);

        $pdo->commit();

        // Limpiar carrito de la suscripción push tras completar la orden con éxito
        if (!empty($o['pushEndpoint'])) {
            try {
                $cleanStmt = $pdo->prepare("UPDATE `push_subscriptions` SET cart_items = NULL, cart_updated_at = NULL, cart_notified = 0 WHERE endpoint = ?");
                $cleanStmt->execute([$o['pushEndpoint']]);
            } catch (Exception $e) {}
        }

        // Hook asíncrono CRM WhatsApp (post-commit, cero latencia para POS/Checkout)
        $crmAutoSent = false;
        try {
            $statusChanged = ($oldStatus !== $newStatus);
            if ($statusChanged && in_array($newStatus, ['pending', 'completed', 'cancelled'], true)) {
                require_once __DIR__ . '/crm_common.php';
                if (crmHasTables($pdo) && !crmIsTenantSuspended()) {
                    $crmSt = crmGetSettings($pdo, false);
                    if (($crmSt['crm_tier'] ?? 'off') !== 'off' && ($crmSt['mode'] ?? 'off') !== 'off') {
                        $ordIdStr = strval($o['id']);
                        $isCreditOrder = ($newStatus === 'completed' && in_array($ordPayStatus, ['credit_unpaid', 'credit_partial'], true) && !empty($ordCreditAccId));
                        if ($isCreditOrder && function_exists('creditsGetConfig')) {
                            $creditCfg = creditsGetConfig($pdo);
                            if (!empty($creditCfg['notify_on_credit_created'])) {
                                creditsEnqueueCrmJob($pdo, [
                                    'kind'      => 'credit_originated',
                                    'credit_id' => $ordCreditAccId,
                                    'order_id'  => $ordIdStr,
                                ], 1, "cred_orig:{$ordCreditAccId}");
                            }
                        } else {
                            $enqueued = crmEnqueueJob(
                                $pdo,
                                'order_notify',
                                [
                                    'order_id'   => $ordIdStr,
                                    'old_status' => $oldStatus,
                                    'new_status' => $newStatus,
                                    'branch_id'  => $activeBranchId,
                                ],
                                1,
                                null,
                                "order:{$ordIdStr}:{$newStatus}"
                            );
                            if (
                                $enqueued
                                && $newStatus === 'pending'
                                && crmIsAutoCheckoutActive($pdo, $crmSt)
                                && crmNormalizePhone($o['customerPhone'] ?? '') !== ''
                            ) {
                                $crmAutoSent = true;
                            }
                        }

                        // Alerta de stock bajo al dueño si la venta recién completada bajó algún producto a <= min_stock
                        if ($newStatus === 'completed' && !empty($stockAfterMap) && !empty($crmSt['owner_whatsapp'])) {
                            require_once __DIR__ . '/crm_notify.php';
                            $notifyCfg = crmGetNotifyConfig($pdo);
                            if (!empty($notifyCfg['low_stock_owner_alert'])) {
                                $soldItems = safeJsonDecode($itemsJson);
                                $checkedProdIds = [];
                                $stLow = $pdo->prepare("SELECT `title`, `code`, `track_stock`, `min_stock` FROM `products` WHERE `id` = ? LIMIT 1");
                                foreach ($soldItems as $sIt) {
                                    $pid = strval($sIt['productId'] ?? '');
                                    if ($pid === '' || isset($checkedProdIds[$pid]) || str_starts_with($pid, 'manual-') || str_starts_with($pid, 'custom')) {
                                        continue;
                                    }
                                    $checkedProdIds[$pid] = true;
                                    if (!array_key_exists($pid, $stockAfterMap)) continue;
                                    $stLow->execute([$pid]);
                                    $pRow = $stLow->fetch(PDO::FETCH_ASSOC);
                                    if ($pRow && !empty($pRow['track_stock'])) {
                                        $minLim = max(0, intval($pRow['min_stock'] ?? 5));
                                        $remStk = intval($stockAfterMap[$pid]);
                                        if ($remStk <= $minLim) {
                                            crmEnqueueJob(
                                                $pdo,
                                                'owner_report',
                                                [
                                                    'kind'          => 'low_stock',
                                                    'product_id'    => $pid,
                                                    'product_title' => (string)$pRow['title'],
                                                    'product_code'  => (string)($pRow['code'] ?? ''),
                                                    'branch_id'     => $activeBranchId,
                                                    'stock_after'   => $remStk,
                                                    'min_stock'     => $minLim,
                                                    'reason'        => 'Venta #' . strtoupper(substr($ordIdStr, 0, 8)),
                                                ],
                                                3,
                                                null,
                                                "lowstk:{$pid}:{$activeBranchId}:" . date('Y-m-d')
                                            );
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }
        } catch (\Throwable $crmHookErr) {
            error_log('[ARA CRM Order Hook] ' . $crmHookErr->getMessage());
        }

        jsonResponse([
            'status' => 'success',
            'order_id' => strval($o['id']),
            'date' => $orderDate,
            'stock_deducted' => $isDeducted,
            'stockAfter' => $stockAfterMap,
            'crm_auto_sent' => $crmAutoSent,
            'credit' => $creditMeta,
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        jsonResponse(['error' => $e->getMessage()], 400);
    }
}

function handleSaveSettings($pdo, $input)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Se requiere sesión activa para modificar la configuración.'], 401);
    }

    $role = $authUser['role'] ?? '';
    $isFullAdmin = ($role === 'admin' || $role === 'master');
    // Si no es administrador principal, solo tiene permiso de registrar asesores de venta (salesAdvisors) desde el POS
    if (!$isFullAdmin) {
        if (!isset($input['salesAdvisors'])) {
            jsonResponse(['error' => 'No autorizado. Se requiere sesión de administrador para modificar la configuración global.'], 403);
        }
        // Para cajeras y personal operativo, procesar exclusivamente salesAdvisors sin bloquear por otras claves
        $input = ['salesAdvisors' => $input['salesAdvisors']];
    }

    // Cargar usuarios actuales de la base de datos para preservar sus contraseñas existentes
    $existingUsersMap = [];
    try {
        $stmtUsers = $pdo->prepare("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'users' LIMIT 1");
        $stmtUsers->execute();
        $rawExUsers = $stmtUsers->fetchColumn();
        $exUsers = safeJsonDecode($rawExUsers);
        if (is_array($exUsers)) {
            foreach ($exUsers as $eu) {
                if (!empty($eu['id'])) {
                    $existingUsersMap[strval($eu['id'])] = $eu;
                }
                if (!empty($eu['username'])) {
                    $existingUsersMap['u_' . strtolower(trim($eu['username']))] = $eu;
                }
            }
        }
    } catch (\Throwable $e) {}

    foreach ($input as $k => $v) {
        // Bloquear sobrescritura de secretos de servidor, configuración interna CRM y switches de módulos gestionados por Super-Admin
        if (in_array($k, ['app_secret', 'plugin_crm_enabled', 'crm_notify_config', 'crm_last_daily_report'], true)) continue;

        // Proteger contraseñas legacy contra vaciado accidental
        if (in_array($k, ['adminPassword', 'sellerPassword', 'masterPassword']) && (empty($v) || trim(strval($v)) === '')) {
            continue;
        }

        // Si se actualizan usuarios, PRESERVAR contraseñas existentes de aquellos que no enviaron nueva contraseña
        if ($k === 'users' && (is_array($v) || is_object($v))) {
            $usersList = is_array($v) ? $v : (array)$v;
            foreach ($usersList as &$u) {
                $uid = strval($u['id'] ?? '');
                $uNameKey = 'u_' . strtolower(trim($u['username'] ?? ''));
                $match = $existingUsersMap[$uid] ?? ($existingUsersMap[$uNameKey] ?? null);

                // Si el frontend no envió contraseña (porque read.php la ocultó por seguridad), restaurar la que está en BD
                if ((empty($u['password']) || trim(strval($u['password'])) === '') && $match && !empty($match['password'])) {
                    $u['password'] = $match['password'];
                }
            }
            unset($u);
            $v = $usersList;
        }

        if (is_bool($v)) $val = $v ? 'true' : 'false';
        elseif (is_array($v) || is_object($v)) $val = safeJsonEncode($v);
        else $val = $v;

        $pdo->prepare("INSERT INTO `settings` (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$k, $val]);
    }

    syncPhysicalManifestFiles($pdo);
    jsonResponse(['status' => 'success']);
}

function syncPhysicalManifestFiles($pdo)
{
    try {
        if (defined('ARA_IS_SHARED_CORE') && ARA_IS_SHARED_CORE) {
            // En arquitectura de núcleo compartido /manifest.json se sirve dinámicamente vía manifest.json.php
            return;
        }
        $stmt = $pdo->query("SELECT `setting_key`, `setting_value` FROM `settings` WHERE `setting_key` IN ('storeName', 'seoTitle', 'seoDescription', 'appIconUrl', 'logoUrl', 'primaryColor')");
        $s = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $s[$row['setting_key']] = $row['setting_value'];
        }
        $storeName = trim($s['storeName'] ?? '');
        $seoTitle  = trim($s['seoTitle'] ?? '');
        $appName   = !empty($storeName) ? $storeName : (!empty($seoTitle) ? $seoTitle : 'Tienda Virtual');
        $shortName = !empty($storeName) ? (mb_strlen($storeName) > 12 ? mb_substr($storeName, 0, 12) : $storeName) : 'Tienda';
        $iconUrl   = !empty($s['appIconUrl']) ? $s['appIconUrl'] : (!empty($s['logoUrl']) ? $s['logoUrl'] : 'https://cdn-icons-png.flaticon.com/512/3081/3081559.png');
        $themeCol  = !empty($s['primaryColor']) ? $s['primaryColor'] : '#007AFF';
        $desc      = !empty($s['seoDescription']) ? $s['seoDescription'] : "Tienda oficial de {$appName}. Realiza tus pedidos con la mejor experiencia online.";

        $candidateFiles = [
            __DIR__ . '/../manifest.json',
            __DIR__ . '/../../manifest.json',
            __DIR__ . '/../../dist/manifest.json'
        ];

        foreach ($candidateFiles as $file) {
            if (file_exists($file) && is_writable($file)) {
                $content = @file_get_contents($file);
                if ($content) {
                    $json = json_decode($content, true);
                    if (is_array($json)) {
                        $json['id'] = '/?source=pwa';
                        $json['name'] = $appName;
                        $json['short_name'] = $shortName;
                        $json['start_url'] = '/';
                        $json['scope'] = '/';
                        $json['theme_color'] = $themeCol;
                        $json['description'] = $desc;
                        if (!empty($json['icons']) && is_array($json['icons'])) {
                            foreach ($json['icons'] as &$ic) {
                                $ic['src'] = $iconUrl;
                            }
                            unset($ic);
                        }
                        @file_put_contents($file, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
                    }
                }
            }
        }
    } catch (\Throwable $e) {}
}

function handleDelete($pdo, $table, $idField, $idValue)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Se requiere sesión activa para eliminar registros.'], 401);
    }

    // Blindaje de Seguridad: Whitelist estricta de tablas y campos ID permitidos
    $allowedTables = [
        'products'   => 'id',
        'orders'     => 'id',
        'customers'  => 'phone',
        'categories' => 'id',
        'branches'   => 'id',
        'coupons'    => 'code'
    ];
    if (!isset($allowedTables[$table]) || $allowedTables[$table] !== $idField) {
        jsonResponse(['error' => 'Operación de eliminación no permitida para esta entidad.'], 400);
    }

    $role = $authUser['role'] ?? '';
    $perms = is_array($authUser['permissions'] ?? null) ? $authUser['permissions'] : [];
    $isFullAdmin = ($role === 'admin' || $role === 'master');

    if (!$isFullAdmin) {
        if ($table === 'branches' || $table === 'categories' || $table === 'coupons') {
            jsonResponse(['error' => 'No autorizado. Solo administradores pueden eliminar sedes, categorías o cupones.'], 403);
        }
        if ($table === 'products' && !in_array('products_manage', $perms) && !in_array('all', $perms)) {
            jsonResponse(['error' => 'No autorizado para eliminar productos.'], 403);
        }
    }

    if ($idValue === null || $idValue === '') {
        jsonResponse(['error' => 'Identificador del registro requerido para eliminar.'], 400);
    }

    // Validación previa para sedes: No permitir eliminar sedes con inventario activo ni la Sede 1
    if ($table === 'branches') {
        if (intval($idValue) === 1) {
            jsonResponse(['error' => 'No se puede eliminar la sede principal predeterminada (Sede 1).'], 400);
        }
        $stkCheck = $pdo->prepare("SELECT COALESCE(SUM(stock), 0) FROM `inventory` WHERE branch_id = ?");
        $stkCheck->execute([$idValue]);
        $totBranchStock = intval($stkCheck->fetchColumn() ?: 0);
        if ($totBranchStock > 0) {
            jsonResponse(['error' => "No se puede eliminar la sede: tiene {$totBranchStock} unidades de inventario activo. Transfiera o ajuste el stock a cero antes de eliminarla."], 400);
        }
    }

    // Si es producto, leer variantes ANTES del DELETE FROM products para no perder sus referencias
    $variantIdsToDelete = [];
    if ($table === 'products') {
        try {
            $stmtV = $pdo->prepare("SELECT `variants` FROM `products` WHERE id = ?");
            $stmtV->execute([$idValue]);
            $rawVars = $stmtV->fetchColumn();
            if ($rawVars) {
                $varsList = safeJsonDecode($rawVars);
                if (is_array($varsList)) {
                    foreach ($varsList as $v) {
                        if (!empty($v['id'])) {
                            $variantIdsToDelete[] = strval($v['id']);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {}
    }

    $pdo->beginTransaction();
    try {
        // Si se elimina una orden que ya había descontado inventario, restituir stock y conciliar crédito
        if ($table === 'orders') {
            $stmtOrd = $pdo->prepare("SELECT branch_id, items, stock_deducted, status, credit_account_id FROM `orders` WHERE `$idField` = ?");
            $stmtOrd->execute([$idValue]);
            $order = $stmtOrd->fetch(PDO::FETCH_ASSOC);

            if ($order && !empty($order['credit_account_id']) && is_file(__DIR__ . '/credits_ledger.php')) {
                require_once __DIR__ . '/credits_ledger.php';
                if (creditsHasTables($pdo)) {
                    $stCr = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? LIMIT 1 FOR UPDATE");
                    $stCr->execute([$order['credit_account_id']]);
                    $acc = $stCr->fetch(PDO::FETCH_ASSOC);
                    if ($acc && $acc['status'] !== 'cancelled') {
                        if (floatval($acc['total_paid_usd'] ?? 0) > 0.009 && !creditsHasPerm($authUser, 'credits_manage')) {
                            throw new Exception("Este pedido fiado tiene abonos registrados. Solo un administrador/supervisor de créditos puede eliminarlo.");
                        }
                        if (floatval($acc['balance_usd'] ?? 0) > 0.009) {
                            $pdo->prepare("INSERT INTO `credit_ledger` (`id`, `credit_id`, `customer_phone`, `phone_canon10`, `branch_id`, `entry_type`, `direction`, `amount_usd`, `balance_after_usd`, `wallet_after_usd`, `currency_paid`, `created_by_id`, `created_by_name`, `notes`, `created_at`) VALUES (?, ?, ?, ?, ?, 'credit_note', 'credit', ?, 0, 0, 'USD', ?, ?, ?, ?)")
                                ->execute(['cld_' . generateUniqueId(), $acc['id'], $acc['customer_phone'], $acc['phone_canon10'], intval($order['branch_id'] ?: 1), floatval($acc['balance_usd']), $authUser['id'] ?? 'system', $authUser['name'] ?? 'Admin', 'Anulación por eliminación de pedido #' . $idValue, intval(microtime(true) * 1000)]);
                        }
                        $pdo->prepare("UPDATE `credit_accounts` SET `status` = 'cancelled', `balance_usd` = 0 WHERE `id` = ?")->execute([$acc['id']]);
                    }
                }
            }

            if ($order && intval($order['stock_deducted'] ?? 0) === 1) {
                $branchId = intval($order['branch_id'] ?: 1);
                $items = safeJsonDecode($order['items'] ?? '[]');

                $ensureRowDel = $pdo->prepare("INSERT IGNORE INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, 0, ?)");
                $stockRestore = $pdo->prepare("UPDATE `inventory` SET `stock` = `stock` + ?, `updated_at` = ? WHERE `product_id` = ? AND `branch_id` = ?");
                $movementInsert = $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)");
                $stockFetch = $pdo->prepare("SELECT `stock` FROM `inventory` WHERE `product_id` = ? AND `branch_id` = ?");

                foreach ($items as $item) {
                    if (!empty($item['productId']) && !str_starts_with($item['productId'], 'manual-') && !str_starts_with($item['productId'], 'custom')) {
                        $qty = intval($item['quantity'] ?? 1);
                        $prodId = $item['productId'];
                        $targetId = !empty($item['variantId']) ? $item['variantId'] : $prodId;

                        $ensureRowDel->execute([$targetId, $branchId, time()]);
                        $stockRestore->execute([$qty, time(), $targetId, $branchId]);
                        if ($targetId !== $prodId) {
                            recalcParentVariantStock($pdo, $prodId, $branchId);
                        }
                        $stockFetch->execute([$targetId, $branchId]);
                        $currentStock = $stockFetch->fetchColumn() ?: 0;

                        $movementInsert->execute([
                            generateUniqueId(),
                            $targetId,
                            $branchId,
                            $authUser['id'] ?? 'system',
                            $authUser['name'] ?? 'Administrador',
                            'entry',
                            $qty,
                            intval($currentStock),
                            "Devolución por Eliminación Pedido #" . $idValue,
                            time() * 1000
                        ]);
                    }
                }
            }
        }

        // Proteger clientes con deudas activas o saldo a favor antes de eliminar
        if ($table === 'customers' && is_file(__DIR__ . '/credits_ledger.php')) {
            require_once __DIR__ . '/credits_ledger.php';
            if (creditsHasTables($pdo)) {
                $canonDel = creditsCanonicalPhone10($idValue);
                if ($canonDel !== '') {
                    $stOpenDel = $pdo->prepare("SELECT COALESCE(SUM(`balance_usd`), 0) FROM `credit_accounts` WHERE `phone_canon10` = ? AND `status` IN ('active','partial','overdue')");
                    $stOpenDel->execute([$canonDel]);
                    $openDebtDel = floatval($stOpenDel->fetchColumn() ?: 0);
                    if ($openDebtDel > 0.009) {
                        throw new Exception("No se puede eliminar este cliente: tiene un saldo pendiente por cobrar de $" . number_format($openDebtDel, 2) . ".");
                    }
                }
                $stWalDel = $pdo->prepare("SELECT COALESCE(`wallet_balance_usd`, 0) FROM `customers` WHERE `phone` = ? LIMIT 1");
                $stWalDel->execute([$idValue]);
                $walDel = floatval($stWalDel->fetchColumn() ?: 0);
                if ($walDel > 0.009) {
                    throw new Exception("No se puede eliminar este cliente: tiene $" . number_format($walDel, 2) . " de saldo a favor registrado.");
                }
            }
        }

        // Ejecutar borrado de la entidad principal
        $stmtDel = $pdo->prepare("DELETE FROM `$table` WHERE `$idField` = ?");
        $stmtDel->execute([$idValue]);
        $deletedRows = $stmtDel->rowCount();

        // Limpieza en cascada manual si es producto (incluye sus variantes, preservando Kardex en product_movements)
        if ($table === 'products') {
            $allInvIds = array_values(array_unique(array_merge([strval($idValue)], $variantIdsToDelete)));
            $phInv = implode(',', array_fill(0, count($allInvIds), '?'));
            $pdo->prepare("DELETE FROM `inventory` WHERE product_id IN ($phInv)")->execute($allInvIds);
        }

        // Limpieza en cascada si se elimina una sede
        if ($table === 'branches') {
            $pdo->prepare("DELETE FROM `inventory` WHERE branch_id = ?")->execute([$idValue]);
        }

        $pdo->commit();
        jsonResponse(['status' => 'success', 'deleted' => $deletedRows]);
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        jsonResponse(['error' => 'Error al eliminar: ' . $e->getMessage()], 500);
    }
}

function handleReset($pdo, $input)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
    }
    if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
        jsonResponse(['error' => 'Acceso denegado. Se requiere sesión de administrador para reiniciar la base de datos.'], 403);
    }

    $opts = $input['options'] ?? [];
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    try {
        if (in_array('products', $opts)) {
            $pdo->exec("DELETE FROM `products`");
            $pdo->exec("DELETE FROM `inventory`");
            $pdo->exec("DELETE FROM `product_movements`");
        }
        if (in_array('orders', $opts)) {
            $pdo->exec("DELETE FROM `orders`");
            $pdo->exec("DELETE FROM `product_movements`");
            try {
                $pdo->exec("DELETE FROM `credit_dunning_log`");
                $pdo->exec("DELETE FROM `credit_ledger`");
                $pdo->exec("DELETE FROM `credit_installments`");
                $pdo->exec("DELETE FROM `credit_accounts`");
            } catch (Exception $e) {}
        }
        if (in_array('customers', $opts)) {
            $pdo->exec("DELETE FROM `customers`");
            try {
                $pdo->exec("DELETE FROM `credit_dunning_log`");
                $pdo->exec("DELETE FROM `credit_ledger`");
                $pdo->exec("DELETE FROM `credit_installments`");
                $pdo->exec("DELETE FROM `credit_accounts`");
            } catch (Exception $e) {}
        }
        if (in_array('categories', $opts)) {
            $pdo->exec("DELETE FROM `categories`");
        }
        if (in_array('coupons', $opts)) {
            $pdo->exec("DELETE FROM `coupons`");
        }
        if (in_array('branches', $opts)) {
            $pdo->exec("DELETE FROM `branches` WHERE id != 1");
            $pdo->exec("DELETE FROM `inventory` WHERE branch_id != 1");
        }
        if (in_array('settings', $opts)) {
            $pdo->exec("DELETE FROM `settings` WHERE `setting_key` != 'users'");
            $pdo->exec("DELETE FROM `push_subscriptions`");
        }
    } catch (Exception $e) {
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        jsonResponse(['error' => 'Reset Error', 'details' => $e->getMessage()], 500);
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
    jsonResponse(['status' => 'success']);
}

// Nueva función encapsulada para Sedes
function handleSaveBranch($pdo, $input)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
    }
    if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
        jsonResponse(['error' => 'Acceso denegado. Se requiere rol de administrador para gestionar sedes.'], 403);
    }

    // 1. Obtener Plan Tier desde Settings
    $rawPlan = $pdo->query("SELECT setting_value FROM settings WHERE setting_key = 'planTier'")->fetchColumn();
    $planTier = $rawPlan ? str_replace('"', '', $rawPlan) : 'multi';

    // 2. Si es Single y estamos creando una nueva (no editando), validar conteo
    $b = $input;
    if ($planTier === 'single' && !isset($b['id'])) {
        $count = $pdo->query("SELECT COUNT(*) FROM branches")->fetchColumn();
        if ($count >= 1) {
            jsonResponse(['error' => 'Upgrade Required', 'details' => 'Tu plan actual (Básico) solo permite 1 sede principal.'], 403);
            return;
        }
    }

    if (isset($b['id'])) {
        $pdo->prepare("UPDATE `branches` SET name=?, address=?, is_active=? WHERE id=?")->execute([$b['name'], $b['address'], $b['isActive'] ? 1 : 0, $b['id']]);
    } else {
        $pdo->prepare("INSERT INTO `branches` (name, address, is_active) VALUES (?, ?, ?)")->execute([$b['name'], $b['address'], $b['isActive'] ? 1 : 0]);
    }
    jsonResponse(['status' => 'success']);
}

function handleUpdateProductOffer($pdo, $input)
{
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Se requiere sesión activa.'], 401);
    }
    $role = $authUser['role'] ?? '';
    $perms = is_array($authUser['permissions'] ?? null) ? $authUser['permissions'] : [];
    if ($role !== 'admin' && $role !== 'master' && !in_array('products_manage', $perms) && !in_array('all', $perms)) {
        jsonResponse(['error' => 'No autorizado para gestionar precios u ofertas.'], 403);
    }

    $id = strval($input['id'] ?? '');
    if (empty($id)) {
        jsonResponse(['error' => 'ID de producto requerido'], 400);
    }

    $salePrice = max(0, floatval($input['salePrice'] ?? ($input['sale_price'] ?? 0)));

    $stmtSel = $pdo->prepare("SELECT id, title, cost, price, sale_price FROM `products` WHERE id = ?");
    $stmtSel->execute([$id]);
    $prod = $stmtSel->fetch(PDO::FETCH_ASSOC);

    if (!$prod) {
        jsonResponse(['error' => 'Producto no encontrado'], 404);
    }

    $cost = floatval($prod['cost'] ?? 0);
    $price = floatval($prod['price'] ?? 0);

    // Validación inquebrantable de integridad de costos:
    if ($salePrice > 0 && $cost > 0 && $salePrice < $cost) {
        jsonResponse([
            'error' => "El precio de oferta ($" . number_format($salePrice, 2) . ") no puede ser menor al costo ($" . number_format($cost, 2) . ")."
        ], 422);
    }

    $stmtUpd = $pdo->prepare("UPDATE `products` SET `sale_price` = :sale_price WHERE id = :id");
    $stmtUpd->execute([
        ':sale_price' => $salePrice,
        ':id' => $id
    ]);

    jsonResponse([
        'status' => 'success',
        'id' => $id,
        'title' => $prod['title'] ?? '',
        'salePrice' => $salePrice,
        'price' => $price,
        'cost' => $cost
    ]);
}
?>

