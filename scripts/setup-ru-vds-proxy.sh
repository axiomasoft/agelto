#!/usr/bin/env bash
set -euo pipefail

# Быстрая настройка приватного прокси (SOCKS5 + опционально HTTP) на чистом российском Ubuntu/Debian VDS
# под профиль Agelto / ЕИС (IPv4-only, maxconn 256, UFW DROP allowlist против Active Probing, 1 IP = 1 выход).
#
# Режимы установки:
#   --mode auto   (по умолчанию): на VDS с <900 МБ RAM (например, Sprintbox 0.6 ГБ) ставит нативный 3proxy
#                 под systemd (~4 МБ RAM), на остальных — Docker-контейнер 3proxy/3proxy.
#   --native      принудительно нативный 3proxy под systemd (без Docker).
#   --docker      принудительно Docker-контейнер.
#
# Использование на VDS (от root):
#   bash setup-ru-vds-proxy.sh \
#     --prefix vds-sprintbox \
#     --allow-from auto \
#     [--native | --docker | --mode auto] \
#     [--socks-port 1080] \
#     [--http-port 0] \
#     [--maxconn 256] \
#     [--ips 198.51.100.10,198.51.100.11]
#
# Примечание: --allow-from auto автоматически берёт реальный IP клиента из $SSH_CLIENT
# (надёжнее, чем 2ip.io при включённом split-VPN). Поддерживается также список IP через запятую.

export DEBIAN_FRONTEND=noninteractive
umask 077

PREFIX="vds-ru"
ALLOW_FROM=""
SOCKS_PORT="1080"
HTTP_PORT="0"
MAXCONN="256"
EXPLICIT_IPS=""
PROXY_USER="agelto"
PROXY_PASS=""
PROXY_PASS_FILE=""
PROXY_PASS_STDIN=0
PRINT_PASSWORD=0
INSTALL_DIR="/opt/agelto-proxy"
MODE="auto"

need_arg() {
    if [[ "$1" -lt 2 ]]; then
        echo "Параметр $2 требует значение." >&2
        exit 2
    fi
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --prefix) need_arg $# "$1"; PREFIX="$2"; shift 2 ;;
        --allow-from) need_arg $# "$1"; ALLOW_FROM="$2"; shift 2 ;;
        --socks-port) need_arg $# "$1"; SOCKS_PORT="$2"; shift 2 ;;
        --http-port) need_arg $# "$1"; HTTP_PORT="$2"; shift 2 ;;
        --maxconn) need_arg $# "$1"; MAXCONN="$2"; shift 2 ;;
        --ips) need_arg $# "$1"; EXPLICIT_IPS="$2"; shift 2 ;;
        --user) need_arg $# "$1"; PROXY_USER="$2"; shift 2 ;;
        --password)
            need_arg $# "$1"
            echo "[WARN] Передача --password через аргументы командной строки видна в списке процессов; используйте --password-file или --password-stdin." >&2
            PROXY_PASS="$2"
            shift 2
            ;;
        --password-file) need_arg $# "$1"; PROXY_PASS_FILE="$2"; shift 2 ;;
        --password-stdin) PROXY_PASS_STDIN=1; shift ;;
        --print-password) PRINT_PASSWORD=1; shift ;;
        --mode) need_arg $# "$1"; MODE="$2"; shift 2 ;;
        --native) MODE="native"; shift ;;
        --docker) MODE="docker"; shift ;;
        *) echo "Неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done

if [[ -n "$PROXY_PASS_FILE" ]]; then
    [[ -f "$PROXY_PASS_FILE" && ! -L "$PROXY_PASS_FILE" && -r "$PROXY_PASS_FILE" ]] || { echo "Недопустимое значение --password-file: файл недоступен" >&2; exit 2; }
    IFS= read -r PROXY_PASS < "$PROXY_PASS_FILE" || true
elif [[ "$PROXY_PASS_STDIN" -eq 1 ]]; then
    IFS= read -r PROXY_PASS || true
fi

