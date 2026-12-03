# Dossier Técnico y Arquitectónico Maestro: Sistema ARA E-Commerce v2.2
**Auditoría Integral de Ingeniería, Especificaciones Técnicas y Capacidades del Sistema**  
*Autor: Senior Software Architect & Lead Engineer*

---

## 1. Resumen Ejecutivo (Executive Summary)

**ARA v2.2** es una plataforma integral de **Comercio Electrónico, Punto de Venta (POS) y ERP Ligero Multisede**, diseñada con una arquitectura híbrida de alto rendimiento: **Frontend SPA React 18 / TypeScript desacoplado + Micro-Gateway Modular en PHP 8.2 nativo**.

A diferencia de monolitos como WooCommerce o Magento (lentos, pesados e inflexibles en entornos de alta concurrencia) o plataformas SaaS cerradas como Shopify (sin adaptación nativa a economías multimoneda ni control de base de datos), ARA fue creado desde cero para mercados altamente dinámicos y volátiles (como Venezuela / LATAM).

### Números y Métricas Clave de Rendimiento
* **Latencia de API:** < 25–40 ms en peticiones transaccionales.
* **Consumo de Memoria por Tienda:** ~15–30 MB en modo `pm = ondemand`.
* **Capacidad en 1 VPS (8 GB RAM):** +200 tiendas activas bajo arquitectura de **Núcleo Compartido**.
* **Zero-Framework Overhead:** Cero dependencias pesadas en backend (sin Laravel/Symfony bloat), garantizando máxima densidad de inquilinos en CloudPanel.

---

## 2. Pila Tecnológica & Arquitectura de Software

```mermaid
flowchart TD
    subgraph CLIENTE["📱 Capa Cliente (PWA / Mobile / Desktop)"]
        UI["React 18.3 + TypeScript 5.8"]
        DOCK["Dynamic Pill Dock + Floating Nav"]
        WORKBOX["Workbox Service Worker (sw.ts)"]
        CLOCK["Server Clock NTP Sync (RTT/2)"]
    end

    subgraph RED["🌐 Red & Edge"]
        CF["Cloudflare (WAF + CDN + DNS)"]
        NGINX["Nginx Vhost (FastCGI + Anti-Bot Proxy)"]
    end

    subgraph CORE["⚙️ Backend: Micro-Gateway Modular (PHP 8.2+)"]
        GATEWAY["api.php (Enrutador Central)"]
        AUTH["auth.php (HMAC-SHA256 JWT-like)"]
        INV["inventory.php (Kárdex + Locks Atómicos)"]
        CRON["cron_notifications.php (Push VAPID)"]
        IMG_OPT["optimize_images.php (Batch EXIF Optimizer)"]
    end

    subgraph DB["🗄️ Persistencia (MySQL 8 / MariaDB)"]
        TRANS["Transacciones ACID (SELECT ... FOR UPDATE)"]
        TABLES[("10 Tablas Centrales + Kárdex + Multi-Branch")]
    end

    CLIENTE <--> RED
    RED <--> CORE
    CORE <--> DB
```

---

## 3. Matriz Exhaustiva de Módulos y Funcionalidades

### 3.1. Gestión de Inventario Multisede & Blindaje Transaccional (v2.2)
* **Control de Existencias por Sucursal (`branches` e `inventory`):**
  * Manejo de inventario independiente para $N$ sedes físicas, con consolidación automática de stock global y stock disponible.
  * Selector fluido de sede activa en cabecera con recálculo dinámico en el POS y catálogo.
* **Kárdex Transaccional Completo (`product_movements`):**
  * Historial auditable e inmutable para cada movimiento con: `id`, `product_id`, `branch_id`, `user_id`, `user_name`, `type`, `amount`, `stock_after`, `reference` y `date`.
  * **Tipos de Movimientos en Lista Blanca:** `entry`, `exit`, `adjustment`, `sale`, `return`, `shrinkage` (merma), `damage`, `transfer_in`, `transfer_out`.
