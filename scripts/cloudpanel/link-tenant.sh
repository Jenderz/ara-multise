#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# ARA E-COMMERCE — ENLACE DE TIENDA EN MODELO HÍBRIDO (SYMLINK + ACL)
# ==============================================================================
# Mantiene todos los archivos propios del cliente (config.php, uploads/, icon.png,
# screenshots/, cache/) dentro de su propio sitio en CloudPanel:
#   /home/<site_user>/htdocs/<dominio>/
# y crea el symlink en el núcleo compartido:
#   /home/ara-core/tenants/<dominio> -> /home/<site_user>/htdocs/<dominio>
# otorgando permisos ACL (setfacl) al usuario ara-core.
#
# Uso:
#   sudo bash link-tenant.sh <dominio> <site_user> [db_name] [db_user] [db_pass] [db_host] [--apply-vhost]
#
# Ejemplos:
#   sudo bash link-tenant.sh lypply.com lypply
#   sudo bash link-tenant.sh zavalaparts.com zavala --apply-vhost
#   sudo bash link-tenant.sh mitienda.com mitienda db_name db_user 'db_pass' localhost --apply-vhost
# ==============================================================================

CORE_USER="${CORE_USER:-ara-core}"
BASE_DIR="/home/${CORE_USER}"
TENANTS_DIR="${BASE_DIR}/tenants"
CURRENT_LINK="${BASE_DIR}/core/current"
PHP_BIN="${PHP_BIN:-/usr/bin/php8.3}"
TPL_FILE="/opt/ara-scripts/ara-multitienda.tpl"

APPLY_VHOST=0
ARGS=()
for arg in "$@"; do
    if [ "$arg" = "--apply-vhost" ]; then
        APPLY_VHOST=1
    else
        ARGS+=("$arg")
    fi
done

RAW_DOMAIN="${ARGS[0]:-}"
SITE_USER="${ARGS[1]:-}"
DB_NAME="${ARGS[2]:-}"
DB_USER="${ARGS[3]:-}"
DB_PASS="${ARGS[4]:-}"
DB_HOST="${ARGS[5]:-}"

if [ "$(id -u)" -ne 0 ]; then
    echo "[ERROR] Este script debe ejecutarse como root (sudo)."
    exit 1
fi

if [ -z "$RAW_DOMAIN" ] || [ -z "$SITE_USER" ]; then
    echo "Uso: sudo bash $0 <dominio> <site_user> [db_name] [db_user] [db_pass] [db_host] [--apply-vhost]"
    exit 1
fi

if ! command -v setfacl >/dev/null 2>&1; then
    echo "[ERROR] 'setfacl' no está instalado. Ejecuta primero: apt-get update && apt-get install -y acl"
    exit 1
fi

DOMAIN="$(echo "$RAW_DOMAIN" | tr '[:upper:]' '[:lower:]' | sed -E 's/^www\.//; s/[^a-z0-9.-]//g')"
HTDOCS_DIR="/home/${SITE_USER}/htdocs/${DOMAIN}"

if [ ! -d "$HTDOCS_DIR" ]; then
    echo "[ERROR] No existe el directorio del sitio en CloudPanel: ${HTDOCS_DIR}"
    exit 1
fi

if ! id "$SITE_USER" >/dev/null 2>&1; then
    echo "[ERROR] El usuario '${SITE_USER}' no existe en el sistema."
    exit 1
fi

echo "==> Configurando tienda híbrida '${DOMAIN}' en ${HTDOCS_DIR}..."

mkdir -p \
    "${HTDOCS_DIR}/uploads" \
    "${HTDOCS_DIR}/screenshots" \
    "${HTDOCS_DIR}/cache/seo" \
    "${HTDOCS_DIR}/cache/sitemaps" \
    "${HTDOCS_DIR}/cache/favicons" \
    "${HTDOCS_DIR}/.well-known"

# Resolver o escribir config.php en la carpeta del cliente (usando var_export seguro ante caracteres especiales)
TARGET_CFG="${HTDOCS_DIR}/config.php"
write_safe_config() {
    "${PHP_BIN}" -r '
        $cfg = [
            "host"           => $argv[2] ?: "127.0.0.1",
            "db"             => $argv[3],
            "user"           => $argv[4],
            "pass"           => $argv[5],
            "charset"        => "utf8mb4",
            "timezone"       => "America/Caracas",
            "mysql_timezone" => "-04:00",
        ];
        file_put_contents($argv[1], "<?php\n\nreturn " . var_export($cfg, true) . ";\n");
    ' "$1" "$2" "$3" "$4" "$5"
}

