# Auditoría y Plan de Mejora: CRM WhatsApp Natural y Centrado en Negocio (Menos "IA", Más Humano)

**Fecha:** 2026-12-03  
**Alcance auditado:** Frontend Admin/CRM (`components/admin/CRMHub.tsx`, `components/admin/crm/*`, `components/admin/marketing/WhatsAppCampaignsTab.tsx`, `components/admin/orders/ReceiptModal.tsx`) + Backend CRM & Worker (`public/lib/crm_ai.php`, `public/lib/crm_tools.php`, `public/lib/crm_common.php`, `public/lib/crm_notify.php`, `public/lib/crm_png.php`, `public/lib/crm_api.php`, `public/cli/ara-crm-worker.php`, `public/webhook_whatsapp.php`, `superadmin/lib/crm.php`).

---

## 1. Diagnóstico Ejecutivo

El módulo CRM actual es técnicamente sólido y funcional, pero **expone demasiado su naturaleza de "Bot / IA" en dos frentes críticos**:

1. **Hacia el cliente final en WhatsApp:** las respuestas suenan redactadas por un modelo de lenguaje (saludos de call center, explicaciones largas, uso ocasional de formato Markdown `**negrita**` incompatible con WhatsApp, respuesta instantánea de `900 ms` sin indicador real de *"escribiendo..."*, redundancia de texto después de enviar una imagen PNG, y pie de página técnico `ARA E-Commerce` en comprobantes).
2. **Hacia el dueño/vendedor dentro del panel administrativo:** toda la interfaz gira alrededor de terminología de IA (`"Bot IA"`, `"ARA IA"`, `"Piloto IA"`, `"Copiloto IA"`, `"Simulador Sandbox IA"`, `"Pausar Bot"`, `"0 tokens IA"`, chips técnicos con nombres internos de funciones PHP como `buscar_productos`, y una barra de cupo IA fija sobre la ficha del cliente). Esto hace que una tienda perciba el módulo como un "experimento de chatbot" en lugar de un **CRM comercial profesional para vender por WhatsApp**.

---

## 2. Hallazgos Detallados de Auditoría

### 2.1 Experiencia del Cliente Final en WhatsApp (Backend y Prompts)

