<?php

/**
 * ARA CRM — MOTOR DE IA MULTIMODAL (OPENROUTER QWEN + GROQ WHISPER + VISION + TOOL LOOP)
 */

require_once __DIR__ . '/crm_common.php';
require_once __DIR__ . '/crm_notify.php';
require_once __DIR__ . '/crm_tools.php';

if (!function_exists('crmSanitizeWhatsappMarkdown')) {
    function crmSanitizeWhatsappMarkdown($text)
    {
        $out = trim((string)$text);
        if ($out === '') return '';
        // Convertir **negrita** Markdown a *negrita* nativa de WhatsApp y limpiar encabezados ###
        $out = preg_replace('/\*\*([^\n*]+)\*\*/u', '*$1*', $out);
        $out = preg_replace('/^[ \t]*#{1,4}[ \t]+/mu', '', (string)$out);
        $out = preg_replace('/\n{3,}/', "\n\n", (string)$out);
        return trim((string)$out);
    }
}

if (!function_exists('crmResolveOpenRouterKey')) {
    function crmResolveOpenRouterKey($crmSettings, $masterCfg = null)
    {
        $cfg = $masterCfg ?: crmLoadMasterConfig();
        $enc = trim((string)($crmSettings['openrouter_key_enc'] ?? ''));
        if ($enc !== '') {
            $dec = crmDecryptSecret($enc, (string)($cfg['encryption_key'] ?? ''));
            if ($dec !== '') return $dec;
        }
        // Fallback opcional si aún no se creó sub-key o se configuró una key compartida
        return trim((string)($cfg['openrouter_fallback_key'] ?? ''));
    }
}

if (!function_exists('crmCallOpenRouter')) {
    function crmCallOpenRouter($apiKey, $model, $messages, $tools = [], $fallbackModel = '', $timeout = 35, $temperature = 0.45)
    {
        if (trim((string)$apiKey) === '') {
            throw new \RuntimeException('No hay API Key de OpenRouter configurada para esta tienda.');
        }

        $modelsToTry = array_values(array_unique(array_filter([
            trim((string)$model) ?: 'qwen/qwen2.5-72b-instruct',
            trim((string)$fallbackModel),
        ])));

        $lastErr = 'Error desconocido en OpenRouter';
        foreach ($modelsToTry as $idx => $mName) {
            $payload = [
                'model'       => $mName,
                'messages'    => $messages,
                'temperature' => max(0.0, min(1.0, floatval($temperature))),
                'max_tokens'  => 520,
            ];
            if (!empty($tools)) {
                $payload['tools'] = $tools;
                $payload['tool_choice'] = 'auto';
            }

            $ch = curl_init('https://openrouter.ai/api/v1/chat/completions');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $apiKey,
                    'Content-Type: application/json',
                    'HTTP-Referer: https://ara.lyberate.app',
                    'X-Title: ARA CRM WhatsApp',
                ],
            ]);
            $raw  = curl_exec($ch);
            $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            $err  = curl_error($ch);
            curl_close($ch);

            if ($raw === false || $err !== '') {
                $lastErr = "Red OpenRouter ({$mName}): {$err}";
                continue;
            }

            $decoded = json_decode($raw, true);
            if ($code >= 400 || !is_array($decoded) || empty($decoded['choices'][0]['message'])) {
                $errMsg = is_array($decoded) ? ($decoded['error']['message'] ?? $raw) : $raw;
                $lastErr = "OpenRouter HTTP {$code} ({$mName}): " . substr((string)$errMsg, 0, 200);
                // Reintentar en fallback si hay otro modelo disponible
                if ($idx === 0 && count($modelsToTry) > 1) {
                    continue;
                }
                throw new \RuntimeException($lastErr);
            }

            $usage = $decoded['usage'] ?? [];
            $tIn   = intval($usage['prompt_tokens'] ?? 0);
            $tOut  = intval($usage['completion_tokens'] ?? 0);
            $cost  = floatval($usage['cost'] ?? 0);
            if ($cost <= 0 && ($tIn > 0 || $tOut > 0)) {
                // Estimación conservadora si OpenRouter no incluyó el campo `cost` en la respuesta
                $cost = (($tIn * 0.35) + ($tOut * 0.80)) / 1000000.0;
            }

            return [
                'model'      => $mName,
                'message'    => $decoded['choices'][0]['message'],
                'tokens_in'  => $tIn,
                'tokens_out' => $tOut,
                'cost_usd'   => $cost,
            ];
        }

        throw new \RuntimeException($lastErr);
    }
}

