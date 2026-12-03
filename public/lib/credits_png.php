<?php

/**
 * ARA PLUGIN CUENTAS POR COBRAR — GENERADOR DE COMPROBANTES PNG (PHP GD)
 *
 * Genera imágenes PNG limpias y profesionales para WhatsApp / descarga / compartir:
 * - Comprobante de Cuenta Fiada / Apartado (`originated`, acento Índigo)
 * - Recibo Oficial de Abono `ABO-XXXXX` (`payment`, acento Verde Esmeralda)
 * - Estado de Cuenta Consolidado de Cliente (`statement`, acento Azul Fintech)
 *
 * Almacenamiento seguro en TENANT_UPLOADS_DIR/credit_receipts/ (compatible con CloudPanel read-only core).
 */

require_once __DIR__ . '/credits_ledger.php';
if (is_file(__DIR__ . '/crm_png.php')) {
    require_once __DIR__ . '/crm_png.php';
}

if (!function_exists('creditsPngCleanOldFiles')) {
    function creditsPngCleanOldFiles($dir, $maxAgeDays = 90)
    {
        if (!is_dir($dir)) return;
        // Ejecutar purga probabilística (2% de las llamadas) para cero overhead
        if (mt_rand(1, 50) !== 1) return;
        $cutoff = time() - ($maxAgeDays * 86400);
        foreach (@glob(rtrim($dir, '/\\') . '/*.png') ?: [] as $file) {
            if (@filemtime($file) && @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}

if (!function_exists('creditsPngSaveImage')) {
    function creditsPngSaveImage($img, $prefix)
    {
        ob_start();
        imagepng($img, null, 6);
        $pngBinary = ob_get_clean();
        imagedestroy($img);
        if (!$pngBinary) return null;

        $baseDir = defined('TENANT_UPLOADS_DIR') ? TENANT_UPLOADS_DIR : (dirname(__DIR__) . '/uploads');
        $targetDir = rtrim($baseDir, '/\\') . '/credit_receipts';
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0755, true);
        }
        creditsPngCleanOldFiles($targetDir, 90);

        $fileName = preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix) . '_' . time() . '.png';
        $fullPath = $targetDir . '/' . $fileName;
        if (@file_put_contents($fullPath, $pngBinary) === false) {
            return null;
        }
        return [
            'path'     => $fullPath,
            'url'      => '/uploads/credit_receipts/' . $fileName,
            'fileName' => $fileName,
            'base64'   => base64_encode($pngBinary),
        ];
    }
}

if (!function_exists('creditsPngWrap')) {
    function creditsPngWrap($text, $max = 46)
    {
        $clean = trim(preg_replace('/\s+/', ' ', (string)$text));
        return $clean === '' ? [] : explode("\n", wordwrap($clean, $max, "\n", true));
    }
}