| # | Archivo y ubicación | Hallazgo real observado | Impacto ("suena a robot/IA") |
|---|---|---|---|
| **A1** | `public/lib/crm_ai.php` (L323–334) y `superadmin/lib/crm.php` (L11) | El system prompt inicia con *"Eres el asistente virtual oficial de '{$storeName}' en WhatsApp..."* y sin reglas anti-muletillas ni tope de brevedad. | El modelo se auto-presenta o responde con frases tipo ChatGPT (*"¡Claro que sí! Con muchísimo gusto..."*, listas numeradas largas, cierres robóticos). |
| **A2** | `public/lib/crm_ai.php` (L333, L41–42) | No prohíbe explícitamente doble asterisco `**texto**` (WhatsApp usa `*texto*`), ni exige párrafos cortos (1–3 líneas), ni define un **nombre/tono de asesor** configurable por tienda. Además `temperature: 0.3` + `max_tokens: 700` favorece respuestas rígidas y extensas. | Si el modelo emite `**$25.00**` o 6 párrafos seguidos con bullets perfectos, el cliente nota al instante que habla con un bot. |
| **A3** | `public/lib/crm_common.php` (L653–657) | `crmSendWhatsAppText()` envía un `'delay' => 900` fijo (0.9 s) y nunca llama a `/chat/sendPresence/` con estado `composing` proporcional ni marca leído previo. | Contestar consultas de catálogo en 0.9 s exactos sin *"escribiendo..."* delata automatización inmediata. |
| **A4** | `public/lib/crm_tools.php` (L642–677) y `crm_ai.php` (L410–440) | Cuando la herramienta `crear_presupuesto` o `actualizar_presupuesto` envía el PNG por WhatsApp, el bucle del LLM genera **además** un mensaje de texto largo repitiendo todo el presupuesto. | Doble mensaje redundante: imagen del presupuesto + bloque de texto repitiendo precios e ítems. |
| **A5** | `public/lib/crm_ai.php` (L446, L471) | Los mensajes fallback tras error o filtro anti-alucinación dicen frases de guion mecánico: *"Permíteme confirmar exactamente el precio y disponibilidad actualizada con nuestro catálogo; indícame qué artículo deseas consultar..."*. | Texto antinatural de chatbot corporativo. |
| **A6** | `public/cli/ara-crm-worker.php` (L222–233) | Cuando el cliente envía un comprobante de pago (`isPaymentProof`), siempre envía el mismo acuse exacto (`"¡Recibido! 🙏 Nuestro equipo está verificando..."`). Si el cliente manda 2 imágenes seguidas (capture + cédula o 2 pagos parciales), dispara el mismo mensaje dos veces. | Respuesta repetitiva en ráfaga típica de bot sin contexto. |
| **A7** | `public/lib/crm_png.php` (L376, L380) y `crm_tools.php` (L634) | El pie del comprobante/presupuesto PNG imprime `"ARA E-Commerce"` en lugar de centrarse en la marca/dominio de la tienda; en BD guarda `seller_id = 'ara-crm-bot'` y `seller_name = 'Agente WhatsApp'`. | Expone el software subyacente en documentos enviados al cliente y en listados internos. |
| **A8** | `public/lib/crm_api.php` (L796) | El botón de prueba envía al WhatsApp real el pie `🧪 _(Prueba de aviso sin IA · ARA CRM)_`. | Jerga interna visible en el mensaje real de WhatsApp. |
| **A9** | `public/lib/crm_tools.php` (L768) | Al escalar a humano guarda `⚠️ Escalamiento IA: {$motivo}` dentro de `crm_conversations.bot_draft`. | Muestra una alerta técnica en el cuadro de texto del asesor. |
| **A10** | `public/webhook_whatsapp.php` (L138, L310–315) y `crm_api.php` (L428–431) | Al intervenir un humano, solo silencia por `human_takeover_minutes` (default 30 min). No existe opción de **"mantener en atención humana hasta reactivar"**. | Si una negociación humana dura >30 min entre respuestas del cliente, el bot puede reaparecer en mitad de la conversación y desorientar al comprador. |

---

### 2.2 Interfaz Administrativa del CRM (Frontend React)

| # | Archivo y ubicación | Texto / Patrón actual | Por qué parece "herramienta de IA" |
|---|---|---|---|
| **B1** | `components/admin/CRMHub.tsx` (L74–80, L126) | Badge **`Piloto IA`** / `WhatsApp Incluido`; pestaña **`Conexión y Bot`** (`<Settings2 />` pero texto "Bot"). | Etiqueta toda la suite con lenguaje de chatbot desde el encabezado. |
| **B2** | `components/admin/crm/CRMInboxTab.tsx` (L24–29, L331–337, L461–463, L531–532) | Estado `bot` → **`Bot IA`**; filtro **`Bot`**; botón **`Pausar Bot` / `Reanudar Bot`**; remitente en burbuja con ícono `<Bot />` + **`ARA IA`** en **todos** los mensajes salientes automáticos (incluso avisos sin IA). | Incluso un presupuesto automático de tienda web aparece etiquetado como si lo hubiera escrito una IA (`ARA IA`). |
| **B3** | `components/admin/crm/CRMInboxTab.tsx` (L286–314, L660) | En la Columna 3 (panel derecho), el primer widget arriba de *Ficha del Cliente* es la tarjeta de cuota (**`Prueba IA Gratis`** / **`Cupo Mensual IA`**), visible incluso en modo `Solo Avisos` o `Manual`. | Desvía la atención de los datos comerciales del cliente y recuerda constantemente límites técnicos de IA. |
| **B4** | `components/admin/crm/CRMInboxTab.tsx` (L578–579) | El borrador asistido dice **`Borrador sugerido por Copiloto IA`** con `<Sparkles />`. | Puede presentarse sobrio como **`Respuesta sugerida`**. |
| **B5** | `components/admin/crm/CRMConfigTab.tsx` (L359–364, L453–493, L622–685) | Título **`Modo del Asistente & Horario Híbrido`** con `<Bot />`; tarjetas **`Copiloto`** (*"IA crea borradores"*) y **`Piloto 24/7`** (*"IA responde sola"*); bloque inferior **`Simulador Sandbox IA`** que imprime nombres crudos de funciones PHP (`buscar_productos`, `crear_presupuesto`, etc.) con ícono `<Wrench />` y enlace *"Ver Presupuesto PNG simulado"*. | Parece una consola de debugging de prompts para ingenieros, no el panel de un comercio. |
| **B6** | `components/admin/crm/CRMNotifyStudio.tsx` (L248–252, L424, L457, L636, L678) | Repite en títulos, badges y footer el contraste con IA (**`0 tokens IA`**, **`Sin IA`**, **`consumen 0 créditos de IA`**). | Sobrecarga al usuario con conceptos de tokens/créditos cuando debería leer simplemente **"Automatizaciones de Pedidos y Mensajes"**. |
| **B7** | `components/admin/marketing/WhatsAppCampaignsTab.tsx` (L217–228, L240) | Pantalla de upsell centrada en `<Sparkles />` y el texto **`Piloto Automático IA (+$20/mes)`** + **`sin consumir tu barra de 1,500 mensajes IA`**. | Vende campañas de marketing como si dependieran de la barra de IA, cuando en realidad son automatización comercial pura. |
| **B8** | `components/admin/orders/ReceiptModal.tsx` (L544–547) | Botones dicen `¡Enviado por WhatsApp CRM!` / `Enviar Imagen por WhatsApp CRM`. | Término interno técnico; más natural decir **`Enviar por WhatsApp`** / **`¡Enviado por WhatsApp!`**. |

