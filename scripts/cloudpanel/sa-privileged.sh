#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# ARA SUPER-ADMIN — EJECUTOR PRIVILEGIADO CON WHITELIST ESTRICTA
# ==============================================================================
# Propietario: root:root | Permisos: 0700
# Autorizado en /etc/sudoers.d/ara-core-sa exclusivamente para usuario ara-core.
#
# Subcomandos permitidos:
#   discover-unlinked
#   link-existing <domain>
#   provision-new <domain> <site_user> <store_name_b64> <admin_pass_b64>
#   rollback-core <release_id>
#   ssl-info <domain>
#   reload-fpm
# ==============================================================================

CORE_USER="ara-core"
BASE_DIR="/home/${CORE_USER}"
CORE_DIR="${BASE_DIR}/core"
RELEASES_DIR="${CORE_DIR}/releases"
CURRENT_LINK="${CORE_DIR}/current"
TENANTS_DIR="${BASE_DIR}/tenants"
PHP_BIN="/usr/bin/php8.3"
PHP_FPM_SERVICE="php8.3-fpm"

SUBCMD="${1:-}"

valid_domain() {
    [[ "$1" =~ ^[a-z0-9][a-z0-9.-]{1,120}$ ]] && [[ "$1" != *".."* ]]
}

valid_user() {
    [[ "$1" =~ ^[a-z][a-z0-9_-]{2,24}$ ]]
}

valid_release() {
    [[ "$1" =~ ^[0-9]{8}_[0-9]{6}$ ]]
}

