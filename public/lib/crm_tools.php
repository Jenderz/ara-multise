<?php

/**
 * ARA CRM — 9 HERRAMIENTAS PHP DEL AGENTE IA + COPILOTO EJECUTIVO + FILTRO ANTI-ALUCINACIÓN
 *
 * Reglas de seguridad:
 * - Ninguna tool expone `cost`, márgenes ni datos de otros clientes.
 * - `estado_pedido` y `actualizar_presupuesto` usan estrictamente el `telefono_canonico`
 *   inyectado por el backend (últimos 10 dígitos), jamás manipulable por el usuario.
 * - `crear_presupuesto` y `actualizar_presupuesto` recalculan precios 100% en PHP desde MySQL
 *   y solo operan en `status = 'pending'` (`stock_deducted = 0`).
 */

require_once __DIR__ . '/crm_common.php';
require_once __DIR__ . '/crm_png.php';

if (!function_exists('crmGetCustomerToolDefinitions')) {
    function crmGetCustomerToolDefinitions($pdo = null)
    {
        $tools = [
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'buscar_productos',
                    'description' => 'Busca productos reales en el catálogo por nombre, código, código de barras o categoría. Devuelve precio en USD/Bs y stock disponible.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'query'     => ['type' => 'string', 'description' => 'Texto o palabras clave de búsqueda (ej. filtro aceite, cadena oro, pestañas)'],
                            'categoria' => ['type' => 'string', 'description' => 'Nombre opcional de categoría para filtrar'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'detalle_producto',
                    'description' => 'Obtiene variantes (tallas, colores, medidas), precios exactos y stock desglosado por cada sede activa de un producto.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'description' => 'ID o código SKU del producto'],
                        ],
                        'required' => ['id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'listar_categorias',
                    'description' => 'Lista las categorías disponibles en la tienda.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => new \stdClass(),
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'info_tienda',
                    'description' => 'Obtiene sedes activas, direcciones, horarios de atención, métodos de pago aceptados y tasa de cambio vigente.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => new \stdClass(),
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'estado_pedido',
                    'description' => 'Consulta los pedidos recientes y su estado del cliente actual usando su número verificado.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => new \stdClass(),
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'crear_presupuesto',
                    'description' => 'Crea un presupuesto formal en estado pending (sin descontar inventario), calcula precios oficiales, genera la imagen PNG y la envía al cliente por WhatsApp.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'items' => [
                                'type'  => 'array',
                                'items' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'product_id' => ['type' => 'string', 'description' => 'ID del producto'],
                                        'variant_id' => ['type' => 'string', 'description' => 'ID opcional de variante elegida'],
                                        'quantity'   => ['type' => 'integer', 'description' => 'Cantidad solicitada (>= 1)'],
                                    ],
                                    'required' => ['product_id', 'quantity'],
                                ],
                            ],
                            'delivery_method' => ['type' => 'string', 'enum' => ['delivery', 'pickup'], 'description' => 'delivery o pickup (retiro en sede)'],
                            'pickup_branch_id'=> ['type' => 'integer', 'description' => 'ID de sede si eligió pickup'],
                            'nota'            => ['type' => 'string', 'description' => 'Dirección o nota opcional del cliente'],
                        ],
                        'required' => ['items'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'actualizar_presupuesto',
                    'description' => 'Edita los productos o cantidades de un presupuesto existente en estado pending de este mismo cliente y reenvía la imagen PNG actualizada.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'order_id' => ['type' => 'string', 'description' => 'ID o prefijo corto del presupuesto pending a editar'],
                            'items'    => [
                                'type'  => 'array',
                                'items' => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'product_id' => ['type' => 'string'],
                                        'variant_id' => ['type' => 'string'],
                                        'quantity'   => ['type' => 'integer'],
                                    ],
                                    'required' => ['product_id', 'quantity'],
                                ],
                            ],
                            'nota' => ['type' => 'string'],
                        ],
                        'required' => ['order_id', 'items'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'enviar_ficha_producto',
                    'description' => 'Envía la fotografía real del producto y su enlace directo en la tienda web al WhatsApp del cliente.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'id' => ['type' => 'string', 'description' => 'ID del producto'],
                        ],
                        'required' => ['id'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'escalar_a_humano',
                    'description' => 'Pasa la conversación a un asesor humano, silencia al bot temporalmente y envía notificación inmediata al equipo.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'motivo' => ['type' => 'string', 'description' => 'Resumen breve de por qué requiere asesor humano'],
                        ],
                        'required' => ['motivo'],
                    ],
                ],
            ],
        ];

        try {
            if ($pdo && is_file(__DIR__ . '/credits_ledger.php')) {
                require_once __DIR__ . '/credits_ledger.php';
                if (function_exists('creditsIsPluginEnabled') && creditsIsPluginEnabled($pdo)) {
                    $tools[] = [
                        'type' => 'function',
                        'function' => [
                            'name'        => 'estado_credito',
                            'description' => 'Consulta únicamente para este cliente su saldo pendiente de crédito/fiado, cuentas abiertas, fecha acordada y saldo a favor en tienda.',
                            'parameters'  => ['type' => 'object', 'properties' => new \stdClass()],
                        ],
                    ];
                }
            }
        } catch (\Throwable $e) {
        }

        return $tools;
    }
}

if (!function_exists('crmGetOwnerToolDefinitions')) {
    function crmGetOwnerToolDefinitions($pdo = null)
    {
        $tools = [
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'resumen_ventas_hoy',
                    'description' => 'Obtiene ventas del día de hoy, total facturado, métodos de pago y pedidos pendientes.',
                    'parameters'  => ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'alertas_stock_bajo',
                    'description' => 'Lista productos con inventario igual o por debajo de su stock mínimo configurado.',
                    'parameters'  => ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'buscar_productos',
                    'description' => 'Consulta precios y existencias reales en inventario.',
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => [
                            'query' => ['type' => 'string'],
                        ],
                        'required' => ['query'],
                    ],
                ],
            ],
            [
                'type' => 'function',
                'function' => [
                    'name'        => 'info_tienda',
                    'description' => 'Consulta sedes activas y tasa de cambio vigente.',
                    'parameters'  => ['type' => 'object', 'properties' => new \stdClass()],
                ],
            ],
        ];

        try {
            if ($pdo && is_file(__DIR__ . '/credits_ledger.php')) {
                require_once __DIR__ . '/credits_ledger.php';
                if (function_exists('creditsIsPluginEnabled') && creditsIsPluginEnabled($pdo)) {
                    $tools[] = [
                        'type' => 'function',
                        'function' => [
                            'name'        => 'resumen_cartera_creditos',
                            'description' => 'Obtiene la cartera por cobrar (fiados), cuentas vencidas, abonos cobrados hoy y comprobantes pendientes de verificación.',
                            'parameters'  => ['type' => 'object', 'properties' => new \stdClass()],
                        ],
                    ];
                }
            }
        } catch (\Throwable $e) {
        }

        return $tools;
    }
}