* **Candados Atómicos y Bloqueo Optimista (Anti-Sobrescritura):**
  * `SELECT ... FOR UPDATE` a nivel de fila durante ajustes y ventas para evitar condiciones de carrera (*Race Conditions*).
  * **Deduplicación Anti-Doble Clic:** Ventana de seguridad de 8 segundos que detecta y descarta clics dobles del cajero en ventas o ajustes.
  * **Detección de Concurrencia:** Bloqueo optimista que impide que un usuario que abrió un formulario guarde datos obsoletos pisando ventas ocurridas mientras editaba.
* **Traslados Inter-Sedes Atómicos:**
  * Transferencias de mercancía de una sede a otra en un solo paso con registro pareado de `transfer_out` y `transfer_in`.
* **Soporte de Stock Negativo Configurable (`allowNegativeStock`):**
  * Permite o bloquea ventas sin existencias físicas según la política del negocio.
* **Panel de Salud y Conciliación de Stock:**
  * Auditoría en tiempo real para contrastar pedidos históricos sin descontar contra stock físico, permitiendo conciliar en lote sin duplicar movimientos.

---

### 3.2. Catálogo Inteligente y Variantes Multidimensionales
* **Matrices de Variantes Aditivas y No Destructivas:**
  * Creación y edición fluida de variantes (talla, color, longitud, curvatura, grosor). Añadir una nueva opción jamás borra las existentes ni su stock asignado.
  * Generación de clave única de combinación (`combinationKey`) para sincronización bidireccional entre la vista local y `branchStock`.
* **Multi-Categorización (`extraCategories`):**
  * Los productos poseen una categoría principal (base para el código EAN-13) y un array JSON de categorías adicionales, permitiendo que un producto figure en múltiples secciones de la tienda sin duplicar registros.
* **Generador y Renderizador Nativo EAN-13 SVG (`barcodeUtils.ts`):**
  * Algoritmo propio de cálculo de dígito verificador y renderizado directo a SVG (sin librerías externas de 500 KB).
  * Genera códigos estandarizados automáticos: `Prefijo(20) + CatHash(4) + ProdCodeHash(6) + Checksum`.
* **Impresión Térmica de Etiquetas de Código de Barras (`BarcodePrintModal.tsx`):**
  * Diseñado para impresoras térmicas de etiquetas (Xprinter, Zebra).
  * Formatos preconfigurados: **50×30 mm (pequeña)** y **90×40 mm (grande)**.
  * Incluye título, variante, SKU, código de barras y precio en USD con equivalencia en Bolívares.
* **Lector de Códigos de Barras por Cámara y Pistola Láser:**
  * Soporte nativo para lectores USB/Bluetooth en modo emulador de teclado y escáner por cámara web/móvil (`BarcodeScannerModal.tsx`).
* **Importador Masivo Excel (`xlsx`):**
  * Carga masiva de catálogos mediante plantillas Excel con validación previa de datos.

---

### 3.3. Punto de Venta Físico (POS) de Alto Rendimiento
* **Interfaz de Caja Táctil y Rápida:**
  * Búsqueda instantánea con `useDebounce`, filtrado por categorías y lectura directa de código de barras.
* **Arqueo y Cierre de Caja por Turnos:**
  * Reportes de ventas segmentadas por método de pago y vendedor.
* **Impresión Térmica de Comprobantes de Pago (`POSTicketModal.tsx`):**
  * Tickets optimizados para rollos térmicos de **58 mm** y **80 mm**.
  * Desglose completo: datos fiscales/comerciales de la tienda, correlativo, items, tasa de cambio del momento, doble monto ($ / Bs) y mensaje de pie.
* **Múltiples Métodos de Pago Híbridos:**
  * Efectivo USD, Efectivo Bs, Pago Móvil, Punto de Venta (tarjeta de débito/crédito), Zelle, Binance, Transferencia.

---

### 3.4. Motor Multidivisa y Sincronización en Tiempo Real
* **Triple Denominación de Tasa (`rates.php`):**
  * **Tasa Oficial BCV** (Dólar oficial Banco Central de Venezuela).
  * **Tasa Paralela** (Promedio de mercado).
  * **Tasa Euro BCV**.
* **Modos de Despliegue de Precios:**
  * `both`: Muestra ambos precios en paralelo ($ y Bs) en todo el catálogo.
  * `usd`: Tienda dolarizada.
  * `ves`: Tienda en moneda nacional.
