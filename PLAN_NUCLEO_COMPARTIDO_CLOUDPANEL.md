# Plan de Implementación: Núcleo Compartido en CloudPanel (Opción A)
## Arquitectura Multitienda con 1 Sitio Maestro, 1 Pool PHP-FPM y Despliegue Zero-Downtime

---

## 1. Arquitectura Implementada (Opción A)

Con esta arquitectura ya integrada en el repositorio:
* **Un solo código fuente (Frontend React compilado + Backend PHP)** vive en `/home/ara-core/core/current` (symlink a `/home/ara-core/core/releases/<timestamp>`).
* **Un solo pool PHP-FPM** (`ara-core`) ejecuta todas las tiendas, compartiendo **un único OPcache en RAM** y evitando conflictos de `open_basedir` o permisos Linux entre usuarios de CloudPanel.
* **Cada cliente está completamente aislado en sus datos y archivos:**
  * Su propia base de datos MySQL (`config.php` mínimo que solo retorna credenciales).
  * Sus propias imágenes (`uploads/`), capturas PWA (`screenshots/`), icono (`icon.png`), caché (`cache/`) y bloqueo de migración (`.schema_version`) en `/home/ara-core/tenants/<dominio>/`.
  * Su propio sitio en CloudPanel para gestionar SSL Let's Encrypt automático y logs Nginx por dominio.

```mermaid
flowchart TD
    subgraph CORE["📦 /home/ara-core/core/current (NÚCLEO COMPARTIDO)"]
        FE["index.html + assets/ + sw.js (Vite Build)"]
        API["api.php · seo-proxy.php · sitemap.php · favicon.php · manifest.json.php"]
        LIB["lib/ (tenant.php, helpers.php, schema.php, auth.php, inventory.php, write.php)"]
        CLI["cli/run_all_tenants.php"]
    end

    subgraph T1["🏪 /home/ara-core/tenants/tienda1.com"]
        C1["config.php (DB cliente 1) · .schema_version"]
        U1["uploads/ · screenshots/ · icon.png · cache/"]
    end

    subgraph T2["🏪 /home/ara-core/tenants/tienda2.com"]
        C2["config.php (DB cliente 2) · .schema_version"]
        U2["uploads/ · screenshots/ · icon.png · cache/"]
    end

    CORE -->|"fastcgi_param ARA_TENANT_DIR + pool PHP-FPM único"| T1
    CORE -->|"fastcgi_param ARA_TENANT_DIR + pool PHP-FPM único"| T2
```

---

## 2. Modelo Híbrido Definitivo (Symlink + ACL) en CloudPanel

Para mantener los archivos de cada tienda visibles directamente en su propio **Sites → `<cliente>` → File Manager** (sin duplicar espacio en disco para `uploads/`):
* Los archivos reales del cliente (`config.php`, `uploads/`, `screenshots/`, `icon.png`, `cache/`, `.schema_version`) permanecen dentro de **`/home/<cliente>/htdocs/<dominio>/`**.
* En **`/home/ara-core/tenants/<dominio>`** existe un **symlink** hacia `/home/<cliente>/htdocs/<dominio>` con permisos ACL (`setfacl`) para que el pool único `ara-core` pueda leer y escribir en esa carpeta.
* En **`/home/ara-core/core/current`** vive el único código fuente compartido (React compilado + PHP).

```text
/home/
├── ara-core/
│   ├── core/
│   │   ├── releases/20261127_113218/
│   │   └── current -> releases/20261127_113218
│   └── tenants/
│       └── lypply.com -> /home/lypply/htdocs/lypply.com   (symlink + ACL)
└── lypply/
    └── htdocs/lypply.com/             ← Visible en Sites -> lypply.com -> File Manager
        ├── config.php                 ← Solo array de credenciales DB
        ├── .schema_version            ← Control de migraciones DDL de esta tienda
        ├── icon.png
        ├── uploads/
        ├── screenshots/
        └── cache/{seo,sitemaps,favicons}/
```

---

