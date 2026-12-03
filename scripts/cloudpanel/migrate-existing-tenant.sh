#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# ARA E-COMMERCE — MIGRACIÓN DE TIENDA EXISTENTE AL MODELO HÍBRIDO (SYMLINK + ACL)
# ==============================================================================
# Wrapper de compatibilidad sobre link-tenant.sh que mantiene los archivos reales
# dentro de /home/<site_user>/htdocs/<dominio>/ (visibles en File Manager de
# CloudPanel) sin duplicar uploads/ ni copiar imágenes.
#
# Uso:
#   sudo bash migrate-existing-tenant.sh <dominio> <ruta_htdocs_actual> [db_name] [db_user] [db_pass] [db_host] [--apply-vhost]
# ==============================================================================

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

RAW_DOMAIN="${1:-}"
OLD_HTDOCS="${2:-}"

if [ -z "$RAW_DOMAIN" ] || [ -z "$OLD_HTDOCS" ]; then
    echo "Uso: sudo bash $0 <dominio.com> <ruta_htdocs_actual> [db_name] [db_user] [db_pass] [db_host] [--apply-vhost]"
    exit 1
fi

if [ ! -d "$OLD_HTDOCS" ]; then
    echo "[ERROR] No existe el directorio origen: ${OLD_HTDOCS}"
    exit 1
fi

# Inferir site_user a partir de la ruta /home/<site_user>/htdocs/...
SITE_USER="$(echo "$OLD_HTDOCS" | sed -nE 's#^/home/([^/]+)/htdocs/.*#\1#p')"
if [ -z "$SITE_USER" ]; then
    SITE_USER="$(stat -c '%U' "$OLD_HTDOCS")"
fi

shift 2
exec bash "${SCRIPT_DIR}/link-tenant.sh" "$RAW_DOMAIN" "$SITE_USER" "$@"