---

## 3. Principios de Diseño del Nuevo CRM Humanizado

1. **Para el comprador en WhatsApp:** cada mensaje debe leerse como escrito por una persona real del equipo de la tienda (conciso, cercano, sin adornos Markdown de IA, con tiempo de escritura natural y sin repetir datos que ya van en la imagen).
2. **Para el dueño/vendedor en Admin:** el CRM es un **Centro de Mensajería, Clientes y Ventas por WhatsApp**. La IA pasa a ser un motor silencioso detrás de la etiqueta *"Atención Automática"* o *"Respuesta Sugerida"*, nunca la protagonista visual ni la jerga dominante.
3. **Cero regresiones de arquitectura:** mantener intacto el esquema MySQL `v15` (guardando preferencias nuevas de tono/persona/silencio en `settings.crm_notify_config` JSON), preservar el blindaje financiero anti-alucinación y el principio de *"cero aprobación automática de pagos"*.

---

## 4. Plan de Implementación por Fases

### Fase 1: Humanización Real hacia el Cliente Final (Backend WhatsApp)
**Objetivo:** Que el cliente en WhatsApp perciba atención natural, fluida y de marca propia.

1. **Identidad, Tono y Reglas Anti-IA en `public/lib/crm_ai.php` y `superadmin/lib/crm.php`**
   - Agregar bloque configurable de **estilo de atención** en `crm_notify_config` (con valores por defecto ya optimizados):
     - `advisor_alias`: nombre opcional del equipo/asesor (ej. `Equipo de {$storeName}` o nombre humano como `Sofía`).
     - `chat_tone`: `'warm'` (cercano y amable, por defecto) | `'direct'` (breve y ejecutivo) | `'formal'` (usted / corporativo).
     - `natural_splitting`: dividir respuestas largas (>240 caracteres) en máx. 2 burbujas naturales con pausa breve, en lugar de muros de texto.
   - Reescribir el prompt de `crmRunAgentTurn()` eliminando *"Eres el asistente virtual oficial..."* y añadiendo reglas estrictas de estilo WhatsApp real:
     - Prohibir explícitamente doble asterisco `**` (solo `*negrita*` simple de WhatsApp cuando haga falta), tablas y listas largas numeradas.
     - Prohibir muletillas robóticas (*"¡Excelente pregunta!"*, *"Con muchísimo gusto te indico"*, *"Como asistente"*, *"No dudes en contactarnos si tienes alguna otra inquietud"*).
     - Limitar cada respuesta normal a **1–3 frases cortas** (máx. ~45–65 palabras salvo que el cliente pida detalle de varios artículos).
     - Ajustar `temperature` de `0.3` → `0.45` (más naturalidad léxica sin comprometer precios porque las cifras siguen validadas determinísticamente contra MySQL por `crmValidateAiResponseAgainstTools()`).
   - Limpiar también el prompt por defecto en `superadmin/lib/crm.php` (`saDefaultCrmRubricPrompts()`) para alinear todos los rubros (repuestos, belleza, joyería, ropa, general) al tono humano breve.