case "$SUBCMD" in
    discover-unlinked)
        "$PHP_BIN" -r '
            $tenantsDir = "/home/ara-core/tenants";
            $linked = [];
            if (is_dir($tenantsDir)) {
                foreach (scandir($tenantsDir) as $e) {
                    if ($e === "." || $e === "..") continue;
                    $linked[strtolower($e)] = true;
                }
            }
            $results = [];
            foreach (glob("/home/*/htdocs/*/api.php") ?: [] as $apiFile) {
                $htdocs = dirname($apiFile);
                $domain = strtolower(basename($htdocs));
                if (isset($linked[$domain])) continue;
                if (!preg_match("#^/home/([^/]+)/htdocs/#", $htdocs, $m)) continue;
                $siteUser = $m[1];
                if ($siteUser === "ara-core") continue;

                $uploadsBytes = 0;
                $uDir = $htdocs . "/uploads";
                if (is_dir($uDir)) {
                    $out = [];
                    @exec("du -sb " . escapeshellarg($uDir) . " 2>/dev/null", $out, $code);
                    if ($code === 0 && !empty($out[0]) && preg_match("/^(\d+)\s+/", $out[0], $dm)) {
                        $uploadsBytes = intval($dm[1]);
                    }
                }
                $hasCfg = is_file($htdocs . "/config.php")
                    || is_file($htdocs . "/lib/config.php")
                    || is_file($htdocs . "/lib/config.example.php");

                $results[] = [
                    "domain"        => $domain,
                    "site_user"     => $siteUser,
                    "htdocs"        => $htdocs,
                    "uploads_bytes" => $uploadsBytes,
                    "has_config"    => $hasCfg,
                ];
            }
            usort($results, fn($a, $b) => strcmp($a["domain"], $b["domain"]));
            echo json_encode(["ok" => true, "sites" => $results], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        '
        ;;

    link-existing)
        DOMAIN="${2:-}"
        if ! valid_domain "$DOMAIN"; then
            echo '{"ok":false,"error":"Dominio inválido"}'
            exit 1
        fi

        FOUND_HTDOCS=""
        SITE_USER=""
        for api_file in /home/*/htdocs/"${DOMAIN}"/api.php; do
            if [ -f "$api_file" ]; then
                FOUND_HTDOCS="$(dirname "$api_file")"
                SITE_USER="$(echo "$FOUND_HTDOCS" | sed -nE 's#^/home/([^/]+)/htdocs/.*#\1#p')"
                break
            fi
        done

        if [ -z "$FOUND_HTDOCS" ] || [ -z "$SITE_USER" ] || [ "$SITE_USER" = "$CORE_USER" ]; then
            echo '{"ok":false,"error":"No se encontró instalación ARA sin migrar para ese dominio"}'
            exit 1
        fi

        # 1. Enlazar al núcleo y aplicar Vhost (link-tenant extrae credenciales de lib/config*.php)
        OUT_LOG="$(bash /opt/ara-scripts/link-tenant.sh "$DOMAIN" "$SITE_USER" --apply-vhost 2>&1)"

        # 2. Mover archivos de código legado fuera del File Manager del cliente (conservando respaldo)
        BKP_DIR="/root/backups-ara/${DOMAIN}-old-code"
        mkdir -p "$BKP_DIR"
        for item in api.php assets assets.zip cron_notifications.php dist dist.zip favicon.php .htaccess index.html index.php lib manifest.json manifest.json.php manifest.php migrations optimize_images.php rates.php robots.php seo-proxy.php sitemap.php sw.js; do
            if [ -e "${FOUND_HTDOCS}/${item}" ]; then
                mv "${FOUND_HTDOCS}/${item}" "${BKP_DIR}/"
            fi
        done
        # Si existe carpeta heredada api/ con scripts viejos, respaldar solo .php/logs y preservar api/uploads e api/img
        if [ -d "${FOUND_HTDOCS}/api" ]; then
            mkdir -p "${BKP_DIR}/api-scripts"
            for apif in index.php indexx.php error_log; do
                if [ -f "${FOUND_HTDOCS}/api/${apif}" ]; then
                    mv "${FOUND_HTDOCS}/api/${apif}" "${BKP_DIR}/api-scripts/"
                fi
            done
        fi

        # 3. Asegurar propiedad limpia del cliente + ACLs para ara-core
        chown -R "${SITE_USER}:${SITE_USER}" "$FOUND_HTDOCS"
        chmod 640 "${FOUND_HTDOCS}/config.php"
        setfacl -m "u:${CORE_USER}:x" "/home/${SITE_USER}" "/home/${SITE_USER}/htdocs"
        setfacl -R -m "u:${CORE_USER}:rwX" "$FOUND_HTDOCS"
        setfacl -R -d -m "u:${CORE_USER}:rwX" "$FOUND_HTDOCS"
        setfacl -R -d -m "u:${SITE_USER}:rwX" "$FOUND_HTDOCS"

        "$PHP_BIN" -r '
            echo json_encode([
                "ok" => true,
                "domain" => $argv[1],
                "site_user" => $argv[2],
                "backup_dir" => $argv[3],
                "log" => $argv[4],
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        ' "$DOMAIN" "$SITE_USER" "$BKP_DIR" "$OUT_LOG"
        ;;

    provision-new)
        DOMAIN="${2:-}"
        SITE_USER="${3:-}"
        STORE_NAME_B64="${4:-}"
        ADMIN_PASS_B64="${5:-}"

        if ! valid_domain "$DOMAIN"; then
            echo '{"ok":false,"error":"Dominio inválido"}'
            exit 1
        fi
        if ! valid_user "$SITE_USER" || [ "$SITE_USER" = "$CORE_USER" ] || [ "$SITE_USER" = "root" ]; then
            echo '{"ok":false,"error":"Usuario de sistema inválido (solo minúsculas, números, guiones, 3-25 chars)"}'
            exit 1
        fi
        if [ -e "${TENANTS_DIR}/${DOMAIN}" ] || [ -f "/etc/nginx/sites-enabled/${DOMAIN}.conf" ]; then
            echo '{"ok":false,"error":"El dominio ya existe en CloudPanel o en el núcleo"}'
            exit 1
        fi

        STORE_NAME="$(echo "$STORE_NAME_B64" | base64 -d 2>/dev/null || true)"
        ADMIN_PASS="$(echo "$ADMIN_PASS_B64" | base64 -d 2>/dev/null || true)"
        if [ -z "$STORE_NAME" ]; then STORE_NAME="$DOMAIN"; fi
        if [ "${#ADMIN_PASS}" -lt 6 ]; then
            echo '{"ok":false,"error":"La contraseña inicial del admin debe tener al menos 6 caracteres"}'
            exit 1
        fi

        SITE_PASS="$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | head -c 20)A1!"
        SLUG="$(echo "$DOMAIN" | tr '.-' '_' | cut -c1-16)"
        RAND_HEX="$(openssl rand -hex 2)"
        DB_NAME="ara_${SLUG}_${RAND_HEX}"
        DB_USER="usr_${SLUG}_${RAND_HEX}"
        DB_PASS="$(openssl rand -base64 18 | tr -dc 'A-Za-z0-9' | head -c 20)"

        # 1. Crear sitio PHP 8.3 en CloudPanel usando plantilla ARA Multitienda
        clpctl site:add:php \
            --domainName="$DOMAIN" \
            --phpVersion=8.3 \
            --vhostTemplate='ARA Multitienda' \
            --siteUser="$SITE_USER" \
            --siteUserPassword="$SITE_PASS" >/dev/null

        # 2. Crear base de datos vinculada al sitio en CloudPanel
        clpctl db:add \
            --domainName="$DOMAIN" \
            --databaseName="$DB_NAME" \
            --databaseUserName="$DB_USER" \
            --databaseUserPassword="$DB_PASS" >/dev/null

        # 3. Enlazar al núcleo (config.php + ACL + symlink + migración v14)
        if ! bash /opt/ara-scripts/link-tenant.sh "$DOMAIN" "$SITE_USER" "$DB_NAME" "$DB_USER" "$DB_PASS" "127.0.0.1" >/dev/null 2>&1; then
            bash /opt/ara-scripts/link-tenant.sh "$DOMAIN" "$SITE_USER" "$DB_NAME" "$DB_USER" "$DB_PASS" "localhost" >/dev/null
        fi

        # 4. Sembrar nombre comercial y usuario admin inicial en settings
        "$PHP_BIN" -r '
            $domain = $argv[1];
            $storeName = $argv[2];
            $adminPass = $argv[3];
            $cfg = require "/home/ara-core/tenants/" . $domain . "/config.php";
            $dsn = "mysql:host=" . $cfg["host"] . ";dbname=" . $cfg["db"] . ";charset=utf8mb4";
            $pdo = new PDO($dsn, $cfg["user"], $cfg["pass"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $hash = hash("sha256", $adminPass);
            $users = [[
                "id" => "admin-main",
                "username" => "admin",
                "name" => "Administrador",
                "password" => $hash,
                "role" => "admin",
                "active" => true,
                "permissions" => ["all"],
                "assignedBranchId" => 0
            ]];
            $stmt = $pdo->prepare("INSERT INTO `settings` (`setting_key`, `setting_value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `setting_value` = VALUES(`setting_value`)");
            $stmt->execute(["storeName", $storeName]);
            $stmt->execute(["adminPassword", $hash]);
            $stmt->execute(["users", json_encode($users, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        ' "$DOMAIN" "$STORE_NAME" "$ADMIN_PASS"

        # 5. Intentar SSL Let'\''s Encrypt (no abortar si DNS aún no apunta)
        SSL_OK=0
        if clpctl lets-encrypt:install:certificate --domainName="$DOMAIN" >/dev/null 2>&1; then
            SSL_OK=1
        fi

        "$PHP_BIN" -r '
            echo json_encode([
                "ok" => true,
                "domain" => $argv[1],
                "site_user" => $argv[2],
                "db_name" => $argv[3],
                "ssl_installed" => ($argv[4] === "1"),
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        ' "$DOMAIN" "$SITE_USER" "$DB_NAME" "$SSL_OK"
        ;;

    rollback-core)
        REL_ID="${2:-}"
        if ! valid_release "$REL_ID"; then
            echo '{"ok":false,"error":"ID de release inválido"}'
            exit 1
        fi
        TARGET_REL="${RELEASES_DIR}/${REL_ID}"
        if [ ! -d "$TARGET_REL" ] || [ ! -f "${TARGET_REL}/api.php" ]; then
            echo '{"ok":false,"error":"La release solicitada no existe o está incompleta"}'
            exit 1
        fi
        ln -sfn "$TARGET_REL" "${CURRENT_LINK}.tmp"
        mv -Tf "${CURRENT_LINK}.tmp" "$CURRENT_LINK"
        chown -h "${CORE_USER}:${CORE_USER}" "$CURRENT_LINK"
        systemctl reload "$PHP_FPM_SERVICE"
        echo "{\"ok\":true,\"release\":\"${REL_ID}\"}"
        ;;

    ssl-info)
        DOMAIN="${2:-}"
        if ! valid_domain "$DOMAIN"; then
            echo '{"exists":false}'
            exit 0
        fi
        CERT="/etc/nginx/ssl-certificates/${DOMAIN}.crt"
        if [ ! -f "$CERT" ]; then
            echo '{"exists":false}'
            exit 0
        fi
        END_STR="$(openssl x509 -in "$CERT" -noout -enddate 2>/dev/null | sed 's/^notAfter=//')"
        ISSUER_STR="$(openssl x509 -in "$CERT" -noout -issuer 2>/dev/null | sed 's/^issuer=//')"
        "$PHP_BIN" -r '
            $end = trim($argv[1]);
            $issuer = trim($argv[2]);
            $ts = $end ? strtotime($end) : false;
            $days = $ts ? intval(floor(($ts - time()) / 86400)) : null;
            echo json_encode([
                "exists" => true,
                "valid_to" => $ts ? date("Y-m-d", $ts) : "",
                "days_left" => $days,
                "issuer" => $issuer,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
        ' "$END_STR" "$ISSUER_STR"
        ;;

    reload-fpm)
        nginx -t >/dev/null 2>&1
        systemctl reload "$PHP_FPM_SERVICE"
        echo '{"ok":true,"message":"Nginx verificado y PHP 8.3 FPM recargado."}'
        ;;

    *)
        echo '{"ok":false,"error":"Subcomando no permitido"}'
        exit 1
        ;;
esac
