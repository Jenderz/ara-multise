<?php

/**
 * ARA CRM — GENERADOR DE PRESUPUESTOS EDITABLES EN IMAGEN PNG (PHP GD)
 *
 * Genera una imagen PNG nítida y profesional del presupuesto (orden en estado `pending`)
 * para ser enviada por WhatsApp tanto por el Agente IA como por notificaciones automáticas.
 */

require_once __DIR__ . '/crm_common.php';

if (!function_exists('crmFindTtfFont')) {
    function crmFindTtfFont($bold = false)
    {
        $candidates = $bold
            ? [
                '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
                '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf',
                'C:/Windows/Fonts/arialbd.ttf',
            ]
            : [
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/liberation/LiberationSans-Regular.ttf',
                '/usr/share/fonts/truetype/freefont/FreeSans.ttf',
                'C:/Windows/Fonts/arial.ttf',
            ];

        foreach ($candidates as $path) {
            if (is_file($path) && is_readable($path)) {
                return $path;
            }
        }
        return null;
    }
}

if (!function_exists('crmDrawTextLine')) {
    function crmDrawTextLine($img, $sizePt, $x, $y, $color, $text, $fontPath = null, $align = 'left')
    {
        $str = (string)$text;
        if ($fontPath !== null && function_exists('imagettftext')) {
            $bbox = @imagettfbbox($sizePt, 0, $fontPath, $str);
            $textW = $bbox ? abs($bbox[2] - $bbox[0]) : 0;
            $drawX = $x;
            if ($align === 'right') {
                $drawX = $x - $textW;
            } elseif ($align === 'center') {
                $drawX = $x - intval($textW / 2);
            }
            @imagettftext($img, $sizePt, 0, $drawX, $y, $color, $fontPath, $str);
            return;
        }

        // Fallback GD bitmap cuando no hay fuente TTF en el sistema
        $fontNum = $sizePt >= 14 ? 5 : ($sizePt >= 11 ? 4 : ($sizePt >= 9 ? 3 : 2));
        $ascii = function_exists('iconv') ? (@iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $str) ?: $str) : $str;
        $charW = imagefontwidth($fontNum);
        $charH = imagefontheight($fontNum);
        $textW = strlen($ascii) * $charW;
        $drawX = $x;
        if ($align === 'right') {
            $drawX = $x - $textW;
        } elseif ($align === 'center') {
            $drawX = $x - intval($textW / 2);
        }
        imagestring($img, $fontNum, $drawX, $y - $charH + 2, $ascii, $color);
    }
}

if (!function_exists('crmWrapText')) {
    function crmWrapText($text, $maxChars = 34)
    {
        $clean = trim(preg_replace('/\s+/', ' ', (string)$text));
        if ($clean === '') return [''];
        $wrapped = wordwrap($clean, $maxChars, "\n", true);
        return explode("\n", $wrapped);
    }
}

if (!function_exists('crmPngSub')) {
    function crmPngSub($text, $len)
    {
        $s = (string)$text;
        return function_exists('mb_substr') ? mb_substr($s, 0, $len, 'UTF-8') : substr($s, 0, $len);
    }
}

if (!function_exists('crmPngUpper')) {
    function crmPngUpper($text)
    {
        $s = (string)$text;
        return function_exists('mb_strtoupper') ? mb_strtoupper($s, 'UTF-8') : strtoupper($s);
    }
}