if (!function_exists('crmRecordQuotedPrice')) {
    function crmRecordQuotedPrice(&$turnCtx, $price)
    {
        $val = round(floatval($price), 2);
        if ($val > 0) {
            $turnCtx['quoted_prices'][] = $val;
            $rate = floatval($turnCtx['active_rate'] ?? 0);
            if ($rate > 0) {
                $turnCtx['quoted_prices'][] = round($val * $rate, 2);
            }
        }
    }
}

if (!function_exists('crmLoadProductInventoryMaps')) {
    function crmLoadProductInventoryMaps($pdo, $itemIds)
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('strval', $itemIds))));
        if (empty($cleanIds)) return [[], []];

        $ph = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $pdo->prepare("
            SELECT i.product_id, i.branch_id, b.name AS branch_name, i.stock
            FROM `inventory` i
            INNER JOIN `branches` b ON b.id = i.branch_id AND b.is_active = 1
            WHERE i.branch_id > 0 AND i.product_id IN ($ph)
        ");
        $stmt->execute($cleanIds);

        $byBranch = [];
        $totals = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $pid = (string)$row['product_id'];
            $stk = intval($row['stock']);
            $totals[$pid] = ($totals[$pid] ?? 0) + $stk;
            $byBranch[$pid][] = [
                'branch_id'   => intval($row['branch_id']),
                'branch_name' => (string)$row['branch_name'],
                'stock'       => $stk,
            ];
        }
        return [$totals, $byBranch];
    }
}

if (!function_exists('crmBuildTokenSearchVariants')) {
    /**
     * Genera variantes ligeras de búsqueda (singular/plural y sinónimos locales comunes)
     * para reducir falsos "no encontrado" cuando el cliente usa jerga venezolana.
     */
    function crmBuildTokenSearchVariants($token)
    {
        $low = mb_strtolower(trim((string)$token), 'UTF-8');
        if ($low === '') return [];
        $variants = [$low];

        $len = mb_strlen($low, 'UTF-8');
        if ($len > 4 && substr($low, -2) === 'es') {
            $variants[] = substr($low, 0, -2);
        } elseif ($len > 3 && substr($low, -1) === 's') {
            $variants[] = substr($low, 0, -1);
        }

        $synMap = [
            'franela'   => ['camiseta', 'camisa', 'polo'],
            'franelas'  => ['camiseta', 'camisa', 'polo'],
            'camiseta'  => ['franela', 'camisa'],
            'chemise'   => ['polo', 'camisa'],
            'mono'      => ['jogger', 'pantalon'],
            'bluejean'  => ['jean', 'pantalon'],
            'jean'      => ['pantalon', 'bluejean'],
            'zapato'    => ['calzado', 'zapatilla', 'tenis'],
            'zapatos'   => ['calzado', 'zapatilla', 'tenis'],
            'goma'      => ['tenis', 'zapatilla', 'calzado'],
            'gomas'     => ['tenis', 'zapatilla', 'calzado'],
            'caucho'    => ['neumatico', 'llanta'],
            'cauchos'   => ['neumatico', 'llanta'],
            'pila'      => ['bateria'],
            'pilas'     => ['bateria'],
            'celular'   => ['telefono', 'smartphone'],
            'telefono'  => ['celular', 'smartphone'],
            'forro'     => ['funda', 'estuche', 'case'],
            'vidrio'    => ['mica', 'templado'],
            'zarcillo'  => ['arete', 'pantalla'],
            'zarcillos' => ['arete', 'pantallas'],
            'prenda'    => ['cadena', 'collar', 'pulsera', 'anillo'],
            'combo'     => ['kit', 'pack'],
        ];
        if (isset($synMap[$low])) {
            foreach ($synMap[$low] as $alt) {
                $variants[] = $alt;
            }
        }
        return array_values(array_unique($variants));
    }
}