if (!function_exists('crmTranscribeAudioGroq')) {
    function crmTranscribeAudioGroq($groqKey, $audioBinary, $mimeType = 'audio/ogg')
    {
        $key = trim((string)$groqKey);
        if ($key === '' || $audioBinary === '') {
            return null;
        }
        $ext = (strpos($mimeType, 'mp4') !== false || strpos($mimeType, 'm4a') !== false)
            ? 'm4a'
            : ((strpos($mimeType, 'mpeg') !== false || strpos($mimeType, 'mp3') !== false) ? 'mp3' : 'ogg');

        $tmpFile = tempnam(sys_get_temp_dir(), 'ara_aud_') . '.' . $ext;
        if (@file_put_contents($tmpFile, $audioBinary) === false) {
            return null;
        }

        try {
            $cFile = new \CURLFile($tmpFile, $mimeType ?: 'audio/ogg', 'audio.' . $ext);
            $ch = curl_init('https://api.groq.com/openai/v1/audio/transcriptions');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_HTTPHEADER     => [
                    'Authorization: Bearer ' . $key,
                ],
                CURLOPT_POSTFIELDS     => [
                    'file'            => $cFile,
                    'model'           => 'whisper-large-v3-turbo',
                    'language'        => 'es',
                    'response_format' => 'json',
                ],
            ]);
            $raw  = curl_exec($ch);
            $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
            curl_close($ch);

            if ($code >= 200 && $code < 300 && $raw) {
                $data = json_decode($raw, true);
                return isset($data['text']) ? trim((string)$data['text']) : null;
            }
            return null;
        } finally {
            if (is_file($tmpFile)) @unlink($tmpFile);
        }
    }
}

if (!function_exists('crmDownloadEvolutionMedia')) {
    function crmDownloadEvolutionMedia($crmSettings, $evoPendingUri)
    {
        if (strpos((string)$evoPendingUri, 'evo_pending://') !== 0) {
            return null;
        }
        $meta = json_decode((string)base64_decode(substr($evoPendingUri, 14)), true);
        if (!is_array($meta) || empty($meta['key'])) {
            return null;
        }
        $inst = trim((string)($crmSettings['evolution_instance'] ?? ''));
        if ($inst === '') {
            return null;
        }

        $res = crmEvolutionRequest(
            'POST',
            '/chat/getBase64FromMediaMessage/' . rawurlencode($inst),
            ['message' => ['key' => $meta['key']], 'convertToMp4' => false],
            25
        );

        $b64 = (string)($res['base64'] ?? ($res['data']['base64'] ?? ''));
        if ($b64 === '') return null;
        if (strpos($b64, ',') !== false) {
            $b64 = substr($b64, strpos($b64, ',') + 1);
        }
        $bin = base64_decode($b64, true);
        if ($bin === false || $bin === '') return null;

        return [
            'base64'   => $b64,
            'binary'   => $bin,
            'mimetype' => (string)($res['mimetype'] ?? ($meta['mimetype'] ?? 'application/octet-stream')),
            'fileName' => (string)($meta['fileName'] ?? 'archivo'),
            'type'     => (string)($meta['type'] ?? 'image'),
        ];
    }
}