2. **Eliminar Redundancia tras Envío de Imagen PNG (`public/lib/crm_tools.php` & `crm_ai.php`)**
   - Cuando `crear_presupuesto` o `actualizar_presupuesto` envían exitosamente la imagen PNG, retornar en el JSON de herramienta `'instruction' => 'La imagen con todos los detalles ya se envió al chat. Responde con 1 sola frase corta y natural preguntando si desea cambiar algo o confirmar el pago, SIN repetir la lista ni el desglose.'`.
   - Mismo criterio tras `enviar_ficha_producto`.

3. **Presencia Humana `"Escribiendo..."` y Ritmo Natural (`public/lib/crm_common.php` & `public/cli/ara-crm-worker.php`)**
   - Implementar `crmSendWhatsAppPresence($crmSettings, $remoteJidOrPhone, $state = 'composing', $delayMs = 1800)` usando el endpoint de Evolution API `/chat/sendPresence/{instance}`.
   - En `workerHandleAiReply`: calcular una pausa humana proporcional al tamaño de la respuesta (`1.4 s – 3.2 s`, sin bloquear el pool PHP-FPM porque corre en el worker CLI), enviar `composing` antes del `sendText` y marcar leído el mensaje entrante.
   - Reducir el pie de texto de prueba en `crm_api.php` (`crm_test_notify`) a algo limpio de tienda (`_(Mensaje de prueba · {$storeName})_`).

4. **Humanizar Fallbacks, Acuses de Capture, Notas y Pie PNG**
   - **`crm_ai.php`:** cambiar fallbacks L446 y L471 a frases cotidianas breves (ej. *"Déjame confirmar ese monto exacto en inventario y ya te paso el dato."* / *"¡Hola! Cuéntame qué estás buscando y te ayudo por aquí."*).
   - **`ara-crm-worker.php`:** evitar acuses duplicados si el cliente manda múltiples fotos del mismo pago en <90 segundos (verificar si el último mensaje `'bot'` en esa conversación ya fue un acuse de capture dentro de los últimos 90s); añadir ligera rotación natural en saludos de acuse.
   - **`crm_png.php`:** en el pie de página L376 y L380, mostrar el nombre/dominio de la propia tienda en lugar de `"ARA E-Commerce"`.
   - **`crm_tools.php`:** usar `seller_name = 'Atención WhatsApp'` (o alias de tienda) en lugar de `'Agente WhatsApp'`, y guardar notas de escalamiento como `"📌 Requiere atención personalizada: {$motivo}"` en lugar de `"⚠️ Escalamiento IA: ..."`.

---

### Fase 2: Rebranding Visual y Semántico en el Panel Admin (UI sin "Ruido IA")
**Objetivo:** Transformar la interfaz en un CRM comercial moderno donde la automatización se sienta parte natural de la tienda.

