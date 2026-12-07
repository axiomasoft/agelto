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

cat <<EOF
<?xml version='1.0' encoding='UTF-8'?>
<gupdate xmlns='http://www.google.com/update2/response' protocol='2.0'>
  <app appid='${EXT_ID}'>
    <updatecheck codebase='${CRX_URL}' version='${VERSION}' />
  </app>
</gupdate>
EOF
