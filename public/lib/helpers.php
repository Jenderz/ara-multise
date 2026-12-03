<?php

/**
 * ARA E-COMMERCE MULTISEDE — HELPERS Y MAPPERS DEL NÚCLEO
 *
 * Funciones utilitarias, CORS/runtime para el API Gateway y mappers de entidades.
 * Este archivo vive en el núcleo compartido (/home/ara-core/core/current/lib/helpers.php)
 * para que todas las actualizaciones de lógica de datos se apliquen a todas las tiendas.
 */

if (!function_exists('araInitApiRuntime')) {
    function araInitApiRuntime()
    {
        if (ob_get_level() === 0) {
            ob_start();
        }
        ini_set('display_errors', 0);
        ini_set('log_errors', 1);
        error_reporting(E_ALL);

        @ini_set('memory_limit', '1024M');
        @ini_set('max_execution_time', '1200');
        date_default_timezone_set('America/Caracas');

        // Manejador de errores fatales en formato JSON con headers CORS
        register_shutdown_function(function () {
            $error = error_get_last();
            if ($error && ($error['type'] === E_ERROR || $error['type'] === E_PARSE || $error['type'] === E_COMPILE_ERROR)) {
                if (ob_get_length()) ob_clean();
                http_response_code(500);
                header("Access-Control-Allow-Origin: *");
                header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-Branch-ID, X-App-Token, X-Admin-Token");
                header("Content-Type: application/json; charset=UTF-8");
                echo json_encode(['error' => 'Fatal Server Error', 'details' => $error['message']]);
                exit();
            }
        });

        // Headers y CORS para endpoints API
        if (ob_get_length()) ob_clean();
        header("Access-Control-Allow-Origin: *");
        header("Access-Control-Allow-Headers: Content-Type, Access-Control-Allow-Headers, Authorization, X-Requested-With, X-Branch-ID, X-App-Token, X-Admin-Token");
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
        header("Content-Type: application/json; charset=UTF-8");

        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
            http_response_code(200);
            exit();
        }
    }
}

// --- HELPERS JSON Y UTILS ---
if (!function_exists('jsonResponse')) {
    function jsonResponse($data, $code = 200)
    {
        if (ob_get_length()) ob_clean();
        http_response_code($code);
        header("Content-Type: application/json; charset=UTF-8");
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            echo json_encode(['error' => 'JSON Encoding Error', 'details' => json_last_error_msg()]);
        } else {
            echo $json;
        }
        exit();
    }
}

if (!function_exists('safeJsonDecode')) {
    function safeJsonDecode($str)
    {
        if (is_array($str)) return $str;
        if (!is_string($str) || empty(trim($str))) return [];
        $decoded = json_decode($str, true);
        return (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) ? $decoded : [];
    }
}

