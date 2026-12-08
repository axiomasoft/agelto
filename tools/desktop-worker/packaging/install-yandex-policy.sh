#!/usr/bin/env bash
set -euo pipefail

# Устанавливает managed-политику Яндекс Браузера для автоматической установки
# расширения Agelto во ВСЕ профили (включая динамически создаваемые `profile-create`)
# и сохранения его активности после перезапусков без ручного «Включить».
#
# Использование:
#   sudo ./install-yandex-policy.sh --update-url https://internal.example/agelto/updates.xml
#   ./install-yandex-policy.sh --update-url http://127.0.0.1:8787/updates.xml --policy-dir /tmp/test-policy

EXT_ID="dppclpdomednagohpngppiegpldkpofa"
UPDATE_URL=""
POLICY_DIR="/etc/opt/yandex/browser/policies/managed"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --update-url)
            [[ $# -ge 2 ]] || { echo "Для --update-url требуется значение." >&2; exit 2; }
            UPDATE_URL="$2"
            shift 2
            ;;
        --policy-dir)
            [[ $# -ge 2 ]] || { echo "Для --policy-dir требуется значение." >&2; exit 2; }
            POLICY_DIR="$2"
            shift 2
            ;;
        *) echo "Неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done

if [[ -z "$UPDATE_URL" ]]; then
    echo "Укажите --update-url (HTTPS или локальный http://127.0.0.1|localhost URL файла updates.xml для подписанного .crx)." >&2
    exit 2
fi

if [[ "$UPDATE_URL" =~ [[:space:]\'\"\\[:cntrl:]] ]] || ! [[ "$UPDATE_URL" =~ ^(https://[^/]+/|http://(127\.0\.0\.1|localhost)(:[0-9]+)?/).+ ]]; then
    echo "Недопустимый --update-url: разрешены только https:// или локальный http://127.0.0.1|localhost без пробелов, кавычек и спецсимволов." >&2
    exit 2
fi

mkdir -p "$POLICY_DIR"
tmp_policy=$(mktemp "$POLICY_DIR/.agelto-extension.json.XXXXXX")
trap 'rm -f "$tmp_policy"' EXIT
python3 -c '
import json, sys
ext_id, url = sys.argv[1], sys.argv[2]
print(json.dumps({
    "ExtensionInstallForcelist": [f"{ext_id};{url}"],
    "NativeMessagingBlocklist": ["*"],
    "NativeMessagingAllowlist": ["ru.agelto.desktop"],
    "WebRtcIPHandling": "disable_non_proxied_udp",
    "QuicAllowed": False,
    "DnsOverHttpsMode": "off",
    "NetworkPredictionOptions": 2,
}, ensure_ascii=False, indent=2))
' "$EXT_ID" "$UPDATE_URL" > "$tmp_policy"
chmod 0644 "$tmp_policy"
mv -f "$tmp_policy" "$POLICY_DIR/agelto-extension.json"
trap - EXIT
echo "Установлена политика: $POLICY_DIR/agelto-extension.json"
