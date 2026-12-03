# Guía de Instalación: VPS 2 Contabo — Ubuntu 24.04 LTS (Evolution API v2.3.8)

Esta carpeta contiene todo lo necesario para preparar tu VPS de Contabo con **Ubuntu 24.04 LTS (o 22.04)** exclusivamente para **Evolution API + PostgreSQL + Redis + Uptime Kuma**, aislado del VPS 1 (CloudPanel / Tiendas ARA).

> **Imagen recomendada en Contabo:** En el panel de Contabo, instala **Ubuntu 24.04 LTS (64-bit) limpio** (sin cPanel, Plesk ni paneles adicionales).

---

## 1. Subir estos archivos al Contabo

Desde tu PC (o clonando el repositorio en el Contabo):

```bash
scp -r scripts/evolution root@IP_DE_TU_CONTABO:/root/ara-evolution-setup
```

Luego entra por SSH a tu Contabo:

```bash
ssh root@IP_DE_TU_CONTABO
cd /root/ara-evolution-setup
```

---

## 2. Ejecutar el script de preparación y seguridad

### Opción A — Empezar rápido restringiendo por IP de tu VPS 1 (CloudPanel)
Reemplaza `1.2.3.4` por la IP pública real de tu servidor CloudPanel:

```bash
sudo bash setup-contabo.sh --vps1-ip=1.2.3.4
```

### Opción B — Con túnel privado WireGuard (recomendado en producción)
```bash
sudo bash setup-contabo.sh --wireguard
```

> El script configura: actualización de Ubuntu 24.04, **4 GB de Swap**, Docker Engine + Compose, **Fail2ban (`systemd` backend)**, **Firewall UFW** + **Nginx proxy local** (`127.0.0.1:18080 → :8080` permitido solo a tu VPS 1 / WireGuard para que Docker no salte UFW), y genera `/opt/ara-evolution/.env` con contraseñas aleatorias.

---

## 3. Levantar Evolution API

```bash
cd /opt/ara-evolution
docker compose up -d
docker compose ps
```

Verifica que los 4 contenedores (`ara_evolution_api`, `ara_evolution_postgres`, `ara_evolution_redis`, `ara_uptime_kuma`) estén en estado `Up` / `healthy`:

```bash
curl -s http://127.0.0.1:8080/
```

---

## 4. Probar un Proxy ISP Estático (Opcional / Recomendado por grupo de tiendas)

Antes de asignarlo en Evolution API, verifica desde el propio Contabo que el proxy conecta bien con WhatsApp:

```bash
curl -I -x socks5://USUARIO:CLAVE@IP_PROXY:PUERTO_SOCKS5 https://web.whatsapp.com
```

Si responde HTTP `200` o `302`, puedes crear una instancia de prueba y asignarle ese proxy (sin reiniciar el contenedor):

```bash
# Reemplaza TU_API_KEY con AUTHENTICATION_API_KEY de /opt/ara-evolution/.env
curl -X POST http://127.0.0.1:8080/instance/create \
  -H "apikey: TU_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "instanceName": "ara_prueba",
    "integration": "WHATSAPP-BAILEYS",
    "qrcode": true
  }'

# Asignar Proxy ISP SOCKS5 solo a esa instancia
curl -X POST http://127.0.0.1:8080/proxy/set/ara_prueba \
  -H "apikey: TU_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{
    "enabled": true,
    "host": "IP_PROXY",
    "port": "PUERTO_SOCKS5",
    "protocol": "socks5",
    "username": "USUARIO",
    "password": "CLAVE"
  }'
```

---

## 5. Recomendación de Backup Diario de Sesiones

Para no perder los QR conectados si el Contabo falla, programa un cron diario (`crontab -e`):

```bash
0 3 * * * docker exec ara_evolution_postgres pg_dump -U ara_evo_user evolution_ara | gzip > /opt/ara-evolution/backup_$(date +\%F).sql.gz
```

*(Idealmente sincroniza esa carpeta hacia Cloudflare R2 / Backblaze B2 / S3 con `rclone`).*

---

## 6. Acceder a Uptime Kuma (Monitor 24/7 privado)

Uptime Kuma queda ligado exclusivamente a `127.0.0.1:3001` (no expuesto a Internet). Para abrirlo desde tu PC Windows (PowerShell):

```powershell
ssh -N -L 3001:127.0.0.1:3001 root@IP_DE_TU_CONTABO
```

Mientras esa terminal esté abierta, entra en tu navegador a **`http://localhost:3001`**:
* Agrega los dominios HTTPS de tus tiendas en VPS 1 (incluye alerta de vencimiento SSL).
* Agrega la salud local de Evolution API usando la red interna de Docker: `http://evolution-api:8080/`.
* Configura notificaciones **Webhook** hacia `http://evolution-api:8080/message/sendText/TU_INSTANCIA_ADMIN` para recibir alertas de caídas directo en tu WhatsApp.