1. **Glosario Unificado (Tabla de Reemplazo en UI)**

   | Ubicación actual | Texto actual (técnico/IA) | Nuevo texto recomendado (comercial/humano) |
   |---|---|---|
   | `CRMHub.tsx` | `Piloto IA` / `WhatsApp Incluido` | `Atención 24/7` / `WhatsApp Conectado` |
   | `CRMHub.tsx` | `Conexión y Bot` | `Configuración WhatsApp` |
   | `CRMInboxTab.tsx` | `Bot IA` / `Bot` (estado y filtro) | `Automático` / `Auto` |
   | `CRMInboxTab.tsx` | `ARA IA` (remitente burbuja) | `Equipo (Auto)` o alias de tienda (con ícono discreto de rayo/envío, no robot) |
   | `CRMInboxTab.tsx` | `Pausar Bot` / `Reanudar Bot` | `Tomar chat (Pausar auto)` / `Reactivar automático` |
   | `CRMInboxTab.tsx` | `Borrador sugerido por Copiloto IA` | `Respuesta sugerida` |
   | `CRMConfigTab.tsx` | `Modo del Asistente & Horario Híbrido` | `Atención al Cliente y Horarios` |
   | `CRMConfigTab.tsx` | `Manual / Avisos / Copiloto / Piloto 24/7` | `Solo Manual / Solo Avisos / Sugerencias para Asesor / Atención Automática 24/7` |
   | `CRMConfigTab.tsx` | `Simulador Sandbox IA` + chips `Wrench` | `Probador de Atención al Cliente` (traduciendo tool names a acciones humanas: *Consultó catálogo*, *Generó presupuesto*, *Consultó pedido*, dejando JSON/tools solo bajo un toggle opcional *"Detalle técnico"*) |
   | `CRMNotifyStudio.tsx` | `Centro de Avisos Automáticos sin IA` + `0 tokens IA` | `Mensajes Automáticos de Pedidos` · badge `Sin consumo de cupo` |
   | `WhatsAppCampaignsTab.tsx` | `Piloto Automático IA (+$20/mes)` | `Plan CRM Avanzado` / `Campañas de Retención WhatsApp` |
   | `ReceiptModal.tsx` | `Enviar Imagen por WhatsApp CRM` | `Enviar Comprobante por WhatsApp` |

2. **Limpieza Jerárquica en `CRMInboxTab.tsx`**
   - **Priorizar contexto comercial en Columna 3:** mover la barra de consumo de mensajes automáticos inteligente (`renderQuotaBar`) **debajo** de *Ficha del Cliente* y *Pedidos & Presupuestos* en formato compacto y sutil (y ocultarla si `crm_tier === 'whatsapp'` con `ai_trial_msgs_left === 0` o modo `'notify'/'off'`, para no mostrar "Prueba IA Gratis" a quien solo usa bandeja y avisos de pedidos).
   - **Indicador de conversación tomada por asesor:** mostrar claramente cuánto tiempo queda de pausa automática (ej. *"Atendiendo tú · Auto en pausa 24 min"*) con opción de 1 clic para mantenerla en modo manual permanente.

3. **Sección Amigable de Estilo de Atención en `CRMConfigTab.tsx`**
   - Integrar el selector de **Nombre del asesor / firma**, **Tono de conversación** (*Cercano*, *Directo*, *Formal*) y **Modo de pausa tras intervención humana** (`30 min`, `2 horas`, `Todo el día`, `Manual hasta reactivar`).

---

### Fase 3: Continuidad Humano ↔ Automático sin Fricción
**Objetivo:** Evitar el error más delator de cualquier chatbot: interrumpir una conversación activa con un humano.

1. **Pausa Inteligente Prolongada (`webhook_whatsapp.php` + `crm_api.php` + `ara-crm-worker.php`)**
   - Permitir en `crm_settings` o `crm_notify_config` un modo de toma de control configurable (`takeover_behavior`: `'timed'` vs `'sticky_human'`): en modo `'sticky_human'`, cuando un asesor responde desde la web o desde el celular, la conversación pasa a `'human'` y **permanece en humano hasta que alguien pulse "Reactivar automático"**.
   - Auto-extender el `silenced_until` cuando el último mensaje del asesor fue reciente y el cliente responde dentro de la misma ventana activa.
   - Si en modo automático el mensaje del cliente es solo un sticker, emoji de aprobación (`👍`, `👌`, `🙏`) o *"Ok gracias"* tras ya haber cerrado/enviado un presupuesto, evitar responder innecesariamente o responder con una reacción/cierre mínimo.

2. **Soporte Multi-burbuja Natural (`crmSendWhatsAppHumanBurst`)**
   - Si una respuesta conversacional (no aviso de pedido) tiene 2 ideas claras separadas por párrafo doble y supera ~220 caracteres, enviarla opcionalmente en 2 mensajes breves separados por ~1.2 s (con presencia `composing`), registrando ambos limpiamente en `crm_messages` para evitar race conditions con el webhook `fromMe`.

---

## 5. Matriz de Archivos a Modificar

