<?php

/**
 * ARA CRM — MOTOR SENIOR DE AVISOS AUTOMÁTICOS SIN IA (0 TOKENS)
 *
 * Centraliza plantillas personalizables, datos de pago en presupuestos,
 * horario de cortesía diurno, recordatorios de presupuestos pendientes,
 * seguimiento post-compra, auto-respuesta de bienvenida/fuera de horario
 * y alertas ejecutivas al dueño — todo almacenado en `settings.crm_notify_config`
 * sin modificar el esquema MySQL v15.
 */

require_once __DIR__ . '/crm_common.php';

if (!function_exists('crmDefaultNotifyTemplates')) {
    function crmDefaultNotifyTemplates()
    {
        return [
            'order_pending' =>
                "Hola {cliente}, te paso el presupuesto *#{pedido}* de *{tienda}*:\n\n"
                . "{items}\n\n"
                . "*Total:* {total}{total_bs_paren}\n"
                . "*Entrega:* {entrega}\n"
                . "{bloque_pago}\n"
                . "Cuando realices el pago envíanos el capture por aquí para verificarlo y confirmar tu pedido.",

            'order_pending_remind' =>
                "Hola {cliente}, te escribo de *{tienda}* por tu presupuesto *#{pedido}* ({total}{total_bs_paren}), sigue disponible por si deseas confirmarlo.\n"
                . "{bloque_pago}\n"
                . "Si ya hiciste el pago envíanos el capture por aquí, o dime si quieres cambiar algún producto.",

            'order_completed_pickup' =>
                "¡Listo, {cliente}! Confirmamos tu pago del pedido *#{pedido}* en *{tienda}*.\n\n"
                . "{items}\n\n"
                . "*Pagado:* {total}{total_bs_paren} ({metodo_pago})\n"
                . "*Retiro en:* {sede}{direccion_sede_paren}\n\n"
                . "Ya puedes pasar a retirar cuando gustes.",

            'order_completed_delivery' =>
                "¡Listo, {cliente}! Confirmamos tu pago del pedido *#{pedido}* en *{tienda}* y ya está en preparación para envío.\n\n"
                . "{items}\n\n"
                . "*Pagado:* {total}{total_bs_paren} ({metodo_pago})\n"
                . "*Dirección:* {direccion_cliente}\n\n"
                . "Apenas salga en camino te avisamos por aquí.",

            'order_completed_pos' =>
                "Hola {cliente}, aquí tienes tu comprobante de compra *#{pedido}* en *{tienda}*:\n\n"
                . "{items}\n\n"
                . "*Total pagado:* {total}{total_bs_paren}\n"
                . "*Método:* {metodo_pago}\n\n"
                . "¡Gracias por tu compra!",

            'order_cancelled' =>
                "Hola {cliente}, te informamos que tu pedido *#{pedido}* en *{tienda}* fue cancelado.\n"
                . "Si fue un error o quieres retomarlo, escríbenos por aquí y lo resolvemos.",

            'post_purchase' =>
                "Hola {cliente}, ¿qué tal recibiste tu compra *#{pedido}* de *{tienda}*?\n"
                . "Cualquier comentario o detalle nos avisas. ¡Seguimos a la orden!",

            'waitlist_restock' =>
                "Hola, te avisamos de *{tienda}* que ya volvió a entrar *{producto}* ({precio}{precio_bs_paren}).\n"
                . "Puedes verlo aquí: {link}\n\n"
                . "Si quieres apartar el tuyo escríbenos por este chat.",

            'welcome_work' =>
                "¡Hola {cliente}! Gracias por escribir a *{tienda}*, en un momento te respondemos por aquí.\n"
                . "Mientras tanto puedes ver disponibilidad y precios en {link_tienda} (horario: {horario}).",

            'welcome_offhours' =>
                "¡Hola {cliente}! Gracias por escribir a *{tienda}*. Ahorita estamos fuera de horario ({horario}), pero apenas abramos te respondemos.\n"
                . "Si quieres ir viendo productos y precios, el catálogo está en {link_tienda}.",

            'owner_dispatch' =>
                "*Despacho #{pedido}* ({entrega})\n"
                . "Cliente: {cliente} ({telefono})\n"
                . "{sede_o_direccion}\n"
                . "Pago: {metodo_pago} · {total}\n\n"
                . "{items}",

            'owner_new_order' =>
                "*Nuevo pedido web #{pedido}* ({tienda})\n"
                . "Cliente: {cliente} ({telefono})\n"
                . "Entrega: {entrega}\n"
                . "*Total:* {total}{total_bs_paren}\n\n"
                . "{items}",

            'capture_ack' =>
                "Recibido, {cliente}. Ya pasamos tu comprobante{pedido_paren} para verificarlo en cuenta y confirmarte por aquí.",

            // Plantillas de Cuentas por Cobrar
            'credit_originated' =>
                "Hola {cliente}, te compartimos el resumen de tu nota en *{tienda}* ({codigo}).\n"
                . "Total: {total} | Inicial: {inicial}\n"
                . "Saldo pendiente: *{saldo}*{saldo_bs_paren}\n"
                . "Fecha acordada: {vencimiento}.",
            'credit_payment_receipt' =>
                "Hola {cliente}, confirmamos tu abono de *{abono}*{abono_bs_paren} (Recibo {recibo}).\n"
                . "Saldo pendiente actual: *{saldo}*{saldo_bs_paren}.\n"
                . "Adjuntamos tu comprobante.",
            'credit_paid_off' =>
                "Hola {cliente}, recibimos tu pago de *{abono}*{abono_bs_paren} (Recibo {recibo}). Tu cuenta en *{tienda}* quedó al día (\$0,00).\n"
                . "Gracias por tu pago.",
            'credit_remind_pre' =>
                "Hola {cliente}, te escribimos de *{tienda}*. Te recordamos que tu saldo de *{saldo}*{saldo_bs_paren} ({codigo}) vence el *{vencimiento}*.\n"
                . "Tasa referencial: {tasa}.{bloque_pago}",
            'credit_due_today' =>
                "Hola {cliente}, buen día. Hoy vence tu saldo pendiente en *{tienda}* ({codigo}) por *{saldo}*{saldo_bs_paren}.\n"
                . "Tasa del día: {tasa}.{bloque_pago}\n"
                . "Cuando realices el pago nos pasas el capture por aquí.",
            'credit_overdue' =>
                "Hola {cliente}, te saludamos de *{tienda}*. Tienes pendiente tu saldo de *{saldo}*{saldo_bs_paren} ({codigo}, fecha {vencimiento}).\n"
                . "Avísanos por aquí para coordinar tu abono.{bloque_pago}",
        ];
    }
}