if (!function_exists('crmInspectImageVision')) {
    /**
     * Clasifica una imagen recibida sin NUNCA aprobar pagos automáticamente.
     */
    function crmInspectImageVision($apiKey, $visionModel, $base64Image, $mimeType = 'image/jpeg', $caption = '')
    {
        $capLow = strtolower(trim((string)$caption));
        // Atajo heurístico si el texto ya indica explícitamente pago
        if ($capLow !== '' && preg_match('/\b(pago|pagu[eé]|comprobante|capture|captura|transferencia|pago\s*m[oó]vil|zelle|binance|referencia|ref)\b/iu', $capLow)) {
            return [
                'kind'         => 'payment_proof',
                'search_query' => '',
                'summary'      => 'Comprobante de pago reportado por el cliente',
                'tokens_in'    => 0,
                'tokens_out'   => 0,
                'cost_usd'     => 0.0,
            ];
        }

        if (trim((string)$apiKey) === '') {
            return [
                'kind'         => 'other',
                'search_query' => '',
                'summary'      => 'Imagen recibida',
                'tokens_in'    => 0,
                'tokens_out'   => 0,
                'cost_usd'     => 0.0,
            ];
        }

        $dataUrl = 'data:' . ($mimeType ?: 'image/jpeg') . ';base64,' . $base64Image;
        $prompt = "Analiza esta imagen enviada por un cliente a una tienda por WhatsApp. "
            . "Responde ÚNICAMENTE con JSON válido sin markdown: "
            . "{\"kind\":\"payment_proof|product_photo|other\",\"search_query\":\"palabras clave cortas si es producto o repuesto, vacío si no\",\"summary\":\"descripción breve en español\"}. "
            . "Regla: si parece recibo bancario, transferencia, Zelle, Pago Móvil o captura de pago, kind DEBE ser payment_proof (NUNCA digas que el pago es válido). "
            . ($caption !== '' ? "Texto acompañante del cliente: " . $caption : "");

        try {
            $res = crmCallOpenRouter($apiKey, $visionModel ?: 'qwen/qwen-vl-plus', [
                [
                    'role'    => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $prompt],
                        ['type' => 'image_url', 'image_url' => ['url' => $dataUrl]],
                    ],
                ],
            ], [], '', 30);

            $rawTxt = trim((string)($res['message']['content'] ?? ''));
            if (preg_match('/\{.*\}/s', $rawTxt, $m)) {
                $parsed = json_decode($m[0], true);
                if (is_array($parsed)) {
                    $kind = in_array(($parsed['kind'] ?? ''), ['payment_proof', 'product_photo', 'other'], true)
                        ? $parsed['kind']
                        : 'other';
                    return [
                        'kind'         => $kind,
                        'search_query' => trim((string)($parsed['search_query'] ?? '')),
                        'summary'      => trim((string)($parsed['summary'] ?? '')),
                        'tokens_in'    => $res['tokens_in'],
                        'tokens_out'   => $res['tokens_out'],
                        'cost_usd'     => $res['cost_usd'],
                    ];
                }
            }
        } catch (\Throwable $e) {
            error_log('[ARA CRM Vision] ' . $e->getMessage());
        }

        return [
            'kind'         => 'other',
            'search_query' => '',
            'summary'      => 'Imagen adjunta del cliente',
            'tokens_in'    => 0,
            'tokens_out'   => 0,
            'cost_usd'     => 0.0,
        ];
    }
}

if (!function_exists('crmDefaultRubricGuidanceMap')) {
    function crmDefaultRubricGuidanceMap()
    {
        return [
            'general'    => 'Atiendes a clientes por WhatsApp como asesor comercial de la tienda: sé cercano, breve y natural (1 a 3 frases cortas, sin lenguaje robótico); consulta siempre stock y precios reales antes de responder.',
            'ropa'       => 'Rubro Ropa y Calzado: confirma talla, color y horma/corte con existencia real en sede antes de cotizar. Si falta una talla, ofrece alternativas similares disponibles.',
            'repuestos'  => 'Rubro Repuestos Automotrices: antes de confirmar compatibilidad pregunta marca, modelo, año, motor o código SKU/OEM. Aclara si es original o reemplazo según la ficha.',
            'belleza'    => 'Rubro Belleza y Estética: confirma tono, curvatura, grosor, longitud o presentación en variantes antes de armar presupuesto.',
            'joyeria'    => 'Rubro Joyería: aclara material/quilataje, medidas y, si se cotiza por peso, informa los gramos y que el monto se calcula según tasa vigente.',
            'tecnologia' => 'Rubro Tecnología y Celulares: confirma modelo exacto del equipo, capacidad/almacenamiento, compatibilidad y garantía o accesorios incluidos.',
            'farmacia'   => 'Rubro Farmacia y Salud: confirma presentación, gramaje/concentración o cantidad disponible; nunca recetes ni des diagnósticos médicos.',
            'alimentos'  => 'Rubro Alimentos y Bebidas: confirma presentación, peso/porciones, sabor o variedad disponible y coordina ventana de entrega o retiro.',
            'hogar'      => 'Rubro Hogar y Ferretería: confirma medidas, acabado/color, capacidad o voltaje antes de emitir presupuesto.',
        ];
    }
}

