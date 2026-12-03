#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# ARA E-COMMERCE — CONFIGURACIÓN INICIAL DEL NÚCLEO COMPARTIDO (CLOUDPANEL OPCIÓN A)
# ==============================================================================
# Ejecutar UNA sola vez como root después de crear el sitio maestro "ara-core"
# en CloudPanel (Site User: ara-core).
#
# Uso:
#   sudo bash setup-core.sh
# ==============================================================================

CORE_USER="${CORE_USER:-ara-core}"
BASE_DIR="/home/${CORE_USER}"
RELEASES_DIR="${BASE_DIR}/core/releases"
TENANTS_DIR="${BASE_DIR}/tenants"
LOGS_DIR="${BASE_DIR}/logs"
PHP_BIN="${PHP_BIN:-/usr/bin/php8.3}"

if [ "$(id -u)" -ne 0 ]; then
    echo "[ERROR] Este script debe ejecutarse como root (sudo)."
    exit 1
fi

if ! id "$CORE_USER" >/dev/null 2>&1; then
    echo "[ERROR] El usuario '${CORE_USER}' no existe en el sistema."
    echo "        Primero crea el sitio maestro en CloudPanel con Site User '${CORE_USER}'."
    exit 1
fi

echo "==> Preparando estructura de núcleo compartido en ${BASE_DIR}..."
mkdir -p "$RELEASES_DIR" "$TENANTS_DIR" "$LOGS_DIR"

chown -R "${CORE_USER}:${CORE_USER}" "${BASE_DIR}/core" "${TENANTS_DIR}" "${LOGS_DIR}"
chmod 750 "$BASE_DIR"
chmod 755 "${BASE_DIR}/core" "$RELEASES_DIR" "$TENANTS_DIR" "$LOGS_DIR"

echo ""
echo "[OK] Estructura base lista:"
echo "  - Releases del núcleo : ${RELEASES_DIR}"
echo "  - Datos de clientes   : ${TENANTS_DIR}"
echo "  - Logs de cron        : ${LOGS_DIR}"
echo ""
echo "==> Cron maestro sugerido (1 solo cron para todas las tiendas):"
echo "    Crea /etc/cron.d/ara-core con el siguiente contenido:"
echo ""
echo "0 * * * * ${CORE_USER} ${PHP_BIN} ${BASE_DIR}/core/current/cli/run_all_tenants.php --task=cron >> ${LOGS_DIR}/cron.log 2>&1"
echo ""
echo "==> Siguiente paso:"
echo "    Despliega tu primer build de dist/ usando deploy-core.sh."