if [ -n "$DB_NAME" ] && [ -n "$DB_USER" ]; then
    write_safe_config "$TARGET_CFG" "${DB_HOST:-127.0.0.1}" "$DB_NAME" "$DB_USER" "$DB_PASS"
elif [ ! -f "$TARGET_CFG" ]; then
    # Intentar extraer credenciales de lib/config.php o lib/config.example.php existente
    LEGACY_CFG=""
    if [ -f "${HTDOCS_DIR}/lib/config.php" ]; then
        LEGACY_CFG="${HTDOCS_DIR}/lib/config.php"
    elif [ -f "${HTDOCS_DIR}/lib/config.example.php" ]; then
        LEGACY_CFG="${HTDOCS_DIR}/lib/config.example.php"
    fi

    if [ -n "$LEGACY_CFG" ]; then
        if "${PHP_BIN}" -r '
            $src = file_get_contents($argv[1]);
            preg_match("/\\\$host\s*=\s*[\x27\"]([^\x27\"]*)[\x27\"]/", $src, $mh);
            preg_match("/\\\$db\s*=\s*[\x27\"]([^\x27\"]*)[\x27\"]/", $src, $md);
            preg_match("/\\\$user\s*=\s*[\x27\"]([^\x27\"]*)[\x27\"]/", $src, $mu);
            preg_match("/\\\$pass\s*=\s*[\x27\"]([^\x27\"]*)[\x27\"]/", $src, $mp);
            $db = $md[1] ?? "";
            $u  = $mu[1] ?? "";
            if ($db === "" || $db === "nombre_de_tu_base_datos" || $u === "") exit(1);
            $cfg = [
                "host"           => ($mh[1] ?? "") ?: "localhost",
                "db"             => $db,
                "user"           => $u,
                "pass"           => $mp[1] ?? "",
                "charset"        => "utf8mb4",
                "timezone"       => "America/Caracas",
                "mysql_timezone" => "-04:00",
            ];
            file_put_contents($argv[2], "<?php\n\nreturn " . var_export($cfg, true) . ";\n");
        ' "$LEGACY_CFG" "$TARGET_CFG"; then
            echo "==> config.php generado automáticamente desde ${LEGACY_CFG}."
        else
            echo "[ERROR] No se pudieron extraer credenciales válidas de ${LEGACY_CFG}. Pasa db_name, db_user y db_pass por parámetro."
            exit 1
        fi
    else
        echo "[ERROR] No existe ${TARGET_CFG} ni configuración heredada. Pasa db_name, db_user y db_pass por parámetro."
        exit 1
    fi
fi

chown "${SITE_USER}:${SITE_USER}" "$TARGET_CFG"
chmod 640 "$TARGET_CFG"

# Aplicar ACL para que ara-core pueda atravesar /home/<site_user>/htdocs y leer/escribir dentro de <dominio>
echo "==> Aplicando permisos ACL para ${CORE_USER} y ${SITE_USER}..."
setfacl -m "u:${CORE_USER}:x" "/home/${SITE_USER}" "/home/${SITE_USER}/htdocs"
setfacl -R -m "u:${CORE_USER}:rwX" "$HTDOCS_DIR"
setfacl -R -d -m "u:${CORE_USER}:rwX" "$HTDOCS_DIR"
setfacl -R -d -m "u:${SITE_USER}:rwX" "$HTDOCS_DIR"

# Crear symlink en /home/ara-core/tenants/<dominio>
mkdir -p "$TENANTS_DIR"
LINK_PATH="${TENANTS_DIR}/${DOMAIN}"
if [ -L "$LINK_PATH" ] || [ -e "$LINK_PATH" ]; then
    rm -rf "$LINK_PATH"
fi
ln -s "$HTDOCS_DIR" "$LINK_PATH"
chown -h "${CORE_USER}:${CORE_USER}" "$LINK_PATH"

echo "==> Symlink activo: ${LINK_PATH} -> ${HTDOCS_DIR}"

