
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
        
        elseif ($type === 'credit_accounts') {
            $stmt = $pdo->prepare("INSERT INTO `credit_accounts` (id, code, order_id, branch_id, customer_phone, phone_canon10, customer_name, credit_type, currency_anchor, rate_policy, origination_rate, principal_usd, down_payment_usd, financed_amount_usd, balance_usd, total_paid_usd, discount_usd, status, auto_remind, issued_at, due_at, paid_at, last_payment_at, seller_id, seller_name, notes)
            VALUES (:id, :code, :order_id, :branch_id, :customer_phone, :phone_canon10, :customer_name, :credit_type, :currency_anchor, :rate_policy, :origination_rate, :principal_usd, :down_payment_usd, :financed_amount_usd, :balance_usd, :total_paid_usd, :discount_usd, :status, :auto_remind, :issued_at, :due_at, :paid_at, :last_payment_at, :seller_id, :seller_name, :notes)
            ON DUPLICATE KEY UPDATE balance_usd=VALUES(balance_usd), total_paid_usd=VALUES(total_paid_usd), discount_usd=VALUES(discount_usd), status=VALUES(status), paid_at=VALUES(paid_at), last_payment_at=VALUES(last_payment_at)");
            foreach ($items as $ca) {
                if (empty($ca['id']) || empty($ca['code'])) continue;
                $stmt->execute([
                    ':id' => strval($ca['id']),
                    ':code' => strval($ca['code']),
                    ':order_id' => $ca['order_id'] ?? null,
                    ':branch_id' => intval($ca['branch_id'] ?? 1),
                    ':customer_phone' => strval($ca['customer_phone'] ?? ''),
                    ':phone_canon10' => strval($ca['phone_canon10'] ?? ''),
                    ':customer_name' => strval($ca['customer_name'] ?? 'Cliente'),
                    ':credit_type' => strval($ca['credit_type'] ?? 'open_account'),
                    ':currency_anchor' => strval($ca['currency_anchor'] ?? 'usd'),
                    ':rate_policy' => strval($ca['rate_policy'] ?? 'bcv'),
                    ':origination_rate' => floatval($ca['origination_rate'] ?? 0),
                    ':principal_usd' => floatval($ca['principal_usd'] ?? 0),
                    ':down_payment_usd' => floatval($ca['down_payment_usd'] ?? 0),
                    ':financed_amount_usd' => floatval($ca['financed_amount_usd'] ?? max(0, floatval($ca['principal_usd'] ?? 0) - floatval($ca['down_payment_usd'] ?? 0))),
                    ':balance_usd' => floatval($ca['balance_usd'] ?? 0),
                    ':total_paid_usd' => floatval($ca['total_paid_usd'] ?? 0),
                    ':discount_usd' => floatval($ca['discount_usd'] ?? 0),
                    ':status' => strval($ca['status'] ?? 'active'),
                    ':auto_remind' => !empty($ca['auto_remind']) ? 1 : 0,
                    ':issued_at' => intval($ca['issued_at'] ?? (time() * 1000)),
                    ':due_at' => !empty($ca['due_at']) ? intval($ca['due_at']) : null,
                    ':paid_at' => !empty($ca['paid_at']) ? intval($ca['paid_at']) : null,
                    ':last_payment_at' => !empty($ca['last_payment_at']) ? intval($ca['last_payment_at']) : null,
                    ':seller_id' => strval($ca['seller_id'] ?? 'system'),
                    ':seller_name' => strval($ca['seller_name'] ?? 'Admin'),
                    ':notes' => $ca['notes'] ?? null,
                ]);
            }
        }
        elseif ($type === 'credit_installments') {
            $stmt = $pdo->prepare("INSERT INTO `credit_installments` (id, credit_id, installment_no, due_date, amount_due_usd, paid_usd, status, paid_at)
            VALUES (:id, :credit_id, :installment_no, :due_date, :amount_due_usd, :paid_usd, :status, :paid_at)
            ON DUPLICATE KEY UPDATE paid_usd=VALUES(paid_usd), status=VALUES(status), paid_at=VALUES(paid_at)");
            foreach ($items as $ci) {
                if (empty($ci['id']) || empty($ci['credit_id'])) continue;
                $stmt->execute([
                    ':id' => strval($ci['id']),
                    ':credit_id' => strval($ci['credit_id']),
                    ':installment_no' => intval($ci['installment_no'] ?? 1),
                    ':due_date' => intval($ci['due_date'] ?? 0),
                    ':amount_due_usd' => floatval($ci['amount_due_usd'] ?? 0),
                    ':paid_usd' => floatval($ci['paid_usd'] ?? 0),
                    ':status' => strval($ci['status'] ?? 'pending'),
                    ':paid_at' => !empty($ci['paid_at']) ? intval($ci['paid_at']) : null,
                ]);
            }
        }
        elseif ($type === 'credit_ledger') {
            $stmt = $pdo->prepare("INSERT IGNORE INTO `credit_ledger` (id, receipt_code, credit_id, customer_phone, phone_canon10, branch_id, entry_type, direction, amount_usd, balance_after_usd, wallet_after_usd, payment_method, bank_name, currency_paid, amount_native, exchange_rate_used, rate_mode, reference_code, receipt_image_url, idempotency_key, reversed_entry_id, batch_group_id, created_by_id, created_by_name, notes, created_at)
            VALUES (:id, :receipt_code, :credit_id, :customer_phone, :phone_canon10, :branch_id, :entry_type, :direction, :amount_usd, :balance_after_usd, :wallet_after_usd, :payment_method, :bank_name, :currency_paid, :amount_native, :exchange_rate_used, :rate_mode, :reference_code, :receipt_image_url, :idempotency_key, :reversed_entry_id, :batch_group_id, :created_by_id, :created_by_name, :notes, :created_at)");
            foreach ($items as $cl) {
                if (empty($cl['id'])) continue;
                $stmt->execute([
                    ':id' => strval($cl['id']),
                    ':receipt_code' => $cl['receipt_code'] ?? null,
                    ':credit_id' => $cl['credit_id'] ?? null,
                    ':customer_phone' => strval($cl['customer_phone'] ?? ''),
                    ':phone_canon10' => strval($cl['phone_canon10'] ?? ''),
                    ':branch_id' => intval($cl['branch_id'] ?? 1),
                    ':entry_type' => strval($cl['entry_type'] ?? 'payment'),
                    ':direction' => strval($cl['direction'] ?? 'credit'),
                    ':amount_usd' => floatval($cl['amount_usd'] ?? 0),
                    ':balance_after_usd' => floatval($cl['balance_after_usd'] ?? 0),
                    ':wallet_after_usd' => floatval($cl['wallet_after_usd'] ?? 0),
                    ':payment_method' => $cl['payment_method'] ?? null,
                    ':bank_name' => $cl['bank_name'] ?? null,
                    ':currency_paid' => strval($cl['currency_paid'] ?? 'USD'),
                    ':amount_native' => floatval($cl['amount_native'] ?? 0),
                    ':exchange_rate_used' => floatval($cl['exchange_rate_used'] ?? 0),
                    ':rate_mode' => $cl['rate_mode'] ?? 'bcv',
                    ':reference_code' => $cl['reference_code'] ?? null,
                    ':receipt_image_url' => $cl['receipt_image_url'] ?? null,
                    ':idempotency_key' => $cl['idempotency_key'] ?? null,
                    ':reversed_entry_id' => $cl['reversed_entry_id'] ?? null,
                    ':batch_group_id' => $cl['batch_group_id'] ?? null,
                    ':created_by_id' => strval($cl['created_by_id'] ?? 'system'),
                    ':created_by_name' => strval($cl['created_by_name'] ?? 'Admin'),
                    ':notes' => $cl['notes'] ?? null,
                    ':created_at' => intval($cl['created_at'] ?? (time() * 1000)),
                ]);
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