if (!function_exists('crmAvailableRubrics')) {
    function crmAvailableRubrics()
    {
        return ['auto', 'general', 'ropa', 'repuestos', 'belleza', 'joyeria', 'tecnologia', 'farmacia', 'alimentos', 'hogar'];
    }
}

if (!function_exists('crmDefaultNotifyConfig')) {
    function crmDefaultNotifyConfig()
    {
        return [
            'payment_instructions'       => '',
            'advisor_alias'              => '',
            'chat_tone'                  => 'warm',
            'business_rubric'            => 'auto',
            'shipping_summary'           => '',
            'sticky_human_takeover'      => false,
            'natural_splitting'          => true,
            'skip_checkout_wa_redirect'  => true,
            'new_order_owner_alert'      => false,
            'send_receipt_png_completed' => true,
            'include_items_in_text'      => true,
            'include_payment_in_pending' => true,
            'pending_reminder_enabled'   => false,
            'pending_reminder_hours'     => 3,
            'post_purchase_enabled'      => false,
            'post_purchase_hours'        => 24,
            'auto_welcome_enabled'       => false,
            'welcome_cooldown_hours'     => 12,
            'low_stock_owner_alert'      => false,
            'dispatch_owner_alert'       => true,
            'quiet_hours_enabled'        => true,
            'quiet_start'                => '20:30',
            'quiet_end'                  => '08:30',
            'work_days'                  => [1, 2, 3, 4, 5, 6],
            'work_start'                 => '08:30',
            'work_end'                   => '18:00',
            'templates'                  => crmDefaultNotifyTemplates(),
        ];
    }
}