| Archivo | Cambios clave | Prioridad | Riesgo |
|---|---|---|---|
| `public/lib/crm_ai.php` | System prompt humano anti-IA, tono/alias, prohibición `**`, fallbacks naturales, nota limpia | **P0** | Bajo |
| `public/lib/crm_tools.php` | Instrucción anti-redundancia tras PNG, `seller_name` natural, nota escalamiento limpia | **P0** | Bajo |
| `public/lib/crm_common.php` | `crmSendWhatsAppPresence()` (`composing`), lectura natural, soporte pausa persistente | **P1** | Bajo–Medio |
| `public/cli/ara-crm-worker.php` | Presencia `"escribiendo..."`, delay proporcional, deduplicación acuse capture (90s), burbuja natural | **P1** | Medio (cuidar concurrencia/webhook `fromMe`) |
| `public/lib/crm_png.php` | Pie de comprobante/presupuesto centrado en la marca de la tienda (sin `"ARA E-Commerce"`) | **P0** | Bajo |
| `public/lib/crm_notify.php` y `crm_api.php` | Campos `advisor_alias`, `chat_tone`, `sticky_human_takeover`, texto limpio de prueba WhatsApp | **P1** | Bajo |
| `public/webhook_whatsapp.php` | Soporte `sticky_human_takeover` y filtro de agradecimientos cortos (`ok`, `👍`) tras cierre | **P2** | Bajo |
| `superadmin/lib/crm.php` | Alinear `saDefaultCrmRubricPrompts()` sin frase *"asistente virtual oficial"* | **P1** | Bajo |
| `components/admin/CRMHub.tsx` | Rebranding títulos/tabs/badges comerciales | **P0** | Nulo |
| `components/admin/crm/CRMInboxTab.tsx` | Etiquetas humanas (`Automático`, alias asesor), reordenar cuota IA abajo, selector pausa | **P0** | Bajo |
| `components/admin/crm/CRMConfigTab.tsx` | Renombrar modos y `Probador de Atención`, ocultar chips técnicos por defecto, selector tono/alias | **P0** | Bajo |
| `components/admin/crm/CRMNotifyStudio.tsx` | Limpiar repeticiones de `"0 tokens IA"` / `"sin IA"` manteniendo claridad comercial | **P1** | Nulo |
| `components/admin/marketing/WhatsAppCampaignsTab.tsx` | Rebranding comercial de pantalla promocional y banner anti-ban | **P2** | Nulo |
| `components/admin/orders/ReceiptModal.tsx` | Textos limpios *"Enviar por WhatsApp"* / *"¡Enviado por WhatsApp!"* | **P2** | Nulo |

---

## 6. Criterios de Verificación Posterior a la Implementación

1. **Prueba conversacional real (Checklist Anti-IA):**
   - Preguntar precio de un producto → responde en ≤ 3 líneas, sin `**`, sin *"como asistente virtual"* ni cierre robótico, con `*negrita*` nativa de WhatsApp.
   - Solicitar cotización → envía PNG ámbar con marca de la tienda + 1 sola frase corta de confirmación (sin repetir el listado completo).
   - Observar en WhatsApp móvil antes de llegar el mensaje → aparece el estado *"escribiendo..."* durante 1.5–3 s antes de llegar la respuesta.
   - Enviar 2 fotos seguidas de comprobante de pago → solo dispara 1 acuse cordial (sin duplicar mensaje).
2. **Prueba de toma de control humana:**
   - Responder como asesor desde celular o bandeja → si está activo modo persistente, las siguientes respuestas del cliente pasados 40 minutos **no** disparan respuesta automática hasta reactivar manualmente.
3. **Auditoría visual del Panel Admin:**
   - Recorrer `CRM & Clientes` (Bandeja, Clientes, Configuración), `Marketing → WhatsApp` y `Pedidos → Recibo` comprobando ausencia de jerga `"Bot IA"`, `"ARA IA"`, `"Sandbox IA"` y chips técnicos expuestos por defecto.
4. **Compilación y sintaxis:**
   - `npx tsc --noEmit`, `npm run build` y `/usr/bin/php8.3 -l` en todos los archivos PHP con 0 errores.