if (!function_exists('crmResolveEffectiveRubric')) {
    function crmResolveEffectiveRubric($notifyCfg, $storeCtx)
    {
        $configured = strtolower(trim((string)($notifyCfg['business_rubric'] ?? 'auto')));
        $allowedExplicit = ['general', 'ropa', 'repuestos', 'belleza', 'joyeria', 'tecnologia', 'farmacia', 'alimentos', 'hogar'];
        if (in_array($configured, $allowedExplicit, true)) {
            return $configured;
        }

        $settings = $storeCtx['settings'] ?? [];
        if (!empty($settings['plugin_jewelry_enabled'])) {
            return 'joyeria';
        }

        $catsText = mb_strtolower(
            implode(' ', $storeCtx['categories'] ?? []) . ' ' . (string)($settings['storeName'] ?? ''),
            'UTF-8'
        );
        $patterns = [
            'repuestos'  => '/\b(repuesto|repuestos|filtro|freno|pastilla|amortiguador|bujia|bujía|aceite|motor|correa|caucho|llanta|bateria|batería|autoparte)/u',
            'ropa'       => '/\b(ropa|franela|camisa|camiseta|pantalon|pantalón|jean|calzado|zapato|tenis|vestido|blusa|short|chaqueta|lenceria|lencería|moda)/u',
            'belleza'    => '/\b(belleza|pestaña|pestanas|maquillaje|labial|shampoo|crema|skincare|uñas|unas|serum|sérum|estetica|estética|cosmetico|cosmético|peluqueria|peluquería)/u',
            'joyeria'    => '/\b(joya|joyas|joyeria|joyería|oro|plata|anillo|cadena|pulsera|zarcillo|reloj|dijes?)/u',
            'tecnologia' => '/\b(celular|telefono|teléfono|iphone|samsung|xiaomi|laptop|audifono|audífono|cargador|forro|computaci[oó]n|tecnologia|tecnología|electr[oó]nica)/u',
            'farmacia'   => '/\b(farmacia|medicina|medicamento|vitamina|suplemento|salud|jarabe|analg[eé]sico)/u',
            'alimentos'  => '/\b(comida|alimento|restaurante|cafe|café|hamburguesa|pizza|dulce|torta|postre|bebida|charcuteria|charcutería|viveres|víveres)/u',
            'hogar'      => '/\b(hogar|ferreteria|ferretería|herramienta|mueble|cocina|decoraci[oó]n|bombillo|iluminaci[oó]n|electrodom[eé]stico)/u',
        ];
        foreach ($patterns as $rubKey => $regex) {
            if (preg_match($regex, $catsText)) {
                return $rubKey;
            }
        }
        return 'general';
    }
}

if (!function_exists('crmBuildLiveBusinessContext')) {
    function crmBuildLiveBusinessContext($storeCtx, $notifyCfg)
    {
        $st = $storeCtx['settings'] ?? [];
        $lines = [];

        $branches = $storeCtx['branches'] ?? [];
        if (!empty($branches)) {
            $bList = [];
            foreach (array_slice($branches, 0, 5) as $b) {
                $bn = trim((string)($b['name'] ?? 'Sede'));
                $ba = trim((string)($b['address'] ?? ''));
                $bList[] = $ba !== '' ? "{$bn} ({$ba})" : $bn;
            }
            $lines[] = 'Sedes: ' . implode(' | ', $bList);
        } elseif (!empty($st['contactAddress'])) {
            $lines[] = 'Ubicación: ' . trim((string)$st['contactAddress']);
        }

        $hours = trim((string)($st['businessHours'] ?? ''));
        if ($hours !== '') {
            $lines[] = 'Horario: ' . $hours;
        }

        $rateMode = (string)($storeCtx['rateMode'] ?? 'bcv');
        $rateLbl = $rateMode === 'paralelo' ? 'Paralelo' : ($rateMode === 'euro_bcv' ? 'Euro BCV' : 'BCV');
        $rateVal = floatval($storeCtx['activeRate'] ?? 0);
        $sym = (string)($storeCtx['currencySymbol'] ?? '$');
        $lines[] = $rateVal > 0
            ? "Moneda: precios base en {$sym}; tasa vigente ({$rateLbl}): Bs " . number_format($rateVal, 2, ',', '.')
            : "Moneda: precios en {$sym} (tasa {$rateLbl}).";

        $pmNames = [];
        if (!empty($st['paymentMethods']) && is_array($st['paymentMethods'])) {
            foreach ($st['paymentMethods'] as $pm) {
                if (!empty($pm['isActive']) && !empty($pm['name'])) {
                    $pmNames[] = trim((string)$pm['name']);
                }
            }
        }
        if (!empty($pmNames)) {
            $lines[] = 'Métodos de pago activos: ' . implode(', ', array_slice($pmNames, 0, 8));
        }

        $ship = trim((string)($notifyCfg['shipping_summary'] ?? ''));
        if ($ship !== '') {
            $lines[] = 'Envíos y entregas: ' . $ship;
        }

        $payInstr = trim((string)($notifyCfg['payment_instructions'] ?? ''));
        if ($payInstr !== '') {
            $payOneLine = preg_replace('/\s+/', ' ', mb_substr($payInstr, 0, 260, 'UTF-8'));
            $lines[] = 'Datos de pago configurados: ' . $payOneLine;
        }

        $cats = $storeCtx['categories'] ?? [];
        if (!empty($cats)) {
            $lines[] = 'Categorías del catálogo: ' . implode(', ', array_slice($cats, 0, 20));
        }

        return empty($lines) ? '' : ("CONTEXTO ACTUAL DE ESTA TIENDA:\n- " . implode("\n- ", $lines) . "\n");
    }
}