if (!function_exists('creditsPngText')) {
    function creditsPngText($img, $sizePt, $x, $y, $color, $text, $fontPath = null, $align = 'left')
    {
        if (function_exists('crmDrawTextLine')) {
            crmDrawTextLine($img, $sizePt, $x, $y, $color, $text, $fontPath, $align);
            return;
        }
        $ascii = function_exists('iconv') ? (@iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', (string)$text) ?: (string)$text) : (string)$text;
        $fontNum = $sizePt >= 14 ? 5 : ($sizePt >= 11 ? 4 : 3);
        $w = strlen($ascii) * imagefontwidth($fontNum);
        $drawX = $align === 'right' ? ($x - $w) : ($align === 'center' ? ($x - intval($w / 2)) : $x);
        imagestring($img, $fontNum, $drawX, $y - imagefontheight($fontNum) + 2, $ascii, $color);
    }
}

if (!function_exists('creditsPngFont')) {
    function creditsPngFont($bold = false)
    {
        if (function_exists('crmFindTtfFont')) {
            return crmFindTtfFont($bold);
        }
        return null;
    }
}

if (!function_exists('creditsPngLoadStoreInfo')) {
    function creditsPngLoadStoreInfo($pdo)
    {
        if (function_exists('crmGetStoreContext')) {
            $ctx = crmGetStoreContext($pdo);
            return $ctx;
        }
        $settings = [];
        foreach ($pdo->query("SELECT `setting_key`, `setting_value` FROM `settings`") as $r) {
            $settings[$r['setting_key']] = $r['setting_value'];
        }
        $rates = creditsGetLiveRates();
        $mode = (string)($settings['currencyRateMode'] ?? 'bcv');
        return [
            'settings'       => $settings,
            'rates'          => $rates,
            'activeRate'     => creditsResolveRate($rates, $mode),
            'currencySymbol' => $mode === 'euro_bcv' ? '€' : '$',
            'rateMode'       => $mode,
        ];
    }
}

if (!function_exists('creditsGeneratePaymentReceiptPng')) {
    /**
     * Genera PNG de Recibo Oficial de Abono (por receipt_code `ABO-XXXXX`).
     */
    function creditsGeneratePaymentReceiptPng($pdo, $receiptCode, $storeCtx = null)
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) return null;

        $st = $pdo->prepare("SELECT * FROM `credit_ledger` WHERE `receipt_code` = ? AND `entry_type` != 'reversal' ORDER BY `created_at` ASC");
        $st->execute([$receiptCode]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) return null;

        $ctx = $storeCtx ?: creditsPngLoadStoreInfo($pdo);
        $settings = $ctx['settings'] ?? [];
        $storeName = trim((string)($settings['storeName'] ?? 'Tienda ARA')) ?: 'Tienda ARA';
        $storePhone = trim((string)($settings['whatsappNumber'] ?? ''));

        $first = $rows[0];
        $canon10 = $first['phone_canon10'];
        $cust = creditsFindCustomerByPhone($pdo, $first['customer_phone']);
        $custName = $cust['name'] ?? 'Cliente';
        $custCedula = $cust['cedula'] ?? '';

        $paidUsd = 0.0;
        $discUsd = 0.0;
        $walletInUsd = 0.0;
        $nativeVes = 0.0;
        $creditCodes = [];
        foreach ($rows as $r) {
            $amt = floatval($r['amount_usd']);
            if (in_array($r['entry_type'], ['payment', 'down_payment'], true)) {
                $paidUsd += $amt;
                if (($r['currency_paid'] ?? '') === 'VES') {
                    $nativeVes += floatval($r['amount_native'] ?? 0);
                }
            } elseif ($r['entry_type'] === 'early_discount') {
                $discUsd += $amt;
            } elseif ($r['entry_type'] === 'overpayment_credit') {
                $walletInUsd += $amt;
                $paidUsd += $amt;
            }
            if (!empty($r['credit_id'])) {
                $stC = $pdo->prepare("SELECT `code` FROM `credit_accounts` WHERE `id` = ? LIMIT 1");
                $stC->execute([$r['credit_id']]);
                $cCode = $stC->fetchColumn();
                if ($cCode) $creditCodes[] = $cCode;
            }
        }
        $creditCodes = array_values(array_unique($creditCodes));

        // Deuda actual total del cliente tras el abono
        $stRem = $pdo->prepare("SELECT COALESCE(SUM(`balance_usd`), 0) FROM `credit_accounts` WHERE `phone_canon10` = ? AND `status` IN ('active', 'partial', 'overdue')");
        $stRem->execute([$canon10]);
        $remDebt = round(floatval($stRem->fetchColumn() ?: 0), 2);
        $walletNow = round(floatval($cust['wallet_balance_usd'] ?? 0), 2);
        $rateUsed = floatval($first['exchange_rate_used'] ?? 0);
        if ($rateUsed <= 0) $rateUsed = floatval($ctx['activeRate'] ?? 0);
        $remBs = $rateUsed > 0 ? number_format($remDebt * $rateUsed, 2, ',', '.') : '';

        $metaLines = [];
        $metaLines[] = ['Método:', (string)($first['payment_method'] ?: 'Efectivo')];
        if (!empty($first['bank_name'])) $metaLines[] = ['Banco / App:', (string)$first['bank_name']];
        if (!empty($first['reference_code'])) $metaLines[] = ['Referencia:', (string)$first['reference_code']];
        if ($nativeVes > 0) {
            $metaLines[] = ['Monto en Bs:', 'Bs ' . number_format($nativeVes, 2, ',', '.') . ($rateUsed > 0 ? ' (Tasa ' . number_format($rateUsed, 2, ',', '.') . ')' : '')];
        }
        if ($discUsd > 0) $metaLines[] = ['Desc. Pronto Pago:', '-$' . number_format($discUsd, 2)];
        if (!empty($creditCodes)) $metaLines[] = ['Aplicado a:', implode(', ', $creditCodes)];
        if (!empty($first['created_by_name'])) $metaLines[] = ['Recibido por:', (string)$first['created_by_name']];

        $width = 660;
        $headerH = 140;
        $custBoxH = 88;
        $amountBoxH = 112;
        $metaH = (count($metaLines) * 28) + 28;
        $statusBoxH = 92;
        $footerH = 56;
        $height = $headerH + $custBoxH + $amountBoxH + $metaH + $statusBoxH + $footerH;

        $img = imagecreatetruecolor($width, $height);
        $cWhite   = imagecolorallocate($img, 255, 255, 255);
        $cNavy    = imagecolorallocate($img, 24, 24, 27);
        $cGreen   = imagecolorallocate($img, 5, 150, 105);
        $cGreenDk = imagecolorallocate($img, 6, 95, 70);
        $cGreenBg = imagecolorallocate($img, 236, 253, 245);
        $cBg      = imagecolorallocate($img, 244, 246, 250);
        $cBorder  = imagecolorallocate($img, 228, 228, 231);
        $cSlate9  = imagecolorallocate($img, 24, 24, 27);
        $cSlate6  = imagecolorallocate($img, 82, 82, 91);
        $cSlate4  = imagecolorallocate($img, 161, 161, 170);
        $cAmberDk = imagecolorallocate($img, 180, 83, 9);
        $cAmberBg = imagecolorallocate($img, 254, 243, 199);

        $fReg = creditsPngFont(false);
        $fBold = creditsPngFont(true) ?: $fReg;

        imagefilledrectangle($img, 0, 0, $width, $height, $cWhite);
        imagefilledrectangle($img, 0, 0, $width, $headerH, $cNavy);
        imagefilledrectangle($img, 0, $headerH - 5, $width, $headerH, $cGreen);

        creditsPngText($img, 17, 28, 46, $cWhite, strtoupper(substr($storeName, 0, 24)), $fBold, 'left');
        if ($storePhone !== '') {
            creditsPngText($img, 9.5, 28, 70, $cBorder, 'WhatsApp: ' . $storePhone, $fReg, 'left');
        }
        $dtStr = date('d/m/Y h:i A', intval(intval($first['created_at']) / 1000));
        creditsPngText($img, 9, 28, 104, $cSlate4, 'Emitido: ' . $dtStr, $fReg, 'left');

        imagefilledrectangle($img, $width - 230, 26, $width - 26, 62, $cGreenBg);
        creditsPngText($img, 11, $width - 128, 49, $cGreenDk, 'RECIBO ' . $receiptCode, $fBold, 'center');
        creditsPngText($img, 8.5, $width - 128, 82, $cGreen, 'ABONO REGISTRADO', $fBold, 'center');

        // Cliente
        $y = $headerH + 14;
        imagefilledrectangle($img, 26, $y, $width - 26, $y + 66, $cBg);
        imagerectangle($img, 26, $y, $width - 26, $y + 66, $cBorder);
        creditsPngText($img, 8.5, 42, $y + 20, $cSlate4, 'CLIENTE', $fBold, 'left');
        creditsPngText($img, 11.5, 42, $y + 42, $cSlate9, $custName . ($custCedula ? " · {$custCedula}" : ''), $fBold, 'left');
        creditsPngText($img, 9, $width - 42, $y + 42, $cSlate6, $first['customer_phone'], $fReg, 'right');

        // Monto Abonado
        $y = $headerH + $custBoxH;
        imagefilledrectangle($img, 26, $y, $width - 26, $y + 92, $cGreenBg);
        imagerectangle($img, 26, $y, $width - 26, $y + 92, $cGreen);
        creditsPngText($img, 9.5, $width / 2, $y + 25, $cGreenDk, 'MONTO RECIBIDO', $fBold, 'center');
        creditsPngText($img, 24, $width / 2, $y + 62, $cGreenDk, '$' . number_format($paidUsd, 2), $fBold, 'center');
        if ($nativeVes > 0) {
            creditsPngText($img, 10, $width / 2, $y + 82, $cGreenDk, 'Equivalente: Bs ' . number_format($nativeVes, 2, ',', '.'), $fReg, 'center');
        }

        // Detalles
        $y += $amountBoxH;
        foreach ($metaLines as $ml) {
            creditsPngText($img, 9.5, 34, $y + 18, $cSlate6, $ml[0], $fBold, 'left');
            creditsPngText($img, 9.5, $width - 34, $y + 18, $cSlate9, substr($ml[1], 0, 44), $fReg, 'right');
            imageline($img, 34, $y + 25, $width - 34, $y + 25, $cBorder);
            $y += 28;
        }

        // Estado final de la libreta
        $y += 14;
        $isClear = ($remDebt <= 0.009);
        imagefilledrectangle($img, 26, $y, $width - 26, $y + 72, $isClear ? $cGreenBg : $cAmberBg);
        imagerectangle($img, 26, $y, $width - 26, $y + 72, $isClear ? $cGreen : $cAmberDk);
        creditsPngText($img, 9.5, 42, $y + 28, $isClear ? $cGreenDk : $cAmberDk, $isClear ? 'ESTADO DE TU LIBRETA:' : 'SALDO RESTANTE PENDIENTE:', $fBold, 'left');
        if ($isClear) {
            $clearTxt = 'CUENTA AL DÍA ($0.00)' . ($walletNow > 0 ? " · A favor: +$" . number_format($walletNow, 2) : '');
            creditsPngText($img, 12, $width - 42, $y + 46, $cGreenDk, $clearTxt, $fBold, 'right');
        } else {
            creditsPngText($img, 16, $width - 42, $y + 38, $cAmberDk, '$' . number_format($remDebt, 2), $fBold, 'right');
            if ($remBs !== '') {
                creditsPngText($img, 9.5, $width - 42, $y + 58, $cAmberDk, "Ref. hoy: Bs {$remBs}", $fReg, 'right');
            }
        }

        $y += 88;
        creditsPngText($img, 8.5, $width / 2, $y + 10, $cSlate4, $storeName . ' · Comprobante digital de abono', $fReg, 'center');

        return creditsPngSaveImage($img, 'abono_' . $receiptCode);
    }
}

