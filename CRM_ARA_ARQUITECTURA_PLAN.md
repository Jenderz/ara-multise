# Plan Maestro v3: CRM WhatsApp + Agente IA para ARA E-Commerce
## Arquitectura «Núcleo Compartido» · Evolution API (VPS dedicado) · OpenRouter (Qwen)
### Gestión Centralizada desde Super-Admin

---

## 1. Visión General y Posicionamiento Comercial

El módulo **ARA CRM** conecta WhatsApp directamente al panel administrativo de cada tienda, en tiempo real con el inventario multisede, variantes, tasas de cambio, pedidos y clientes — **sin aprobación automática de pagos por IA** (control financiero 100% humano).

### Modelo de 3 Niveles (Mismo Código Base)

| Nivel (`crm_tier`) | Nombre Comercial | Qué incluye | Precio sugerido | Costo técnico aprox. |
|---|---|---|---|---|
| **`off`** | **Sin CRM (Clásico)** | Tienda Web + POS + Inventario + módulo `Clientes` tradicional con botón `wa.me`. Cero recursos en VPS 2 ni OpenRouter. | Plan Base ARA | \$0 extra |
| **`whatsapp`** | **CRM WhatsApp (Incluido)** | QR en VPS 2 + Bandeja `<CRMHub />` integrada con `Clientes` + avisos automáticos de pedidos + **presupuestos editables en imagen PNG** + recepción de captures para revisión humana. | **Gratis en Plan Base** *(o +\$10–\$15 si aplica)* | ~\$0.15–\$0.35 USD/mes |
| **`ai`** | **Piloto Automático IA + Campañas** | *"¿Quieres que ARA responda por ti 24/7?"* Todo lo anterior + Agente IA Qwen + presupuestos creados/editados por IA + Copiloto + Horario Híbrido + Audios/Fotos + Copiloto Ejecutivo + **Campañas WhatsApp Anti-Ban** + **Barra de 1,500 mensajes IA/mes**. | **+\$20 USD/mes** *(recargas +1,500 msgs a \$10–\$12)* | Tope sub-key **\$3.00 USD/mes** *(margen ~\$16.50+)* |

> **Gancho de conversión:** Las tiendas en nivel `whatsapp` reciben **50 mensajes IA de prueba** al conectar su QR para ver a ARA respondiendo con su propio catálogo y presupuestos antes de activar los \$20/mes.

---

## 2. Arquitectura de 3 Capas y Flujo Real

```mermaid
flowchart TD
    subgraph CLIENTES["📱 Clientes y Dueño en WhatsApp"]
        WA["Chat de WhatsApp"]
    end

    subgraph VPS2["🖥️ VPS 2: Evolution API + Monitor (dedicado)"]
        EVO["Evolution API v2 en Docker\n(Solo puente WhatsApp — sin lógica de negocio)"]
        PG[("PostgreSQL\nSesiones e instancias")]
        REDIS[("Redis\nCaché de Baileys")]
        KUMA["Uptime Kuma\nMonitor 24/7 (Tiendas, SSL, Worker)"]
        EVO --- PG
        EVO --- REDIS
        KUMA -->|"Alerta WhatsApp"| EVO
    end

    subgraph VPS1["🖥️ VPS 1: CloudPanel (Núcleo Compartido ARA)"]
        NGINX["Nginx — location = /webhook_whatsapp.php"]
        HOOK["webhook_whatsapp.php\n(< 20 ms: valida, guarda y encola)"]
        QUEUE[("crm_jobs — MySQL\nCola única con debounce 4s")]
        WORKER["ara-crm-worker (systemd)\nWorker CLI PHP multitenante"]
        TOOLS["tools.php + Generador PNG\nConsulta MySQL aislado por tienda"]
        subgraph TENANTS["Bases de Datos Aisladas"]
            DB1[("ara_tienda1\ncrm_settings, crm_conversations\ncrm_messages, crm_jobs\ncrm_order_captures, crm_waitlist\ncrm_missed_searches, crm_campaigns")]
            DB2[("ara_tienda2")]
        end
        HOOK --> QUEUE
        QUEUE --> WORKER
        WORKER --> TOOLS
        TOOLS <--> TENANTS
    end

    subgraph AI["🧠 OpenRouter.ai + Audio"]
        QWEN["Qwen 2.5 / 3 — Chat + Tool Calling"]
        QWENv["Qwen VL — Búsqueda visual de productos\n(NO aprueba comprobantes bancarios)"]
        WHISPER["Whisper (Groq) — Audios OGG → Texto"]
        MGMT["Sub-keys por tienda (tope USD)\nManagement API"]
    end

    subgraph SA["⚙️ Super-Admin (ARA Console)"]
        SA_CRM["Sección CRM & IA\n• Salud VPS 2 · Limpieza sesiones\n• Saldo OpenRouter · Ranking USD\n• Plantillas por rubro · QA Bot"]
        SA_TENANT["Drawer por Tienda — Tab CRM\n• Aprovisionar / QR / Reiniciar\n• Tier: off / whatsapp / ai\n• Barra 1,500 msgs + tope USD"]
    end

    WA <-->|"Mensajería en vivo"| EVO
    EVO -->|"POST Webhook firmado\n(Túnel WireGuard + X-CRM-Secret)"| NGINX
    NGINX --> HOOK
    WORKER <-->|"Enviar texto / imagen PNG / media"| EVO
    WORKER <-->|"Transcribir notas de voz"| WHISPER
    WORKER <-->|"Tool Calling JSON (sub-key tienda)"| QWEN
    WORKER <-->|"Foto de repuesto / producto"| QWENv
    KUMA -.->|"Vigila HTTPS/SSL/Health"| NGINX
    SA_CRM <-->|"Gestión de instancias"| EVO
    SA_CRM <-->|"Management API"| MGMT
    SA_TENANT --> SA_CRM
```

> **Regla crítica de rendimiento:** `webhook_whatsapp.php` **nunca** descarga audios ni llama a Whisper ni a OpenRouter. Todo procesamiento pesado ocurre en `ara-crm-worker` fuera del pool PHP-FPM (`17001`) de las tiendas.