if [ -f "${CURRENT_LINK}/cli/run_all_tenants.php" ]; then
    echo "==> Verificando conexión BD y migrando esquema..."
    su -s /bin/bash "$CORE_USER" -c "${PHP_BIN} ${CURRENT_LINK}/cli/run_all_tenants.php --task=migrate --tenants-dir=${TENANTS_DIR} --only=${DOMAIN}"
    su -s /bin/bash "$CORE_USER" -c "${PHP_BIN} ${CURRENT_LINK}/cli/run_all_tenants.php --task=status --tenants-dir=${TENANTS_DIR} --only=${DOMAIN}"
fi

if [ "$APPLY_VHOST" -eq 1 ]; then
    VHOST_FILE="/etc/nginx/sites-enabled/${DOMAIN}.conf"
    if [ ! -f "$TPL_FILE" ]; then
        echo "[ERROR] No existe la plantilla ${TPL_FILE}."
        exit 1
    fi

    mkdir -p /root/backups-ara
    if [ -f "$VHOST_FILE" ]; then
        cp -a "$VHOST_FILE" "/root/backups-ara/${DOMAIN}.conf.bak"
    fi
    cp -a /home/clp/htdocs/app/data/db.sq3 "/root/backups-ara/db.sq3.$(date +%Y%m%d_%H%M%S).bak"

    SERVER_NAME_LINE="server_name ${DOMAIN} www.${DOMAIN};"
    if [ -f "$VHOST_FILE" ]; then
        EXISTING_SN="$(grep -E '^\s*server_name\s+' "$VHOST_FILE" | head -n 1 | sed -E 's/^[[:space:]]+//; s/[[:space:]]+$//')"
        if [ -n "$EXISTING_SN" ]; then
            SERVER_NAME_LINE="$EXISTING_SN"
        fi
    fi

    "${PHP_BIN}" -r '
        $tpl = file_get_contents($argv[1]);
        $rendered = str_replace([
            "{{server_name}}",
            "{{ssl_certificate_key}}",
            "{{ssl_certificate}}",
            "{{root}}",
            "{{nginx_access_log}}",
            "{{nginx_error_log}}",
            "{{basic_auth}}"
        ], [
            $argv[3],
            "ssl_certificate_key /etc/nginx/ssl-certificates/" . $argv[2] . ".key;",
            "ssl_certificate /etc/nginx/ssl-certificates/" . $argv[2] . ".crt;",
            "root " . $argv[4] . ";",
            "access_log /home/" . $argv[5] . "/logs/nginx/access.log main;",
            "error_log /home/" . $argv[5] . "/logs/nginx/error.log;",
            ""
        ], $tpl);
        file_put_contents($argv[6], $rendered);
    ' "$TPL_FILE" "$DOMAIN" "$SERVER_NAME_LINE" "$HTDOCS_DIR" "$SITE_USER" "$VHOST_FILE"

    if ! nginx -t; then
        echo "[ERROR] nginx -t falló; restaurando Vhost anterior..."
        if [ -f "/root/backups-ara/${DOMAIN}.conf.bak" ]; then
            cp -a "/root/backups-ara/${DOMAIN}.conf.bak" "$VHOST_FILE"
        fi
        exit 1
    fi
    systemctl reload nginx

    # Sincronizar vhost_template en CloudPanel SQLite
    "${PHP_BIN}" -r '
        $tpl = file_get_contents($argv[1]);
        $db = new PDO("sqlite:/home/clp/htdocs/app/data/db.sq3");
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $stmt = $db->prepare("UPDATE site SET vhost_template = :vt, updated_at = datetime(\"now\") WHERE domain_name = :dom");
        $stmt->execute([":vt" => $tpl, ":dom" => $argv[2]]);
        echo "CloudPanel db.sq3 filas actualizadas: " . $stmt->rowCount() . "\n";
    ' "$TPL_FILE" "$DOMAIN"

    if [ -f "/etc/cron.d/${SITE_USER}" ]; then
        mv "/etc/cron.d/${SITE_USER}" "/root/backups-ara/cron-${SITE_USER}.bak"
        echo "==> Cron individual /etc/cron.d/${SITE_USER} respaldado y retirado (ahora lo gestiona /etc/cron.d/ara-core)."
    fi
fi

echo "[OK] Tienda '${DOMAIN}' enlazada en modelo híbrido."