if (!function_exists('crmGetNotifyConfig')) {
    function crmGetNotifyConfig($pdo)
    {
        $defaults = crmDefaultNotifyConfig();
        try {
            $raw = $pdo->query("SELECT `setting_value` FROM `settings` WHERE `setting_key` = 'crm_notify_config' LIMIT 1")->fetchColumn();
            if (is_string($raw) && trim($raw) !== '') {
                $parsed = json_decode($raw, true);
                if (is_array($parsed)) {
                    $merged = array_merge($defaults, $parsed);
                    $tpls = is_array($parsed['templates'] ?? null) ? $parsed['templates'] : [];
                    $merged['templates'] = array_merge($defaults['templates'], $tpls);

                    // Sanitizar tipos y rangos
                    $merged['payment_instructions']       = trim((string)($merged['payment_instructions'] ?? ''));
                    $merged['advisor_alias']              = mb_substr(trim((string)($merged['advisor_alias'] ?? '')), 0, 50, 'UTF-8');
                    $merged['chat_tone']                  = in_array(($merged['chat_tone'] ?? 'warm'), ['warm', 'direct', 'formal'], true) ? $merged['chat_tone'] : 'warm';
                    $rubVal = trim((string)($merged['business_rubric'] ?? 'auto'));
                    $merged['business_rubric']            = in_array($rubVal, crmAvailableRubrics(), true) ? $rubVal : 'auto';
                    $merged['shipping_summary']           = mb_substr(trim((string)($merged['shipping_summary'] ?? '')), 0, 300, 'UTF-8');
                    $merged['sticky_human_takeover']      = !empty($merged['sticky_human_takeover']);
                    $merged['natural_splitting']          = !empty($merged['natural_splitting']);
                    $merged['skip_checkout_wa_redirect']  = !empty($merged['skip_checkout_wa_redirect']);
                    $merged['new_order_owner_alert']      = !empty($merged['new_order_owner_alert']);
                    $merged['send_receipt_png_completed'] = !empty($merged['send_receipt_png_completed']);
                    $merged['include_items_in_text']      = !empty($merged['include_items_in_text']);
                    $merged['include_payment_in_pending'] = !empty($merged['include_payment_in_pending']);
                    $merged['pending_reminder_enabled']   = !empty($merged['pending_reminder_enabled']);
                    $merged['pending_reminder_hours']     = max(1, min(48, intval($merged['pending_reminder_hours'] ?: 3)));
                    $merged['post_purchase_enabled']      = !empty($merged['post_purchase_enabled']);
                    $merged['post_purchase_hours']        = max(2, min(168, intval($merged['post_purchase_hours'] ?: 24)));
                    $merged['auto_welcome_enabled']       = !empty($merged['auto_welcome_enabled']);
                    $merged['welcome_cooldown_hours']     = max(1, min(72, intval($merged['welcome_cooldown_hours'] ?: 12)));
                    $merged['low_stock_owner_alert']      = !empty($merged['low_stock_owner_alert']);
                    $merged['dispatch_owner_alert']       = !empty($merged['dispatch_owner_alert']);
                    $merged['quiet_hours_enabled']        = !empty($merged['quiet_hours_enabled']);
                    $merged['quiet_start']                = preg_match('/^\d{2}:\d{2}$/', (string)$merged['quiet_start']) ? (string)$merged['quiet_start'] : '20:30';
                    $merged['quiet_end']                  = preg_match('/^\d{2}:\d{2}$/', (string)$merged['quiet_end']) ? (string)$merged['quiet_end'] : '08:30';
                    $merged['work_start']                 = preg_match('/^\d{2}:\d{2}$/', (string)$merged['work_start']) ? (string)$merged['work_start'] : '08:30';
                    $merged['work_end']                   = preg_match('/^\d{2}:\d{2}$/', (string)$merged['work_end']) ? (string)$merged['work_end'] : '18:00';
                    $merged['work_days']                  = is_array($merged['work_days'] ?? null)
                        ? array_values(array_unique(array_filter(array_map('intval', $merged['work_days']), fn($d) => $d >= 1 && $d <= 7)))
                        : [1, 2, 3, 4, 5, 6];

                    foreach ($defaults['templates'] as $k => $defVal) {
                        $val = trim((string)($merged['templates'][$k] ?? ''));
                        $merged['templates'][$k] = $val !== '' ? $val : $defVal;
                    }
                    return $merged;
                }
            }
        } catch (\Throwable $e) {
        }
        return $defaults;
    }
}