---

## 3. VPS 2 — Evolution API (Dedicado y Blindado)

### 3.1 Dimensionamiento y Aislamiento
* **Servidor inicial:** VPS 4 vCPU / 8 GB RAM (~\$5.28–\$8/mes) soporta **50–80 sesiones** Baileys (~60–120 MB RAM c/u). A 100+ tiendas, subir a 16 GB RAM (~\$12–\$18/mes).
* **Imagen con tag fijo:** Nunca usar `:latest` ni auto-updates (evita que cambios en Baileys desconecten sesiones activas).
* **No duplicar datos en VPS 2:** Desactivar persistencia redundante de chats/mensajes en Evolution (`DATABASE_SAVE_DATA_CHATS=false`, `DATABASE_SAVE_DATA_HISTORIC=false`, `DATABASE_SAVE_DATA_CONTACTS=false`), guardando en Postgres solo la autenticación/sesiones. El historial completo vive aislado en la BD MySQL de cada tienda en VPS 1.

### 3.2 Despliegue en Contabo (`scripts/evolution/`)

Los scripts listos para producción viven en `scripts/evolution/`:
* [setup-contabo.sh](file:///c:/Users/pc/Documents/WORK/ARA/scripts/evolution/setup-contabo.sh): actualiza Ubuntu, crea **4 GB de swap**, instala Docker Engine, configura **Firewall UFW** (puerto `8080` permitido solo desde la IP de VPS 1 o `wg0`; Postgres y Redis cerrados al exterior), Fail2ban y genera claves aleatorias en `/opt/ara-evolution/.env`.
* [docker-compose.yml](file:///c:/Users/pc/Documents/WORK/ARA/scripts/evolution/docker-compose.yml): levanta `evoapicloud/evolution-api:v2.3.8` (`mem_limit: 4g`, `DEL_INSTANCE=false`, sin guardar chats/mensajes duplicados) + `postgres:16-alpine` (con `healthcheck`) + `redis:7-alpine` (`--appendonly yes`, `allkeys-lru`).
* [.env.example](file:///c:/Users/pc/Documents/WORK/ARA/scripts/evolution/.env.example) y [README.md](file:///c:/Users/pc/Documents/WORK/ARA/scripts/evolution/README.md): plantilla de variables, pruebas `curl` de proxy SOCKS5 y comando de backup diario.

Para añadir **Uptime Kuma** en el mismo Compose (acceso privado por túnel SSH):

```yaml
  uptime-kuma:
    image: louislam/uptime-kuma:1
    mem_limit: 256m
    restart: unless-stopped
    ports:
      - "127.0.0.1:3001:3001"
    volumes:
      - kuma_data:/app/data
```

### 3.3 Enlace Seguro VPS 1 ↔ VPS 2 y Backups
* **Túnel WireGuard (preferido):** VPS 1 (`10.0.0.1`) ↔ VPS 2 (`10.0.0.2`). Los webhooks y envíos viajan por la red privada sin pasar por Cloudflare Bot Fight Mode ni exponer puertos públicos. *(Alternativa: subdominio DNS-only sin proxy Cloudflare + whitelist IP en Nginx/UFW).*
* **Backup diario de sesiones:** `pg_dump` hacia almacenamiento externo (R2/S3/Backblaze B2) para restaurar el VPS 2 sin obligar a las tiendas a re-escanear QR.
* **Auto-limpieza de RAM:** Si una tienda con `whatsapp` gratis lleva >15 días desconectada o >15 días suspendida (`.suspended.json`), Super-Admin cierra/hiberna la instancia en memoria para liberar RAM.

### 3.4 Monitoreo 24/7 con Uptime Kuma (Alertas por WhatsApp)
* **Por qué corre en VPS 2 (Contabo):** Ocupa solo ~70–100 MB de RAM y, al estar separado de CloudPanel, **si VPS 1 se cae, Uptime Kuma sigue vivo en Contabo** y envía la alerta inmediata por WhatsApp usando la instancia maestra en Evolution API local (`http://evolution-api:8080`).
* **Qué vigila cada 60 segundos:**
  * Disponibilidad HTTPS y **vencimiento de certificados SSL** de todas las tiendas alojadas en VPS 1.
  * Salud del gateway PHP (`api.php?action=server_time`) y disponibilidad de `webhook_whatsapp.php`.
  * Heartbeat de `ara-crm-worker` (alerta si la cola `crm_jobs` acumula retrasos o el servicio se detiene).
  * Salud interna de `evolution-api` y estado de conexión de instancias críticas.
* **Acceso seguro:** El puerto `3001` queda ligado a `127.0.0.1` (accesible por túnel SSH `ssh -L 3001:127.0.0.1:3001` o WireGuard), nunca expuesto abierto en Internet. *(Recomendado complementar con 1 monitor externo hacia VPS 2 para avisarte por email/Telegram si Contabo llegara a caer).*

### 3.5 Protección de IP en Contabo (Arranque \$0, Proxies ISP y Cloud API)
* **Fase inicial (\$0 extra directo en Contabo):**
  * Validar primero la IP del VPS en listas negras y con 1–2 números de prueba propios.
  * Operar únicamente tráfico esperado por el cliente (respuestas en chat, presupuestos PNG solicitados y avisos de pedidos), **sin campañas en frío** ni validación masiva (`checkNumber`).
  * **Nunca usar proxies públicos gratuitos** (están quemados y exponen tráfico).
* **Escalamiento con Proxies ISP Estáticos (recomendado desde 5+ tiendas o campañas):**
  * Evolution API v2 soporta asignar proxy distinto por instancia (`POST /proxy/set/{instanceName}`).
  * Usar **Static Residential / ISP dedicados** (SOCKS5, EE. UU. o LATAM, ej. Proxy-Seller / IPRoyal ~\$2.40–\$3.00 USD/mes), asignando **1 proxy por cada 5–10 tiendas**.
  * Aísla reputación entre tiendas y evita que WhatsApp vea múltiples cuentas conectadas desde una IP de datacenter europeo. *(Nunca usar proxies "Rotating" ni "Shared").*
* **Escudo para alto volumen — WhatsApp Cloud API (Oficial de Meta):**
  * Soportado nativamente dentro de Evolution API v2 (`wa_engine = 'cloud_api'`).
  * Meta ofrece **1,000 mensajes de servicio gratis/mes** en ventana de 24 h (y 72 h gratis desde anuncios *Click-to-WhatsApp*). Si una tienda requiere campañas masivas frecuentes, conecta su tarjeta en Meta Business: **cero riesgo de baneo para la IP de Contabo**.

### 3.6 Estabilidad de Sesiones WhatsApp (Evitar Cierres y Re-escaneo de QR)
* **Reglas operativas para la tienda (teléfono principal):**
  * Mantener el teléfono conectado a Internet y abrir WhatsApp periódicamente (WhatsApp cierra dispositivos vinculados tras **14 días** de inactividad total del móvil principal; evitar ahorro extremo de batería).
  * Respetar el límite de **4 dispositivos vinculados**: pedir al dueño cerrar sesiones antiguas de WhatsApp Web en navegadores, dejando ARA como único dispositivo de equipo.
* **Reglas operativas en Contabo / Docker:**
  * **Nunca** ejecutar `docker compose down -v` (el flag `-v` borra `evolution_instances` y `postgres_data`). Usar `docker compose up -d` o `docker compose restart`.
  * **1 número = 1 instancia** (nunca duplicar el mismo número en pruebas y producción para evitar `401 / device_removed`).
  * Mantener `DEL_INSTANCE=false`, Redis con `--appendonly yes`, y no fijar manualmente un `CONFIG_SESSION_PHONE_VERSION` obsoleto (dejar negociación automática de `v2.3.8`).
  * Si llega webhook `CONNECTION_UPDATE` (`close`/`loggedOut`), marcar `evolution_status = 'disconnected'`, detener bucles de reconexión tras 24 h y alertar al dueño por Web Push + Super-Admin.

---

## 4. VPS 1 — Webhook, Cola con *Debounce* y Nginx

### 4.1 Flujo del Webhook (`< 20 ms`)
1. Nginx enruta `location = /webhook_whatsapp.php` (restringido a la IP del VPS 2, fuera del rate limiter de 120 req/min de `api.php`).
2. `webhook_whatsapp.php`:
   * Verifica cabecera `X-CRM-Secret` (`hash_equals`) y valida que `instance` pertenezca al tenant (`ARA_TENANT_DIR`).
   * Verifica `.suspended.json`: si la tienda está suspendida, responde `200 OK` y no procesa ni gasta recursos.
   * **Filtra ruido:** descarta grupos (`@g.us`), estados (`status@broadcast`), reacciones y encuestas.
   * **Opt-Out de campañas:** Si el cliente responde `PARAR`, `STOP` o `NO`, marca `wa_optout = 1` en `crm_conversations` para excluirlo automáticamente de futuras campañas.
   * Detecta `fromMe = true`: si el `wa_message_id` no fue generado por ARA (lo escribió el dueño desde su celular), lo guarda como `sender = 'agent'` y silencia el bot por `human_takeover_minutes`.
   * Normaliza teléfono (`584141234567`) guardando el `remote_jid` original (soporte `@lid`).
   * Inserta en `crm_messages` (deduplicado por `wa_message_id UNIQUE`) y encola en `crm_jobs` (`job_type = 'ai_reply'`, `run_after = NOW() + 4s`) para agrupar ráfagas de mensajes.
   * Responde `HTTP 200 OK` inmediato.

### 4.2 Nginx en [cloudpanel-tenant.conf](file:///c:/Users/pc/Documents/WORK/ARA/nginx/cloudpanel-tenant.conf)

```nginx
location = /webhook_whatsapp.php {
    allow 10.0.0.2; # IP privada del VPS 2 (WireGuard) o IP pública fija
    deny all;

    try_files $fastcgi_script_name =404;
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME /home/ara-core/core/current/webhook_whatsapp.php;
    fastcgi_param DOCUMENT_ROOT /home/ara-core/core/current;
    fastcgi_param ARA_TENANT_DIR /home/ara-core/tenants/$ara_tenant;
    fastcgi_param ARA_TENANT_DOMAIN $ara_tenant;
    fastcgi_pass 127.0.0.1:17001;
    fastcgi_read_timeout 10;
}
```

### 4.3 Worker CLI (`ara-crm-worker`)
* Un servicio `systemd` en VPS 1 consulta `crm_jobs` pendientes (`run_after <= NOW() AND locked = 0`).
* Ejecuta trabajos aislados por tenant (cargando su `config.php` vía [tenant.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/tenant.php)) sin mantener workers de PHP-FPM ocupados.
* Soporta 5 tipos de jobs: `ai_reply`, `order_notify`, `waitlist_notify`, `campaign_msg`, `owner_report`.

---

## 5. Presupuestos Editables en Imagen PNG y Recepción Segura de Pagos

**Decisión de arquitectura:** La IA **NO** aprueba ni valida pagos bancarios automáticamente (cero riesgo de captures editados o fraude). Todo pago es verificado por el dueño en su cuenta bancaria real.

### 5.1 Flujo Completo de Presupuesto Editable (Antes de Pagar)
1. **Creación en `pending`:** Cuando el cliente pide artículos por WhatsApp (vía IA con `crear_presupuesto` o armado por un vendedor), se crea la orden en `orders` con `status = 'pending'`. Respetando el invariante de [write.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/write.php#L883-L886), en `pending` **no se descuenta stock**.
2. **Envío de Presupuesto en Imagen PNG:**
   * **Vía IA / Backend:** PHP (con GD/Imagick) genera automáticamente una imagen PNG limpia con encabezado **`PRESUPUESTO #...`** (logo de la tienda, fecha, sede, productos/variantes, subtotal, descuento, total en **USD y Bs** a la tasa activa de [rates.php](file:///c:/Users/pc/Documents/WORK/ARA/public/rates.php), vigencia y datos de pago) y la envía por Evolution API como foto.
   * **Vía Panel Admin:** Aprovechando [ReceiptModal.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/orders/ReceiptModal.tsx) (`html2canvas-pro`), cuando `order.status === 'pending'` renderiza modo **Presupuesto** con botón **"Enviar imagen por WhatsApp"** directo al hilo CRM.
3. **Edición de productos y reenvío:**
   * **Por el vendedor:** Abre [OrderEditModal.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/orders/OrderEditModal.tsx) desde el chat CRM o [OrdersModule.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/OrdersModule.tsx), agrega/quita artículos, cambia variantes o aplica descuentos y pulsa **"Reenviar presupuesto por WhatsApp"**.
   * **Por la IA:** Si el cliente pide cambiar o quitar artículos en el chat, la IA ejecuta `actualizar_presupuesto(order_id, items)` (restringido a pedidos `pending` de ese cliente), recalcula totales en PHP y reenvía la nueva imagen PNG actualizada.

### 5.2 Recepción de Comprobantes (Sin Validación Automática)
1. El cliente envía la foto del pago o escribe *"ya pagué"*.
2. La IA / sistema detecta el capture, lo guarda en `uploads/crm_captures/` y en `crm_order_captures` enlazado al pedido `pending`.
3. Cambia `crm_conversations.status = 'waiting_payment'` (**Por verificar pago**), dispara Web Push al dueño ([push_sender.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/push_sender.php)) y responde al cliente: *"¡Recibido! Nuestro equipo está verificando tu pago en cuenta para confirmar tu pedido."*
4. El dueño verifica su banco real y marca la orden como **`completed`** en [OrdersModule.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/OrdersModule.tsx) (o desde el chat CRM) → recién ahí se descuenta el Kárdex y Evolution API envía automáticamente la confirmación de compra.

---

## 6. Motor de IA: OpenRouter + Qwen (Tool Calling & Guardrails)

### 6.1 Enrutamiento, Fallback y Ahorro de Tokens
* **Modelos con fallback en OpenRouter:** Modelo principal (`qwen/qwen2.5-72b-instruct` o Qwen 3 equivalente) + fallback económico (`qwen/qwen-turbo`) para evitar caídas por *rate limit*.
* **Notas de voz:** Worker descarga OGG/Opus de Evolution API → transcribe vía Whisper (Groq) → pasa texto a Qwen.
* **Búsqueda visual de productos:** Si el cliente envía foto de un repuesto o producto (no capture de pago), Qwen VL identifica el artículo y busca coincidencias en el catálogo.
* **Contexto comprimido:** Enviar solo `ai_summary` (resumen incremental de 2–3 líneas) + últimos **6–8 mensajes** en lugar de todo el historial.

### 6.2 Control de Cupo: Barra de 1,500 Mensajes + Doble Candado
* **Barra visible para la tienda:** `0 / 1,500 mensajes IA/mes` (1 texto = 1 crédito; opcional: 1 audio o búsqueda visual = 2 créditos). Alertas al **80%** y **100%**.
* **Al llegar al 100%:** Se pausa **solo** el respondedor automático (`ai_reply`). La bandeja manual y los avisos de pedidos siguen operando con normalidad.
* **Candado oculto en OpenRouter:** La sub-key de la tienda tiene límite estricto en USD (**\$3.00 USD/mes** para el plan de \$20), protegiendo tu margen aunque un usuario haga consultas muy extensas. El cliente nunca ve costos en USD de OpenRouter (solo su barra de mensajes); los montos en USD solo los ve Super-Admin.
* **Anti-abuso por cliente final:** Tope de 20 respuestas IA/hora por número remitente.

### 6.3 Las 9 Herramientas PHP (`tools.php`) + Seguridad
1. `buscar_productos(query, categoria?)`: Busca en `products` (`title`, `code`, `barcode_ean`, `extra_categories`) e `inventory` por sede (`LIMIT 6`). Calcula precio real en PHP incluyendo **Plugin Joyería (`by_weight`)** y conversión en Bs según [rates.php](file:///c:/Users/pc/Documents/WORK/ARA/public/rates.php). Registra términos sin resultado/stock 0 en `crm_missed_searches`.
2. `detalle_producto(id)`: Retorna variantes e inventario real por sede activa (`branches.is_active = 1`) usando la lógica de [injectVariantStock](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/read.php#L3-L50).
3. `listar_categorias()`: Categorías de la tienda.
4. `info_tienda()`: Sedes activas, horarios, cuentas de pago y tasa del día.
5. `estado_pedido()`: Consulta `orders` usando el **`telefono_canonico` inyectado desde el backend** (últimos 10 dígitos; nunca manipulable por el usuario en el chat).
6. `crear_presupuesto(items[], delivery_method?, nota?)`: Crea orden `pending` en `orders` recalculando precios/descuentos 100% en PHP desde MySQL, genera PNG del presupuesto y lo envía por WhatsApp.
7. `actualizar_presupuesto(order_id, items[], nota?)`: Modifica una orden `pending` perteneciente a ese cliente, regenera el PNG y lo reenvía.
8. `enviar_ficha_producto(id)`: Envía imagen real de `/uploads/...` del producto + link `/product/<slug>` (aprovecha `seo-proxy.php`).
9. `escalar_a_humano(motivo)`: Pasa a `status = 'human'`, silencia el bot, guarda micro-resumen para el asesor en `bot_draft` y envía Web Push.

**Blindajes obligatorios:**
* Ninguna tool expone `cost`, márgenes ni datos de otras tiendas o clientes.
* **Filtro determinístico anti-alucinación:** Antes de enviar la respuesta de Qwen, PHP verifica que no cite precios o disponibilidad no respaldados por las tools ejecutadas en ese turno.

---

## 7. Modos de Operación, Copiloto Ejecutivo y Automatizaciones

### 7.1 Modos de Atención (en `crm_settings.mode`)
* **`off`**: Solo bandeja humana (sin notificaciones ni IA).
* **`notify`**: Bandeja humana + notificaciones transaccionales automáticas (modo por defecto del nivel gratuito `whatsapp`).
* **`copilot`**: IA genera borrador (`bot_draft`) con precios/stock calculados; el asesor presiona *Enviar*.
* **`auto`**: Agente IA responde 24/7.
* **Horario Híbrido (`hybrid_schedule_json`):** Permite operar en `copilot` en horario laboral (con vendedores presentes) y pasar automáticamente a `auto` de noche, domingos o feriados.

### 7.2 Automatizaciones Nativas Sin Costo de Tokens (Alineadas a ARA)
Enganchadas después de `$pdo->commit()` en [handleSaveOrder](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/write.php#L941) y en [handleAdjustStock](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/inventory.php#L3), encolando `crm_jobs` para nunca frenar la caja POS ni el checkout:

| Evento Real en ARA | Acción Automática por WhatsApp (Deduplicada por `order_id + status`) |
|---|---|
| Nueva orden `pending` (Web / CRM) | Envía imagen PNG del Presupuesto o confirmación de recibido + datos de pago / dirección de sede `pickup`. |
| Orden pasa a `completed` (`delivery`) | *"✅ Pago confirmado, tu pedido #... está en preparación para envío."* |
| Orden pasa a `completed` (`pickup`) | *"✅ Tu pedido #... está confirmado y listo para retirar en [Sede y dirección]."* |
| Orden pasa a `completed` (`pos`, opcional) | Envía ticket/comprobante digital directo al WhatsApp del cliente. |
| Orden pasa a `cancelled` | Aviso amable de cancelación con opción a responder en el chat. |
| `handleAdjustStock` (`entry`) | Avisa a clientes en `crm_waitlist` con *jitter* anti-ban (15–45 s). |
| Despacho interno (`pickup`/`delivery`) | Reenvía detalle de la orden al WhatsApp del encargado de sede o motorizado. |
| Stock Estancado / Carritos abandonados | Campañas segmentadas (solo en nivel pago, con *jitter* anti-ban y opt-in). |

### 7.3 Capacidades Diferenciadoras Adicionales
* **Copiloto Ejecutivo del Dueño:** Los teléfonos autorizados (`owner_whatsapp` / admins en `settings.users`) pueden consultar ventas del día, métodos de pago o stock bajo por WhatsApp, recibir resumen nocturno de cierre y alertas en vivo por mermas (`shrinkage`/`damage`) o cancelaciones.
* **Mayoristas y VIP (`customers.category`):** Al detectar clientes `wholesale` o `vip`, la IA adapta tono, mínimos de compra y condiciones comerciales.
* **Multisede por Pin GPS:** Si el cliente envía su ubicación por WhatsApp, calcula la sede activa más cercana con existencias disponibles.
* **Memoria del Cliente (`crm_profile_json`) + Demanda Perdida (`crm_missed_searches`):** Recuerda vehículo/talla/preferencias y muestra al dueño qué buscan los clientes que hoy no existe o está agotado.
* **Simulador / Sandbox Interno:** Chat de prueba dentro de `<CRMHub />` para ajustar tono e instrucciones sin escribir a clientes reales.

### 7.4 Campañas por WhatsApp (Sin gastar la barra de 1,500 msgs IA + Blindaje Anti-Ban)

Integrado en [MarketingModule.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/MarketingModule.tsx) (nueva pestaña **Campañas WhatsApp** junto a Cupones y Push Web) y conectado con Stock Estancado ([StagnantStockAnalytics.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/statistics/StagnantStockAnalytics.tsx)):

* **Cero consumo de cupo IA:** Enviar una campaña usa plantillas con variables (`{nombre}`, `{tienda}`, `{cupon}`, `{producto}`, `{link}`) e imagen promocional opcional — **no descuenta** de la barra de `1,500` mensajes IA. La IA solo entra si el cliente **responde** el mensaje interesado.
* **Segmentación real desde MySQL:**
  * Por segmento en `customers`: `all`, `vip`, `wholesale` (mayoristas), recurrentes (`order_count >= 2`) o inactivos (`> 30/60 días`).
  * Por historial de compra: clientes que compraron determinada **categoría** o artículo (ideal para liquidar Stock Estancado o avisar reposiciones).
  * Prioridad de seguridad: muestra qué destinatarios **ya chatearon antes** por WhatsApp (bajo riesgo) vs. números fríos del POS, excluyendo automáticamente a quienes tengan `wa_optout = 1`.
* **Motor Anti-Ban obligatorio (cola de goteo en `ara-crm-worker`):**
  * **Goteo con *jitter*:** Envía 1 mensaje cada **20–45 segundos aleatorios**, exclusivamente en horario diurno (ej. 8:30 AM – 7:30 PM).
  * **Tope diario y calentamiento (*warm-up*):** Máximo configurable por tienda desde Super-Admin (ej. 80–150 envíos/día; 30–50/día los primeros días).
  * **Variación automática (*Spintax*):** Alterna saludos (`"Hola {nombre} 👋"`, `"¡Hola {nombre}! ✨"`, `"Saludos {nombre},"`) para no mandar textos idénticos en masa.
  * **Opt-Out + Pausa automática:** Pie opcional para darse de baja (`"Responde PARAR para no recibir promos"`). Si Evolution API reporta desconexión o fallos seguidos, pausa la campaña y avisa al dueño.
  * **Restricción por nivel:** Reservado para tiendas en nivel pago (`ai` o add-on aprobado desde Super-Admin) para proteger la reputación IP del VPS 2.
* **Métricas de ROI por campaña:** Registra `enviados`, `fallidos`, `respuestas` en las siguientes 48 h y `pedidos atribuidos` (cruzando ventas posteriores o uso del cupón de la campaña).

---

## 8. UX Integrada en el Admin: `<CRMHub />` (Patrón `InventoryHub`)

Siguiendo la estructura de [InventoryHub.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/InventoryHub.tsx) en [AdminSidebar.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/AdminSidebar.tsx):
* Si `crm_tier === 'off'`: Muestra únicamente el [CustomersModule.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/CustomersModule.tsx) actual (con banner opcional de *upgrade*).
* Si `crm_tier` es `whatsapp` o `ai`: Evoluciona a **`<CRMHub />`** (con badge de mensajes sin leer) con 3 pestañas:
  1. **Chats / Bandeja:** Conversaciones en vivo (polling ligero por `since` timestamp cada 3–4 s para no ocupar workers PHP-FPM) + panel derecho con ficha viva de `customers`, historial de `orders`, **botón directo a `OrderEditModal` y reenvío de presupuesto PNG**, y **barra de consumo `0 / 1,500 mensajes`**.
  2. **Clientes:** El [CustomersModule.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/CustomersModule.tsx) actual, donde [handleWhatsApp](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/CustomersModule.tsx#L120-L125) abre directo el chat interno en la pestaña Bandeja.
  3. **Conexión y Bot:** QR de Evolution API, selector de modo/horario híbrido, instrucciones personalizadas, lista de espera, demanda perdida y Simulador Sandbox.

---

## 9. Esquema SQL Completo en [schema.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/schema.php) (`ARA_SCHEMA_VERSION = 15`)

```sql
-- 1. Configuración CRM por tienda
CREATE TABLE IF NOT EXISTS `crm_settings` (
    `id`                       INT PRIMARY KEY DEFAULT 1,
    `crm_tier`                 ENUM('off','whatsapp','ai') DEFAULT 'off',
    `mode`                     ENUM('off','notify','copilot','auto') DEFAULT 'notify',
    `wa_engine`                ENUM('baileys','cloud_api') DEFAULT 'baileys',
    `evolution_instance`       VARCHAR(100) DEFAULT NULL,
    `evolution_token`          VARCHAR(255) DEFAULT NULL,
    `evolution_status`         VARCHAR(30) DEFAULT 'disconnected',
    `proxy_label`              VARCHAR(100) DEFAULT NULL,
    `webhook_secret`           VARCHAR(64) DEFAULT NULL,
    `openrouter_key_id`        VARCHAR(100) DEFAULT NULL,
    `openrouter_key_enc`       TEXT DEFAULT NULL,
    `ai_model`                 VARCHAR(100) DEFAULT 'qwen/qwen2.5-72b-instruct',
    `ai_fallback_model`        VARCHAR(100) DEFAULT 'qwen/qwen-turbo',
    `ai_vision_model`          VARCHAR(100) DEFAULT 'qwen/qwen-vl-plus',
    `ai_custom_instructions`   TEXT DEFAULT NULL,
    `ai_monthly_msg_limit`     INT DEFAULT 1500,
    `ai_monthly_msg_used`      INT DEFAULT 0,
    `ai_trial_msgs_left`       INT DEFAULT 50,
    `ai_monthly_limit_usd`     DECIMAL(6,2) DEFAULT 3.00,
    `ai_current_spend_usd`     DECIMAL(6,2) DEFAULT 0.00,
    `ai_cycle_reset_at`        BIGINT DEFAULT 0,
    `human_takeover_minutes`   INT DEFAULT 30,
    `hybrid_schedule_json`     TEXT DEFAULT NULL,
    `owner_whatsapp`           VARCHAR(50) DEFAULT NULL,
    `notify_order_pending`     TINYINT(1) DEFAULT 1,
    `notify_order_completed`   TINYINT(1) DEFAULT 1,
    `notify_order_cancelled`   TINYINT(1) DEFAULT 1,
    `notify_pos_receipt`       TINYINT(1) DEFAULT 0,
    `notify_stock_arrival`     TINYINT(1) DEFAULT 1,
    `notify_owner_daily`       TINYINT(1) DEFAULT 0,
    `campaigns_enabled`        TINYINT(1) DEFAULT 0,
    `campaign_daily_limit`     INT DEFAULT 100
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 2. Hilos de Conversación
CREATE TABLE IF NOT EXISTS `crm_conversations` (
    `id`                     VARCHAR(100) PRIMARY KEY,
    `remote_jid`             VARCHAR(100) NOT NULL,
    `customer_phone`         VARCHAR(50) NOT NULL,
    `customer_name`          VARCHAR(255) DEFAULT NULL,
    `unread_count`           INT DEFAULT 0,
    `status`                 ENUM('bot','human','waiting_payment','closed') DEFAULT 'bot',
    `silenced_until`         BIGINT DEFAULT 0,
    `lock_until`             BIGINT DEFAULT 0,
    `assigned_user_id`       VARCHAR(255) DEFAULT NULL,
    `last_message`           TEXT DEFAULT NULL,
    `last_message_at`        BIGINT DEFAULT 0,
    `last_customer_msg_at`   BIGINT DEFAULT 0,
    `ai_summary`             TEXT DEFAULT NULL,
    `bot_draft`              TEXT DEFAULT NULL,
    `crm_profile_json`       TEXT DEFAULT NULL,
    `wa_optout`              TINYINT(1) DEFAULT 0,
    INDEX (`customer_phone`),
    INDEX (`status`),
    INDEX (`last_message_at`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 3. Mensajes
CREATE TABLE IF NOT EXISTS `crm_messages` (
    `id`               VARCHAR(100) PRIMARY KEY,
    `conversation_id`  VARCHAR(100) NOT NULL,
    `sender`           ENUM('customer','bot','agent') NOT NULL,
    `sender_user_id`   VARCHAR(255) DEFAULT NULL,
    `type`             ENUM('text','image','audio','document','sticker','location') DEFAULT 'text',
    `content`          TEXT DEFAULT NULL,
    `media_url`        TEXT DEFAULT NULL,
    `related_order_id` VARCHAR(255) DEFAULT NULL,
    `wa_message_id`    VARCHAR(150) UNIQUE,
    `status`           ENUM('pending','sent','delivered','read','failed') DEFAULT 'sent',
    `tokens_in`        INT DEFAULT 0,
    `tokens_out`       INT DEFAULT 0,
    `credits_used`     INT DEFAULT 0,
    `cost_usd`         DECIMAL(8,6) DEFAULT 0,
    `created_at`       BIGINT NOT NULL,
    INDEX (`conversation_id`),
    INDEX (`created_at`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 4. Cola Unificada de Jobs (Debounce + Notificaciones + Campañas sin bloquear PHP-FPM)
CREATE TABLE IF NOT EXISTS `crm_jobs` (
    `id`               VARCHAR(100) PRIMARY KEY,
    `job_type`         ENUM('ai_reply','order_notify','waitlist_notify','campaign_msg','owner_report') NOT NULL DEFAULT 'ai_reply',
    `conversation_id`  VARCHAR(100) DEFAULT NULL,
    `dedup_key`        VARCHAR(150) UNIQUE DEFAULT NULL,
    `payload_json`     TEXT DEFAULT NULL,
    `run_after`        BIGINT NOT NULL,
    `locked`           TINYINT(1) DEFAULT 0,
    `lock_until`       BIGINT DEFAULT 0,
    `attempts`         INT DEFAULT 0,
    `last_error`       TEXT DEFAULT NULL,
    `created_at`       BIGINT NOT NULL,
    INDEX (`run_after`, `locked`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 5. Captures de Pago Adjuntos (Solo revisión humana — sin aprobación automática)
CREATE TABLE IF NOT EXISTS `crm_order_captures` (
    `id`               VARCHAR(100) PRIMARY KEY,
    `conversation_id`  VARCHAR(100) NOT NULL,
    `order_id`         VARCHAR(255) DEFAULT NULL,
    `image_path`       TEXT NOT NULL,
    `customer_note`    TEXT DEFAULT NULL,
    `review_status`    ENUM('pending_review','approved_by_human','rejected_by_human') DEFAULT 'pending_review',
    `reviewed_by`      VARCHAR(255) DEFAULT NULL,
    `created_at`       BIGINT NOT NULL,
    INDEX (`order_id`),
    INDEX (`review_status`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 6. Lista de Espera ("Avísame cuando llegue")
CREATE TABLE IF NOT EXISTS `crm_waitlist` (
    `id`              VARCHAR(100) PRIMARY KEY,
    `product_id`      VARCHAR(255) NOT NULL,
    `variant_id`      VARCHAR(255) DEFAULT NULL,
    `customer_phone`  VARCHAR(50) NOT NULL,
    `notified`        TINYINT(1) DEFAULT 0,
    `notified_at`     BIGINT DEFAULT NULL,
    `created_at`      BIGINT NOT NULL,
    INDEX (`product_id`, `notified`),
    INDEX (`customer_phone`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 7. Demanda Perdida (Búsquedas sin resultado o sin stock)
CREATE TABLE IF NOT EXISTS `crm_missed_searches` (
    `id`              VARCHAR(100) PRIMARY KEY,
    `query_text`      VARCHAR(255) NOT NULL,
    `customer_phone`  VARCHAR(50) DEFAULT NULL,
    `reason`          ENUM('not_found','out_of_stock') NOT NULL,
    `created_at`      BIGINT NOT NULL,
    INDEX (`created_at`),
    INDEX (`reason`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 8. Campañas WhatsApp (Segmentación + Métricas ROI)
CREATE TABLE IF NOT EXISTS `crm_campaigns` (
    `id`               VARCHAR(100) PRIMARY KEY,
    `name`             VARCHAR(255) NOT NULL,
    `segment_type`     VARCHAR(50) NOT NULL, -- all, vip, wholesale, inactive, category, stagnant
    `segment_filter`   TEXT DEFAULT NULL,
    `message_template` TEXT NOT NULL,
    `media_url`        TEXT DEFAULT NULL,
    `coupon_code`      VARCHAR(50) DEFAULT NULL,
    `status`           ENUM('draft','running','paused','completed','cancelled') DEFAULT 'draft',
    `total_targets`    INT DEFAULT 0,
    `sent_count`       INT DEFAULT 0,
    `failed_count`     INT DEFAULT 0,
    `replied_count`    INT DEFAULT 0,
    `created_by`       VARCHAR(255) DEFAULT NULL,
    `created_at`       BIGINT NOT NULL,
    INDEX (`status`),
    INDEX (`created_at`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

-- 9. Destinatarios por Campaña (Auditoría y atribución)
CREATE TABLE IF NOT EXISTS `crm_campaign_recipients` (
    `id`              VARCHAR(100) PRIMARY KEY,
    `campaign_id`     VARCHAR(100) NOT NULL,
    `customer_phone`  VARCHAR(50) NOT NULL,
    `status`          ENUM('queued','sent','failed','skipped_optout','replied') DEFAULT 'queued',
    `sent_at`         BIGINT DEFAULT NULL,
    `replied_at`      BIGINT DEFAULT NULL,
    `error_msg`       TEXT DEFAULT NULL,
    INDEX (`campaign_id`, `status`),
    INDEX (`customer_phone`)
) ENGINE=InnoDB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

---

## 10. Control Completo desde Super-Admin (`superadmin/`)

### 10.1 Secretos Maestros Protegidos
Archivo `/home/ara-core/crm_config.php` (`chmod 0600`, mismo patrón que `SA_AUTH_FILE` en [bootstrap.php](file:///c:/Users/pc/Documents/WORK/ARA/superadmin/lib/bootstrap.php#L10)):
* `evolution_base_url` (`http://10.0.0.2:8080`), `evolution_global_apikey`
* `openrouter_management_key`, `groq_whisper_key`, `encryption_key` (para cifrar `openrouter_key_enc`)
* Modelos globales por defecto (`default_model`, `default_fallback`, `default_vision`) y plantillas maestras de prompt por rubro.

### 10.2 Nueva Sección Lateral «CRM & IA» en [superadmin/index.php](file:///c:/Users/pc/Documents/WORK/ARA/superadmin/index.php)
* **Monitor del Nodo VPS 2 (Contabo):** Latencia, versión de Evolution API, instancias activas vs. desconectadas, pool de **Proxies ISP estáticos** asignables por grupo de tiendas y detector/limpiador de **instancias huérfanas o desconectadas (>24h en bucle o >15 días inactivas)**.
* **Semáforo Anti-Ban:** Cortafuegos automático que apaga `campaigns_enabled` en una tienda si presenta alta tasa de fallos de envío o reportes `PARAR`, protegiendo al resto del VPS 2.
* **Finanzas OpenRouter (Solo Super-Admin):** Saldo maestro, gasto USD real acumulado por tienda vs. MRR, ranking de consumo y alertas de tiendas al 80%–100%.
* **Plantillas por Rubro y QA:** Editor central de prompts base (Repuestos, Belleza, Joyería, Ropa, General) y probador/QA de agente sobre cualquier tienda.
* **Monitor `ara-crm-worker` y Uptime Kuma:** Estado del servicio, jobs en cola, log del worker en *Auditoría y Logs* y enlace/resumen del monitor Uptime Kuma (alertas de caídas/SSL vía WhatsApp).
* **Instancia Maestra del Super-Admin:** Conectada a `superadmin.sqlite` ([meta.php](file:///c:/Users/pc/Documents/WORK/ARA/superadmin/lib/meta.php)) para enviar recordatorios automáticos de mensualidad al `owner_phone` 3 días antes de `next_billing_date` y despachar las alertas críticas de Uptime Kuma al administrador.

### 10.3 Pestaña «CRM / WhatsApp» en el Drawer de Cada Tienda
* Selector de nivel en 1 clic: **`off` / `whatsapp` (Gratis) / `ai` (\$20/mes)** y motor (**`Baileys QR` / `Meta Cloud API`**).
* Aprovisionar instancia Evolution + proxy ISP asignado (`proxy_label`) + webhook secreto + sub-key OpenRouter en 1 clic (extendiendo [saUpdateTenantCapabilities](file:///c:/Users/pc/Documents/WORK/ARA/superadmin/lib/tenants.php#L359-L375)).
* Ver/regenerar **QR**, reiniciar o desconectar sesión desde Super-Admin.
* Control de cupo: editar barra (`1,500` msgs o recarga), ajustar tope USD (`\$3.00`), otorgar prueba de `50` msgs, pausa de emergencia, y habilitar/limitar **envío diario de campañas WhatsApp** (`campaign_daily_limit`).
* **Suspensión inteligente (`toggle_suspend` / `record_payment`):** Al suspender la tienda, pausa la sub-key de OpenRouter en `\$0` pero **mantiene la sesión QR**; al registrar el pago, reactiva al instante sin re-escanear QR.
* **Indicadores en la tabla de tiendas:** Badges compactos `WA` (`Conectado`/`QR`) y `IA` (`940/1500 · \$1.42`).

---

## 11. Ruta Crítica de Desarrollo (4 Fases)

1. **Fase 1 — Infraestructura Base**
   * *(Listo en repo)* Scripts de instalación Contabo en `scripts/evolution/` (`setup-contabo.sh`, `docker-compose.yml` con Evolution API v2.3.8 + Postgres + Redis, `.env.example`, `README.md`).
   * Desplegar VPS 2 en Contabo, añadir Uptime Kuma + túnel WireGuard VPS 1 ↔ VPS 2 + backup diario de sesiones + prueba inicial con número de test (y proxy ISP si aplica).
   * Configurar en Uptime Kuma los monitores iniciales (tiendas VPS 1, SSL, worker y alertas a WhatsApp vía instancia maestra).
   * Añadir las 9 tablas `crm_*` en [schema.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/schema.php) (`ARA_SCHEMA_VERSION = 15`).
   * Crear `/home/ara-core/crm_config.php`, `webhook_whatsapp.php`, `ara-crm-worker.php` (`systemd`) y `location = /webhook_whatsapp.php` en [cloudpanel-tenant.conf](file:///c:/Users/pc/Documents/WORK/ARA/nginx/cloudpanel-tenant.conf).
2. **Fase 2 — CRM WhatsApp Incluido (Nivel `whatsapp`) y Presupuestos PNG**
   * Construir `<CRMHub />` en React integrando [CustomersModule.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/CustomersModule.tsx) y `crm_api.php` (bandeja en vivo, ficha de cliente, recepción de captures).
   * Integrar modo **Presupuesto** + envío directo por WhatsApp en [ReceiptModal.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/orders/ReceiptModal.tsx) y [OrderEditModal.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/orders/OrderEditModal.tsx).
   * Conectar hooks asíncronos en [handleSaveOrder](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/write.php#L426) (`pending`, `completed`, `cancelled`) y [handleAdjustStock](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/inventory.php#L3).
3. **Fase 3 — Agente IA 24/7 + Campañas WhatsApp (Nivel `ai` — \$20/mes)**
   * Implementar `tools.php` (9 herramientas + generador PNG de presupuestos en PHP + filtro anti-alucinación).
   * Conectar OpenRouter (Qwen + fallback + Qwen VL búsqueda de productos) y Groq Whisper en `ara-crm-worker.php`.
   * Implementar barra de `1,500` mensajes + doble candado USD, horario híbrido, memoria de cliente, demanda perdida, Copiloto Ejecutivo y Sandbox.
   * Implementar pestaña **Campañas WhatsApp** en [MarketingModule.tsx](file:///c:/Users/pc/Documents/WORK/ARA/components/admin/MarketingModule.tsx) (segmentación, cola de goteo anti-ban con *jitter*/Spintax, opt-out y métricas ROI).
4. **Fase 4 — Panel Super-Admin CRM y Lanzamiento Comercial**
   * Sección «CRM & IA» y pestaña CRM en el drawer de [superadmin/index.php](file:///c:/Users/pc/Documents/WORK/ARA/superadmin/index.php) + endpoints en [superadmin/api.php](file:///c:/Users/pc/Documents/WORK/ARA/superadmin/api.php).
   * Aprovisionamiento en 1 clic, suspensión inteligente, limpieza automática de sesiones inactivas y recordatorios de cobranza desde Super-Admin.