if (!function_exists('crmExecuteTool')) {
    /**
     * Ejecuta una tool invocada por el modelo IA y retorna resultado JSON-serializable.
     */
    function crmExecuteTool($pdo, $toolName, $args, $conv, $crmSettings, $storeCtx, &$turnCtx)
    {
        $args = is_array($args) ? $args : [];
        $canon10 = (string)($turnCtx['canonical_phone_10'] ?? crmCanonicalPhone10($conv['customer_phone'] ?? ''));
        $activeRate = floatval($storeCtx['activeRate'] ?? 0);
        $turnCtx['active_rate'] = $activeRate;
        $symbol = (string)($storeCtx['currencySymbol'] ?? '$');
        $sandbox = !empty($turnCtx['sandbox']);
        $tenantDomain = (string)($turnCtx['tenant_domain'] ?? (defined('TENANT_DOMAIN') ? TENANT_DOMAIN : 'localhost'));

        switch ($toolName) {
            case 'buscar_productos': {
                $query = trim((string)($args['query'] ?? ''));
                $cat   = trim((string)($args['categoria'] ?? ''));
                $stopwords = ['de', 'del', 'la', 'el', 'los', 'las', 'un', 'una', 'unos', 'unas', 'para', 'por', 'con', 'en', 'y', 'o'];
                $rawTokens = array_values(array_filter(preg_split('/\s+/', $query) ?: [], fn($t) => mb_strlen($t, 'UTF-8') >= 2));
                $tokens = array_values(array_filter($rawTokens, fn($t) => !in_array(mb_strtolower($t, 'UTF-8'), $stopwords, true)));
                if (empty($tokens) && !empty($rawTokens)) {
                    $tokens = $rawTokens;
                }
                if (empty($tokens) && $query !== '') {
                    $tokens = [$query];
                }

                $where = ["p.is_visible = 1"];
                $params = [];
                foreach (array_slice($tokens, 0, 5) as $idx => $tok) {
                    $variants = crmBuildTokenSearchVariants($tok);
                    $orParts = [];
                    foreach ($variants as $vIdx => $variant) {
                        $k = ":tok{$idx}_{$vIdx}";
                        $orParts[] = "(p.title LIKE {$k} OR p.code LIKE {$k} OR p.barcode_ean LIKE {$k} OR p.category LIKE {$k} OR p.extra_categories LIKE {$k} OR p.description LIKE {$k})";
                        $params[$k] = '%' . $variant . '%';
                    }
                    $where[] = '(' . implode(' OR ', $orParts) . ')';
                }
                if ($cat !== '') {
                    $where[] = "(p.category LIKE :cat OR p.extra_categories LIKE :cat)";
                    $params[':cat'] = '%' . $cat . '%';
                }

                $sql = "SELECT p.id, p.code, p.title, p.category, p.price, p.sale_price, p.variants, p.track_stock, p.pricing_type, p.metal_type, p.weight_gram, p.making_cost, p.making_cost_type
                        FROM `products` p
                        WHERE " . implode(' AND ', $where) . "
                        ORDER BY p.is_featured DESC, p.created_at DESC
                        LIMIT 6";
                $st = $pdo->prepare($sql);
                $st->execute($params);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                if (empty($rows)) {
                    if ($query !== '' && !$sandbox) {
                        try {
                            $pdo->prepare("INSERT INTO `crm_missed_searches` (`id`, `query_text`, `customer_phone`, `reason`, `created_at`) VALUES (?, ?, ?, 'not_found', ?)")
                                ->execute(['ms_' . bin2hex(random_bytes(8)), substr($query, 0, 250), $canon10 ?: null, intval(microtime(true) * 1000)]);
                        } catch (\Throwable $e) {
                        }
                    }
                    return ['found' => 0, 'products' => [], 'note' => 'No hay coincidencias en catálogo.'];
                }

                $allIds = [];
                foreach ($rows as $r) {
                    $allIds[] = (string)$r['id'];
                    $vars = json_decode((string)$r['variants'], true);
                    if (is_array($vars)) {
                        foreach ($vars as $v) {
                            if (!empty($v['id'])) $allIds[] = (string)$v['id'];
                        }
                    }
                }
                [$totalsMap, $byBranchMap] = crmLoadProductInventoryMaps($pdo, $allIds);

                $out = [];
                $anyStock = false;
                foreach ($rows as $r) {
                    $pid = (string)$r['id'];
                    $vars = json_decode((string)$r['variants'], true);
                    $tracks = !isset($r['track_stock']) || !empty($r['track_stock']);

                    $avail = 0;
                    if (is_array($vars) && !empty($vars)) {
                        foreach ($vars as $v) {
                            $vid = (string)($v['id'] ?? '');
                            if ($vid !== '') $avail += intval($totalsMap[$vid] ?? 0);
                        }
                    } else {
                        $avail = intval($totalsMap[$pid] ?? 0);
                    }
                    if (!$tracks || $avail > 0) $anyStock = true;

                    $priceUsd = crmComputeProductPrice($r, null, $storeCtx);
                    crmRecordQuotedPrice($turnCtx, $priceUsd);
                    $entry = [
                        'id'             => $pid,
                        'code'           => (string)($r['code'] ?? ''),
                        'title'          => (string)($r['title'] ?? ''),
                        'category'       => (string)($r['category'] ?? ''),
                        'price_usd'      => $priceUsd,
                        'currency'       => $symbol,
                        'price_bs'       => $activeRate > 0 ? round($priceUsd * $activeRate, 2) : null,
                        'available_stock'=> $tracks ? $avail : 'Disponible (bajo pedido)',
                        'has_variants'   => is_array($vars) && !empty($vars),
                    ];
                    if (!$tracks || $avail > 0) {
                        $entry['branches'] = $byBranchMap[$pid] ?? [];
                    }
                    $out[] = $entry;
                }

                if (!$anyStock && $query !== '' && !$sandbox) {
                    try {
                        $pdo->prepare("INSERT INTO `crm_missed_searches` (`id`, `query_text`, `customer_phone`, `reason`, `created_at`) VALUES (?, ?, ?, 'out_of_stock', ?)")
                            ->execute(['ms_' . bin2hex(random_bytes(8)), substr($query, 0, 250), $canon10 ?: null, intval(microtime(true) * 1000)]);
                    } catch (\Throwable $e) {
                    }
                }

                return ['found' => count($out), 'active_rate_bs' => $activeRate, 'products' => $out];
            }

            case 'detalle_producto': {
                $id = trim((string)($args['id'] ?? ''));
                if ($id === '') return ['error' => 'ID de producto requerido'];

                $st = $pdo->prepare("SELECT * FROM `products` WHERE (`id` = ? OR `code` = ?) AND `is_visible` = 1 LIMIT 1");
                $st->execute([$id, $id]);
                $p = $st->fetch(PDO::FETCH_ASSOC);
                if (!$p) return ['error' => 'Producto no encontrado o no visible'];

                $pid = (string)$p['id'];
                $vars = json_decode((string)$p['variants'], true);
                if (!is_array($vars)) $vars = [];

                $ids = [$pid];
                foreach ($vars as $v) {
                    if (!empty($v['id'])) $ids[] = (string)$v['id'];
                }
                [$totalsMap, $byBranchMap] = crmLoadProductInventoryMaps($pdo, $ids);
                $tracks = !isset($p['track_stock']) || !empty($p['track_stock']);

                $basePrice = crmComputeProductPrice($p, null, $storeCtx);
                crmRecordQuotedPrice($turnCtx, $basePrice);

                $varOut = [];
                foreach ($vars as $v) {
                    $vid = (string)($v['id'] ?? '');
                    $vPrice = crmComputeProductPrice($p, $v, $storeCtx);
                    crmRecordQuotedPrice($turnCtx, $vPrice);
                    $vStock = intval($totalsMap[$vid] ?? 0);
                    $varOut[] = [
                        'variant_id'  => $vid,
                        'sku'         => (string)($v['sku'] ?? ''),
                        'selections'  => $v['selections'] ?? [],
                        'price_usd'   => $vPrice,
                        'price_bs'    => $activeRate > 0 ? round($vPrice * $activeRate, 2) : null,
                        'stock'       => $tracks ? $vStock : 'Disponible',
                        'branches'    => $byBranchMap[$vid] ?? [],
                    ];
                }

                return [
                    'id'              => $pid,
                    'code'            => (string)($p['code'] ?? ''),
                    'title'           => (string)$p['title'],
                    'description'     => substr(strip_tags((string)($p['description'] ?? '')), 0, 300),
                    'category'        => (string)($p['category'] ?? ''),
                    'pricing_type'    => (string)($p['pricing_type'] ?? 'fixed'),
                    'weight_gram'     => floatval($p['weight_gram'] ?? 0),
                    'metal_type'      => $p['metal_type'] ?: null,
                    'price_usd'       => $basePrice,
                    'price_bs'        => $activeRate > 0 ? round($basePrice * $activeRate, 2) : null,
                    'available_stock' => $tracks ? intval($totalsMap[$pid] ?? 0) : 'Disponible',
                    'branches'        => $byBranchMap[$pid] ?? [],
                    'variants'        => $varOut,
                ];
            }

            case 'listar_categorias': {
                $cats = $pdo->query("SELECT `id`, `name` FROM `categories` ORDER BY `name` ASC")->fetchAll(PDO::FETCH_ASSOC);
                return ['categories' => $cats];
            }

            case 'info_tienda': {
                $st = $storeCtx['settings'] ?? [];
                $payMethods = [];
                if (!empty($st['paymentMethods']) && is_array($st['paymentMethods'])) {
                    foreach ($st['paymentMethods'] as $pm) {
                        if (!empty($pm['isActive'])) {
                            $payMethods[] = ['name' => $pm['name'], 'type' => $pm['type'] ?? 'bank'];
                        }
                    }
                }
                return [
                    'store_name'      => (string)($st['storeName'] ?? 'Tienda ARA'),
                    'whatsapp'        => (string)($st['whatsappNumber'] ?? ''),
                    'address'         => (string)($st['contactAddress'] ?? ''),
                    'business_hours'  => (string)($st['businessHours'] ?? ''),
                    'currency_symbol' => $symbol,
                    'rate_mode'       => (string)($storeCtx['rateMode'] ?? 'bcv'),
                    'active_rate_bs'  => $activeRate,
                    'branches'        => $storeCtx['branches'] ?? [],
                    'payment_methods' => $payMethods,
                ];
            }

            case 'estado_pedido': {
                if ($canon10 === '') return ['orders' => [], 'note' => 'No hay teléfono verificado del cliente'];
                $st = $pdo->prepare("
                    SELECT `id`, `status`, `total`, `subtotal`, `discount`, `delivery_method`, `pickup_branch_id`, `date`, `items`
                    FROM `orders`
                    WHERE RIGHT(REPLACE(REPLACE(`customer_phone`, '+', ''), ' ', ''), 10) = ?
                    ORDER BY `date` DESC
                    LIMIT 5
                ");
                $st->execute([$canon10]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
                $out = [];
                foreach ($rows as $o) {
                    $tot = round(floatval($o['total']), 2);
                    crmRecordQuotedPrice($turnCtx, $tot);
                    $items = json_decode((string)$o['items'], true) ?: [];
                    $itemsSummary = array_map(fn($it) => ($it['quantity'] ?? 1) . 'x ' . ($it['productTitle'] ?? ''), array_slice($items, 0, 5));
                    $out[] = [
                        'order_id'        => (string)$o['id'],
                        'short_id'        => strtoupper(substr((string)$o['id'], 0, 8)),
                        'status'          => (string)$o['status'],
                        'total_usd'       => $tot,
                        'total_bs'        => $activeRate > 0 ? round($tot * $activeRate, 2) : null,
                        'delivery_method' => (string)$o['delivery_method'],
                        'date'            => date('d/m/Y H:i', intval($o['date'] > 9999999999 ? $o['date'] / 1000 : $o['date'])),
                        'items'           => $itemsSummary,
                    ];
                }
                return ['orders' => $out];
            }

            case 'crear_presupuesto':
            case 'actualizar_presupuesto': {
                $isUpdate = ($toolName === 'actualizar_presupuesto');
                $reqItems = $args['items'] ?? [];
                if (!is_array($reqItems) || empty($reqItems)) {
                    return ['error' => 'Debes indicar al menos un producto para el presupuesto.'];
                }

                $existingOrder = null;
                if ($isUpdate) {
                    $targetId = trim((string)($args['order_id'] ?? ''));
                    if ($targetId === '' || $canon10 === '') {
                        return ['error' => 'order_id y teléfono verificado son requeridos para actualizar presupuesto.'];
                    }
                    $stOrd = $pdo->prepare("
                        SELECT * FROM `orders`
                        WHERE (`id` = ? OR `id` LIKE ?)
                          AND RIGHT(REPLACE(REPLACE(`customer_phone`, '+', ''), ' ', ''), 10) = ?
                          AND `status` = 'pending'
                        ORDER BY `date` DESC
                        LIMIT 1
                    ");
                    $stOrd->execute([$targetId, $targetId . '%', $canon10]);
                    $existingOrder = $stOrd->fetch(PDO::FETCH_ASSOC);
                    if (!$existingOrder) {
                        return ['error' => 'No se encontró un presupuesto pendiente (pending) perteneciente a este cliente con ese ID.'];
                    }
                }

                // Recalcular ítems y precios 100% desde MySQL (cero confianza en precios LLM)
                $builtItems = [];
                $stockWarnings = [];
                $subtotal = 0.0;
                $stProd = $pdo->prepare("SELECT * FROM `products` WHERE (`id` = ? OR `code` = ?) AND `is_visible` = 1 LIMIT 1");

                foreach ($reqItems as $reqIt) {
                    $pid = trim((string)($reqIt['product_id'] ?? ''));
                    $vid = trim((string)($reqIt['variant_id'] ?? ''));
                    $qty = max(1, min(999, intval($reqIt['quantity'] ?? 1)));
                    if ($pid === '') continue;

                    $stProd->execute([$pid, $pid]);
                    $pRow = $stProd->fetch(PDO::FETCH_ASSOC);
                    if (!$pRow) {
                        return ['error' => "Producto '{$pid}' no existe o no está disponible."];
                    }

                    $variants = json_decode((string)$pRow['variants'], true);
                    $chosenVar = null;
                    if ($vid !== '' && is_array($variants)) {
                        foreach ($variants as $v) {
                            if (strval($v['id'] ?? '') === $vid || strval($v['sku'] ?? '') === $vid) {
                                $chosenVar = $v;
                                break;
                            }
                        }
                    }

                    $tracks = !isset($pRow['track_stock']) || !empty($pRow['track_stock']);
                    if ($tracks) {
                        $lookupId = $chosenVar && !empty($chosenVar['id']) ? (string)$chosenVar['id'] : (string)$pRow['id'];
                        [$stkTotals] = crmLoadProductInventoryMaps($pdo, [$lookupId]);
                        $availQty = intval($stkTotals[$lookupId] ?? 0);
                        if ($availQty < $qty) {
                            $stockWarnings[] = "{$pRow['title']}: solicitado {$qty}, disponible actual {$availQty}";
                        }
                    }

                    $unitPrice = crmComputeProductPrice($pRow, $chosenVar, $storeCtx);
                    crmRecordQuotedPrice($turnCtx, $unitPrice);
                    $lineTotal = round($unitPrice * $qty, 2);
                    crmRecordQuotedPrice($turnCtx, $lineTotal);
                    $subtotal += $lineTotal;

                    $imgs = json_decode((string)$pRow['images'], true);
                    $builtItems[] = [
                        'cartId'          => 'crm-' . $pRow['id'] . '-' . ($chosenVar['id'] ?? 'base') . '-' . time(),
                        'productId'       => (string)$pRow['id'],
                        'productTitle'    => (string)$pRow['title'],
                        'variantId'       => $chosenVar ? (string)$chosenVar['id'] : null,
                        'variantSku'      => $chosenVar ? (string)($chosenVar['sku'] ?? $pRow['code']) : (string)$pRow['code'],
                        'selectedOptions' => $chosenVar && is_array($chosenVar['selections'] ?? null) ? $chosenVar['selections'] : new \stdClass(),
                        'price'           => $unitPrice,
                        'quantity'        => $qty,
                        'image'           => ($chosenVar['image'] ?? '') ?: (is_array($imgs) && !empty($imgs[0]) ? (string)$imgs[0] : ''),
                    ];
                }

                if (empty($builtItems)) {
                    return ['error' => 'No se pudieron validar productos para el presupuesto.'];
                }

                $subtotal = round($subtotal, 2);
                $discount = $existingOrder ? floatval($existingOrder['discount'] ?? 0) : 0.0;
                $total    = max(0.0, round($subtotal - $discount, 2));
                crmRecordQuotedPrice($turnCtx, $subtotal);
                crmRecordQuotedPrice($turnCtx, $total);

                $branches = $storeCtx['branches'] ?? [];
                $defaultBranchId = !empty($branches[0]['id']) ? intval($branches[0]['id']) : 1;
                $deliveryMethod = $existingOrder
                    ? (string)($existingOrder['delivery_method'] ?: 'delivery')
                    : (in_array(($args['delivery_method'] ?? ''), ['delivery', 'pickup'], true) ? $args['delivery_method'] : 'delivery');
                $pickupBranchId = $existingOrder
                    ? intval($existingOrder['pickup_branch_id'] ?? 0)
                    : ($deliveryMethod === 'pickup' ? intval($args['pickup_branch_id'] ?? $defaultBranchId) : 0);
                $branchId = $pickupBranchId > 0 ? $pickupBranchId : ($existingOrder ? intval($existingOrder['branch_id']) : $defaultBranchId);

                $custName = trim((string)($conv['customer_name'] ?? '')) ?: 'Cliente WhatsApp';
                $custPhone = trim((string)($conv['customer_phone'] ?? ''));
                $custAddr = trim((string)($args['nota'] ?? ($existingOrder['customer_address'] ?? '')));

                $orderId = $existingOrder ? (string)$existingOrder['id'] : ('PRE-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)));
                $nowMs = intval(microtime(true) * 1000);

                $orderPayload = [
                    'id'               => $orderId,
                    'branch_id'        => $branchId,
                    'customer_name'    => $custName,
                    'customer_phone'   => $custPhone,
                    'customer_address' => $custAddr,
                    'items'            => $builtItems,
                    'subtotal'         => $subtotal,
                    'discount'         => $discount,
                    'total'            => $total,
                    'status'           => 'pending',
                    'date'             => $existingOrder ? intval($existingOrder['date']) : $nowMs,
                    'delivery_method'  => $deliveryMethod,
                    'pickup_branch_id' => $pickupBranchId,
                ];

                if (!$sandbox) {
                    $itemsJson = json_encode($builtItems, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    if ($existingOrder) {
                        $pdo->prepare("
                            UPDATE `orders`
                            SET `items` = ?, `subtotal` = ?, `total` = ?, `customer_address` = ?
                            WHERE `id` = ? AND `status` = 'pending'
                        ")->execute([$itemsJson, $subtotal, $total, $custAddr, $orderId]);
                    } else {
                        $sellerLabel = 'Atención WhatsApp';
                        try {
                            require_once __DIR__ . '/crm_notify.php';
                            $ncfg = crmGetNotifyConfig($pdo);
                            if (!empty($ncfg['advisor_alias'])) {
                                $sellerLabel = (string)$ncfg['advisor_alias'];
                            }
                        } catch (\Throwable $e) {
                        }
                        $pdo->prepare("
                            INSERT INTO `orders` (`id`, `branch_id`, `customer_name`, `customer_phone`, `customer_address`, `items`, `subtotal`, `discount`, `total`, `status`, `date`, `payment_method`, `seller_id`, `seller_name`, `delivery_method`, `pickup_branch_id`, `stock_deducted`)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', ?, 'Por Definir', 'ara-crm-bot', ?, ?, ?, 0)
                        ")->execute([$orderId, $branchId, $custName, $custPhone, $custAddr, $itemsJson, $subtotal, $discount, $total, $nowMs, $sellerLabel, $deliveryMethod, $pickupBranchId]);
                    }
                }

                $pngInfo = crmGenerateBudgetPng($pdo, $orderPayload, $storeCtx);
                $sentImg = false;
                if (!$sandbox && $pngInfo && !empty($conv['remote_jid']) && !empty($crmSettings['evolution_instance'])) {
                    $caption = ($isUpdate ? "*Presupuesto actualizado #{$orderId}*" : "*Presupuesto #{$orderId}*")
                        . "\nTotal: {$symbol}" . number_format($total, 2)
                        . ($activeRate > 0 ? " (Bs " . number_format($total * $activeRate, 2, ',', '.') . ")" : '')
                        . "\n\nCuando hagas el pago envíanos el capture por aquí.";
                    [$resMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', 'image', $caption, $pngInfo['url'], $orderId);
                    try {
                        $evoRes = crmSendWhatsAppMedia(
                            $crmSettings,
                            $conv['remote_jid'],
                            'image',
                            $pngInfo['base64'],
                            $caption,
                            $pngInfo['fileName'],
                            'image/png'
                        );
                        $waId = crmExtractWaMessageId($evoRes);
                        crmFinalizeOutgoingMessage($pdo, $resMsgId, $conv['id'], 'image', $caption, $waId);
                        $sentImg = true;
                    } catch (\Throwable $e) {
                        crmFinalizeOutgoingMessage($pdo, $resMsgId, $conv['id'], 'image', $caption, null, [], true);
                        error_log('[ARA CRM Tool PNG Send] ' . $e->getMessage());
                    }
                }

                return [
                    'ok'             => true,
                    'sandbox'        => $sandbox,
                    'order_id'       => $orderId,
                    'status'         => 'pending',
                    'subtotal_usd'   => $subtotal,
                    'total_usd'      => $total,
                    'total_bs'       => $activeRate > 0 ? round($total * $activeRate, 2) : null,
                    'image_sent'     => $sentImg,
                    'image_url'      => $pngInfo['url'] ?? null,
                    'stock_warnings' => $stockWarnings,
                    'note'           => $sentImg
                        ? 'La imagen del presupuesto con precios y datos ya se envió al chat. Responde con UNA frase corta natural (ej. preguntando si desea cambiar algo o si necesita los datos de pago), SIN volver a listar los productos ni montos.'
                        : 'Presupuesto generado.',
                ];
            }

            case 'enviar_ficha_producto': {
                $id = trim((string)($args['id'] ?? ''));
                if ($id === '') return ['error' => 'ID de producto requerido'];

                $st = $pdo->prepare("SELECT * FROM `products` WHERE (`id` = ? OR `code` = ?) AND `is_visible` = 1 LIMIT 1");
                $st->execute([$id, $id]);
                $p = $st->fetch(PDO::FETCH_ASSOC);
                if (!$p) return ['error' => 'Producto no encontrado'];

                $priceUsd = crmComputeProductPrice($p, null, $storeCtx);
                crmRecordQuotedPrice($turnCtx, $priceUsd);

                $slug = crmSlugify($p['title']) . '--' . $p['id'];
                $productUrl = "https://{$tenantDomain}/product/{$slug}";
                $imgs = json_decode((string)$p['images'], true);
                $firstImg = (is_array($imgs) && !empty($imgs[0])) ? (string)$imgs[0] : '';

                $caption = "*{$p['title']}*\nPrecio: {$symbol}" . number_format($priceUsd, 2)
                    . ($activeRate > 0 ? " (Bs " . number_format($priceUsd * $activeRate, 2, ',', '.') . ")" : '')
                    . "\nVer en tienda: {$productUrl}";

                $sent = false;
                if (!$sandbox && !empty($conv['remote_jid']) && !empty($crmSettings['evolution_instance'])) {
                    $mediaPayload = null;
                    $mime = 'image/jpeg';
                    $ext = 'jpg';
                    if ($firstImg !== '') {
                        if (preg_match('#^data:(image/[a-zA-Z0-9.+-]+);base64,(.+)$#s', $firstImg, $dm)) {
                            $mime = strtolower($dm[1]);
                            $ext = strpos($mime, 'png') !== false ? 'png' : (strpos($mime, 'webp') !== false ? 'webp' : 'jpg');
                            $mediaPayload = $dm[2];
                        } elseif (strpos($firstImg, 'http') === 0) {
                            $parsed = parse_url($firstImg);
                            $imgHost = strtolower((string)($parsed['host'] ?? ''));
                            $relPath = (string)($parsed['path'] ?? '');
                            $cleanTenantHost = strtolower(preg_replace('/^www\./i', '', $tenantDomain));
                            $cleanImgHost = preg_replace('/^www\./i', '', $imgHost);
                            $sameHost = ($cleanImgHost !== '' && $cleanImgHost === $cleanTenantHost);
                            $safeRel = ($relPath !== '' && strpos($relPath, '..') === false && strpos($relPath, '/uploads/') === 0);
                            $localCandidate = ($sameHost && $safeRel && defined('TENANT_ROOT')) ? (TENANT_ROOT . $relPath) : '';
                            if ($localCandidate !== '' && is_file($localCandidate)) {
                                $mediaPayload = base64_encode(file_get_contents($localCandidate));
                                $lowPath = strtolower($relPath);
                                if (substr($lowPath, -4) === '.png') { $mime = 'image/png'; $ext = 'png'; }
                                elseif (substr($lowPath, -5) === '.webp') { $mime = 'image/webp'; $ext = 'webp'; }
                            } else {
                                $mediaPayload = $firstImg;
                            }
                        } elseif (defined('TENANT_ROOT') && strpos($firstImg, '..') === false && is_file(TENANT_ROOT . '/' . ltrim($firstImg, '/'))) {
                            $localCandidate = TENANT_ROOT . '/' . ltrim($firstImg, '/');
                            $mediaPayload = base64_encode(file_get_contents($localCandidate));
                            $lowPath = strtolower($firstImg);
                            if (substr($lowPath, -4) === '.png') { $mime = 'image/png'; $ext = 'png'; }
                            elseif (substr($lowPath, -5) === '.webp') { $mime = 'image/webp'; $ext = 'webp'; }
                        }
                    }

                    $outType = $mediaPayload !== null ? 'image' : 'text';
                    [$resMsgId] = crmReserveOutgoingMessage($pdo, $conv['id'], 'bot', $outType, $caption, $mediaPayload !== null ? $firstImg : null);
                    try {
                        if ($mediaPayload !== null) {
                            $evoRes = crmSendWhatsAppMedia($crmSettings, $conv['remote_jid'], 'image', $mediaPayload, $caption, 'producto.' . $ext, $mime);
                        } else {
                            $evoRes = crmSendWhatsAppText($crmSettings, $conv['remote_jid'], $caption);
                        }
                        $waId = crmExtractWaMessageId($evoRes);
                        crmFinalizeOutgoingMessage($pdo, $resMsgId, $conv['id'], $outType, $caption, $waId);
                        $sent = true;
                    } catch (\Throwable $e) {
                        crmFinalizeOutgoingMessage($pdo, $resMsgId, $conv['id'], $outType, $caption, null, [], true);
                        error_log('[ARA CRM Ficha Send] ' . $e->getMessage());
                    }
                }

                return [
                    'ok'          => true,
                    'product_url' => $productUrl,
                    'price_usd'   => $priceUsd,
                    'sent_media'  => $sent,
                    'note'        => $sent
                        ? 'La foto, precio y enlace ya se enviaron al chat. Añade solo 1 frase breve de seguimiento sin repetir los mismos datos.'
                        : 'Ficha preparada.',
                ];
            }

            case 'escalar_a_humano': {
                $motivo = trim((string)($args['motivo'] ?? 'Solicitud de atención personalizada'));
                if (!$sandbox && !empty($conv['id'])) {
                    $silencedUntil = crmComputeTakeoverSilenceUntil($pdo, $crmSettings);
                    $draft = "Requiere atención humana: {$motivo}";
                    $pdo->prepare("UPDATE `crm_conversations` SET `status` = 'human', `silenced_until` = ?, `bot_draft` = ? WHERE `id` = ?")
                        ->execute([$silencedUntil, $draft, $conv['id']]);
                    $turnCtx['escalated'] = true;

                    try {
                        require_once __DIR__ . '/push_sender.php';
                        $cName = $conv['customer_name'] ?: ($conv['customer_phone'] ?? 'Cliente');
                        $staffSubs = $pdo->query("SELECT endpoint, p256dh, auth FROM `push_subscriptions` WHERE `user_name` LIKE 'staff:%'")->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($staffSubs as $sub) {
                            WebPushSender::sendNotification($pdo, $sub['endpoint'], $sub['p256dh'], $sub['auth'], [
                                'title' => "👤 Atención requerida: {$cName}",
                                'body'  => $motivo,
                                'icon'  => './icon.png',
                                'url'   => './#/admin',
                            ]);
                        }
                    } catch (\Throwable $e) {
                    }
                }
                return ['ok' => true, 'status' => 'human', 'motivo' => $motivo];
            }

            // --- TOOLS DEL COPILOTO EJECUTIVO (SOLO TELÉFONO AUTORIZADO DEL DUEÑO) ---
            case 'resumen_ventas_hoy': {
                $todayStartMs = strtotime(date('Y-m-d 00:00:00')) * 1000;
                $st = $pdo->prepare("
                    SELECT `status`, `payment_method`, `total`
                    FROM `orders`
                    WHERE `date` >= ?
                ");
                $st->execute([$todayStartMs]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);

                $completedCount = 0;
                $completedTotal = 0.0;
                $pendingCount = 0;
                $cancelledCount = 0;
                $byMethod = [];

                foreach ($rows as $r) {
                    $stt = strtolower((string)$r['status']);
                    $tot = floatval($r['total']);
                    if ($stt === 'completed') {
                        $completedCount++;
                        $completedTotal += $tot;
                        $pm = trim((string)($r['payment_method'] ?: 'Otro'));
                        $byMethod[$pm] = round(($byMethod[$pm] ?? 0) + $tot, 2);
                    } elseif ($stt === 'pending') {
                        $pendingCount++;
                    } elseif ($stt === 'cancelled') {
                        $cancelledCount++;
                    }
                }
                $completedTotal = round($completedTotal, 2);
                crmRecordQuotedPrice($turnCtx, $completedTotal);
                foreach ($byMethod as $mAmt) crmRecordQuotedPrice($turnCtx, $mAmt);

                return [
                    'date'            => date('d/m/Y'),
                    'completed_orders'=> $completedCount,
                    'total_usd'       => $completedTotal,
                    'total_bs'        => $activeRate > 0 ? round($completedTotal * $activeRate, 2) : null,
                    'by_payment_method' => $byMethod,
                    'pending_orders'  => $pendingCount,
                    'cancelled_orders'=> $cancelledCount,
                ];
            }

            case 'alertas_stock_bajo': {
                $rows = $pdo->query("
                    SELECT p.id, p.code, p.title, p.min_stock, COALESCE(SUM(i.stock), 0) AS total_stock
                    FROM `products` p
                    LEFT JOIN `inventory` i ON i.product_id = p.id AND i.branch_id > 0
                    WHERE p.track_stock = 1 AND p.is_visible = 1
                    GROUP BY p.id, p.code, p.title, p.min_stock
                    HAVING total_stock <= COALESCE(p.min_stock, 5)
                    ORDER BY total_stock ASC
                    LIMIT 12
                ")->fetchAll(PDO::FETCH_ASSOC);
                return ['low_stock_count' => count($rows), 'items' => $rows];
            }

            case 'estado_credito': {
                require_once __DIR__ . '/credits_ledger.php';
                if (!creditsHasTables($pdo) || !creditsIsPluginEnabled($pdo)) {
                    return ['enabled' => false, 'message' => 'El módulo de cuentas por cobrar no está activado.'];
                }
                if ($canon10 === '') {
                    return ['error' => 'No se pudo identificar tu número telefónico para consultar saldo.'];
                }
                $stOpen = $pdo->prepare("
                    SELECT `code`, `principal_usd`, `total_paid_usd`, `balance_usd`, `due_at`, `status`, `rate_policy`
                    FROM `credit_accounts`
                    WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue') AND `balance_usd` > 0.009
                    ORDER BY `issued_at` ASC
                    LIMIT 8
                ");
                $stOpen->execute([$canon10]);
                $rows = $stOpen->fetchAll(PDO::FETCH_ASSOC);
                $cust = creditsFindCustomerByPhone($pdo, $canon10);
                $wallet = round(floatval($cust['wallet_balance_usd'] ?? 0), 2);
                crmRecordQuotedPrice($turnCtx, $wallet);

                $totalDebt = 0.0;
                $rates = creditsGetLiveRates();
                $accountsOut = [];
                foreach ($rows as $r) {
                    $bal = round(floatval($r['balance_usd']), 2);
                    $totalDebt = round($totalDebt + $bal, 2);
                    $rVal = creditsResolveRate($rates, $r['rate_policy'] ?? 'bcv');
                    if ($rVal <= 0) $rVal = $activeRate;
                    crmRecordQuotedPrice($turnCtx, $bal);
                    if ($rVal > 0) crmRecordQuotedPrice($turnCtx, round($bal * $rVal, 2));
                    $accountsOut[] = [
                        'codigo'      => (string)$r['code'],
                        'estado'      => (string)$r['status'],
                        'saldo_usd'   => $bal,
                        'saldo_bs'    => $rVal > 0 ? round($bal * $rVal, 2) : null,
                        'tasa_usd_bs' => $rVal > 0 ? round($rVal, 2) : null,
                        'vencimiento' => !empty($r['due_at']) ? date('d/m/Y', intval(intval($r['due_at']) / 1000)) : 'Por acordar',
                    ];
                }
                crmRecordQuotedPrice($turnCtx, $totalDebt);
                $effRate = $activeRate > 0 ? $activeRate : creditsResolveRate($rates, creditsGetConfig($pdo)['default_rate_policy']);
                if ($effRate > 0) crmRecordQuotedPrice($turnCtx, round($totalDebt * $effRate, 2));

                return [
                    'tiene_saldo_pendiente' => $totalDebt > 0.009,
                    'saldo_total_usd'       => $totalDebt,
                    'saldo_total_bs'        => ($effRate > 0 && $totalDebt > 0) ? round($totalDebt * $effRate, 2) : null,
                    'saldo_a_favor_usd'     => $wallet,
                    'cuentas_abiertas'      => $accountsOut,
                ];
            }

            case 'resumen_cartera_creditos': {
                require_once __DIR__ . '/credits_ledger.php';
                if (!creditsHasTables($pdo) || !creditsIsPluginEnabled($pdo)) {
                    return ['enabled' => false, 'message' => 'El plugin de créditos no está activo.'];
                }
                creditsSyncOverdueStatuses($pdo);
                $agg = $pdo->query("
                    SELECT
                        COALESCE(SUM(CASE WHEN `status` IN ('active','partial','overdue') THEN `balance_usd` ELSE 0 END), 0) AS open_usd,
                        COALESCE(SUM(CASE WHEN `status` = 'overdue' THEN `balance_usd` ELSE 0 END), 0) AS overdue_usd,
                        COALESCE(SUM(CASE WHEN `status` = 'overdue' AND `balance_usd` > 0.009 THEN 1 ELSE 0 END), 0) AS overdue_cnt,
                        COALESCE(SUM(CASE WHEN `status` IN ('active','partial','overdue') AND `balance_usd` > 0.009 THEN 1 ELSE 0 END), 0) AS open_cnt
                    FROM `credit_accounts`
                ")->fetch(PDO::FETCH_ASSOC) ?: [];
                $todayStartMs = strtotime(date('Y-m-d 00:00:00')) * 1000;
                $stCol = $pdo->prepare("
                    SELECT COALESCE(SUM(`amount_usd`), 0) AS amt, COUNT(*) AS cnt
                    FROM `credit_ledger` l
                    WHERE l.entry_type IN ('payment', 'down_payment')
                      AND l.created_at >= ?
                      AND NOT EXISTS (SELECT 1 FROM `credit_ledger` rv WHERE rv.reversed_entry_id = l.id)
                ");
                $stCol->execute([$todayStartMs]);
                $col = $stCol->fetch(PDO::FETCH_ASSOC) ?: [];
                $pendCaps = intval($pdo->query("SELECT COUNT(*) FROM `crm_order_captures` WHERE `review_status` = 'pending_review' AND `credit_id` IS NOT NULL")->fetchColumn() ?: 0);

                $openUsd = round(floatval($agg['open_usd'] ?? 0), 2);
                $overdueUsd = round(floatval($agg['overdue_usd'] ?? 0), 2);
                $colUsd = round(floatval($col['amt'] ?? 0), 2);
                crmRecordQuotedPrice($turnCtx, $openUsd);
                crmRecordQuotedPrice($turnCtx, $overdueUsd);
                crmRecordQuotedPrice($turnCtx, $colUsd);

                return [
                    'cartera_por_cobrar_usd'  => $openUsd,
                    'cuentas_abiertas'        => intval($agg['open_cnt'] ?? 0),
                    'monto_vencido_usd'       => $overdueUsd,
                    'cuentas_vencidas'        => intval($agg['overdue_cnt'] ?? 0),
                    'abonado_hoy_usd'         => $colUsd,
                    'abonos_hoy_cnt'          => intval($col['cnt'] ?? 0),
                    'captures_por_verificar'  => $pendCaps,
                ];
            }

            default:
                return ['error' => 'Herramienta desconocida: ' . $toolName];
        }
    }
}

if (!function_exists('crmParseCurrencyNumber')) {
    function crmParseCurrencyNumber($rawNum)
    {
        $s = trim((string)$rawNum);
        if ($s === '') return 0.0;
        // Formato con miles y decimales (ej. 1,250.50 o 1.250,50)
        if (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d{1,2})?$/', $s)) {
            $s = str_replace(',', '', $s);
        } elseif (preg_match('/^\d{1,3}(?:\.\d{3})+(?:,\d{1,2})?$/', $s)) {
            $s = str_replace(['.', ','], ['', '.'], $s);
        } else {
            $s = str_replace(',', '.', $s);
        }
        return round(floatval($s), 2);
    }
}

if (!function_exists('crmValidateAiResponseAgainstTools')) {
    /**
     * Filtro determinístico anti-alucinación:
     * Verifica si la respuesta del modelo cita precios en dólares/euros ($/USD/€/EUR)
     * que NO hayan sido devueltos por ninguna herramienta ejecutada en este turno.
     */
    function crmValidateAiResponseAgainstTools($replyText, $turnCtx)
    {
        $text = (string)$replyText;
        $quotedPrices = array_map(fn($v) => round(floatval($v), 2), $turnCtx['quoted_prices'] ?? []);
        $rawNums = [];

        $numPat = '(\d{1,3}(?:[.,]\d{3})+(?:[.,]\d{1,2})?|\d+(?:[.,]\d{1,2})?)';
        if (preg_match_all('/(?:\$\s*|€\s*|\bUSD\s*|\bEUR\s*)' . $numPat . '/iu', $text, $m1)) {
            $rawNums = array_merge($rawNums, $m1[1]);
        }
        if (preg_match_all('/' . $numPat . '\s*(?:\$|€|\bUSD\b|\bEUR\b)/iu', $text, $m2)) {
            $rawNums = array_merge($rawNums, $m2[1]);
        }
        if (empty($rawNums)) {
            return ['valid' => true, 'unverified' => []];
        }

        $unverified = [];
        foreach ($rawNums as $rawNum) {
            $num = crmParseCurrencyNumber($rawNum);
            if ($num <= 0) continue;

            $matched = false;
            foreach ($quotedPrices as $qp) {
                if (abs($num - $qp) <= 0.05) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                $unverified[] = $num;
            }
        }

        return [
            'valid'      => empty($unverified),
            'unverified' => array_values(array_unique($unverified)),
        ];
    }
}