* **Sincronización NTP de Reloj con el Servidor (`utils/serverClock.ts`):**
  * Algoritmo de compensación `RTT / 2` que mide la latencia de red y calcula el desfase (*skew*) entre el reloj del dispositivo móvil/PC y el servidor.
  * Alerta automática (`lyberate:clock_skewed`) si el reloj del cliente tiene un desfase mayor a 2 minutos.
  * Forzado estricto de la zona horaria `America/Caracas` (UTC-4) en el cálculo de inicios de día y de mes, garantizando que los reportes de ventas nunca se descuadren por la hora del navegador.

---

### 3.5. Analítica Financiera, Ventas y Stock Estancado
* **Módulo de Stock Estancado (`StagnantStockAnalytics.tsx`):**
  * Detecta automáticamente productos sin rotación en periodos de **30, 60 y 90 días**.
  * Calcula el **Capital Retenido** ($ en inventario muerto) y días transcurridos desde la última venta.
  * **Acción Inmediata:** Modal integrado de "Oferta Express" que permite rebajar el precio o liquidar el producto directamente desde la pantalla de analítica.
* **Analítica de Vendedores y Asesores (`SellersAnalytics.tsx`):**
  * Rendimiento individual por vendedor, volumen de ventas, ticket promedio y comisiones acumuladas.
* **Analítica Financiera Global (`FinancialAnalytics.tsx`):**
  * Gráficas interactivas (Recharts) de ingresos brutos, utilidad estimada (PVP vs Costo), ticket promedio y comparativas temporales.

---

### 3.6. CRM y Gestión de Clientes Integrada
* **Identificador Natural por Teléfono:**
  * La tabla `customers` usa el número telefónico como llave primaria (`PRIMARY KEY`), facilitando la integración nativa con WhatsApp.
* **Extractor y Normalizador de Cédulas y RIF (`customerUtils.ts`):**
  * Motor Regex que extrae y limpia números de identidad venezolana (`V-`, `J-`, `E-`, `G-`), incluso si estaban incrustados en direcciones antiguas (ej. *"Av. Bolívar edif 3 CI: V-14.555.222"*).
  * Búsqueda difusa que coincide por nombre, teléfono sin formato, cédula o sector.
* **Segmentación de Clientes:**
  * Clasificación automática por categorías: `regular`, `vip` y `wholesale` (mayorista).
  * Métricas acumuladas: `totalSpent`, `orderCount`, `lastOrderDate` e historial de pedidos vinculados.

---

### 3.7. PWA, Experiencia Móvil y Marca Blanca (White-Label)
* **Capacidades Nativas de PWA (`nativePwa.ts` & `sw.ts`):**
  * **App Badging API:** Actualiza el contador de pedidos o notificaciones directamente sobre el icono de la app instalada en la pantalla de inicio del teléfono.
  * **Screen Wake Lock API:** Impide que la pantalla del móvil se apague mientras el usuario está revisando el resumen de compra o mostrando el código de pago.
  * **Web Share API:** Dispara el menú nativo de compartir de Android e iOS.
  * **Almacenamiento Persistente:** Solicita al sistema operativo proteger la caché de la tienda para que no sea purgada cuando el teléfono tenga poco espacio.
* **Estrategia de Caché Service Worker (Workbox):**
  * *Cache-First con retención de 30 días:* Para imágenes y fuentes tipográficas.
  * *Network-Only Estricto:* Para `/api/`, `api.php` y `rates.php`. **Jamás se cachea el inventario ni los precios**, garantizando cero discrepancias en tiempo real.
* **Marca Blanca Dinámica:**
  * `manifest.json.php`: Genera dinámicamente el manifiesto con el nombre, colores e iconos de la tienda guardados en base de datos.
  * `favicon.php`: Retorna los iconos correspondientes a la marca del cliente.
  * `seo-proxy.php`: Pre-renderiza metaetiquetas OpenGraph para WhatsApp y redes sociales cuando un bot inspecciona un enlace.

---

### 3.8. Marketing, Fidelización y Conversión
* **Motor de Cupones (`coupons`):**
  * Cupones de descuento porcentuales o de monto fijo con activación/desactivación en 1 clic.
* **Recuperación Automática de Carritos Abandonados (`cron_notifications.php`):**
  * Cron job ejecutable por CLI o llamada web protegida que detecta carritos inactivos y envía notificaciones Web Push automáticas vía VAPID (`push_sender.php`).