# Значения попадают построчно в 3proxy.cfg, systemd-unit и ufw: перевод строки или пробел в --user/--password
# дописал бы в конфиг произвольную директиву (например, "allow *"), поэтому всё проверяется до установки.
fail_arg() { echo "Недопустимое значение $1: $2" >&2; exit 2; }
valid_port() { [[ "$1" =~ ^[0-9]{1,5}$ ]] && (( 10#$1 <= 65535 )); }
[[ "$PREFIX" =~ ^[a-z0-9][a-z0-9-]{0,47}$ ]] || fail_arg --prefix "$PREFIX"
[[ "$PROXY_USER" =~ ^[A-Za-z0-9_-]{1,32}$ ]] || fail_arg --user "$PROXY_USER"
[[ -z "$PROXY_PASS" || "$PROXY_PASS" =~ ^[A-Za-z0-9_.~-]{12,128}$ ]] || fail_arg --password "(скрыто; 12-128 символов [A-Za-z0-9_.~-])"
valid_port "$SOCKS_PORT" || fail_arg --socks-port "$SOCKS_PORT"
valid_port "$HTTP_PORT" || fail_arg --http-port "$HTTP_PORT"
[[ "$SOCKS_PORT" != "0" || "$HTTP_PORT" != "0" ]] || fail_arg "--socks-port/--http-port" "оба равны 0"
[[ "$MAXCONN" =~ ^[0-9]{1,5}$ ]] && (( 10#$MAXCONN >= 1 )) || fail_arg --maxconn "$MAXCONN"
IPV4_RE='^((25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])$'
if [[ -n "$EXPLICIT_IPS" ]]; then
    IFS=',' read -r -a _ips_check <<< "$EXPLICIT_IPS"
    for _ip in "${_ips_check[@]}"; do [[ "$_ip" =~ $IPV4_RE ]] || fail_arg --ips "$_ip"; done
fi
if [[ -n "$ALLOW_FROM" && "$ALLOW_FROM" != "auto" ]]; then
    IFS=',' read -r -a _allow_check <<< "$ALLOW_FROM"
    for _ip in "${_allow_check[@]}"; do
        _ip="${_ip//[[:space:]]/}"
        [[ "${_ip%/*}" =~ $IPV4_RE && ( "$_ip" != */* || "${_ip#*/}" =~ ^([0-9]|[12][0-9]|3[0-2])$ ) ]] || fail_arg --allow-from "$_ip"
    done
fi

if [[ "${EUID}" -ne 0 ]]; then
    echo "Запустите скрипт от root." >&2
    exit 1
fi

if [[ "$MODE" != "auto" && "$MODE" != "docker" && "$MODE" != "native" ]]; then
    echo "Недопустимый --mode: $MODE (ожидается auto, docker или native)." >&2
    exit 2
fi

if [[ "$MODE" == "auto" ]]; then
    MEM_KB=$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 1048576)
    if [[ "$MEM_KB" -lt 921600 ]]; then
        MODE="native"
        echo "Обнаружено мало RAM ($((MEM_KB / 1024)) МБ < 900 МБ) — выбран лёгкий режим --native (systemd 3proxy без Docker)."
    else
        MODE="docker"
    fi
fi

if [[ -z "$PROXY_PASS" ]]; then
    PROXY_PASS="$(openssl rand -hex 16)"
fi

if [[ -n "$EXPLICIT_IPS" ]]; then
    IFS=',' read -r -a IPS <<< "$EXPLICIT_IPS"
else
    mapfile -t IPS < <(ip -4 -o addr show scope global | awk '{print $4}' | cut -d/ -f1 | grep -vE '^(10\.|100\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\.|169\.254\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.|127\.)')
fi

if [[ "${#IPS[@]}" -eq 0 ]]; then
    echo "Не найдено ни одного публичного IPv4 на интерфейсах." >&2
    exit 1
fi

mkdir -p "$INSTALL_DIR/logs"
chmod 700 "$INSTALL_DIR"

LOG_PATH="/var/log/3proxy/3proxy.log"
if [[ "$MODE" == "native" ]]; then
    LOG_PATH="$INSTALL_DIR/logs/3proxy.log"
fi

CFG="$INSTALL_DIR/3proxy.cfg"
{
    echo "nserver 77.88.8.8"
    echo "nserver 1.1.1.1"
    echo "nscache 65536"
    echo "timeouts 1 5 30 60 180 1800 15 60"
    echo "log ${LOG_PATH} D"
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

if [[ "$MODE" == "docker" ]]; then
    if ! command -v docker >/dev/null 2>&1; then
        echo "Устанавливаю Docker из официального apt-репозитория..."
        apt-get update -qq
        apt-get install -y -qq ca-certificates curl gnupg
        install -m 0755 -d /etc/apt/keyrings
        # shellcheck disable=SC1091
        . /etc/os-release
        DOCKER_DISTRO="${ID:-ubuntu}"
        DOCKER_CODENAME="${UBUNTU_CODENAME:-${VERSION_CODENAME:-}}"
        [[ "$DOCKER_DISTRO" == "ubuntu" || "$DOCKER_DISTRO" == "debian" ]] || { echo "Неподдерживаемый дистрибутив для Docker apt: $DOCKER_DISTRO" >&2; exit 1; }
        [[ -n "$DOCKER_CODENAME" ]] || { echo "Не удалось определить кодовое имя дистрибутива" >&2; exit 1; }
        curl -fsSL "https://download.docker.com/linux/${DOCKER_DISTRO}/gpg" -o /etc/apt/keyrings/docker.asc
        chmod a+r /etc/apt/keyrings/docker.asc
        cat > /etc/apt/sources.list.d/docker.sources <<DOCKER_SRC
Types: deb
URIs: https://download.docker.com/linux/${DOCKER_DISTRO}
Suites: ${DOCKER_CODENAME}
Components: stable
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
DOCKER_SRC
        chmod 0644 /etc/apt/sources.list.d/docker.sources
        apt-get update -qq
        apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-compose-plugin
        systemctl enable --now docker
    fi

    cat > "$INSTALL_DIR/docker-compose.yml" <<EOF
services:
  proxy:
    # Digest соответствует linux/amd64 v2 manifest для 3proxy/3proxy:0.9.5.
    image: 3proxy/3proxy:0.9.5@sha256:6088165319625fe36ffe816613e36a9d0b004c911261103e1c0e733ca89000a9
    container_name: agelto-3proxy
    restart: unless-stopped
    network_mode: host
    read_only: true
    cap_drop:
      - ALL
    security_opt:
      - no-new-privileges:true
    mem_limit: 64m
    pids_limit: 256
    volumes:
      - ./3proxy.cfg:/etc/3proxy/3proxy.cfg:ro
      - ./logs:/var/log/3proxy
EOF
    chmod 600 "$INSTALL_DIR/docker-compose.yml"
    docker compose -f "$INSTALL_DIR/docker-compose.yml" up -d --force-recreate
else
    THREEPROXY_BIN="$(command -v 3proxy || true)"
    if [[ -z "$THREEPROXY_BIN" ]]; then
        echo "Устанавливаю нативный 3proxy..."
        apt-get update -qq
        if apt-cache show 3proxy >/dev/null 2>&1; then
            apt-get install -y -qq 3proxy
            THREEPROXY_BIN="$(command -v 3proxy)"
        else
            apt-get install -y -qq build-essential curl ca-certificates
            BUILD_DIR="$(mktemp -d)"
            trap 'rm -rf "$BUILD_DIR"' EXIT
            # Архив тега GitHub не подписан, поэтому исходники сверяются с зафиксированным SHA-256 до сборки под root.
            curl -fsSL -o "$BUILD_DIR/3proxy.tar.gz" https://github.com/3proxy/3proxy/archive/refs/tags/0.9.5.tar.gz
            echo "6f6da51d9bba93231e12acd707bb6cf86a1ab9491dc6dd0c79750cb3641541a3  $BUILD_DIR/3proxy.tar.gz" | sha256sum -c --quiet -
            tar -xzf "$BUILD_DIR/3proxy.tar.gz" -C "$BUILD_DIR"
            make -C "$BUILD_DIR/3proxy-0.9.5" -f Makefile.Linux >/dev/null
            install -m 0755 "$BUILD_DIR/3proxy-0.9.5/bin/3proxy" /usr/local/bin/3proxy
            THREEPROXY_BIN="/usr/local/bin/3proxy"
            rm -rf "$BUILD_DIR"
            trap - EXIT
        fi
    fi

    id agelto-proxy >/dev/null 2>&1 || useradd --system --no-create-home --shell /usr/sbin/nologin agelto-proxy
    chown -R agelto-proxy:agelto-proxy "$INSTALL_DIR"
    chmod 700 "$INSTALL_DIR" "$INSTALL_DIR/logs"
    chmod 600 "$CFG"

    EXTRA_CAPS=""
    if { [[ "$SOCKS_PORT" != "0" ]] && (( 10#$SOCKS_PORT < 1024 )); } || { [[ "$HTTP_PORT" != "0" ]] && (( 10#$HTTP_PORT < 1024 )); }; then
        EXTRA_CAPS=$'AmbientCapabilities=CAP_NET_BIND_SERVICE\nCapabilityBoundingSet=CAP_NET_BIND_SERVICE'
    else
        EXTRA_CAPS='CapabilityBoundingSet='
    fi

    systemctl disable --now 3proxy 2>/dev/null || true
    cat > /etc/systemd/system/agelto-3proxy.service <<EOF
[Unit]
Description=Agelto private 3proxy (IPv4-only)
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
User=agelto-proxy
Group=agelto-proxy
${EXTRA_CAPS}
ExecStart=${THREEPROXY_BIN} ${CFG}
Restart=on-failure
RestartSec=2s
LimitNOFILE=65536
NoNewPrivileges=true
PrivateTmp=true
ProtectSystem=strict
ReadWritePaths=${INSTALL_DIR}/logs

[Install]
WantedBy=multi-user.target
EOF
    chmod 0644 /etc/systemd/system/agelto-3proxy.service
    systemctl daemon-reload
    systemctl enable --now agelto-3proxy.service
    systemctl restart agelto-3proxy.service
fi

# Защита от Active Probing: молчаливый DROP для всех внешних адресов, кроме --allow-from.
if [[ "$ALLOW_FROM" == "auto" ]]; then
    CANDIDATE_IP="$(printf '%s' "${SSH_CLIENT:-}" | awk '{print $1}')"
    if [[ "$CANDIDATE_IP" =~ $IPV4_RE ]]; then
        ALLOW_FROM="$CANDIDATE_IP"
        echo "Автоопределён реальный IP рабочей станции из SSH_CLIENT: ${ALLOW_FROM}"
    else
        ALLOW_FROM=""
        echo "[WARN] --allow-from auto запрошен, но SSH_CLIENT не содержит валидный IPv4!"
    fi
fi

declare -a SSH_PORTS=()
add_ssh_port() {
    local p="$1" existing
    if valid_port "$p" && [[ "$p" != "0" ]]; then
        for existing in "${SSH_PORTS[@]+"${SSH_PORTS[@]}"}"; do
            [[ "$existing" == "$p" ]] && return 0
        done
        SSH_PORTS+=("$p")
    fi
}

conn_port="$(printf '%s' "${SSH_CONNECTION:-}" | awk '{print $4}')"
add_ssh_port "$conn_port"
if command -v sshd >/dev/null 2>&1; then
    while IFS= read -r p; do
        add_ssh_port "$p"
    done < <(sshd -T 2>/dev/null | awk '$1=="port"{print $2}' || true)
fi
if [[ -r /etc/ssh/sshd_config ]]; then
    while IFS= read -r p; do
        add_ssh_port "$p"
    done < <(awk 'BEGIN{IGNORECASE=1} /^[[:space:]]*Port[[:space:]]+[0-9]+/ {print $2}' /etc/ssh/sshd_config || true)
fi
if command -v ss >/dev/null 2>&1; then
    while IFS= read -r p; do
        add_ssh_port "$p"
    done < <(ss -lntpH 2>/dev/null | awk '/"sshd"/ { n=split($4, a, ":"); print a[n] }' || true)
fi
if [[ "${#SSH_PORTS[@]}" -eq 0 ]]; then
    SSH_PORTS+=("22")
fi

if command -v ufw >/dev/null 2>&1; then
    if [[ -n "$ALLOW_FROM" ]]; then
        ufw default deny incoming >/dev/null
        ufw default allow outgoing >/dev/null
        for ssh_p in "${SSH_PORTS[@]}"; do
            ufw allow "${ssh_p}/tcp" >/dev/null
        done
        IFS=',' read -r -a ALLOW_IPS <<< "$ALLOW_FROM"
        for src_ip in "${ALLOW_IPS[@]}"; do
            src_ip="$(echo "$src_ip" | tr -d '[:space:]')"
            [[ -z "$src_ip" ]] && continue
            [[ "$SOCKS_PORT" != "0" ]] && ufw allow from "$src_ip" to any port "$SOCKS_PORT" proto tcp >/dev/null
            [[ "$HTTP_PORT" != "0" ]] && ufw allow from "$src_ip" to any port "$HTTP_PORT" proto tcp >/dev/null
        done
        ufw --force enable >/dev/null
        echo "UFW активен (default DROP incoming; прокси открыт строго для ${ALLOW_FROM})."
    else
        echo "[WARN] --allow-from не задан! Закройте порт ${SOCKS_PORT} от публичного интернета (Active Probing DROP), оставив только IP вашей рабочей станции."
    fi
else
    echo "[WARN] ufw не установлен; настройте nftables/iptables DROP для порта ${SOCKS_PORT} со всех IP, кроме рабочей станции."
fi

echo ""
echo "=== Готово (режим: ${MODE}). Фрагмент для resources/proxies/list.json ==="
display_pass="***"
if [[ "$PRINT_PASSWORD" -eq 1 ]]; then
    display_pass="$PROXY_PASS"
fi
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
    "password": "${display_pass}",
    "enabled": true
  },
JSON
    idx=$((idx + 1))
done
if [[ "$PRINT_PASSWORD" -eq 0 ]]; then
    echo "Пароль сохранён в ${CFG} (скрыт; для показа в stdout используйте --print-password или прочтите ${CFG})."
fi
echo ""
echo "1. Проверьте каждый новый IP локально до ввода в пул:"
echo "   python3 scripts/proxy-preflight.py --from-list resources/proxies/list.json --profile ${PREFIX}-1"
echo "2. Проверьте скрытность от Active Probing с внешнего хоста (должно быть filtered):"
echo "   nmap -Pn -p ${SOCKS_PORT},3128,8080,443 --script socks-open-proxy,http-open-proxy ${IPS[0]}"
