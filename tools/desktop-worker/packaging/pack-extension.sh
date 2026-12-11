#!/usr/bin/env bash
set -euo pipefail

# Упаковывает MV3-расширение Agelto в подписанный .crx и генерирует updates.xml
# для корпоративной политики ExtensionInstallForcelist Яндекс Браузера.
#
# Использование:
#   ./tools/desktop-worker/packaging/pack-extension.sh \
#     --key ~/.config/agelto/agelto-extension.pem \
#     --base-url http://127.0.0.1:8080/desktop-extension \
#     --out-dir public/desktop-extension

SCRIPT_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
WORKER_DIR=$(cd "$SCRIPT_DIR/.." && pwd)
EXT_DIR="$WORKER_DIR/extension"
EXPECTED_EXT_ID="dppclpdomednagohpngppiegpldkpofa"

KEY_PATH="${HOME}/.config/agelto/agelto-extension.pem"
OUT_DIR=""
BASE_URL=""
BROWSER="/usr/bin/yandex-browser"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --key)
            [[ $# -ge 2 ]] || { echo "Для --key требуется путь к .pem-файлу." >&2; exit 2; }
            KEY_PATH="$2"
            shift 2
            ;;
        --out-dir)
            [[ $# -ge 2 ]] || { echo "Для --out-dir требуется путь к каталогу." >&2; exit 2; }
            OUT_DIR="$2"
            shift 2
            ;;
        --base-url)
            [[ $# -ge 2 ]] || { echo "Для --base-url требуется URL." >&2; exit 2; }
            BASE_URL="${2%/}"
            shift 2
            ;;
        --browser)
            [[ $# -ge 2 ]] || { echo "Для --browser требуется путь к браузеру." >&2; exit 2; }
            BROWSER="$2"
            shift 2
            ;;
        *)
            echo "Неизвестный параметр: $1" >&2
            exit 2
            ;;
    esac
done

if [[ -z "$BASE_URL" || -z "$OUT_DIR" ]]; then
    echo "Использование: $0 --base-url <URL> --out-dir <DIR> [--key <PEM>] [--browser <PATH>]" >&2
    exit 2
fi

if [[ ! -f "$KEY_PATH" ]]; then
    echo "Не найден приватный ключ: $KEY_PATH" >&2
    exit 1
fi

if [[ ! -x "$BROWSER" ]]; then
    echo "Не найден исполняемый файл браузера: $BROWSER" >&2
    exit 1
fi

ACTUAL_EXT_ID=$(python3 -c '
import hashlib, subprocess, sys
der = subprocess.check_output(
    ["openssl", "rsa", "-in", sys.argv[1], "-pubout", "-outform", "DER"],
    stderr=subprocess.DEVNULL,
)
digest = hashlib.sha256(der).hexdigest()[:32]
print("".join(chr(ord("a") + int(c, 16)) for c in digest))
' "$KEY_PATH")

if [[ "$ACTUAL_EXT_ID" != "$EXPECTED_EXT_ID" ]]; then
    echo "Ошибка: ключ $KEY_PATH соответствует ID $ACTUAL_EXT_ID, ожидался $EXPECTED_EXT_ID." >&2
    exit 1
fi

VERSION=$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["version"])' "$EXT_DIR/manifest.json")

TMP_DIR=$(mktemp -d)
trap 'rm -rf "$TMP_DIR"' EXIT
cp -a "$EXT_DIR" "$TMP_DIR/agelto-extension"

"$SCRIPT_DIR/generate-updates-xml.sh" "$VERSION" "${BASE_URL}/agelto-extension.crx" > "$TMP_DIR/updates.xml"
python3 - "$TMP_DIR/agelto-extension/manifest.json" "${BASE_URL}/updates.xml" <<'PY'
import json
import sys
from pathlib import Path

manifest = Path(sys.argv[1])
contents = json.loads(manifest.read_text())
contents["update_url"] = sys.argv[2]
manifest.write_text(json.dumps(contents, ensure_ascii=False, indent=2) + "\n")
PY

"$BROWSER" --user-data-dir="$TMP_DIR/browser-profile" --pack-extension="$TMP_DIR/agelto-extension" --pack-extension-key="$KEY_PATH" >/dev/null 2>&1

if [[ ! -f "$TMP_DIR/agelto-extension.crx" ]]; then
    echo "Ошибка: браузер не создал $TMP_DIR/agelto-extension.crx" >&2
    exit 1
fi

mkdir -p "$OUT_DIR"
PUBLISH_DIR=$(mktemp -d "$OUT_DIR/.crx-release.XXXXXX")
trap 'rm -rf "$TMP_DIR" "$PUBLISH_DIR"' EXIT
install -m 0644 "$TMP_DIR/agelto-extension.crx" "$PUBLISH_DIR/agelto-extension.crx"
install -m 0644 "$TMP_DIR/updates.xml" "$PUBLISH_DIR/updates.xml"
mv -f "$PUBLISH_DIR/agelto-extension.crx" "$OUT_DIR/agelto-extension.crx"
mv -f "$PUBLISH_DIR/updates.xml" "$OUT_DIR/updates.xml"

echo "Собрано расширение:"
echo "  EXT_ID:      $ACTUAL_EXT_ID"
echo "  VERSION:     $VERSION"
echo "  CRX:         $OUT_DIR/agelto-extension.crx"
echo "  UPDATES_XML: $OUT_DIR/updates.xml"
echo "  UPDATE_URL:  ${BASE_URL}/updates.xml"