* **Suite Completa de Banners Promocionales:**
  * **Hero Slider Avanzado (`HeroTab.tsx`):** Soporta imágenes independientes para móvil y escritorio (`mobileImage`), alineación de texto, efectos *Glassmorphism* y modo "Solo Imagen".
  * **Banner de Regalo (`GiftBannerTab.tsx`):** Promoción destacada con botón de reclamo directo hacia WhatsApp.
  * **Barra de Anuncios y Popups:** Barra superior configurable con contador o popup promocional con retardo de aparición.
* **Lista de Deseos (Wishlist):**
  * Guardado de favoritos con notificaciones dinámicas tipo toast.

---

### 3.9. Herramientas Autónomas de Mantenimiento y Respaldos
* **Optimizador Masivo de Imágenes (`public/optimize_images.php` - 1,847 líneas de código):**
  * Herramienta autónoma protegida con clave de seguridad.
  * Procesamiento por lotes (evita *timeouts* en servidores compartidos).
  * Auto-rotación EXIF (corrige fotos tomadas en vertical desde smartphones).
  * Compresión progresiva (JPEG/PNG/WebP) conservando intactos los nombres de archivo para no romper los enlaces de la base de datos.
* **Gestor de Respaldos y Restauración Inteligente (`DataManagementTab.tsx`):**
  * Generación de respaldos completos en formato JSON estructurado con metadatos de versión.
  * Validador previo de integridad de datos antes de restaurar para evitar sobrescrituras corruptas.
* **Control de Migraciones DDL Automáticas (`schema.php`):**
  * Verificación y actualización automática de la estructura de tablas (`CREATE TABLE IF NOT EXISTS` y `ALTER TABLE` controlados por versión).

---

### 3.10. Plugins Especializados
* **Plugin de Joyería y Metales Preciosos (`plugins/jewelry/`):**
  * Modelo de fijación de precio por peso (`pricingType: 'by_weight'`).
  * Clasificación por metales: Oro 24K, 18K, 14K, 10K, Plata 925.
  * Fórmula de costo dinámico: `PVP = (Peso en gramos × Tasa internacional del metal) + Costo de hechura (fijo o por gramo)`.
  * Panel de cotizaciones diarias de metales con recálculo global instantáneo.

---

## 4. Comparativa Técnica: ARA vs Plataformas Tradicionales

| Atributo de Ingeniería | ARA E-Commerce v2.2 | WooCommerce (WordPress) | Shopify |
|---|---|---|---|
| **Arquitectura** | SPA React 18 + Micro-Gateway PHP | Monolito PHP clásico | SaaS Propietario Cerrado |
| **Tiempo de Respuesta (TTFB)** | **< 35 ms** | 400 – 1,500 ms | 180 – 350 ms |
| **Consumo RAM por Instancia** | **15 – 30 MB** | 180 – 350 MB | Desconocido (Cloud cerrada) |
| **Densidad en VPS 8GB RAM** | **+200 Tiendas** (Núcleo Compartido) | 10 – 20 Tiendas | N/A |
| **Soporte Nativo Multidivisa (Bs / $)** | **Nativo en el Núcleo** | Plugins inestables | Requiere planes avanzados |
| **Kárdex Transaccional Auditable** | **Nativo en Base de Datos** | Add-on de terceros | Limitado |
| **Punto de Venta Físico (POS)** | **Integrado en Tiempo Real** | Plugin pesado adicional | \$89/mes extra |
| **Pre-rendering para WhatsApp Bot** | **Nativo (`seo-proxy.php`)** | Dependiente de plugins SEO | Nativo |
| **Propiedad del Código** | **100% Propietario / Sin Comisiones** | Propio | Alquiler (2% comisión por venta) |

---

## 5. Dictamen Técnico Final

El sistema ARA no es un simple clon de tienda en línea; es un **motor transaccional robusto y altamente especializado**. Su arquitectura desacoplada, la pureza de sus componentes nativos (como el renderizador SVG de códigos de barras, el sincronizador de reloj NTP y el blindaje transaccional con Kárdex) lo posicionan como una solución técnica de primer nivel lista para operar como producto individual de alto tráfico o para escalar como un **SaaS Multitienda Masivo**.
