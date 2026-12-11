#!/usr/bin/env bash
set -euo pipefail

# Устанавливает managed-политику Яндекс Браузера для автоматической установки
# расширения Agelto во ВСЕ профили (включая динамически создаваемые `profile-create`)
# и сохранения его активности после перезапусков без ручного «Включить».
#
# Использование:
#   sudo ./install-yandex-policy.sh --update-url https://internal.example/agelto/updates.xml [--crx public/desktop-extension/agelto-extension.crx]
#   sudo ./install-yandex-policy.sh --dev-unpacked
#   sudo ./install-yandex-policy.sh --crx-only --crx public/desktop-extension/agelto-extension.crx
#   ./install-yandex-policy.sh --update-url http://127.0.0.1:8787/updates.xml --policy-dir /tmp/test-policy

SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
EXT_ID="dppclpdomednagohpngppiegpldkpofa"
UPDATE_URL=""
DEV_UNPACKED=0
POLICY_DIR="/etc/opt/yandex/browser/policies/managed"
CRX_PATH=""
CRX_ONLY=0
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
        --crx-only)
            CRX_ONLY=1
            shift
            ;;
        --extensions-dir)
            [[ $# -ge 2 ]] || { echo "Для --extensions-dir требуется путь к каталогу." >&2; exit 2; }
            EXT_DIR="$2"
            shift 2
            ;;
        *) echo "Неизвестный параметр: $1" >&2; exit 2 ;;
    esac
done

publish_local_crx() (
    if [[ ! -f "$CRX_PATH" ]]; then
        echo "Не найден файл .crx: $CRX_PATH" >&2
        exit 1
    fi
    mkdir -p "$EXT_DIR"
    ext_dir=$(cd "$EXT_DIR" && pwd)
    tmp_crx=$(mktemp "$ext_dir/.agelto-crx.XXXXXX")
    tmp_descriptor=""
    cleanup() {
        if [[ -n "${tmp_crx}" ]]; then
            rm -f -- "$tmp_crx"
        fi
        if [[ -n "${tmp_descriptor}" ]]; then
            rm -f -- "$tmp_descriptor"
        fi
    }
    trap cleanup EXIT
    cp -- "$CRX_PATH" "$tmp_crx"
    version=$(python3 - "$tmp_crx" "$EXT_ID" <<'PY'
import base64
import hashlib
import json
import re
import sys
import zipfile

try:
    with open(sys.argv[1], 'rb') as package:
        if package.read(8) != b'Cr24\x03\x00\x00\x00':
            raise ValueError('ожидался пакет CRX3')
        with zipfile.ZipFile(package) as archive:
            manifest = json.loads(archive.read('manifest.json'))
    key = base64.b64decode(manifest['key'], validate=True)
    identifier = hashlib.sha256(key).hexdigest()[:32].translate(
        str.maketrans('0123456789abcdef', 'abcdefghijklmnop')
    )
    if identifier != sys.argv[2]:
        raise ValueError('ключ в манифесте не соответствует ID расширения Agelto')
    version = manifest['version']
    if not re.fullmatch(r'(?:0|[1-9][0-9]{0,4})(?:\.(?:0|[1-9][0-9]{0,4})){0,3}', version):
        raise ValueError('некорректная версия в манифесте')
    print(version)
except (OSError, KeyError, TypeError, ValueError, zipfile.BadZipFile) as error:
    sys.exit(f'Некорректный пакет Agelto CRX: {error}')
PY
    )
    crx_dest="$ext_dir/agelto-extension-$version.crx"
    chmod 0644 "$tmp_crx"
    if [[ -e "$crx_dest" ]]; then
        if ! cmp -s -- "$tmp_crx" "$crx_dest"; then
            echo "Не удалось опубликовать $crx_dest. Если версия уже занята другим пакетом, увеличьте номер релиза." >&2
            exit 1
        fi
    else
        mv -f -- "$tmp_crx" "$crx_dest"
        tmp_crx=""
    fi
    chmod 0644 "$crx_dest"

    tmp_descriptor=$(mktemp "$ext_dir/.agelto-descriptor.XXXXXX")
    python3 -c '
import json, sys
print(json.dumps({"external_crx": sys.argv[1], "external_version": sys.argv[2]}, indent=2))
' "$crx_dest" "$version" > "$tmp_descriptor"
    chmod 0644 "$tmp_descriptor"
    mv -f -- "$tmp_descriptor" "$ext_dir/$EXT_ID.json"
    tmp_descriptor=""
    echo "Установлен external_crx: $ext_dir/$EXT_ID.json (v$version)"
)

if [[ "$CRX_ONLY" -eq 1 ]]; then
    if [[ -z "$CRX_PATH" || -n "$UPDATE_URL" || "$DEV_UNPACKED" -eq 1 ]]; then
        echo "Укажите --crx-only вместе с --crx, без --update-url и --dev-unpacked." >&2
        exit 2
    fi
    publish_local_crx
    exit 0
fi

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

if [[ -n "$CRX_PATH" ]]; then
    publish_local_crx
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
    policy["ExtensionSettings"] = {ext_id: {
        "installation_mode": "force_installed",
        "update_url": url,
        "override_update_url": True,
    }}
print(json.dumps(policy, ensure_ascii=False, indent=2))
' "$EXT_ID" "$UPDATE_URL" "$DEV_UNPACKED" > "$tmp_policy"
chmod 0644 "$tmp_policy"
mv -f "$tmp_policy" "$POLICY_DIR/agelto-extension.json"
trap - EXIT
echo "Установлена политика: $POLICY_DIR/agelto-extension.json"
