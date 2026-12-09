#!/usr/bin/env bash
set -euo pipefail

# Быстрая настройка прокси (SOCKS5 + опционально HTTP) на чистом российском Ubuntu/Debian VDS
# под профиль Agelto / ЕИС (IPv4-only, maxconn 256, UFW allowlist, 1 IP = 1 выделенный выход).
#
# Использование на VDS (от root):
#   bash setup-ru-vds-proxy.sh \
#     --prefix vds-timeweb \
#     --allow-from 203.0.113.10 \
#     [--socks-port 1080] \
#     [--http-port 0] \
#     [--maxconn 256] \
#     [--ips 198.51.100.10,198.51.100.11]

PREFIX="vds-ru"
ALLOW_FROM=""
SOCKS_PORT="1080"
HTTP_PORT="0"
MAXCONN="256"
EXPLICIT_IPS=""
PROXY_USER="agelto"
PROXY_PASS=""
INSTALL_DIR="/opt/agelto-proxy"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --prefix) PREFIX="$2"; shift 2 ;;
        --allow-from) ALLOW_FROM="$2"; shift 2 ;;
        --socks-port) SOCKS_PORT="$2"; shift 2 ;;
        --http-port) HTTP_PORT="$2"; shift 2 ;;
        --maxconn) MAXCONN="$2"; shift 2 ;;
        --ips) EXPLICIT_IPS="$2"; shift 2 ;;
        --user) PROXY_USER="$2"; shift 2 ;;
        --password) PROXY_PASS="$2"; shift 2 ;;
        *) echo "Неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done

if [[ "${EUID}" -ne 0 ]]; then
    echo "Запустите скрипт от root." >&2
    exit 1
fi

if [[ -z "$PROXY_PASS" ]]; then
    PROXY_PASS="$(openssl rand -hex 16)"
fi

if [[ -n "$EXPLICIT_IPS" ]]; then
    IFS=',' read -r -a IPS <<< "$EXPLICIT_IPS"
else
    mapfile -t IPS < <(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | grep -vE '^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|127\.)')
fi

if [[ "${#IPS[@]}" -eq 0 ]]; then
    echo "Не найдено ни одного публичного IPv4 на интерфейсах." >&2
    exit 1
fi

if ! command -v docker >/dev/null 2>&1; then
    echo "Устанавливаю Docker..."
    apt-get update -qq
    apt-get install -y -qq ca-certificates curl
    curl -fsSL https://get.docker.com | sh
fi

mkdir -p "$INSTALL_DIR/logs"
chmod 700 "$INSTALL_DIR"

CFG="$INSTALL_DIR/3proxy.cfg"
{
    echo "nserver 77.88.8.8"
    echo "nserver 1.1.1.1"
    echo "nscache 65536"
    echo "timeouts 1 5 30 60 180 1800 15 60"
    echo "log /var/log/3proxy/3proxy.log D"
    echo "rotate 14"
    echo "maxconn ${MAXCONN}"
    echo "auth strong"
    echo "users ${PROXY_USER}:CL:${PROXY_PASS}"
    echo "allow ${PROXY_USER}"
    echo "deny *"
    for ip in "${IPS[@]}"; do
        if [[ "$SOCKS_PORT" != "0" ]]; then
            echo "socks -4 -p${SOCKS_PORT} -i${ip} -e${ip}"
        fi
        if [[ "$HTTP_PORT" != "0" ]]; then
            echo "proxy -4 -p${HTTP_PORT} -i${ip} -e${ip}"
        fi
    done
} > "$CFG"
chmod 600 "$CFG"

cat > "$INSTALL_DIR/docker-compose.yml" <<EOF
services:
  proxy:
    image: 3proxy/3proxy:latest
    container_name: agelto-3proxy
    restart: unless-stopped
    network_mode: host
    read_only: true
    volumes:
      - ./3proxy.cfg:/etc/3proxy/3proxy.cfg:ro
      - ./logs:/var/log/3proxy
EOF
chmod 600 "$INSTALL_DIR/docker-compose.yml"

if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    if [[ -n "$ALLOW_FROM" ]]; then
        [[ "$SOCKS_PORT" != "0" ]] && ufw allow from "$ALLOW_FROM" to any port "$SOCKS_PORT" proto tcp
        [[ "$HTTP_PORT" != "0" ]] && ufw allow from "$ALLOW_FROM" to any port "$HTTP_PORT" proto tcp
    else
        echo "[WARN] --allow-from не задан; откройте порт вручную только для IP рабочей станции/сервера Agelto!"
    fi
fi

docker compose -f "$INSTALL_DIR/docker-compose.yml" up -d --force-recreate

echo ""
echo "=== Готово. Фрагмент для resources/proxies/list.json ==="
idx=1
for ip in "${IPS[@]}"; do
    proto="socks5"
    port="$SOCKS_PORT"
    if [[ "$SOCKS_PORT" == "0" ]]; then
        proto="http"
        port="$HTTP_PORT"
    fi
    cat <<JSON
  {
    "browser_profile": "${PREFIX}-${idx}",
    "protocol": "${proto}",
    "host": "${ip}",
    "port": ${port},
    "username": "${PROXY_USER}",
    "password": "${PROXY_PASS}",
    "enabled": true
  },
JSON
    idx=$((idx + 1))
done
echo ""
echo "Обязательно проверьте каждый новый IP локально:"
echo "  python3 scripts/proxy-preflight.py --from-list resources/proxies/list.json --profile ${PREFIX}-1"
