
<?php
function handleBatchWrite($pdo, $input, $branchId) {
    $authUser = getAuthUser($pdo);
    if (!$authUser) {
        jsonResponse(['error' => 'No autorizado. Sesión expirada o no iniciada.'], 401);
    }
    if ($authUser['role'] !== 'admin' && $authUser['role'] !== 'master') {
        jsonResponse(['error' => 'Acceso denegado. Se requiere sesión de administrador para importaciones masivas.'], 403);
    }

    $type = $input['type'] ?? '';
    $items = $input['items'] ?? [];
    
    if (empty($items)) jsonResponse(['status' => 'success', 'message' => 'Empty batch']);

    $skipped = 0;
    $pdo->beginTransaction();
    try {
        if ($type === 'products') {
            $stmt = $pdo->prepare("INSERT INTO `products` 
            (id, code, title, description, cost, price, sale_price, images, category, extra_categories, is_visible, is_featured, variant_options, variants, created_at, track_stock, min_stock, barcode_ean) 
            VALUES (:id, :code, :title, :description, :cost, :price, :sale_price, :images, :category, :extra_categories, :is_visible, :is_featured, :variant_options, :variants, :created_at, :track_stock, :min_stock, :barcode_ean) 
            ON DUPLICATE KEY UPDATE 
            code=VALUES(code), title=VALUES(title), description=VALUES(description), cost=VALUES(cost), price=VALUES(price), sale_price=VALUES(sale_price), 
            images=VALUES(images), category=VALUES(category), extra_categories=VALUES(extra_categories), is_visible=VALUES(is_visible), is_featured=VALUES(is_featured), 
            variant_options=VALUES(variant_options), variants=VALUES(variants), track_stock=VALUES(track_stock), min_stock=VALUES(min_stock), barcode_ean=VALUES(barcode_ean)");
            
            // Preparar statements para inventario y auditoría de movimientos
            $stockCheckStmt = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ? FOR UPDATE");
            $stockStmt = $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE stock = VALUES(stock), updated_at = VALUES(updated_at)");
            $movStmt = $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)");

            foreach ($items as $p) {
                // Sanitización Blindada para evitar doble encoding
                $images = is_string($p['images'] ?? '') ? $p['images'] : safeJsonEncode($p['images'] ?? []);
                $vOptions = is_string($p['variantOptions'] ?? '') ? $p['variantOptions'] : safeJsonEncode($p['variantOptions'] ?? []);
                $variantsStr = is_string($p['variants'] ?? '') ? $p['variants'] : safeJsonEncode($p['variants'] ?? []);

                $extraCats = $p['extraCategories'] ?? [];
                if (is_string($extraCats)) {
                    // Soporte CSV: "Cat A|Cat B" o "Cat A,Cat B"
                    $extraCats = array_map('trim', preg_split('/[|,]/', $extraCats));
                }
                $extraCatsJson = safeJsonEncode(array_values(array_filter($extraCats, fn($c) => is_string($c) && $c !== '')));

                $stmt->execute([
                    ':id'               => $p['id'] ?? generateUniqueId(), 
                    ':code'             => $p['code'] ?? '', 
                    ':title'            => $p['title'] ?? 'Sin Nombre', 
                    ':description'      => $p['description'] ?? '', 
                    ':cost'             => floatval($p['cost'] ?? 0),
                    ':price'            => floatval($p['price'] ?? 0), 
                    ':sale_price'       => floatval($p['salePrice'] ?? 0), 
                    ':images'           => $images,
                    ':category'         => $p['category'] ?? 'General', 
                    ':extra_categories' => $extraCatsJson,
                    ':is_visible'       => ($p['isVisible'] ?? true) ? 1 : 0, 
                    ':is_featured'      => ($p['isFeatured'] ?? false) ? 1 : 0,
                    ':variant_options'  => $vOptions,
                    ':variants'         => $variantsStr,
                    ':created_at'       => time() * 1000, // TIEMPO AUTORITATIVO DEL SERVIDOR
                    ':track_stock'      => ($p['trackStock'] ?? true) ? 1 : 0, 
                    ':min_stock'        => intval($p['minStock'] ?? 5),
                    ':barcode_ean'      => $p['barcodeEan'] ?? ($p['barcode_ean'] ?? '')
                ]);
                
                // 1. Insertar stock del PADRE y VARIANTES solo si hay una sede activa seleccionada (branchId > 0) o branchStock explícito
                if ($branchId > 0) {
                    $hasVarList = (!empty($p['variants']) && is_array($p['variants']));
                    if (isset($p['stock']) && !$hasVarList) {
                        $newStk = max(0, intval($p['stock']));
                        $stockCheckStmt->execute([$p['id'], $branchId]);
                        $oldStk = $stockCheckStmt->fetchColumn();
                        $stockStmt->execute([$p['id'], $branchId, $newStk, time()]);
                        if ($oldStk === false && $newStk > 0) {
                            $movStmt->execute([generateUniqueId(), $p['id'], $branchId, $authUser['id'] ?? 'system', $authUser['name'] ?? 'Importador', 'entry', $newStk, $newStk, 'Importación Masiva (Inicial)', time() * 1000]);
                        } else if ($oldStk !== false && intval($oldStk) !== $newStk) {
                            $diff = $newStk - intval($oldStk);
                            $movStmt->execute([generateUniqueId(), $p['id'], $branchId, $authUser['id'] ?? 'system', $authUser['name'] ?? 'Importador', 'adjustment', abs($diff), $newStk, "Importación Masiva ($oldStk -> $newStk)", time() * 1000]);
                        }
                    }

                    if ($hasVarList) {
                        $sumVarStock = 0;
                        foreach ($p['variants'] as $variant) {
                            if (isset($variant['id'])) {
                                $vId = (string)$variant['id'];
                                if (!isset($variant['stock'])) { $stockCheckStmt->execute([$vId, $branchId]); $keepStk = $stockCheckStmt->fetchColumn(); $sumVarStock += ($keepStk !== false ? intval($keepStk) : 0); continue; } // Sin dato de stock en la importación: no tocar la cantidad existente
                                $vStock = max(0, intval($variant['stock']));
                                $sumVarStock += $vStock;
                                $stockCheckStmt->execute([$vId, $branchId]);
                                $oldVStk = $stockCheckStmt->fetchColumn();
                                $stockStmt->execute([$vId, $branchId, $vStock, time()]);
                                if ($oldVStk === false && $vStock > 0) {
                                    $movStmt->execute([generateUniqueId(), $vId, $branchId, $authUser['id'] ?? 'system', $authUser['name'] ?? 'Importador', 'entry', $vStock, $vStock, 'Importación Masiva Variante (Inicial)', time() * 1000]);
                                } else if ($oldVStk !== false && intval($oldVStk) !== $vStock) {
                                    $diff = $vStock - intval($oldVStk);
                                    $movStmt->execute([generateUniqueId(), $vId, $branchId, $authUser['id'] ?? 'system', $authUser['name'] ?? 'Importador', 'adjustment', abs($diff), $vStock, "Importación Masiva Variante ($oldVStk -> $vStock)", time() * 1000]);
                                }
                            }
                        }
                        $stockStmt->execute([$p['id'], $branchId, $sumVarStock, time()]);
                    }
                } else if (!empty($p['branchStock']) && is_array($p['branchStock'])) {
                    foreach ($p['branchStock'] as $bId => $bStk) {
                        $bId = intval($bId);
                        if ($bId > 0) {
                            $stockStmt->execute([$p['id'], $bId, max(0, intval($bStk)), time()]);
                        }
                    }
                }
            }
        }
        elseif ($type === 'inventory') {
            // Importación explícita de tabla de inventario (Multisede) - Auditar cambios en Kardex
            $chkStmt = $pdo->prepare("SELECT stock FROM `inventory` WHERE product_id = ? AND branch_id = ? FOR UPDATE");
            $stmt = $pdo->prepare("INSERT INTO `inventory` (product_id, branch_id, stock, updated_at) VALUES (:pid, :bid, :st, :ua) ON DUPLICATE KEY UPDATE stock=VALUES(stock), updated_at=VALUES(updated_at)");
            $movStmt = $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) VALUES (?,?,?,?,?,?,?,?,?,?)");
            foreach($items as $inv) {
                $targetBid = (!empty($inv['branch_id']) && intval($inv['branch_id']) > 0) ? intval($inv['branch_id']) : 0;
                // No inventar stock en la sede 1: saltar filas sin branch_id válido
                if ($targetBid <= 0) { $skipped++; continue; }
                $pid = strval($inv['product_id'] ?? '');
                if ($pid === '') { $skipped++; continue; }
                $newStk = max(0, intval($inv['stock'] ?? 0));

                $chkStmt->execute([$pid, $targetBid]);
                $oldStk = $chkStmt->fetchColumn();

                $stmt->execute([
                    ':pid' => $pid,
                    ':bid' => $targetBid,
                    ':st' => $newStk,
                    ':ua' => $inv['updated_at'] ?? time()
                ]);

                if ($oldStk !== false && intval($oldStk) !== $newStk) {
                    $diff = $newStk - intval($oldStk);
                    $movStmt->execute([generateUniqueId(), $pid, $targetBid, $authUser['id'] ?? 'system', $authUser['name'] ?? 'Restauración', 'adjustment', abs($diff), $newStk, "Restauración de Inventario ($oldStk -> $newStk)", time() * 1000]);
                }
            }
        }
        elseif ($type === 'product_movements') {
            // Importación de historial de movimientos
            $stmt = $pdo->prepare("INSERT INTO `product_movements` (id, product_id, branch_id, user_id, user_name, type, amount, stock_after, reference, date) 
            VALUES (:id, :pid, :bid, :uid, :uname, :type, :amt, :after, :ref, :date) 
            ON DUPLICATE KEY UPDATE reference=VALUES(reference)"); 
            
            foreach($items as $mov) {
                $targetBid = intval($mov['branch_id'] ?? 0);
                if ($targetBid <= 0) { $skipped++; continue; }
                $stmt->execute([
                    ':id' => $mov['id'] ?? generateUniqueId(),
                    ':pid' => $mov['product_id'],
                    ':bid' => $targetBid,
                    ':uid' => $mov['user_id'] ?? 'system',
                    ':uname' => $mov['user_name'] ?? 'System',
                    ':type' => $mov['type'] ?? 'adjustment',
                    ':amt' => $mov['amount'] ?? 0,
                    ':after' => $mov['stock_after'] ?? 0,
                    ':ref' => $mov['reference'] ?? '',
                    ':date' => $mov['date'] ?? time()*1000
                ]);
            }
        }
        elseif ($type === 'orders') {
            $stmt = $pdo->prepare("INSERT INTO `orders` 
            (id, branch_id, customer_name, customer_phone, customer_address, items, total, subtotal, discount, `status`, `date`, payment_method, seller_id, seller_name, seller_commission, commission_rate, advisor_id, advisor_name, advisor_commission, advisor_rate, delivery_method, pickup_branch_id, stock_deducted, coupon_code) 
            VALUES (:id, :branch_id, :customer_name, :customer_phone, :customer_address, :items, :total, :subtotal, :discount, :status, :date, :payment_method, :seller_id, :seller_name, :seller_commission, :commission_rate, :advisor_id, :advisor_name, :advisor_commission, :advisor_rate, :delivery_method, :pickup_branch_id, :stock_deducted, :coupon_code) 
            ON DUPLICATE KEY UPDATE 
            `status`=VALUES(`status`), customer_name=VALUES(customer_name), customer_phone=VALUES(customer_phone), 
            customer_address=VALUES(customer_address), items=VALUES(items), total=VALUES(total), subtotal=VALUES(subtotal), discount=VALUES(discount),
            payment_method=VALUES(payment_method), seller_id=VALUES(seller_id), seller_name=VALUES(seller_name),
            seller_commission=VALUES(seller_commission), commission_rate=VALUES(commission_rate), 
            advisor_id=VALUES(advisor_id), advisor_name=VALUES(advisor_name), advisor_commission=VALUES(advisor_commission), advisor_rate=VALUES(advisor_rate),
            delivery_method=VALUES(delivery_method), pickup_branch_id=VALUES(pickup_branch_id), stock_deducted=VALUES(stock_deducted), coupon_code=VALUES(coupon_code)");
            
            foreach ($items as $o) {
                $itemsJson = is_string($o['items']) ? $o['items'] : safeJsonEncode($o['items'] ?? []);
                $stmt->execute([
                    ':id' => $o['id'] ?? generateUniqueId(), 
                    ':branch_id' => intval($o['branchId'] ?? ($o['branch_id'] ?? $branchId)), 
                    ':customer_name' => $o['customerName'] ?? ($o['customer_name'] ?? 'Cliente'),
                    ':customer_phone' => $o['customerPhone'] ?? ($o['customer_phone'] ?? ''), 
                    ':customer_address' => $o['customerAddress'] ?? ($o['customer_address'] ?? ''),
                    ':items' => $itemsJson, 
                    ':total' => floatval($o['total'] ?? 0),
                    ':subtotal' => floatval($o['subtotal'] ?? $o['total'] ?? 0),
                    ':discount' => floatval($o['discount'] ?? 0),
                    ':status' => $o['status'] ?? 'pending', 
                    ':date' => $o['date'] ?? time()*1000, 
                    ':payment_method' => $o['paymentMethod'] ?? ($o['payment_method'] ?? 'Efectivo'),
                    ':seller_id' => $o['sellerId'] ?? ($o['seller_id'] ?? 'web-client'), 
                    ':seller_name' => $o['sellerName'] ?? ($o['seller_name'] ?? 'Tienda'),
                    ':seller_commission' => floatval($o['sellerCommission'] ?? ($o['seller_commission'] ?? 0)),
                    ':commission_rate' => floatval($o['commissionRate'] ?? ($o['commission_rate'] ?? 0)),
                    ':advisor_id' => !empty($o['advisorId']) ? strval($o['advisorId']) : (!empty($o['advisor_id']) ? strval($o['advisor_id']) : null),
                    ':advisor_name' => !empty($o['advisorName']) ? strval($o['advisorName']) : (!empty($o['advisor_name']) ? strval($o['advisor_name']) : null),
                    ':advisor_commission' => floatval($o['advisorCommission'] ?? ($o['advisor_commission'] ?? 0)),
                    ':advisor_rate' => floatval($o['advisorRate'] ?? ($o['advisor_rate'] ?? 0)),
                    ':delivery_method' => $o['deliveryMethod'] ?? ($o['delivery_method'] ?? 'pos'),
                    ':pickup_branch_id' => intval($o['pickupBranchId'] ?? ($o['pickup_branch_id'] ?? 0)),
                    ':stock_deducted' => !empty($o['stockDeducted']) ? 1 : 0,
                    ':coupon_code' => !empty($o['couponCode']) ? strtoupper(trim(strval($o['couponCode']))) : (!empty($o['coupon_code']) ? strtoupper(trim(strval($o['coupon_code']))) : null)
                ]);
            }
        }
        elseif ($type === 'customers') {
            $stmt = $pdo->prepare("INSERT INTO `customers` (phone, `name`, cedula, email, notes, category, address, total_spent, order_count, last_order_date, order_ids, created_at) 
            VALUES (:p, :n, :cedula, :email, :notes, :category, :a, :t, :c, :d, :i, :ca) 
            ON DUPLICATE KEY UPDATE `name`=VALUES(`name`), cedula=COALESCE(NULLIF(VALUES(cedula), ''), customers.cedula), email=VALUES(email), notes=VALUES(notes), category=VALUES(category), address=VALUES(address), total_spent=VALUES(total_spent), order_count=VALUES(order_count), last_order_date=VALUES(last_order_date), order_ids=VALUES(order_ids), created_at=VALUES(created_at)");
            
            foreach ($items as $c) {
                if (empty($c['phone'])) continue;
                $orderIdsJson = is_string($c['orderIds'] ?? []) ? $c['orderIds'] : safeJsonEncode($c['orderIds'] ?? []);
                $categoryIn = strval($c['category'] ?? 'regular');
                if (!in_array($categoryIn, ['regular', 'vip', 'wholesale'])) $categoryIn = 'regular';
                $stmt->execute([
                    ':p' => $c['phone'], ':n' => $c['name'] ?? '', ':cedula' => $c['cedula'] ?? '', ':a' => $c['address'] ?? '', 
                    ':email' => strval($c['email'] ?? ''), ':notes' => strval($c['notes'] ?? ''), ':category' => $categoryIn,
                    ':t' => floatval($c['totalSpent'] ?? ($c['total_spent'] ?? 0)), 
                    ':c' => intval($c['orderCount'] ?? ($c['order_count'] ?? 0)), 
                    ':d' => intval($c['lastOrderDate'] ?? ($c['last_order_date'] ?? 0)), 
                    ':i' => $orderIdsJson,
                    ':ca' => !empty($c['createdAt']) ? intval($c['createdAt']) : (!empty($c['created_at']) ? intval($c['created_at']) : (time() * 1000))
                ]);
            }
        }
        elseif ($type === 'categories') {
            $stmt = $pdo->prepare("INSERT INTO `categories` (id, name, image) VALUES (:id, :name, :image) ON DUPLICATE KEY UPDATE name=VALUES(name), image=VALUES(image)");
            foreach ($items as $c) {
                if(empty($c['id'])) continue;
                $stmt->execute([':id' => $c['id'], ':name' => $c['name'] ?? '', ':image' => $c['image'] ?? '']);
            }
        }
        elseif ($type === 'users') {
            // Importación de Usuarios (Almacenados en tabla settings como JSON)
            $stmtU = $pdo->prepare("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'users' LIMIT 1");
            $stmtU->execute();
            $existingUsers = safeJsonDecode($stmtU->fetchColumn()) ?: [];
            $usersMap = [];
            foreach ($existingUsers as $eu) {
                $k = !empty($eu['id']) ? strval($eu['id']) : strtolower(trim($eu['username'] ?? ''));
                $usersMap[$k] = $eu;
            }

            foreach ($items as $u) {
                if (empty($u['username'])) continue;
                $uId = strval($u['id'] ?? generateUniqueId());
                $uKey = $uId ?: strtolower(trim($u['username']));
                $existingMatch = $usersMap[$uKey] ?? null;
                $rawPass = strval($u['password'] ?? '');
                $passToStore = !empty($rawPass) ? ((strlen($rawPass) === 64 && ctype_xdigit($rawPass)) ? $rawPass : hash('sha256', $rawPass)) : ($existingMatch['password'] ?? '');

                $usersMap[$uKey] = [
                    'id' => $uId,
                    'name' => $u['name'] ?? 'Usuario',
                    'username' => $u['username'],
                    'password' => $passToStore,
                    'role' => $u['role'] ?? 'seller',
                    'branchId' => intval($u['branchId'] ?? ($u['branch_id'] ?? 1)),
                    'assignedBranchId' => intval($u['assignedBranchId'] ?? ($u['assigned_branch_id'] ?? 0)),
                    'permissions' => is_array($u['permissions'] ?? null) ? $u['permissions'] : safeJsonDecode($u['permissions'] ?? '[]'),
                    'active' => isset($u['active']) ? (bool)$u['active'] : true,
                    'createdAt' => $u['createdAt'] ?? ($u['created_at'] ?? (time() * 1000))
                ];
            }
            $stmtSaveU = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES ('users', ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)");
            $stmtSaveU->execute([safeJsonEncode(array_values($usersMap))]);
        }
        elseif ($type === 'settings') {
            // Importación de Configuración Global (guardado clave por clave en tabla settings)
            $s = isset($items[0]) && is_array($items[0]) ? $items[0] : $items;
            if (is_array($s)) {
                $stmtS = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)");
                foreach ($s as $sk => $sv) {
                    if ($sk === 'app_secret') continue;
                    $sVal = is_bool($sv) ? ($sv ? 'true' : 'false') : (is_array($sv) || is_object($sv) ? safeJsonEncode($sv) : strval($sv));
                    $stmtS->execute([$sk, $sVal]);
                }
            }
        }
        
        $pdo->commit();
        jsonResponse(['status' => 'success', 'count' => count($items), 'skipped' => $skipped]);
    } catch (Exception $e) {
        $pdo->rollBack();
        jsonResponse(['error' => 'Batch Error', 'details' => $e->getMessage()], 500);
    }
}
?>
