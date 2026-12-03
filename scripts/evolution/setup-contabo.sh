#!/usr/bin/env bash
set -euo pipefail

# ==============================================================================
# ARA CRM — PREPARACIÓN Y HARDENING DE VPS 2 CONTABO (UBUNTU 22.04 / 24.04 LTS)
# ==============================================================================
# Ejecutar como root en Ubuntu 24.04 (o 22.04) limpio:
#   sudo bash setup-contabo.sh --vps1-ip=TU_IP_DE_CLOUDPANEL
# O si vas a usar túnel WireGuard entre VPS 1 y VPS 2:
#   sudo bash setup-contabo.sh --wireguard
# ==============================================================================

VPS1_IP=""
USE_WIREGUARD=false
EVO_DIR="/opt/ara-evolution"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

for arg in "$@"; do
    case "$arg" in
        --vps1-ip=*)
            VPS1_IP="${arg#*=}"
            ;;
        --wireguard)
            USE_WIREGUARD=true
            ;;
        *)
            echo "[ERROR] Argumento no reconocido: $arg"
            echo "Uso: sudo bash setup-contabo.sh --vps1-ip=1.2.3.4 [--wireguard]"
            exit 1
            ;;
    esac
done

if [ "$(id -u)" -ne 0 ]; then
    echo "[ERROR] Este script debe ejecutarse como root (sudo)."
    exit 1
fi

if [ "$USE_WIREGUARD" = false ] && [ -z "$VPS1_IP" ]; then
    echo "[ERROR] Debes indicar --vps1-ip=IP_DE_TU_VPS1_CLOUDPANEL o --wireguard"
    echo "        Nunca expongas el puerto 8080 de Evolution API abierto a todo Internet."
    exit 1
fi

echo "==> 1/7 Actualizando paquetes base (Ubuntu 24.04 compatible)..."
export DEBIAN_FRONTEND=noninteractive
export NEEDRESTART_MODE=a
apt-get update -y
apt-get upgrade -y -o Dpkg::Options::="--force-confdef" -o Dpkg::Options::="--force-confold"
apt-get install -y curl ca-certificates gnupg lsb-release ufw fail2ban python3-systemd openssl jq wireguard nginx

echo "==> 2/7 Configurando Swap de 4 GB (protección contra picos de RAM)..."
if [ ! -f /swapfile ]; then
    fallocate -l 4G /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    if ! grep -q '/swapfile' /etc/fstab; then
        echo '/swapfile none swap sw 0 0' >> /etc/fstab
    fi
fi

cat >/etc/sysctl.d/99-ara-evolution.conf <<'EOF'
vm.swappiness=10
vm.vfs_cache_pressure=50
net.core.somaxconn=1024
EOF
sysctl --system >/dev/null

echo "==> 3/7 Instalando Docker Engine y Docker Compose plugin..."
if ! command -v docker >/dev/null 2>&1; then
    install -m 0755 -d /etc/apt/keyrings
    if [ ! -f /etc/apt/keyrings/docker.asc ]; then
        curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
        chmod a+r /etc/apt/keyrings/docker.asc
    fi
    . /etc/os-release
    echo \
      "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu \
      ${VERSION_CODENAME} stable" > /etc/apt/sources.list.d/docker.list
    apt-get update -y
    apt-get install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
fi
systemctl enable --now docker

echo "==> 4/7 Configurando Firewall UFW + Fail2ban (systemd journald para Ubuntu 24.04)..."
cat >/etc/fail2ban/jail.local <<'EOF'
[DEFAULT]
bantime = 1h
findtime = 10m
maxretry = 5

[sshd]
enabled = true
backend = systemd
EOF
systemctl enable --now fail2ban
systemctl restart fail2ban

ufw --force reset
ufw default deny incoming
ufw default allow outgoing
ufw allow 22/tcp comment 'SSH'

if [ "$USE_WIREGUARD" = true ]; then
    ufw allow 51820/udp comment 'WireGuard VPN'
    ufw allow in on wg0 to any port 8080 proto tcp comment 'Evolution API solo via WireGuard'
fi

if [ -n "$VPS1_IP" ]; then
    ufw allow from "$VPS1_IP" to any port 8080 proto tcp comment 'Evolution API solo desde VPS 1 CloudPanel'
fi

ufw --force enable

echo "==> 5/7 Configurando Nginx proxy local en :8080 (evita que Docker salte UFW)..."
ALLOW_RULES="    allow 127.0.0.1;\n"
if [ -n "$VPS1_IP" ]; then
    ALLOW_RULES="${ALLOW_RULES}    allow ${VPS1_IP};\n"
fi
if [ "$USE_WIREGUARD" = true ]; then
    ALLOW_RULES="${ALLOW_RULES}    allow 10.0.0.0/24;\n"
fi

rm -f /etc/nginx/sites-enabled/default
cat >/etc/nginx/sites-available/ara-evolution <<EOF
server {
    listen 8080;
    server_name _;

    client_max_body_size 50M;

$(printf "%b" "$ALLOW_RULES")    deny all;

    location / {
        proxy_pass http://127.0.0.1:18080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade \$http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_read_timeout 60s;
    }
}
EOF
ln -sf /etc/nginx/sites-available/ara-evolution /etc/nginx/sites-enabled/ara-evolution
nginx -t
systemctl enable --now nginx
systemctl reload nginx

echo "==> 6/7 Preparando directorio ${EVO_DIR} y credenciales seguras..."
mkdir -p "$EVO_DIR"
cp "${SCRIPT_DIR}/docker-compose.yml" "${EVO_DIR}/docker-compose.yml"
cp "${SCRIPT_DIR}/.env.example" "${EVO_DIR}/.env.example"

if [ ! -f "${EVO_DIR}/.env" ]; then
    PG_PASS="$(openssl rand -hex 20)"
    EVO_KEY="$(openssl rand -hex 32)"
    SERVER_URL="http://127.0.0.1:8080"
    if [ "$USE_WIREGUARD" = true ]; then
        SERVER_URL="http://10.0.0.2:8080"
    fi

    cat >"${EVO_DIR}/.env" <<EOF
POSTGRES_DB=evolution_ara
POSTGRES_USER=ara_evo_user
POSTGRES_PASSWORD=${PG_PASS}
AUTHENTICATION_API_KEY=${EVO_KEY}
EVO_BIND_IP=127.0.0.1
EVO_LOCAL_PORT=18080
SERVER_URL=${SERVER_URL}
PROXY_ENABLED=false
PROXY_HOST=
PROXY_PORT=
PROXY_PROTOCOL=socks5
PROXY_USERNAME=
PROXY_PASSWORD=
EOF
    chmod 600 "${EVO_DIR}/.env"
    echo ""
    echo "[IMPORTANTE] Se generó ${EVO_DIR}/.env con claves aleatorias."
    echo "             Guarda tu AUTHENTICATION_API_KEY en un lugar seguro:"
    echo "             AUTHENTICATION_API_KEY=${EVO_KEY}"
else
    echo "[INFO] Ya existe ${EVO_DIR}/.env, se conservan credenciales actuales."
fi

echo "==> 7/7 Validando docker-compose..."
cd "$EVO_DIR"
docker compose config >/dev/null

echo ""
echo "[OK] Contabo Ubuntu 24.04 preparado correctamente."
echo "Siguiente paso:"
echo "  cd ${EVO_DIR} && docker compose up -d"
echo "  docker compose ps"
echo "  curl -s http://127.0.0.1:8080/"
