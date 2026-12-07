#!/usr/bin/env bash
set -euo pipefail

# Устанавливает managed-политику Яндекс Браузера для автоматической установки
# расширения Agelto во ВСЕ профили (включая динамически создаваемые `profile-create`)
# и сохранения его активности после перезапусков без ручного «Включить».
#
# Использование:
#   sudo ./install-yandex-policy.sh --update-url https://internal.example/agelto/updates.xml
#   ./install-yandex-policy.sh --update-url http://127.0.0.1:8787/updates.xml --policy-dir /tmp/test-policy

EXT_ID="decojboedmjojiohafogfjiginklijdh"
UPDATE_URL=""
POLICY_DIR="/etc/opt/yandex/browser/policies/managed"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --update-url) UPDATE_URL="$2"; shift 2 ;;
        --policy-dir) POLICY_DIR="$2"; shift 2 ;;
        *) echo "Неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done

if [[ -z "$UPDATE_URL" ]]; then
    echo "Укажите --update-url (HTTP/HTTPS URL файла updates.xml для подписанного .crx)." >&2
    exit 2
fi

mkdir -p "$POLICY_DIR"
cat > "$POLICY_DIR/agelto-extension.json" <<EOF
{
  "ExtensionInstallForcelist": [
    "${EXT_ID};${UPDATE_URL}"
  ],
  "NativeMessagingAllowlist": [
    "ru.agelto.desktop"
  ]
}
EOF
chmod 0644 "$POLICY_DIR/agelto-extension.json"
echo "Установлена политика: $POLICY_DIR/agelto-extension.json"