## 3. Archivos Creados y Adaptados en el Repositorio

### Backend PHP Multi-Tenant (`public/`)
* [tenant.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/tenant.php): Resuelve `TENANT_ROOT` desde `ARA_TENANT_DIR` (o hace fallback local a `public/`), carga `config.php` del cliente en formato array (o legado) y expone `getDBConnection()`.
* [helpers.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/helpers.php): Contiene `araInitApiRuntime()`, `jsonResponse()`, `safeJsonDecode()`, `safeJsonEncode()`, `generateUniqueId()` y los mappers (`mapProduct`, `mapOrder`, `mapCustomer`, `mapCoupon`).
* [config.example.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/config.example.php): Plantilla ligera que retorna un array asociativo de credenciales MySQL.
* [schema.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/schema.php): Define `ARA_SCHEMA_VERSION` (`14`) y `ensureTenantSchemaMigrated()` usando `TENANT_SCHEMA_LOCK` aislado por tienda.
* [api.php](file:///c:/Users/pc/Documents/WORK/ARA/public/api.php): Aísla rate limiter por dominio+IP, carga `tenant.php`, y guarda `uploads/`, `screenshots/` e `icon.png` dentro de `TENANT_ROOT`.
* [write.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/write.php): Desactiva la sobrescritura de `manifest.json` físico cuando `ARA_IS_SHARED_CORE` está activo (se sirve dinámico vía `manifest.json.php`).
* Scripts auxiliares adaptados: [seo-proxy.php](file:///c:/Users/pc/Documents/WORK/ARA/public/seo-proxy.php), [favicon.php](file:///c:/Users/pc/Documents/WORK/ARA/public/favicon.php), [manifest.json.php](file:///c:/Users/pc/Documents/WORK/ARA/public/manifest.json.php), [sitemap.php](file:///c:/Users/pc/Documents/WORK/ARA/public/sitemap.php), [optimize_images.php](file:///c:/Users/pc/Documents/WORK/ARA/public/optimize_images.php), [rates.php](file:///c:/Users/pc/Documents/WORK/ARA/public/rates.php) (caché compartido en `/tmp`), [cron_notifications.php](file:///c:/Users/pc/Documents/WORK/ARA/public/cron_notifications.php) y [sanitize_data.php](file:///c:/Users/pc/Documents/WORK/ARA/public/lib/sanitize_data.php).
* [run_all_tenants.php](file:///c:/Users/pc/Documents/WORK/ARA/public/cli/run_all_tenants.php): Orquestador CLI para ejecutar `--task=status`, `--task=migrate` o `--task=cron` en todas las tiendas con procesos aislados.

### Infraestructura CloudPanel (`nginx/` y `scripts/cloudpanel/`)
* [cloudpanel-tenant.conf](file:///c:/Users/pc/Documents/WORK/ARA/nginx/cloudpanel-tenant.conf): Plantilla Vhost Nginx para sitios cliente (mapea `/uploads/`, `/screenshots/`, `/icon.png` y `.well-known/assetlinks.json` al tenant, respeta `.well-known/acme-challenge/` para SSL, y envía PHP al pool de `ara-core`).
* [setup-core.sh](file:///c:/Users/pc/Documents/WORK/ARA/scripts/cloudpanel/setup-core.sh): Prepara directorios en `/home/ara-core/` e indica la línea de cron maestro.
* [deploy-core.sh](file:///c:/Users/pc/Documents/WORK/ARA/scripts/cloudpanel/deploy-core.sh): Despliega `dist/` en una release con symlink atómico, recarga PHP-FPM, migra todas las BD y soporta `--rollback`.
* [create-tenant.sh](file:///c:/Users/pc/Documents/WORK/ARA/scripts/cloudpanel/create-tenant.sh): Crea BD MySQL, usuario, directorios y `config.php` de una tienda nueva.
* [link-tenant.sh](file:///c:/Users/pc/Documents/WORK/ARA/scripts/cloudpanel/link-tenant.sh): Enlaza cualquier sitio de CloudPanel (`/home/<usuario>/htdocs/<dominio>`) al núcleo vía symlink + `setfacl`, genera `config.php`, migra su esquema y opcionalmente aplica el Vhost (`--apply-vhost`).
* [migrate-existing-tenant.sh](file:///c:/Users/pc/Documents/WORK/ARA/scripts/cloudpanel/migrate-existing-tenant.sh): Wrapper sobre `link-tenant.sh` para migrar tiendas existentes sin duplicar `uploads/`.

---

## 4. Guía Paso a Paso en CloudPanel

### Paso 1: Crear el Sitio Maestro en CloudPanel (una sola vez)
1. En CloudPanel ve a **Sites -> Add Site -> Create a PHP Site**.
2. Usa un subdominio interno (ej. `core.tudominio.com`), **Site User:** `ara-core`, **PHP Version:** `8.2`.
3. Abre **Sites -> `core.tudominio.com` -> Pestaña Vhost** y anota el puerto de `fastcgi_pass 127.0.0.1:XXXXX;` (por ejemplo `17001`).
4. Conéctate por SSH como `root` y ejecuta:
   ```bash
   sudo bash setup-core.sh
   ```
5. Configura el cron maestro en `/etc/cron.d/ara-core` (una sola línea para todas tus tiendas):
   ```cron
   0 * * * * ara-core /usr/bin/php /home/ara-core/core/current/cli/run_all_tenants.php --task=cron >> /home/ara-core/logs/cron.log 2>&1
   ```

### Paso 2: Subir el Primer Build del Núcleo
En tu PC compilas:
```bash
npm run build
rsync -avz --delete dist/ root@TU_VPS:/tmp/ara-dist/
```
En el VPS despliegas la primera release:
```bash
sudo bash deploy-core.sh /tmp/ara-dist
```

### Paso 3: Crear la Plantilla Vhost en CloudPanel
1. Copia el contenido de [cloudpanel-tenant.conf](file:///c:/Users/pc/Documents/WORK/ARA/nginx/cloudpanel-tenant.conf).
2. Reemplaza `17001` por el puerto PHP-FPM real del sitio maestro `ara-core` anotado en el Paso 1.
3. En CloudPanel (Admin Area -> Vhost Templates), guarda esta plantilla con el nombre `ARA Multitienda` para reutilizarla en cada cliente nuevo.

### Paso 4: Dar de Alta un Cliente Nuevo (o Migrar uno Existente)
* **Cliente nuevo:**
  ```bash
  sudo bash create-tenant.sh mitienda.com
  ```
* **Cliente existente en el mismo VPS:**
  ```bash
  sudo bash migrate-existing-tenant.sh tiendaactual.com /home/usuario-viejo/htdocs/tiendaactual.com DB_NAME DB_USER DB_PASS
  ```
* Luego en CloudPanel:
  1. Crea (o abre) el sitio del dominio del cliente.
  2. En la pestaña **Vhost**, aplica la plantilla `ARA Multitienda` y guarda.
  3. En la pestaña **SSL/TLS**, emite el certificado Let's Encrypt normalmente.

---

## 5. Cómo Actualizar Todas tus Tiendas en 10 Segundos

Cada vez que saques una nueva versión de ARA:
```bash
# 1. En tu PC: compilar y subir el build al directorio temporal de staging
npm run build
rsync -avz --delete dist/ root@TU_VPS:/tmp/ara-dist/

# 2. En el VPS: activar nueva release, limpiar OPcache y migrar todas las BD
ssh root@TU_VPS "sudo bash /ruta/scripts/cloudpanel/deploy-core.sh /tmp/ara-dist"
```

Si necesitas revertir inmediatamente a la versión anterior:
```bash
ssh root@TU_VPS "sudo bash /ruta/scripts/cloudpanel/deploy-core.sh --rollback"
```

Para auditar el estado de conexión y versión de esquema de todas las tiendas en cualquier momento:
```bash
sudo -u ara-core php /home/ara-core/core/current/cli/run_all_tenants.php --task=status
```