if (!function_exists('creditsGenerateStatementPng')) {
    /**
     * Genera Estado de Cuenta Consolidado (o Comprobante de Fiado específico) en PNG.
     */
    function creditsGenerateStatementPng($pdo, $phoneOrCreditId, $storeCtx = null, $mode = 'statement')
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) return null;

        $ctx = $storeCtx ?: creditsPngLoadStoreInfo($pdo);
        $settings = $ctx['settings'] ?? [];
        $storeName = trim((string)($settings['storeName'] ?? 'Tienda ARA')) ?: 'Tienda ARA';
        $storePhone = trim((string)($settings['whatsappNumber'] ?? ''));

        $singleAcc = null;
        if (strpos((string)$phoneOrCreditId, 'crd_') === 0 || strpos((string)$phoneOrCreditId, 'FIA-') === 0) {
            $st = $pdo->prepare("SELECT * FROM `credit_accounts` WHERE `id` = ? OR `code` = ? LIMIT 1");
            $st->execute([$phoneOrCreditId, $phoneOrCreditId]);
            $singleAcc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$singleAcc) return null;
            $canon10 = $singleAcc['phone_canon10'];
            $custPhone = $singleAcc['customer_phone'];
        } else {
            $canon10 = creditsCanonicalPhone10($phoneOrCreditId);
            $custPhone = $phoneOrCreditId;
        }
        if ($canon10 === '') return null;

        $cust = creditsFindCustomerByPhone($pdo, $custPhone);
        $custName = $cust['name'] ?? ($singleAcc['customer_name'] ?? 'Cliente');
        $custPhone = $cust['phone'] ?? $custPhone;

        $stOpen = $pdo->prepare("
            SELECT * FROM `credit_accounts`
            WHERE `phone_canon10` = ?
              AND `status` IN ('active', 'partial', 'overdue')
              AND `balance_usd` > 0.009
            ORDER BY `issued_at` ASC
            LIMIT 10
        ");
        $stOpen->execute([$canon10]);
        $openAccounts = $stOpen->fetchAll(PDO::FETCH_ASSOC);

        $totalDebt = 0.0;
        $ratePolicy = $singleAcc['rate_policy'] ?? creditsGetConfig($pdo)['default_rate_policy'];
        foreach ($openAccounts as $oa) {
            $totalDebt = round($totalDebt + floatval($oa['balance_usd']), 2);
        }

        $rates = $ctx['rates'] ?? creditsGetLiveRates();
        $activeRate = creditsResolveRate($rates, $ratePolicy);
        if ($activeRate <= 0) $activeRate = floatval($ctx['activeRate'] ?? 0);
        $rateLabel = $ratePolicy === 'paralelo' ? 'Binance' : ($ratePolicy === 'euro_bcv' ? 'Euro BCV' : 'BCV');
        $totalBs = $activeRate > 0 ? number_format($totalDebt * $activeRate, 2, ',', '.') : '';

        $stMoves = $pdo->prepare("
            SELECT `entry_type`, `amount_usd`, `receipt_code`, `payment_method`, `notes`, `created_at`
            FROM `credit_ledger`
            WHERE `phone_canon10` = ?
              AND `entry_type` IN ('origination', 'opening_balance', 'down_payment', 'payment', 'early_discount', 'order_adjustment')
            ORDER BY `created_at` DESC
            LIMIT 8
        ");
        $stMoves->execute([$canon10]);
        $moves = $stMoves->fetchAll(PDO::FETCH_ASSOC);

        $payLines = [];
        if (is_file(__DIR__ . '/crm_notify.php')) {
            require_once __DIR__ . '/crm_notify.php';
            $ncfg = crmGetNotifyConfig($pdo);
            $pi = trim((string)($ncfg['payment_instructions'] ?? ''));
            if ($pi !== '') {
                foreach (array_slice(explode("\n", str_replace("\r", '', $pi)), 0, 3) as $pl) {
                    $payLines = array_merge($payLines, creditsPngWrap($pl, 58));
                }
            }
        }

        $rowsToDraw = !empty($openAccounts) ? $openAccounts : ($singleAcc ? [$singleAcc] : []);
        $width = 660;
        $headerH = 140;
        $custH = 82;
        $balH = 104;
        $accH = max(56, (count($rowsToDraw) * 42) + 40);
        $movH = !empty($moves) ? ((count($moves) * 26) + 46) : 0;
        $footH = 66 + (count($payLines) * 18);
        $height = $headerH + $custH + $balH + $accH + $movH + $footH;

        $img = imagecreatetruecolor($width, $height);
        $cWhite    = imagecolorallocate($img, 255, 255, 255);
        $cNavy     = imagecolorallocate($img, 24, 24, 27);
        $cIndigo   = imagecolorallocate($img, 0, 122, 255);
        $cIndigoBg = imagecolorallocate($img, 244, 246, 250);
        $cRed      = imagecolorallocate($img, 220, 38, 38);
        $cGreen    = imagecolorallocate($img, 5, 150, 105);
        $cBg       = imagecolorallocate($img, 249, 250, 251);
        $cBorder   = imagecolorallocate($img, 229, 231, 235);
        $cSlate9   = imagecolorallocate($img, 17, 24, 39);
        $cSlate6   = imagecolorallocate($img, 75, 85, 99);
        $cSlate4   = imagecolorallocate($img, 156, 163, 175);

        $fReg = creditsPngFont(false);
        $fBold = creditsPngFont(true) ?: $fReg;

        imagefilledrectangle($img, 0, 0, $width, $height, $cWhite);
        imagefilledrectangle($img, 0, 0, $width, $headerH, $cNavy);
        imagefilledrectangle($img, 0, $headerH - 5, $width, $headerH, $cIndigo);

        creditsPngText($img, 17, 28, 46, $cWhite, strtoupper(substr($storeName, 0, 24)), $fBold, 'left');
        if ($storePhone !== '') {
            creditsPngText($img, 9.5, 28, 70, $cBorder, 'WhatsApp: ' . $storePhone, $fReg, 'left');
        }
        creditsPngText($img, 9, 28, 104, $cSlate4, 'Fecha de corte: ' . date('d/m/Y h:i A'), $fReg, 'left');

        imagefilledrectangle($img, $width - 236, 26, $width - 26, 62, $cIndigoBg);
        $badgeTxt = ($mode === 'originated' && $singleAcc) ? ('CUENTA ' . $singleAcc['code']) : 'ESTADO DE CUENTA';
        creditsPngText($img, 10.5, $width - 131, 49, $cIndigo, $badgeTxt, $fBold, 'center');
        creditsPngText($img, 8.5, $width - 131, 82, $cIndigoBg, ($mode === 'originated' ? 'COMPROBANTE FIADO' : 'RESUMEN DE LIBRETA'), $fBold, 'center');

        // Cliente
        $y = $headerH + 14;
        imagefilledrectangle($img, 26, $y, $width - 26, $y + 56, $cBg);
        imagerectangle($img, 26, $y, $width - 26, $y + 56, $cBorder);
        creditsPngText($img, 8.5, 42, $y + 20, $cSlate4, 'CLIENTE', $fBold, 'left');
        creditsPngText($img, 11.5, 42, $y + 42, $cSlate9, $custName, $fBold, 'left');
        creditsPngText($img, 9.5, $width - 42, $y + 42, $cSlate6, $custPhone, $fReg, 'right');

        // Total pendiente
        $y = $headerH + $custH;
        imagefilledrectangle($img, 26, $y, $width - 26, $y + 88, $cIndigoBg);
        imagerectangle($img, 26, $y, $width - 26, $y + 88, $cIndigo);
        creditsPngText($img, 9.5, $width / 2, $y + 24, $cIndigo, 'SALDO PENDIENTE TOTAL', $fBold, 'center');
        creditsPngText($img, 23, $width / 2, $y + 58, $cNavy, '$' . number_format($totalDebt, 2), $fBold, 'center');
        if ($totalBs !== '') {
            creditsPngText($img, 9.5, $width / 2, $y + 78, $cIndigo, "Bs {$totalBs} (Tasa {$rateLabel}: Bs " . number_format($activeRate, 2, ',', '.') . ")", $fBold, 'center');
        }

        // Cuentas abiertas
        $y += $balH;
        creditsPngText($img, 9.5, 30, $y + 18, $cSlate6, 'NOTAS / CUENTAS ACTIVAS', $fBold, 'left');
        $y += 28;
        if (empty($rowsToDraw)) {
            creditsPngText($img, 10, 34, $y + 20, $cGreen, 'Sin saldo pendiente. Cuenta al día.', $fBold, 'left');
            $y += 32;
        } else {
            foreach ($rowsToDraw as $oa) {
                $dtIss = date('d/m/y', intval(intval($oa['issued_at']) / 1000));
                $dueTxt = !empty($oa['due_at']) ? ('Vence: ' . date('d/m/y', intval(intval($oa['due_at']) / 1000))) : 'Sin fecha fija';
                $isOvd = ($oa['status'] === 'overdue');
                imagefilledrectangle($img, 26, $y, $width - 26, $y + 36, $cBg);
                imagerectangle($img, 26, $y, $width - 26, $y + 36, $cBorder);
                creditsPngText($img, 9.5, 38, $y + 22, $cSlate9, $oa['code'] . " ({$dtIss}) · " . substr((string)($oa['notes'] ?: 'Compra'), 0, 22), $fBold, 'left');
                creditsPngText($img, 8.5, 455, $y + 22, $isOvd ? $cRed : $cSlate6, $dueTxt, $isOvd ? $fBold : $fReg, 'right');
                creditsPngText($img, 10.5, $width - 38, $y + 22, $cIndigo, '$' . number_format(floatval($oa['balance_usd']), 2), $fBold, 'right');
                $y += 42;
            }
        }

        // Últimos movimientos
        if (!empty($moves)) {
            $y += 14;
            creditsPngText($img, 9.5, 30, $y + 16, $cSlate6, 'ÚLTIMOS MOVIMIENTOS', $fBold, 'left');
            $y += 28;
            foreach ($moves as $mv) {
                $dtM = date('d/m', intval(intval($mv['created_at']) / 1000));
                $isDebit = in_array($mv['entry_type'], ['origination', 'opening_balance'], true);
                $labelM = $isDebit ? 'Cargo' : ($mv['entry_type'] === 'down_payment' ? 'Inicial' : ($mv['entry_type'] === 'early_discount' ? 'Descuento' : 'Abono ' . ($mv['receipt_code'] ?? '')));
                creditsPngText($img, 8.5, 34, $y + 16, $cSlate6, "{$dtM} · {$labelM}" . (!empty($mv['payment_method']) ? " ({$mv['payment_method']})" : ''), $fReg, 'left');
                creditsPngText($img, 9, $width - 34, $y + 16, $isDebit ? $cRed : $cGreen, ($isDebit ? '+' : '-') . '$' . number_format(floatval($mv['amount_usd']), 2), $fBold, 'right');
                $y += 26;
            }
        }

        // Datos de pago
        $y += 14;
        imageline($img, 26, $y, $width - 26, $y, $cBorder);
        $y += 20;
        foreach ($payLines as $pl) {
            creditsPngText($img, 8.5, 30, $y, $cSlate6, $pl, $fReg, 'left');
            $y += 18;
        }
        creditsPngText($img, 8, $width / 2, $y + 14, $cSlate4, $storeName . ' · Puedes enviar tu capture por este chat para acreditarlo', $fReg, 'center');

        return creditsPngSaveImage($img, ($mode === 'originated' ? 'fiado_' : 'estado_') . $canon10);
    }
}