if (!function_exists('crmSaveNotifyConfig')) {
    function crmSaveNotifyConfig($pdo, $inputCfg)
    {
        $cur = crmGetNotifyConfig($pdo);
        $in  = is_array($inputCfg) ? $inputCfg : [];
        $defTpls = crmDefaultNotifyTemplates();

        $next = $cur;
        $boolKeys = [
            'sticky_human_takeover', 'natural_splitting',
            'skip_checkout_wa_redirect', 'new_order_owner_alert',
            'send_receipt_png_completed', 'include_items_in_text', 'include_payment_in_pending',
            'pending_reminder_enabled', 'post_purchase_enabled', 'auto_welcome_enabled',
            'low_stock_owner_alert', 'dispatch_owner_alert', 'quiet_hours_enabled',
        ];
        foreach ($boolKeys as $bk) {
            if (array_key_exists($bk, $in)) {
                $next[$bk] = !empty($in[$bk]);
            }
        }
        if (array_key_exists('advisor_alias', $in)) {
            $next['advisor_alias'] = mb_substr(trim((string)$in['advisor_alias']), 0, 50, 'UTF-8');
        }
        if (array_key_exists('chat_tone', $in) && in_array($in['chat_tone'], ['warm', 'direct', 'formal'], true)) {
            $next['chat_tone'] = (string)$in['chat_tone'];
        }
        if (array_key_exists('business_rubric', $in)) {
            $rub = trim((string)$in['business_rubric']);
            if (in_array($rub, crmAvailableRubrics(), true)) {
                $next['business_rubric'] = $rub;
            }
        }
        if (array_key_exists('shipping_summary', $in)) {
            $next['shipping_summary'] = mb_substr(trim((string)$in['shipping_summary']), 0, 300, 'UTF-8');
        }
        if (array_key_exists('payment_instructions', $in)) {
            $next['payment_instructions'] = mb_substr(trim((string)$in['payment_instructions']), 0, 800, 'UTF-8');
        }
        if (array_key_exists('pending_reminder_hours', $in)) {
            $next['pending_reminder_hours'] = max(1, min(48, intval($in['pending_reminder_hours'])));
        }
        if (array_key_exists('post_purchase_hours', $in)) {
            $next['post_purchase_hours'] = max(2, min(168, intval($in['post_purchase_hours'])));
        }
        if (array_key_exists('welcome_cooldown_hours', $in)) {
            $next['welcome_cooldown_hours'] = max(1, min(72, intval($in['welcome_cooldown_hours'])));
        }
        foreach (['quiet_start', 'quiet_end', 'work_start', 'work_end'] as $tk) {
            if (array_key_exists($tk, $in) && preg_match('/^\d{2}:\d{2}$/', trim((string)$in[$tk]))) {
                $next[$tk] = trim((string)$in[$tk]);
            }
        }
        if (array_key_exists('work_days', $in) && is_array($in['work_days'])) {
            $next['work_days'] = array_values(array_unique(array_filter(array_map('intval', $in['work_days']), fn($d) => $d >= 1 && $d <= 7)));
        }
        if (isset($in['templates']) && is_array($in['templates'])) {
            foreach ($defTpls as $k => $defVal) {
                if (array_key_exists($k, $in['templates'])) {
                    $clean = trim((string)$in['templates'][$k]);
                    $next['templates'][$k] = $clean !== '' ? mb_substr($clean, 0, 1500, 'UTF-8') : $defVal;
                }
            }
        }

        $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $pdo->prepare("
            INSERT INTO `settings` (`setting_key`, `setting_value`)
            VALUES ('crm_notify_config', ?)
            ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)
        ")->execute([$json]);

        return crmGetNotifyConfig($pdo);
    }
}

if (!function_exists('crmRenderNotifyTemplate')) {
    function crmRenderNotifyTemplate($template, $vars = [])
    {
        $out = (string)$template;
        foreach ($vars as $k => $v) {
            $token = (strpos($k, '{') === 0) ? $k : ('{' . $k . '}');
            $out = str_replace($token, (string)$v, $out);
        }
        // Limpiar líneas vacías consecutivas creadas por bloques opcionales vacíos
        $out = preg_replace("/\r\n|\r/", "\n", $out);
        $out = preg_replace("/\n{3,}/", "\n\n", (string)$out);
        return trim((string)$out);
    }
}

