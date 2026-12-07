#!/usr/bin/env bash
set -euo pipefail

# Генерирует updates.xml для ExtensionInstallForcelist.
# Перед этим соберите .crx:
#   /usr/bin/yandex-browser --pack-extension=/path/to/tools/desktop-worker/extension \
#     --pack-extension-key=/secure/path/agelto-extension.pem

EXT_ID="decojboedmjojiohafogfjiginklijdh"
VERSION="${1:-1.1.0}"
CRX_URL="${2:-}"

if [[ -z "$CRX_URL" ]]; then
    echo "Использование: $0 <VERSION> <CRX_URL>" >&2
    exit 2
fi

if ! [[ "$VERSION" =~ ^[0-9]+(\.[0-9]+){1,3}$ ]]; then
    echo "Недопустимая версия расширения: expected N.N[.N[.N]]" >&2
    exit 2
fi

if [[ "$CRX_URL" =~ [[:space:]\'\"\\[:cntrl:]] ]] || ! [[ "$CRX_URL" =~ ^(https://[^/]+/|http://(127\.0\.0\.1|localhost)(:[0-9]+)?/).+ ]]; then
    echo "Недопустимый CRX_URL: разрешены только https:// или локальный http://127.0.0.1|localhost без пробелов, кавычек и спецсимволов." >&2
    exit 2
fi

python3 -c '
import sys
from xml.sax.saxutils import quoteattr

ext_id, crx_url, version = sys.argv[1], sys.argv[2], sys.argv[3]
print("<?xml version=\x271.0\x27 encoding=\x27UTF-8\x27?>")
print("<gupdate xmlns=\x27http://www.google.com/update2/response\x27 protocol=\x272.0\x27>")
print(f"  <app appid={quoteattr(ext_id)}>")
print(f"    <updatecheck codebase={quoteattr(crx_url)} version={quoteattr(version)} />")
print("  </app>")
print("</gupdate>")
' "$EXT_ID" "$CRX_URL" "$VERSION"