if (!function_exists('crmRunAgentTurn')) {
    function crmRunAgentTurn($pdo, $conv, $crmSettings, $storeCtx, $userContent, $options = [])
    {
        $masterCfg = crmLoadMasterConfig();
        $apiKey    = crmResolveOpenRouterKey($crmSettings, $masterCfg);
        $sandbox   = !empty($options['sandbox']);
        $isOwner   = !empty($options['is_owner']);
        $canon10   = crmCanonicalPhone10($conv['customer_phone'] ?? '');
        $storeName = (string)($storeCtx['settings']['storeName'] ?? 'Tienda ARA');

        // Consultar ficha de cliente en `customers` (VIP / Mayorista / Regular)
        $custRow = null;
        if ($canon10 !== '') {
            try {
                $stCust = $pdo->prepare("SELECT `name`, `category`, `order_count`, `total_spent`, `notes` FROM `customers` WHERE RIGHT(REPLACE(REPLACE(`phone`, '+', ''), ' ', ''), 10) = ? LIMIT 1");
                $stCust->execute([$canon10]);
                $custRow = $stCust->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (\Throwable $e) {
            }
        }

        $customInstr  = trim((string)($crmSettings['ai_custom_instructions'] ?? ''));
        $baseRubric   = trim((string)($masterCfg['rubric_prompts']['general'] ?? ''));
        $notifyCfg    = crmGetNotifyConfig($pdo);
        if (!empty($options['notify_override']) && is_array($options['notify_override'])) {
            if (array_key_exists('advisor_alias', $options['notify_override'])) {
                $notifyCfg['advisor_alias'] = mb_substr(trim((string)$options['notify_override']['advisor_alias']), 0, 50, 'UTF-8');
            }
            if (array_key_exists('chat_tone', $options['notify_override']) && in_array($options['notify_override']['chat_tone'], ['warm', 'direct', 'formal'], true)) {
                $notifyCfg['chat_tone'] = (string)$options['notify_override']['chat_tone'];
            }
            if (array_key_exists('business_rubric', $options['notify_override'])) {
                $rubOv = trim((string)$options['notify_override']['business_rubric']);
                if (in_array($rubOv, crmAvailableRubrics(), true)) {
                    $notifyCfg['business_rubric'] = $rubOv;
                }
            }
            if (array_key_exists('shipping_summary', $options['notify_override'])) {
                $notifyCfg['shipping_summary'] = mb_substr(trim((string)$options['notify_override']['shipping_summary']), 0, 300, 'UTF-8');
            }
            if (array_key_exists('payment_instructions', $options['notify_override'])) {
                $notifyCfg['payment_instructions'] = mb_substr(trim((string)$options['notify_override']['payment_instructions']), 0, 800, 'UTF-8');
            }
        }
        $advisorAlias = trim((string)($notifyCfg['advisor_alias'] ?? ''));
        $chatTone     = (string)($notifyCfg['chat_tone'] ?? 'warm');
        $effectiveRubric = crmResolveEffectiveRubric($notifyCfg, $storeCtx);
        $rubricMap       = crmDefaultRubricGuidanceMap();
        $specificRubric  = trim((string)($masterCfg['rubric_prompts'][$effectiveRubric] ?? ($rubricMap[$effectiveRubric] ?? '')));
        if ($effectiveRubric === 'general') {
            $specificRubric = '';
        }
        $liveBizBlock = crmBuildLiveBusinessContext($storeCtx, $notifyCfg);

        $creditsOn = false;
        try {
            if (is_file(__DIR__ . '/credits_ledger.php')) {
                require_once __DIR__ . '/credits_ledger.php';
                $creditsOn = function_exists('creditsIsPluginEnabled') && creditsIsPluginEnabled($pdo);
            }
        } catch (\Throwable $e) {
        }

        if ($isOwner) {
            $ownerCreditHint = $creditsOn ? " También tienes `resumen_cartera_creditos` para fiados y cobranza." : "";
            $sysPrompt = "Eres el asesor ejecutivo de ventas de '{$storeName}' reportando directamente al dueño/administrador por WhatsApp.\n"
                . "Usa las herramientas `resumen_ventas_hoy`, `alertas_stock_bajo`, `buscar_productos` e `info_tienda`{$ownerCreditHint} para entregar cifras reales y precisas.\n"
                . "Responde breve, claro, en español y usando *negrita* simple de WhatsApp (nunca doble asterisco **).";
            $tools = crmGetOwnerToolDefinitions($pdo);
        } else {
            $custTier = (string)($custRow['category'] ?? 'regular');
            $custCtxLines = [];
            if ($custRow) {
                $custCtxLines[] = "Cliente registrado: {$custRow['name']} (segmento: {$custTier}, compras previas: {$custRow['order_count']}).";
                if ($custTier === 'vip') {
                    $custCtxLines[] = "Cliente frecuente/VIP: trato especialmente cordial y ágil.";
                } elseif ($custTier === 'wholesale') {
                    $custCtxLines[] = "Cliente MAYORISTA: enfócate en disponibilidad por volumen y atención comercial ágil.";
                }
            } elseif (!empty($conv['customer_name'])) {
                $custCtxLines[] = "Nombre del cliente en WhatsApp: {$conv['customer_name']}.";
            }
            if (!empty($conv['crm_profile_json'])) {
                $custCtxLines[] = "Notas de ficha: " . $conv['crm_profile_json'];
            }
            if (!empty($conv['ai_summary'])) {
                $custCtxLines[] = "Contexto reciente: " . $conv['ai_summary'];
            }

            $personaLine = $advisorAlias !== ''
                ? "Eres {$advisorAlias}, del equipo de ventas de '{$storeName}', atendiendo directamente por WhatsApp."
                : "Atiendes el WhatsApp comercial de '{$storeName}' como parte del equipo de ventas de la tienda.";

            $toneLine = $chatTone === 'direct'
                ? "Estilo: trato venezolano directo, claro y ágil, sin rodeos ni adornos innecesarios."
                : ($chatTone === 'formal'
                    ? "Estilo: trato cordial de 'usted' al estilo comercial venezolano respetuoso, amable y sin sonar rígido."
                    : "Estilo: trato comercial venezolano cercano, cálido y natural (ej. '¡Hola! Claro', 'Con gusto', 'A la orden'), como un buen asesor de tienda física.");

            $sysPrompt = "{$personaLine}\n{$toneLine}\n"
                . ($baseRubric !== '' ? $baseRubric . "\n" : '')
                . ($specificRubric !== '' ? $specificRubric . "\n" : '')
                . ($liveBizBlock !== '' ? "\n{$liveBizBlock}" : '')
                . ($customInstr !== '' ? "Reglas específicas del negocio:\n{$customInstr}\n" : '')
                . (!empty($custCtxLines) ? implode("\n", $custCtxLines) . "\n" : '')
                . "\nATENCIÓN NATURAL Y CONTEXTO VENEZOLANO (OBLIGATORIO):\n"
                . "- Mensajes breves de WhatsApp de 1 a 3 frases directas (máximo ~60 palabras salvo listas cortas necesarias).\n"
                . "- Comprende términos locales con naturalidad: tasa BCV/paralelo, bolívares/Bs, divisas/efectivo, Pago Móvil, capture/captura, ref, Zelle, Binance, Cashea, envíos cobro en destino (MRW, Zoom, Tealca, Domesa), delivery y retiro en tienda (pick up).\n"
                . "- Usa español venezolano limpio y profesional; NUNCA fuerces modismos exagerados ('mi pana', 'chamo', 'mi amor') ni uses frases típicas de robot ('¡Excelente pregunta!', '¡Claro que sí! Con mucho gusto', 'Como asistente virtual', 'Permíteme informarte', 'No dudes en consultarme').\n"
                . "- Cuando des precios, indica el monto en moneda principal y en Bs si hay tasa vigente en la tienda, sin inventar tasas externas.\n"
                . "- USA *texto* con UN solo asterisco para destacar precios o títulos si hace falta. NUNCA uses `**doble asterisco**`, encabezados `#` ni tablas Markdown.\n"
                . "- Nunca digas que eres un bot, asistente virtual o IA; habla siempre como persona del equipo.\n"
                . "- Si acabas de enviar una imagen o presupuesto PNG con una herramienta, NO repitas los artículos ni el desglose de precios en texto; solo confirma brevemente el envío.\n"
                . "\nREGLAS DE DATOS Y SEGURIDAD:\n"
                . "1. SIEMPRE consulta `buscar_productos`, `detalle_producto`, `listar_categorias`, `info_tienda` o `estado_pedido`" . ($creditsOn ? " (o `estado_credito` si el cliente pregunta por su saldo pendiente/abono)" : "") . " antes de dar precios, stock o datos.\n"
                . "2. JAMÁS inventes precios ni disponibilidad. Si algo está agotado o no existe, dilo natural y ofrece alternativas si hay.\n"
                . "3. NUNCA apruebes ni confirmes un pago bancario por tu cuenta; si el cliente dice que pagó o envía capture, dile que ya pasamos el comprobante a verificación en cuenta.\n"
                . "4. Cuando el cliente quiera cotizar o concretar artículos específicos, usa `crear_presupuesto` (o `actualizar_presupuesto` si ya tiene uno pendiente).\n"
                . "5. Si pide hablar con otra persona o plantea un reclamo/caso especial, llama a `escalar_a_humano`.";
            $tools = crmGetCustomerToolDefinitions($pdo);
        }

        $messages = [['role' => 'system', 'content' => $sysPrompt]];

        // Contexto comprimido: últimos 8 mensajes reales o historial sandbox
        if (!empty($options['history']) && is_array($options['history'])) {
            foreach (array_slice($options['history'], -8) as $hm) {
                $r = ($hm['sender'] ?? '') === 'customer' ? 'user' : 'assistant';
                $c = trim((string)($hm['content'] ?? ''));
                if ($c !== '') $messages[] = ['role' => $r, 'content' => $c];
            }
        } elseif (!empty($conv['id'])) {
            $historyBeforeMs = intval($options['history_before_ms'] ?? 0);
            if ($historyBeforeMs > 0) {
                $histStmt = $pdo->prepare("
                    SELECT `sender`, `type`, `content`
                    FROM `crm_messages`
                    WHERE `conversation_id` = ? AND `created_at` <= ?
                    ORDER BY `created_at` DESC
                    LIMIT 8
                ");
                $histStmt->execute([$conv['id'], $historyBeforeMs]);
            } else {
                $histStmt = $pdo->prepare("
                    SELECT `sender`, `type`, `content`
                    FROM `crm_messages`
                    WHERE `conversation_id` = ?
                    ORDER BY `created_at` DESC
                    LIMIT 8
                ");
                $histStmt->execute([$conv['id']]);
            }
            $histRows = array_reverse($histStmt->fetchAll(PDO::FETCH_ASSOC));
            foreach ($histRows as $hr) {
                $role = ($hr['sender'] === 'customer') ? 'user' : 'assistant';
                $txt  = trim((string)($hr['content'] ?? ''));
                if ($txt === '' && $hr['type'] === 'image') $txt = '[Imagen]';
                if ($txt !== '') {
                    $messages[] = ['role' => $role, 'content' => $txt];
                }
            }
        }

        // Asegurar que el turno actual del usuario esté al final
        $trimmedUser = trim((string)$userContent);
        $lastMsg = end($messages);
        if ($trimmedUser !== '' && (!$lastMsg || $lastMsg['role'] !== 'user' || $lastMsg['content'] !== $trimmedUser)) {
            $messages[] = ['role' => 'user', 'content' => $trimmedUser];
        }

        $turnCtx = [
            'sandbox'            => $sandbox,
            'canonical_phone_10' => $canon10,
            'tenant_domain'      => (string)($options['tenant_domain'] ?? (defined('TENANT_DOMAIN') ? TENANT_DOMAIN : 'localhost')),
            'quoted_prices'      => [],
            'active_rate'        => floatval($storeCtx['activeRate'] ?? 0),
            'escalated'          => false,
            'budget_preview_url' => null,
        ];

        $totalIn   = 0;
        $totalOut  = 0;
        $totalCost = 0.0;
        $toolsUsed = [];
        $finalReply = '';

        $mainModel = (string)($crmSettings['ai_model'] ?? ($masterCfg['default_model'] ?? 'qwen/qwen2.5-72b-instruct'));
        $fallModel = (string)($crmSettings['ai_fallback_model'] ?? ($masterCfg['default_fallback'] ?? 'qwen/qwen-turbo'));

        for ($round = 0; $round < 5; $round++) {
            $res = crmCallOpenRouter($apiKey, $mainModel, $messages, $tools, $fallModel, 35, $isOwner ? 0.3 : 0.45);
            $totalIn   += $res['tokens_in'];
            $totalOut  += $res['tokens_out'];
            $totalCost += $res['cost_usd'];

            $aiMsg = $res['message'];
            $toolCalls = $aiMsg['tool_calls'] ?? [];

            if (empty($toolCalls) || !is_array($toolCalls)) {
                $finalReply = trim((string)($aiMsg['content'] ?? ''));
                break;
            }

            $messages[] = $aiMsg;
            foreach ($toolCalls as $tc) {
                $tcId   = (string)($tc['id'] ?? ('call_' . $round));
                $fnName = (string)($tc['function']['name'] ?? '');
                $fnArgs = json_decode((string)($tc['function']['arguments'] ?? '{}'), true) ?: [];

                $toolResult = crmExecuteTool($pdo, $fnName, $fnArgs, $conv, $crmSettings, $storeCtx, $turnCtx);
                if (!empty($toolResult['image_url'])) {
                    $turnCtx['budget_preview_url'] = $toolResult['image_url'];
                }
                $toolsUsed[] = [
                    'name'   => $fnName,
                    'args'   => $fnArgs,
                    'result' => $toolResult,
                ];

                $messages[] = [
                    'role'         => 'tool',
                    'tool_call_id' => $tcId,
                    'content'      => json_encode($toolResult, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ];
            }
        }

        // Filtro determinístico anti-alucinación sobre precios citados (fail-safe)
        if ($finalReply !== '') {
            $check = crmValidateAiResponseAgainstTools($finalReply, $turnCtx);
            if (!$check['valid']) {
                $safeFallbackReply = 'Déjame verificar ese precio y la disponibilidad exacta en inventario para no pasarte un dato errado. ¿Qué producto específico quieres revisar?';
                $messages[] = ['role' => 'assistant', 'content' => $finalReply];
                $messages[] = [
                    'role'    => 'system',
                    'content' => 'CORRECCIÓN OBLIGATORIA: Citaste montos (' . implode(', ', $check['unverified']) . ') no respaldados por herramientas ejecutadas en este turno. Reescribe en 1–2 frases cortas para WhatsApp usando EXCLUSIVAMENTE precios reales devueltos por las herramientas.',
                ];
                try {
                    $retry = crmCallOpenRouter($apiKey, $mainModel, $messages, [], $fallModel, 25, 0.25);
                    $totalIn   += $retry['tokens_in'];
                    $totalOut  += $retry['tokens_out'];
                    $totalCost += $retry['cost_usd'];
                    $retryTxt   = trim((string)($retry['message']['content'] ?? ''));
                    if ($retryTxt !== '') {
                        $recheck = crmValidateAiResponseAgainstTools($retryTxt, $turnCtx);
                        $finalReply = $recheck['valid'] ? $retryTxt : $safeFallbackReply;
                    } else {
                        $finalReply = $safeFallbackReply;
                    }
                } catch (\Throwable $e) {
                    $finalReply = $safeFallbackReply;
                }
            }
        }

        if ($finalReply === '') {
            $finalReply = '¡Hola! Cuéntame qué estás buscando y con gusto te ayudo por aquí.';
        }
        $finalReply = crmSanitizeWhatsappMarkdown($finalReply);

        // Actualizar resumen incremental ligero en conversaciones reales
        if (!$sandbox && !empty($conv['id']) && !$isOwner) {
            try {
                $shortU = function_exists('mb_substr') ? mb_substr($trimmedUser, 0, 90, 'UTF-8') : substr($trimmedUser, 0, 90);
                $shortB = function_exists('mb_substr') ? mb_substr($finalReply, 0, 120, 'UTF-8') : substr($finalReply, 0, 120);
                $newSum = trim("Último interés: {$shortU} -> Respuesta: {$shortB}");
                $pdo->prepare("UPDATE `crm_conversations` SET `ai_summary` = ? WHERE `id` = ?")
                    ->execute([substr($newSum, 0, 480), $conv['id']]);
            } catch (\Throwable $e) {
            }
        }

        return [
            'reply'              => $finalReply,
            'tools_used'         => $toolsUsed,
            'tokens_in'          => $totalIn,
            'tokens_out'         => $totalOut,
            'cost_usd'           => round($totalCost, 6),
            'escalated'          => $turnCtx['escalated'],
            'budget_preview_url' => $turnCtx['budget_preview_url'],
            'rubric_used'        => $effectiveRubric,
        ];
    }
}
