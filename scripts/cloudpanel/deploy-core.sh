#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# ARA E-COMMERCE — DESPLIEGUE ATÓMICO ZERO-DOWNTIME DEL NÚCLEO (OPCIÓN A)
# ==============================================================================
# Uso normal (desde una carpeta dist/ ya subida o local):
#   sudo bash deploy-core.sh /ruta/a/dist
#
# Rollback inmediato a la release anterior:
#   sudo bash deploy-core.sh --rollback
# ==============================================================================

CORE_USER="${CORE_USER:-ara-core}"
BASE_DIR="/home/${CORE_USER}"
CORE_DIR="${BASE_DIR}/core"
RELEASES_DIR="${CORE_DIR}/releases"
CURRENT_LINK="${CORE_DIR}/current"
TENANTS_DIR="${BASE_DIR}/tenants"
PHP_FPM_SERVICE="${PHP_FPM_SERVICE:-php8.3-fpm}"
PHP_BIN="${PHP_BIN:-/usr/bin/php8.3}"
KEEP_RELEASES="${KEEP_RELEASES:-5}"

if [ "$(id -u)" -ne 0 ]; then
    echo "[ERROR] Este script debe ejecutarse como root (sudo)."
    exit 1
fi

reload_php_fpm() {
    if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "${PHP_FPM_SERVICE}"; then
        echo "==> Recargando ${PHP_FPM_SERVICE} para limpiar OPcache..."
        systemctl reload "${PHP_FPM_SERVICE}"
    else
        echo "[AVISO] El servicio ${PHP_FPM_SERVICE} no está activo; recarga PHP-FPM manualmente si usas otra versión."
    fi
}

restart_crm_worker() {
    if command -v systemctl >/dev/null 2>&1 && systemctl is-active --quiet "ara-crm-worker"; then
        echo "==> Reiniciando worker CRM (ara-crm-worker)..."
        systemctl restart "ara-crm-worker" || true
    fi
}

if [ "${1:-}" = "--rollback" ]; then
    if [ ! -L "$CURRENT_LINK" ]; then
        echo "[ERROR] No existe symlink activo en ${CURRENT_LINK}."
        exit 1
    fi

    CURRENT_TARGET="$(readlink -f "$CURRENT_LINK")"
    mapfile -t RELEASES < <(find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d | sort)

    PREV_RELEASE=""
    for idx in "${!RELEASES[@]}"; do
        if [ "${RELEASES[$idx]}" = "$CURRENT_TARGET" ] && [ "$idx" -gt 0 ]; then
            PREV_RELEASE="${RELEASES[$((idx - 1))]}"
            break
        fi
    done

    if [ -z "$PREV_RELEASE" ]; then
        echo "[ERROR] No hay una release anterior disponible para hacer rollback."
        exit 1
    fi

    echo "==> Revirtiendo núcleo:"
    echo "    Actual   : ${CURRENT_TARGET}"
    echo "    Anterior : ${PREV_RELEASE}"
    ln -sfn "$PREV_RELEASE" "${CURRENT_LINK}.tmp"
    mv -Tf "${CURRENT_LINK}.tmp" "$CURRENT_LINK"
    chown -h "${CORE_USER}:${CORE_USER}" "$CURRENT_LINK"
    reload_php_fpm
    restart_crm_worker
    echo "[OK] Rollback completado en 1 segundo hacia: ${PREV_RELEASE}"
    exit 0
fi

SOURCE_DIR="${1:-}"
if [ -z "$SOURCE_DIR" ] || [ ! -d "$SOURCE_DIR" ]; then
    echo "Uso:"
    echo "  sudo bash $0 /ruta/al/build/dist"
    echo "  sudo bash $0 --rollback"
    exit 1
fi

if [ ! -f "${SOURCE_DIR}/api.php" ] || [ ! -f "${SOURCE_DIR}/index.html" ]; then
    echo "[ERROR] El directorio origen (${SOURCE_DIR}) no parece ser un build completo de ARA (faltan api.php o index.html)."
    exit 1
fi

TIMESTAMP="$(date +%Y%m%d_%H%M%S)"
NEW_RELEASE="${RELEASES_DIR}/${TIMESTAMP}"

echo "==> Creando nueva release: ${NEW_RELEASE}"
mkdir -p "$NEW_RELEASE"

rsync -a --delete \
    --exclude='uploads/' \
    --exclude='screenshots/' \
    --exclude='cache/' \
    --exclude='lib/config.php' \
    --exclude='.schema_version' \
    "${SOURCE_DIR%/}/" "${NEW_RELEASE}/"

# Completar metadatos de release (lib/release.json) con fecha de despliegue y releaseId
if [ -x "$PHP_BIN" ]; then
    "$PHP_BIN" -r '
        $relDir = $argv[1];
        $relId  = $argv[2];
        $file   = $relDir . "/lib/release.json";
        $meta   = is_file($file) ? (json_decode(@file_get_contents($file), true) ?: []) : [];
        if (!is_dir($relDir . "/lib")) @mkdir($relDir . "/lib", 0755, true);
        if (empty($meta["schemaVersion"]) && is_file($relDir . "/lib/schema.php")) {
            $sc = @file_get_contents($relDir . "/lib/schema.php");
            if ($sc && preg_match("/define\(\s*\x27ARA_SCHEMA_VERSION\x27\s*,\s*(\d+)\s*\)/", $sc, $m)) {
                $meta["schemaVersion"] = intval($m[1]);
            }
        }
        $meta["releaseId"]  = $relId;
        $meta["deployedAt"] = date("Y-m-d H:i:s");
        @file_put_contents($file, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    ' "$NEW_RELEASE" "$TIMESTAMP" || true
fi

chown -R "${CORE_USER}:${CORE_USER}" "$NEW_RELEASE"
find "$NEW_RELEASE" -type d -exec chmod 755 {} \;
find "$NEW_RELEASE" -type f -exec chmod 644 {} \;

echo "==> Activando symlink atómico ${CURRENT_LINK} -> ${NEW_RELEASE}"
ln -sfn "$NEW_RELEASE" "${CURRENT_LINK}.tmp"
mv -Tf "${CURRENT_LINK}.tmp" "$CURRENT_LINK"
chown -h "${CORE_USER}:${CORE_USER}" "$CURRENT_LINK"

reload_php_fpm

if [ -f "${CURRENT_LINK}/cli/run_all_tenants.php" ] && [ -d "$TENANTS_DIR" ]; then
    echo "==> Ejecutando migraciones de BD en todas las tiendas activas..."
    su -s /bin/bash "$CORE_USER" -c "${PHP_BIN} ${CURRENT_LINK}/cli/run_all_tenants.php --task=migrate --tenants-dir=${TENANTS_DIR}" || true
fi

restart_crm_worker

# Limpiar releases antiguas dejando las últimas KEEP_RELEASES
mapfile -t ALL_RELEASES < <(find "$RELEASES_DIR" -mindepth 1 -maxdepth 1 -type d | sort)
TOTAL="${#ALL_RELEASES[@]}"
if [ "$TOTAL" -gt "$KEEP_RELEASES" ]; then
    TO_DELETE=$((TOTAL - KEEP_RELEASES))
    echo "==> Limpiando ${TO_DELETE} releases antiguas..."
    for ((i = 0; i < TO_DELETE; i++)); do
        OLD_REL="${ALL_RELEASES[$i]}"
        if [ "$OLD_REL" != "$NEW_RELEASE" ]; then
            rm -rf "$OLD_REL"
        fi
    done
fi

echo ""
echo "[OK] Despliegue completado. Todas las tiendas están usando la release ${TIMESTAMP}."
