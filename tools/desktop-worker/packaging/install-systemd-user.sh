#!/usr/bin/env bash
set -euo pipefail

# Устанавливает systemd --user сервис для agelto-desktop-worker daemon (без sudo).
# После установки daemon работает независимо от терминала и AI-агента,
# а профили браузера управляются через `profile-start`, `profile-stop`
# и серверный флаг `desired_running` (`php artisan desktop:workstation start-profiles`).
#
# Использование:
#   ./tools/desktop-worker/packaging/install-systemd-user.sh \
#     --server http://127.0.0.1:8080 \
#     --token "<WORKSTATION_TOKEN>" \
#     [--max-open-profiles 10] [--driver yandex_mv3|chromium_cdp] \
#     [--chromium-bin /usr/bin/chromium] [--memory-high 4G] [--memory-max 6G] [--enable]

SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
WORKER_BIN=$(cd "$SCRIPT_DIR/.." && pwd)/target/release/agelto-desktop-worker

SERVER_URL=""
TOKEN=""
MAX_OPEN=10
INTERVAL_MS=2000
ENABLE_NOW=0
DRIVER=""
CHROMIUM_BIN=""
MEMORY_HIGH=""
MEMORY_MAX=""

while [[ $# -gt 0 ]]; do
    case "$1" in
        --server)
            SERVER_URL="$2"; shift 2 ;;
        --token)
            TOKEN="$2"; shift 2 ;;
        --bin)
            WORKER_BIN="$2"; shift 2 ;;
        --max-open-profiles)
            MAX_OPEN="$2"; shift 2 ;;
        --interval-ms)
            INTERVAL_MS="$2"; shift 2 ;;
        --driver)
            [[ $# -ge 2 ]] || { echo "Для параметра --driver требуется значение" >&2; exit 2; }
            DRIVER="$2"; shift 2 ;;
        --chromium-bin)
            [[ $# -ge 2 ]] || { echo "Для параметра --chromium-bin требуется значение" >&2; exit 2; }
            CHROMIUM_BIN="$2"; shift 2 ;;
        --memory-high)
            [[ $# -ge 2 ]] || { echo "Для параметра --memory-high требуется значение" >&2; exit 2; }
            MEMORY_HIGH="$2"; shift 2 ;;
        --memory-max)
            [[ $# -ge 2 ]] || { echo "Для параметра --memory-max требуется значение" >&2; exit 2; }
            MEMORY_MAX="$2"; shift 2 ;;
        --enable)
            ENABLE_NOW=1; shift ;;
        *)
            echo "Неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done

if [[ -z "$SERVER_URL" || -z "$TOKEN" ]]; then
    echo "Использование: $0 --server <URL> --token <TOKEN> [--max-open-profiles 10] [--driver yandex_mv3|chromium_cdp] [--chromium-bin <path>] [--memory-high <value>] [--memory-max <value>] [--enable]" >&2
    exit 2
fi

if [[ -n "$DRIVER" && "$DRIVER" != "yandex_mv3" && "$DRIVER" != "chromium_cdp" ]]; then
    echo "Недопустимое значение --driver: '$DRIVER' (допустимо: yandex_mv3, chromium_cdp)" >&2
    exit 2
fi

if [[ -n "$MEMORY_HIGH" && ! "$MEMORY_HIGH" =~ ^[[:alnum:].%]+$ ]]; then
    echo "Недопустимое значение --memory-high: '$MEMORY_HIGH'" >&2
    exit 2
fi

if [[ -n "$MEMORY_MAX" && ! "$MEMORY_MAX" =~ ^[[:alnum:].%]+$ ]]; then
    echo "Недопустимое значение --memory-max: '$MEMORY_MAX'" >&2
    exit 2
fi

if [[ ! -x "$WORKER_BIN" ]]; then
    echo "Не найден бинарник $WORKER_BIN. Выполните: cd tools/desktop-worker && cargo build --release --locked" >&2
    exit 1
fi

CONFIG_DIR="${XDG_CONFIG_HOME:-$HOME/.config}/agelto"
UNIT_DIR="${XDG_CONFIG_HOME:-$HOME/.config}/systemd/user"
ENV_FILE="$CONFIG_DIR/desktop-worker.env"
UNIT_FILE="$UNIT_DIR/agelto-desktop-worker.service"

mkdir -p "$CONFIG_DIR" "$UNIT_DIR"
chmod 700 "$CONFIG_DIR"

umask 077
cat > "$ENV_FILE" <<EOF
AGELTO_SYNC_URL=${SERVER_URL}
AGELTO_SYNC_TOKEN=${TOKEN}
DISPLAY=${DISPLAY:-:0}
EOF
if [[ -n "${WAYLAND_DISPLAY:-}" ]]; then
    echo "WAYLAND_DISPLAY=${WAYLAND_DISPLAY}" >> "$ENV_FILE"
fi
if [[ -n "${XDG_RUNTIME_DIR:-}" ]]; then
    echo "XDG_RUNTIME_DIR=${XDG_RUNTIME_DIR}" >> "$ENV_FILE"
fi
if [[ -n "$DRIVER" ]]; then
    echo "AGELTO_BROWSER_DRIVER=${DRIVER}" >> "$ENV_FILE"
fi
if [[ -n "$CHROMIUM_BIN" ]]; then
    echo "AGELTO_CHROMIUM_BIN=${CHROMIUM_BIN}" >> "$ENV_FILE"
fi
chmod 600 "$ENV_FILE"

EXEC_START="${WORKER_BIN} daemon --interval-ms ${INTERVAL_MS} --max-open-profiles ${MAX_OPEN}"
if [[ -n "$DRIVER" ]]; then
    EXEC_START="${EXEC_START} --driver ${DRIVER}"
fi

{
    cat <<EOF
[Unit]
Description=Agelto Desktop Worker Daemon (proxy sync + browser profile supervisor)
After=graphical-session.target network-online.target

[Service]
Type=simple
EnvironmentFile=${ENV_FILE}
ExecStart=${EXEC_START}
Restart=on-failure
RestartSec=3
EOF
    if [[ -n "$MEMORY_HIGH" || -n "$MEMORY_MAX" ]]; then
        echo "MemoryAccounting=yes"
        if [[ -n "$MEMORY_HIGH" ]]; then
            echo "MemoryHigh=${MEMORY_HIGH}"
        fi
        if [[ -n "$MEMORY_MAX" ]]; then
            echo "MemoryMax=${MEMORY_MAX}"
        fi
    fi
    cat <<EOF

[Install]
WantedBy=default.target
EOF
} > "$UNIT_FILE"
chmod 644 "$UNIT_FILE"

echo "Записаны файлы:"
echo "  ENV:  $ENV_FILE (0600)"
echo "  UNIT: $UNIT_FILE"

if command -v systemctl >/dev/null 2>&1; then
    systemctl --user daemon-reload
    if [[ "$ENABLE_NOW" -eq 1 ]]; then
        systemctl --user enable --now agelto-desktop-worker.service
        systemctl --user --no-pager status agelto-desktop-worker.service || true
    else
        echo "Для запуска выполните:"
        echo "  systemctl --user enable --now agelto-desktop-worker.service"
    fi
fi