if (!function_exists('crmGenerateBudgetPng')) {
    /**
     * Genera una imagen PNG nítida de Presupuesto (ámbar) o Comprobante Pagado (verde esmeralda)
     * y la guarda en uploads/crm_budgets/.
     *
     * @param string|null $docMode 'budget' | 'receipt' | null (auto según orderData['status'])
     * @return array|null ['path' => string, 'url' => string, 'fileName' => string, 'base64' => string]
     */
    function crmGenerateBudgetPng($pdo, $orderData, $storeCtx = null, $docMode = null)
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            return null;
        }

        $ctx = $storeCtx ?: crmGetStoreContext($pdo);
        $settings = $ctx['settings'] ?? [];
        $branches = $ctx['branches'] ?? [];
        $activeRate = floatval($ctx['activeRate'] ?? 0);
        $currencySymbol = (string)($ctx['currencySymbol'] ?? '$');

        $statusStr = strtolower(trim((string)($orderData['status'] ?? 'pending')));
        $isReceipt = ($docMode === 'receipt') || ($docMode === null && $statusStr === 'completed');

        $storeName    = trim((string)($settings['storeName'] ?? 'Tienda ARA')) ?: 'Tienda ARA';
        $storePhone   = trim((string)($settings['whatsappNumber'] ?? ''));
        $storeAddress = trim((string)($settings['contactAddress'] ?? ''));

        $orderId = (string)($orderData['id'] ?? ($isReceipt ? 'COMP' : 'PRES'));
        $shortId = strtoupper(substr($orderId, 0, 8));
        $items = is_array($orderData['items'] ?? null)
            ? $orderData['items']
            : (json_decode((string)($orderData['items'] ?? '[]'), true) ?: []);

        $subtotal = floatval($orderData['subtotal'] ?? 0);
        if ($subtotal <= 0 && !empty($items)) {
            foreach ($items as $it) {
                $subtotal += floatval($it['price'] ?? 0) * max(1, intval($it['quantity'] ?? 1));
            }
        }
        $total = floatval($orderData['total'] ?? $subtotal);
        $discount = floatval($orderData['discount'] ?? max(0, $subtotal - $total));
        $payMethod = trim((string)($orderData['paymentMethod'] ?? ($orderData['payment_method'] ?? '')));

        $branchName = '';
        $targetBid = intval($orderData['pickupBranchId'] ?? ($orderData['pickup_branch_id'] ?? ($orderData['branchId'] ?? ($orderData['branch_id'] ?? 0))));
        foreach ($branches as $b) {
            if (intval($b['id']) === $targetBid) {
                $branchName = (string)$b['name'];
                break;
            }
        }

        $deliveryMethod = (string)($orderData['deliveryMethod'] ?? ($orderData['delivery_method'] ?? 'delivery'));
        $deliveryLabel = $deliveryMethod === 'pickup'
            ? ('Retiro en sede' . ($branchName !== '' ? ": {$branchName}" : ''))
            : ($deliveryMethod === 'pos' ? 'Mostrador (POS)' : 'Delivery / Envío');

        // Preparar líneas de ítems con wrap para calcular altura exacta
        $preparedItems = [];
        $itemAreaHeight = 0;
        foreach ($items as $it) {
            $qty = max(1, intval($it['quantity'] ?? 1));
            $unitPrice = floatval($it['price'] ?? 0);
            $lineTotal = $unitPrice * $qty;
            $title = (string)($it['productTitle'] ?? ($it['title'] ?? 'Producto'));
            $varDetail = '';
            if (!empty($it['selectedOptions']) && is_array($it['selectedOptions'])) {
                $varDetail = implode(' / ', array_values($it['selectedOptions']));
            } elseif (!empty($it['variantSku']) && $it['variantSku'] !== ($it['productId'] ?? '') && $it['variantSku'] !== 'MANUAL') {
                $varDetail = (string)$it['variantSku'];
            }
            $lines = crmWrapText($title, 30);
            if ($varDetail !== '') {
                $lines = array_merge($lines, crmWrapText('Var: ' . $varDetail, 32));
            }
            $rowH = max(36, count($lines) * 18 + 14);
            $itemAreaHeight += $rowH;
            $preparedItems[] = [
                'qty'       => $qty,
                'lines'     => $lines,
                'unit'      => $unitPrice,
                'lineTotal' => $lineTotal,
                'height'    => $rowH,
            ];
        }
        if (empty($preparedItems)) {
            $itemAreaHeight = 40;
        }

        // Métodos de pago o datos de pago en el pie (solo para Presupuesto)
        $payLines = [];
        if ($isReceipt) {
            $payLines = crmWrapText(
                'Método de pago: ' . ($payMethod !== '' && strtolower($payMethod) !== 'por definir' ? $payMethod : 'Verificado') . '  ·  Estado: PAGADO',
                60
            );
        } else {
            $payInstr = '';
            $includePayInPending = true;
            if (is_array($settings['crm_notify_config'] ?? null)) {
                if (array_key_exists('include_payment_in_pending', $settings['crm_notify_config'])) {
                    $includePayInPending = !empty($settings['crm_notify_config']['include_payment_in_pending']);
                }
                if ($includePayInPending) {
                    $payInstr = trim((string)($settings['crm_notify_config']['payment_instructions'] ?? ''));
                }
            }
            if ($payInstr !== '') {
                foreach (array_slice(explode("\n", str_replace("\r", '', $payInstr)), 0, 3) as $plRaw) {
                    $plRaw = trim($plRaw);
                    if ($plRaw !== '') {
                        $payLines = array_merge($payLines, crmWrapText($plRaw, 60));
                    }
                }
            }
            if (empty($payLines) && $includePayInPending) {
                $payList = [];
                if (!empty($settings['paymentMethods']) && is_array($settings['paymentMethods'])) {
                    foreach ($settings['paymentMethods'] as $pm) {
                        if (!empty($pm['isActive']) && !empty($pm['name'])) {
                            $payList[] = (string)$pm['name'];
                        }
                    }
                }
                $payText = !empty($payList) ? implode(' · ', array_slice($payList, 0, 5)) : 'Consultar datos de pago en el chat';
                $payLines = crmWrapText('Métodos: ' . $payText, 56);
            }
        }

        $width = 680;
        $headerH = 148;
        $metaH = 112;
        $tableHeadH = 38;
        $totalsH = 128 + ($discount > 0.009 ? 24 : 0) + ($activeRate > 0 ? 32 : 0);
        $footerH = 98 + (count($payLines) * 18);
        $height = $headerH + $metaH + $tableHeadH + $itemAreaHeight + $totalsH + $footerH;

        $img = imagecreatetruecolor($width, $height);
        imagesavealpha($img, true);

        $cWhite       = imagecolorallocate($img, 255, 255, 255);
        $cBg          = imagecolorallocate($img, 248, 250, 252);
        $cHeaderBg    = imagecolorallocate($img, 15, 23, 42);
        $cAmberBg     = imagecolorallocate($img, 245, 158, 11);
        $cAmberText   = imagecolorallocate($img, 120, 53, 15);
        $cAmberSoft   = imagecolorallocate($img, 254, 243, 199);
        $cGreenBg     = imagecolorallocate($img, 16, 185, 129);
        $cGreenDark   = imagecolorallocate($img, 6, 95, 70);
        $cGreenSoft   = imagecolorallocate($img, 209, 250, 229);
        $cSlate900    = imagecolorallocate($img, 15, 23, 42);
        $cSlate700    = imagecolorallocate($img, 51, 65, 85);
        $cSlate500    = imagecolorallocate($img, 100, 116, 139);
        $cBlue        = imagecolorallocate($img, 37, 99, 235);
        $cGreen       = imagecolorallocate($img, 22, 163, 74);
        $cBorder      = imagecolorallocate($img, 226, 232, 240);
        $cZebra       = imagecolorallocate($img, 248, 250, 252);

        $cAccentBar   = $isReceipt ? $cGreenBg : $cAmberBg;
        $cPillBg      = $isReceipt ? $cGreenSoft : $cAmberSoft;
        $cPillText    = $isReceipt ? $cGreenDark : $cAmberText;
        $cTotalBorder = $isReceipt ? $cGreenBg : $cBlue;
        $cTotalValue  = $isReceipt ? $cGreenDark : $cBlue;

        $fontReg  = crmFindTtfFont(false);
        $fontBold = crmFindTtfFont(true) ?: $fontReg;

        imagefilledrectangle($img, 0, 0, $width, $height, $cWhite);

        // 1. Cabecera Oscura Elegante
        imagefilledrectangle($img, 0, 0, $width, $headerH, $cHeaderBg);
        imagefilledrectangle($img, 0, $headerH - 5, $width, $headerH, $cAccentBar);

        // Pill superior derecha (PRESUPUESTO o COMPROBANTE PAGADO)
        imagefilledrectangle($img, $width - 234, 24, $width - 28, 56, $cPillBg);
        $pillLabel = $isReceipt ? ('PAGADO #' . $shortId) : ('PRESUPUESTO #' . $shortId);
        crmDrawTextLine($img, 10.5, $width - 131, 45, $cPillText, $pillLabel, $fontBold, 'center');
        if ($isReceipt) {
            crmDrawTextLine($img, 8.5, $width - 131, 74, $cGreenBg, 'COMPROBANTE OFICIAL', $fontBold, 'center');
        }

        // Nombre de tienda y datos
        crmDrawTextLine($img, 18, 30, 48, $cWhite, crmPngUpper(crmPngSub($storeName, 26)), $fontBold, 'left');
        if ($branchName !== '') {
            crmDrawTextLine($img, 10, 30, 72, $cAccentBar, 'Sede: ' . $branchName, $fontBold, 'left');
        }
        $subHeader = trim(($storePhone ? 'WA: ' . $storePhone : '') . ($storeAddress ? '  ·  ' . crmPngSub($storeAddress, 40) : ''));
        if ($subHeader !== '') {
            crmDrawTextLine($img, 9, 30, 96, $cBorder, $subHeader, $fontReg, 'left');
        }
        $dateMs = intval($orderData['date'] ?? (time() * 1000));
        if ($dateMs < 100000000000) $dateMs *= 1000;
        $dateText = $isReceipt
            ? ('Fecha: ' . date('d/m/Y h:i A', intval($dateMs / 1000)) . '  ·  Pago verificado')
            : ('Emitido: ' . date('d/m/Y h:i A', intval($dateMs / 1000)) . '  ·  Vigencia: 24 horas');
        crmDrawTextLine($img, 9, 30, 124, $cSlate500, $dateText, $fontReg, 'left');

        // 2. Bloque de Cliente y Entrega
        $y = $headerH + 16;
        imagefilledrectangle($img, 26, $y, $width - 26, $y + 84, $cBg);
        imagerectangle($img, 26, $y, $width - 26, $y + 84, $cBorder);

        $custName  = trim((string)($orderData['customerName'] ?? ($orderData['customer_name'] ?? 'Cliente'))) ?: 'Cliente';
        $custPhone = trim((string)($orderData['customerPhone'] ?? ($orderData['customer_phone'] ?? '')));
        $custAddr  = trim((string)($orderData['customerAddress'] ?? ($orderData['customer_address'] ?? '')));

        crmDrawTextLine($img, 9, 42, $y + 22, $cSlate500, 'CLIENTE', $fontBold, 'left');
        crmDrawTextLine($img, 11, 42, $y + 42, $cSlate900, crmPngSub($custName, 32), $fontBold, 'left');
        if ($custPhone !== '') {
            crmDrawTextLine($img, 9, 42, $y + 62, $cSlate700, 'Tel: ' . $custPhone, $fontReg, 'left');
        }

        crmDrawTextLine($img, 9, 360, $y + 22, $cSlate500, 'ENTREGA', $fontBold, 'left');
        crmDrawTextLine($img, 10, 360, $y + 42, $cSlate900, crmPngSub($deliveryLabel, 34), $fontBold, 'left');
        if ($custAddr !== '') {
            crmDrawTextLine($img, 9, 360, $y + 62, $cSlate700, crmPngSub($custAddr, 38), $fontReg, 'left');
        }

        // 3. Encabezado de Tabla
        $y = $headerH + $metaH;
        imagefilledrectangle($img, 26, $y, $width - 26, $y + $tableHeadH, $cSlate900);
        crmDrawTextLine($img, 9.5, 42, $y + 24, $cWhite, 'CANT', $fontBold, 'left');
        crmDrawTextLine($img, 9.5, 105, $y + 24, $cWhite, 'PRODUCTO / DETALLE', $fontBold, 'left');
        crmDrawTextLine($img, 9.5, 515, $y + 24, $cWhite, 'UNIT.', $fontBold, 'right');
        crmDrawTextLine($img, 9.5, $width - 40, $y + 24, $cWhite, 'SUBTOTAL', $fontBold, 'right');

        $y += $tableHeadH;

        // 4. Filas de productos
        foreach ($preparedItems as $idx => $row) {
            $bgRow = ($idx % 2 === 1) ? $cZebra : $cWhite;
            imagefilledrectangle($img, 26, $y, $width - 26, $y + $row['height'], $bgRow);
            imageline($img, 26, $y + $row['height'], $width - 26, $y + $row['height'], $cBorder);

            crmDrawTextLine($img, 10.5, 58, $y + 24, $cTotalValue, $row['qty'] . 'x', $fontBold, 'center');

            $lineY = $y + 22;
            foreach ($row['lines'] as $lIdx => $lineTxt) {
                $isFirst = ($lIdx === 0);
                crmDrawTextLine($img, $isFirst ? 10 : 8.5, 105, $lineY, $isFirst ? $cSlate900 : $cSlate500, $lineTxt, $isFirst ? $fontBold : $fontReg, 'left');
                $lineY += 18;
            }

            crmDrawTextLine($img, 9.5, 515, $y + 24, $cSlate700, $currencySymbol . number_format($row['unit'], 2), $fontReg, 'right');
            crmDrawTextLine($img, 10.5, $width - 40, $y + 24, $cSlate900, $currencySymbol . number_format($row['lineTotal'], 2), $fontBold, 'right');

            $y += $row['height'];
        }

        // 5. Bloque de Totales
        $y += 18;
        crmDrawTextLine($img, 10, 490, $y + 18, $cSlate500, 'Subtotal:', $fontReg, 'right');
        crmDrawTextLine($img, 10.5, $width - 36, $y + 18, $cSlate900, $currencySymbol . number_format($subtotal, 2), $fontBold, 'right');
        $y += 26;

        if ($discount > 0.009) {
            crmDrawTextLine($img, 10, 490, $y + 18, $cGreen, 'Descuento:', $fontBold, 'right');
            crmDrawTextLine($img, 10.5, $width - 36, $y + 18, $cGreen, '-' . $currencySymbol . number_format($discount, 2), $fontBold, 'right');
            $y += 24;
        }

        imagefilledrectangle($img, 26, $y + 6, $width - 26, $y + 56, $isReceipt ? $cGreenSoft : $cBg);
        imagerectangle($img, 26, $y + 6, $width - 26, $y + 56, $cTotalBorder);
        crmDrawTextLine($img, 12, 42, $y + 38, $cSlate900, $isReceipt ? 'TOTAL PAGADO:' : 'TOTAL PRESUPUESTO:', $fontBold, 'left');
        crmDrawTextLine($img, 16, $width - 40, $y + 40, $cTotalValue, $currencySymbol . number_format($total, 2), $fontBold, 'right');
        $y += 64;

        if ($activeRate > 0) {
            $totalBs = number_format($total * $activeRate, 2, ',', '.');
            $rateFmt = number_format($activeRate, 2, ',', '.');
            crmDrawTextLine($img, 10.5, $width - 36, $y + 18, $cSlate700, "Equivalente: Bs {$totalBs}  (Tasa: Bs {$rateFmt})", $fontBold, 'right');
            $y += 30;
        }

        // 6. Pie de página
        $y += 14;
        imageline($img, 26, $y, $width - 26, $y, $cBorder);
        $y += 22;
        foreach ($payLines as $pl) {
            crmDrawTextLine($img, 9, 30, $y, $cSlate700, $pl, $fontReg, 'left');
            $y += 18;
        }
        $y += 6;
        if ($isReceipt) {
            crmDrawTextLine($img, 8.5, 30, $y, $cGreenDark, 'Gracias por tu compra. Conserva este comprobante digital como respaldo de tu pedido.', $fontBold, 'left');
            $y += 18;
            crmDrawTextLine($img, 8, $width / 2, $y + 4, $cSlate500, crmPngSub($storeName, 40) . '  ·  Comprobante digital de compra', $fontReg, 'center');
        } else {
            crmDrawTextLine($img, 8.5, 30, $y, $cAmberText, 'Nota: Este presupuesto no reserva ni descuenta inventario hasta verificar tu comprobante.', $fontBold, 'left');
            $y += 18;
            crmDrawTextLine($img, 8, $width / 2, $y + 4, $cSlate500, 'Envíanos el capture de tu pago por este chat para confirmar tu pedido · ' . crmPngSub($storeName, 28), $fontReg, 'center');
        }

        ob_start();
        imagepng($img, null, 6);
        $pngBinary = ob_get_clean();
        imagedestroy($img);

        if (!$pngBinary) {
            return null;
        }

        $prefix = $isReceipt ? 'comprobante_' : 'presupuesto_';
        $fileName = $prefix . preg_replace('/[^a-zA-Z0-9_-]/', '', $shortId) . '_' . time() . '.png';
        $saved = crmSaveUploadBinary('crm_budgets', $fileName, $pngBinary);
        if (!$saved) {
            return null;
        }

        return [
            'path'     => $saved['path'],
            'url'      => $saved['url'],
            'fileName' => $fileName,
            'base64'   => base64_encode($pngBinary),
        ];
    }
}
