#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# ARA E-COMMERCE — APROVISIONAMIENTO DE NUEVA TIENDA (OPCIÓN A)
# ==============================================================================
# Crea la base de datos, usuario MySQL, carpetas aisladas del tenant, config.php
# mínimo y ejecuta la migración inicial del esquema.
#
# Uso:
#   sudo bash create-tenant.sh mitienda.com
# ==============================================================================

CORE_USER="${CORE_USER:-ara-core}"
BASE_DIR="/home/${CORE_USER}"
TENANTS_DIR="${BASE_DIR}/tenants"
CURRENT_LINK="${BASE_DIR}/core/current"
PHP_BIN="${PHP_BIN:-/usr/bin/php8.3}"

RAW_DOMAIN="${1:-}"
if [ -z "$RAW_DOMAIN" ]; then
    echo "Uso: sudo bash $0 <dominio.com>"
    exit 1
fi

DOMAIN="$(echo "$RAW_DOMAIN" | tr '[:upper:]' '[:lower:]' | sed -E 's/^www\.//; s/[^a-z0-9.-]//g')"
if [ -z "$DOMAIN" ]; then
    echo "[ERROR] Dominio inválido."
    exit 1
fi

TENANT_DIR="${TENANTS_DIR}/${DOMAIN}"
if [ -f "${TENANT_DIR}/config.php" ]; then
    echo "[ERROR] La tienda ${DOMAIN} ya existe en ${TENANT_DIR}."
    exit 1
fi

# Generar nombres seguros para MySQL (máximo 32 chars para usuario MySQL)
SLUG="$(echo "$DOMAIN" | tr '.-' '_' | cut -c1-20)"
SUFFIX="$(openssl rand -hex 2)"
DB_NAME="ara_${SLUG}_${SUFFIX}"
DB_USER="usr_${SLUG}_${SUFFIX}"
DB_PASS="$(openssl rand -hex 16)"

echo "==> Aprovisionando tienda: ${DOMAIN}"
echo "==> Creando base de datos MySQL '${DB_NAME}'..."

MYSQL_CMD=(mysql)
if command -v clpctl >/dev/null 2>&1; then
    MASTER_CREDS="$(clpctl db:show:master-credentials 2>/dev/null || true)"
    MYSQL_ROOT_USER="$(echo "$MASTER_CREDS" | awk -F':' '/User/ {gsub(/^[ \t]+|[ \t]+$/, "", $2); print $2; exit}')"
    MYSQL_ROOT_PASS="$(echo "$MASTER_CREDS" | awk -F':' '/Password/ {sub(/^[^:]*:[ \t]*/, ""); gsub(/[ \t\r]+$/, ""); print; exit}')"
    if [ -n "${MYSQL_ROOT_USER:-}" ] && [ -n "${MYSQL_ROOT_PASS:-}" ]; then
        MYSQL_CMD=(mysql -u"${MYSQL_ROOT_USER}" -p"${MYSQL_ROOT_PASS}")
    fi
fi

"${MYSQL_CMD[@]}" -e "
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
FLUSH PRIVILEGES;
"

echo "==> Creando estructura aislada en ${TENANT_DIR}..."
mkdir -p \
    "${TENANT_DIR}/uploads" \
    "${TENANT_DIR}/screenshots" \
    "${TENANT_DIR}/cache/seo" \
    "${TENANT_DIR}/cache/sitemaps" \
    "${TENANT_DIR}/cache/favicons" \
    "${TENANT_DIR}/.well-known"

cat > "${TENANT_DIR}/config.php" << EOF
<?php

return [
    'host'           => '127.0.0.1',
    'db'             => '${DB_NAME}',
    'user'           => '${DB_USER}',
    'pass'           => '${DB_PASS}',
    'charset'        => 'utf8mb4',
    'timezone'       => 'America/Caracas',
    'mysql_timezone' => '-04:00',
];
EOF

chown -R "${CORE_USER}:${CORE_USER}" "$TENANT_DIR"
find "$TENANT_DIR" -type d -exec chmod 755 {} \;
chmod 640 "${TENANT_DIR}/config.php"

if [ -f "${CURRENT_LINK}/cli/run_all_tenants.php" ]; then
    echo "==> Ejecutando migración inicial de base de datos..."
    su -s /bin/bash "$CORE_USER" -c "${PHP_BIN} ${CURRENT_LINK}/cli/run_all_tenants.php --task=migrate --tenants-dir=${TENANTS_DIR} --only=${DOMAIN}"
else
    echo "[AVISO] El núcleo aún no está desplegado en ${CURRENT_LINK}; la BD se migrará al desplegar."
fi

echo ""
echo "[OK] Tienda '${DOMAIN}' aprovisionada con éxito."
echo "     - Directorio : ${TENANT_DIR}"
echo "     - Base Datos : ${DB_NAME}"
echo "     - Usuario DB : ${DB_USER}"
echo ""
echo "==> Últimos 2 pasos en el panel web de CloudPanel:"
echo "    1. Ve a Sites -> Add Site -> Create a PHP Site para '${DOMAIN}' (o agrega '${DOMAIN}' al Vhost)."
echo "    2. En la pestaña 'Vhost' del sitio, pega la plantilla 'nginx/cloudpanel-tenant.conf'"
echo "       (con el puerto PHP-FPM real de ara-core) y emite el SSL Let's Encrypt."