if (!function_exists('crmIsQuietHoursNow')) {
    function crmIsQuietHoursNow($notifyCfg)
    {
        if (empty($notifyCfg['quiet_hours_enabled'])) return false;
        $start = (string)($notifyCfg['quiet_start'] ?? '20:30');
        $end   = (string)($notifyCfg['quiet_end'] ?? '08:30');
        $now   = date('H:i');

        if ($start > $end) {
            // Rango cruza medianoche (ej. 20:30 -> 08:30)
            return ($now >= $start || $now < $end);
        }
        return ($now >= $start && $now < $end);
    }
}

if (!function_exists('crmSecondsUntilQuietEnd')) {
    function crmSecondsUntilQuietEnd($notifyCfg)
    {
        $end = (string)($notifyCfg['quiet_end'] ?? '08:30');
        $now = time();
        $todayEnd = strtotime(date('Y-m-d ') . $end . ':00');
        if ($todayEnd === false) {
            return 3600;
        }
        if ($todayEnd <= $now) {
            $todayEnd = strtotime('+1 day', $todayEnd);
        }
        // Agregar pequeño jitter de 2–6 min para no disparar todos exactamente al mismo segundo
        return max(300, ($todayEnd - $now) + rand(120, 360));
    }
}

if (!function_exists('crmIsBusinessHoursNow')) {
    function crmIsBusinessHoursNow($notifyCfg)
    {
        $day = intval(date('N'));
        $workDays = is_array($notifyCfg['work_days'] ?? null) ? $notifyCfg['work_days'] : [1, 2, 3, 4, 5, 6];
        $start = (string)($notifyCfg['work_start'] ?? '08:30');
        $end   = (string)($notifyCfg['work_end'] ?? '18:00');
        $now   = date('H:i');
        return in_array($day, $workDays, true) && ($now >= $start && $now <= $end);
    }
}

if (!function_exists('crmFormatOrderItemsList')) {
    function crmFormatOrderItemsList($items, $symbol = '$', $maxItems = 8)
    {
        if (!is_array($items) || empty($items)) return '';
        $lines = [];
        $count = 0;
        foreach ($items as $it) {
            if ($count >= $maxItems) break;
            $qty   = max(1, intval($it['quantity'] ?? 1));
            $title = trim((string)($it['productTitle'] ?? ($it['title'] ?? 'Producto')));
            $price = floatval($it['price'] ?? 0) * $qty;
            $varTxt = '';
            if (!empty($it['selectedOptions']) && is_array($it['selectedOptions'])) {
                $varTxt = ' (' . implode('/', array_values($it['selectedOptions'])) . ')';
            }
            $lines[] = "- {$qty}x {$title}{$varTxt}: {$symbol}" . number_format($price, 2);
            $count++;
        }
        $rem = count($items) - $count;
        if ($rem > 0) {
            $lines[] = "- ...y {$rem} artículo(s) más (ver detalle en la imagen)";
        }
        return implode("\n", $lines);
    }
}