if (!function_exists('safeJsonEncode')) {
    function safeJsonEncode($data)
    {
        if (is_string($data)) return $data;
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}

if (!function_exists('generateUniqueId')) {
    function generateUniqueId()
    {
        try {
            return bin2hex(random_bytes(16));
        } catch (Exception $e) {
            return uniqid('', true) . mt_rand(1000, 9999);
        }
    }
}

// --- MAPPERS DE OBJETOS ---
if (!function_exists('mapProduct')) {
    function mapProduct($p)
    {
        $p['isVisible']        = (bool)$p['is_visible'];
        $p['isFeatured']       = (bool)$p['is_featured'];
        $p['stock']            = (int)($p['stock'] ?? 0);
        $p['globalStock']      = (int)($p['global_stock'] ?? 0);
        $p['availableStock']   = (int)($p['available_stock'] ?? $p['global_stock'] ?? 0);
        $p['minStock']         = (int)($p['min_stock'] ?? 5);
        $p['price']            = (float)$p['price'];
        $p['salePrice']        = (float)($p['sale_price'] ?? 0);
        $p['cost']             = (float)($p['cost'] ?? 0);
        $p['trackStock']       = isset($p['track_stock']) ? (bool)$p['track_stock'] : true;
        $p['isAvailable']      = !$p['trackStock'] || $p['availableStock'] > 0;
        $p['barcodeEan']       = $p['barcode_ean'] ?? ($p['barcodeEan'] ?? '');
        $p['images']           = safeJsonDecode($p['images']);
        $p['variantOptions']   = safeJsonDecode($p['variant_options']);
        $p['variants']         = safeJsonDecode($p['variants']);
        // Multi-categoría: deserializar array de categorías adicionales
        $rawExtra = $p['extra_categories'] ?? null;
        $p['extraCategories']  = (!empty($rawExtra) && $rawExtra !== 'null')
            ? array_values(array_filter(safeJsonDecode($rawExtra), fn($c) => is_string($c) && $c !== ''))
            : [];
        // Plugin Joyería: atributos de venta por peso
        $p['pricingType']      = $p['pricing_type'] ?? 'fixed';
        $p['metalType']        = !empty($p['metal_type']) ? $p['metal_type'] : null;
        $p['weightGram']       = (float)($p['weight_gram'] ?? 0);
        $p['makingCost']       = (float)($p['making_cost'] ?? 0);
        $p['makingCostType']   = $p['making_cost_type'] ?? 'fixed';
        return $p;
    }
}

if (!function_exists('mapOrder')) {
    function mapOrder($o)
    {
        $o['items'] = safeJsonDecode($o['items']);
        $o['total'] = (float)$o['total'];
        $o['subtotal'] = (float)($o['subtotal'] ?? 0);
        $o['discount'] = (float)($o['discount'] ?? 0);
        $o['date'] = (int)$o['date'];
        $o['branchId'] = (int)($o['branch_id'] ?? 1);
        $o['customerName'] = $o['customer_name'] ?? 'Cliente';
        $o['customerPhone'] = $o['customer_phone'] ?? '';
        $o['customerAddress'] = $o['customer_address'] ?? '';
        $o['paymentMethod'] = $o['payment_method'] ?? 'Por Definir';
        $o['sellerId'] = $o['seller_id'] ?: 'web-client';
        $o['sellerName'] = $o['seller_name'] ?: 'Tienda Online';
        $o['sellerCommission'] = (float)($o['seller_commission'] ?? 0);
        $o['commissionRate'] = (float)($o['commission_rate'] ?? 0);
        $o['advisorId'] = !empty($o['advisor_id']) ? $o['advisor_id'] : ($o['advisorId'] ?? null);
        $o['advisorName'] = !empty($o['advisor_name']) ? $o['advisor_name'] : ($o['advisorName'] ?? null);
        $o['advisorCommission'] = (float)($o['advisor_commission'] ?? ($o['advisorCommission'] ?? 0));
        $o['advisorRate'] = (float)($o['advisor_rate'] ?? ($o['advisorRate'] ?? 0));
        // Inferencia inteligente para pedidos antiguos o mal formados
        $o['deliveryMethod'] = $o['delivery_method'] ?? (
            (empty($o['seller_id']) || $o['seller_id'] === 'web-client' || $o['seller_id'] === 'online')
            ? 'delivery'
            : 'pos'
        );
        $o['pickupBranchId'] = (int)($o['pickup_branch_id'] ?? 0);
        $o['stockDeducted'] = (bool)($o['stock_deducted'] ?? 0);
        $o['couponCode'] = !empty($o['coupon_code']) ? $o['coupon_code'] : ($o['couponCode'] ?? null);
        $o['paymentStatus'] = $o['payment_status'] ?? ($o['paymentStatus'] ?? 'paid');
        $o['creditAccountId'] = !empty($o['credit_account_id']) ? $o['credit_account_id'] : ($o['creditAccountId'] ?? null);
        $o['cashPaidUsd'] = isset($o['cash_paid_usd']) && $o['cash_paid_usd'] !== null
            ? (float)$o['cash_paid_usd']
            : (isset($o['cashPaidUsd']) ? (float)$o['cashPaidUsd'] : (float)$o['total']);
        $o['creditAmountUsd'] = (float)($o['credit_amount_usd'] ?? ($o['creditAmountUsd'] ?? 0));
        return $o;
    }
}

if (!function_exists('mapCustomer')) {
    function mapCustomer($c)
    {
        $c['totalSpent'] = (float)($c['total_spent'] ?? 0);
        $c['orderCount'] = (int)($c['order_count'] ?? 0);
        $c['lastOrderDate'] = (int)($c['last_order_date'] ?? 0);
        $c['orderIds'] = safeJsonDecode($c['order_ids']);
        $c['cedula'] = $c['cedula'] ?? '';
        $c['email'] = $c['email'] ?? '';
        $c['notes'] = $c['notes'] ?? '';
        $c['category'] = $c['category'] ?? 'regular';
        $c['creditLimit'] = isset($c['credit_limit']) && $c['credit_limit'] !== null ? (float)$c['credit_limit'] : null;
        $c['creditBlocked'] = !empty($c['credit_blocked']);
        $c['walletBalanceUsd'] = (float)($c['wallet_balance_usd'] ?? 0);
        $c['creditAutoRemind'] = !empty($c['credit_auto_remind']);
        $c['creditNotes'] = $c['credit_notes'] ?? '';
        if (!empty($c['created_at']) && empty($c['createdAt'])) $c['createdAt'] = (int)$c['created_at'];
        return $c;
    }
}

if (!function_exists('mapCoupon')) {
    function mapCoupon($c)
    {
        return [
            'code' => strtoupper(trim((string)($c['code'] ?? ''))),
            'discountType' => (isset($c['discount_type']) && $c['discount_type'] === 'fixed') || (isset($c['discountType']) && $c['discountType'] === 'fixed') ? 'fixed' : 'percentage',
            'value' => (float)($c['value'] ?? 0),
            'active' => !empty($c['active']),
        ];
    }
}
