#!/usr/bin/env bash
set -euo pipefail

# Устанавливает managed-политику Яндекс Браузера для автоматической установки
# расширения Agelto во ВСЕ профили (включая динамически создаваемые `profile-create`)
# и сохранения его активности после перезапусков без ручного «Включить».
#
# Использование:
#   sudo ./install-yandex-policy.sh --update-url https://internal.example/agelto/updates.xml [--crx public/desktop-extension/agelto-extension.crx]
#   sudo ./install-yandex-policy.sh --dev-unpacked
#   ./install-yandex-policy.sh --update-url http://127.0.0.1:8787/updates.xml --policy-dir /tmp/test-policy

SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
EXT_ID="dppclpdomednagohpngppiegpldkpofa"
UPDATE_URL=""
DEV_UNPACKED=0
POLICY_DIR="/etc/opt/yandex/browser/policies/managed"
CRX_PATH=""
EXT_DIR="/usr/share/YandexBrowser/extensions"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --update-url)
            [[ $# -ge 2 ]] || { echo "Для --update-url требуется значение." >&2; exit 2; }
            UPDATE_URL="$2"
            shift 2
            ;;
        --dev-unpacked)
            DEV_UNPACKED=1
            shift
            ;;
        --policy-dir)
            [[ $# -ge 2 ]] || { echo "Для --policy-dir требуется значение." >&2; exit 2; }
            POLICY_DIR="$2"
            shift 2
            ;;
        --crx)
            [[ $# -ge 2 ]] || { echo "Для --crx требуется путь к файлу .crx." >&2; exit 2; }
            CRX_PATH="$2"
            shift 2
            ;;
        --extensions-dir)
            [[ $# -ge 2 ]] || { echo "Для --extensions-dir требуется путь к каталогу." >&2; exit 2; }
            EXT_DIR="$2"
            shift 2
            ;;
        *) echo "Неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done

if [[ "$DEV_UNPACKED" -eq 0 ]]; then
    if [[ -z "$UPDATE_URL" ]]; then
        echo "Укажите --update-url (HTTPS или локальный http://127.0.0.1|localhost URL файла updates.xml для подписанного .crx) либо --dev-unpacked для локального стенда." >&2
        exit 2
    fi

    if [[ "$UPDATE_URL" =~ [[:space:]\'\"\\[:cntrl:]] ]] || ! [[ "$UPDATE_URL" =~ ^(https://[^/]+/|http://(127\.0\.0\.1|localhost)(:[0-9]+)?/).+ ]]; then
        echo "Недопустимый --update-url: разрешены только https:// или локальный http://127.0.0.1|localhost без пробелов, кавычек и спецсимволов." >&2
        exit 2
    fi
fi

mkdir -p "$POLICY_DIR"
tmp_policy=$(mktemp "$POLICY_DIR/.agelto-extension.json.XXXXXX")
trap 'rm -f "$tmp_policy"' EXIT
python3 -c '
import json, sys
ext_id, url, dev_unpacked = sys.argv[1], sys.argv[2], sys.argv[3] == "1"
policy = {
    "NativeMessagingBlocklist": ["*"],
    "NativeMessagingAllowlist": ["ru.agelto.desktop"],
    "WebRtcIPHandling": "disable_non_proxied_udp",
    "QuicAllowed": False,
    "DnsOverHttpsMode": "off",
    "NetworkPredictionOptions": 2,
    "BackgroundModeEnabled": False,
    "SyncDisabled": True,
    "CloudDocumentsDisabled": True,
    "DefaultNotificationsSetting": 2,
    "DefaultPopupsSetting": 2,
    "DefaultGeolocationSetting": 2,
    "AudioCaptureAllowed": False,
    "VideoCaptureAllowed": False,
    "MetricsReportingEnabled": False,
    "TranslateEnabled": False,
    "SpellcheckEnabled": False,
    "AutofillAddressEnabled": False,
    "AutofillCreditCardEnabled": False,
    "PasswordManagerEnabled": False,
    "PromotionalTabsEnabled": False,
    "WelcomePageOnOSUpgradeEnabled": False,
    "DefaultBrowserSettingEnabled": False,
    "EnableMediaRouter": False,
    "DiskCacheSize": 33554432,
    "HighEfficiencyModeEnabled": True,
    "HardwareAccelerationModeEnabled": False,
}
if dev_unpacked:
    policy["ExtensionInstallAllowlist"] = [ext_id]
else:
    policy["ExtensionInstallForcelist"] = [f"{ext_id};{url}"]
print(json.dumps(policy, ensure_ascii=False, indent=2))
' "$EXT_ID" "$UPDATE_URL" "$DEV_UNPACKED" > "$tmp_policy"
chmod 0644 "$tmp_policy"
mv -f "$tmp_policy" "$POLICY_DIR/agelto-extension.json"
trap - EXIT
echo "Установлена политика: $POLICY_DIR/agelto-extension.json"

if [[ -n "$CRX_PATH" ]]; then
    if [[ ! -f "$CRX_PATH" ]]; then
        echo "Не найден файл .crx: $CRX_PATH" >&2
        exit 1
    fi
    VERSION=$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["version"])' "$SCRIPT_DIR/../extension/manifest.json")
    mkdir -p "$EXT_DIR"
    cp -f "$CRX_PATH" "$EXT_DIR/agelto-extension.crx"
    chmod 0644 "$EXT_DIR/agelto-extension.crx"
    python3 -c '
import json, sys
crx_dest, version = sys.argv[1], sys.argv[2]
print(json.dumps({
    "external_crx": crx_dest,
    "external_version": version,
}, ensure_ascii=False, indent=2))
' "$EXT_DIR/agelto-extension.crx" "$VERSION" > "$EXT_DIR/${EXT_ID}.json"
    chmod 0644 "$EXT_DIR/${EXT_ID}.json"
    echo "Установлен external_crx: $EXT_DIR/${EXT_ID}.json (v${VERSION})"
fi