if (!function_exists('crmBuildOrderNotifyVars')) {
    function crmBuildOrderNotifyVars($order, $storeCtx, $notifyCfg, $domain = '')
    {
        $settings = $storeCtx['settings'] ?? [];
        $branches = $storeCtx['branches'] ?? [];
        $rate     = floatval($storeCtx['activeRate'] ?? 0);
        $sym      = (string)($storeCtx['currencySymbol'] ?? '$');

        $storeName = trim((string)($settings['storeName'] ?? 'Nuestra tienda')) ?: 'Nuestra tienda';
        $hours     = trim((string)($settings['businessHours'] ?? '')) ?: 'Lunes a Sábado 8:30 AM – 6:00 PM';
        $storeLink = $domain !== '' ? ("https://{$domain}") : '';

        $orderId = (string)($order['id'] ?? 'PRES');
        $shortId = strtoupper(substr($orderId, 0, 8));
        $total   = floatval($order['total'] ?? 0);
        $totalFmt = $sym . number_format($total, 2);
        $totalBs  = $rate > 0 ? ('Bs ' . number_format($total * $rate, 2, ',', '.')) : '';
        $totalBsParen = $totalBs !== '' ? (" ({$totalBs})") : '';
        $rateFmt  = $rate > 0 ? ('Bs ' . number_format($rate, 2, ',', '.')) : '';

        $items = is_array($order['items'] ?? null)
            ? $order['items']
            : (json_decode((string)($order['items'] ?? '[]'), true) ?: []);
        $itemsText = !empty($notifyCfg['include_items_in_text'])
            ? crmFormatOrderItemsList($items, $sym, 8)
            : '';

        $targetBid = intval($order['pickup_branch_id'] ?? ($order['pickupBranchId'] ?? ($order['branch_id'] ?? ($order['branchId'] ?? 0))));
        $branchName = '';
        $branchAddr = '';
        foreach ($branches as $b) {
            if (intval($b['id']) === $targetBid) {
                $branchName = trim((string)($b['name'] ?? ''));
                $branchAddr = trim((string)($b['address'] ?? ''));
                break;
            }
        }
        if ($branchName === '' && !empty($branches[0])) {
            $branchName = trim((string)($branches[0]['name'] ?? 'Sede Principal'));
            $branchAddr = trim((string)($branches[0]['address'] ?? ''));
        }

        $deliveryMethod = (string)($order['delivery_method'] ?? ($order['deliveryMethod'] ?? 'pos'));
        $entregaLabel = $deliveryMethod === 'pickup'
            ? ('Retiro en ' . ($branchName ?: 'sede'))
            : ($deliveryMethod === 'pos' ? 'Mostrador (POS)' : 'Delivery / Envío');

        $custName  = trim((string)($order['customer_name'] ?? ($order['customerName'] ?? ''))) ?: 'Cliente';
        $custPhone = trim((string)($order['customer_phone'] ?? ($order['customerPhone'] ?? '')));
        $custAddr  = trim((string)($order['customer_address'] ?? ($order['customerAddress'] ?? ''))) ?: 'Por confirmar en el chat';
        $payMethod = trim((string)($order['payment_method'] ?? ($order['paymentMethod'] ?? ''))) ?: 'Por definir';

        // Bloque de datos de pago (solo si está activado y hay instrucciones o métodos activos)
        $payBlock = '';
        if (!empty($notifyCfg['include_payment_in_pending'])) {
            $instr = trim((string)($notifyCfg['payment_instructions'] ?? ''));
            if ($instr !== '') {
                $payBlock = "\n*Datos de pago:*\n{$instr}\n";
            } else {
                $pmNames = [];
                if (!empty($settings['paymentMethods']) && is_array($settings['paymentMethods'])) {
                    foreach ($settings['paymentMethods'] as $pm) {
                        if (!empty($pm['isActive']) && !empty($pm['name'])) {
                            $pmNames[] = (string)$pm['name'];
                        }
                    }
                }
                if (!empty($pmNames)) {
                    $payBlock = "\n*Métodos aceptados:* " . implode(' · ', array_slice($pmNames, 0, 5)) . "\n";
                }
            }
        }

        $sedeODir = $deliveryMethod === 'pickup'
            ? ('Sede retiro: ' . $branchName . ($branchAddr !== '' ? " ({$branchAddr})" : ''))
            : ('Dirección: ' . $custAddr);

        return [
            'tienda'               => $storeName,
            'cliente'              => $custName,
            'telefono'             => $custPhone,
            'pedido'               => $shortId,
            'items'                => $itemsText,
            'total'                => $totalFmt,
            'total_bs'             => $totalBs,
            'total_bs_paren'       => $totalBsParen,
            'tasa'                 => $rateFmt,
            'metodo_pago'          => $payMethod,
            'entrega'              => $entregaLabel,
            'sede'                 => $branchName ?: 'nuestra sede',
            'direccion_sede'       => $branchAddr,
            'direccion_sede_paren' => $branchAddr !== '' ? (" ({$branchAddr})") : '',
            'direccion_cliente'    => $custAddr,
            'sede_o_direccion'     => $sedeODir,
            'bloque_pago'          => $payBlock,
            'link_tienda'          => $storeLink,
            'horario'              => $hours,
        ];
    }
}
