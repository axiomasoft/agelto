#!/usr/bin/env bash
#
# Запуск Playwright MCP с прокси из .env.
#
# Проблема 1 — прокси. Chromium-флаг --proxy-server игнорирует встроенные в URL креды
# (http://user:pass@host:port) → прокси отдаёт 407 → net::ERR_INVALID_AUTH_CREDENTIALS.
# Решение: передаём прокси-креды Playwright раздельно через browser.launchOptions.proxy
# (server + username + password) во временном конфиге --config.
#
# Проблема 2 — TLS российских госплощадок. zakupki.gov.ru отдаёт цепочку Минцифры
# (корень 2022 + Sub CA 2024), которой нет в дефолтном наборе корней Chromium →
# browser_navigate падает с net::ERR_CERT_AUTHORITY_INVALID. Бандл в репозитории
# (docker/php/certs/russian-trusted-ca.pem) Chromium НЕ читает: он берёт системный
# NSS-store, а NODE_EXTRA_CA_CERTS влияет только на Node, не на сетевой стек браузера.
# Решение: contextOptions.ignoreHTTPSErrors для контекстов РАЗВЕДКИ.
#
# Граница: послабление живёт ТОЛЬКО в этом launcher'е — инструменте ручной разведки.
# Боевой HTTP-клиент площадки проверку НЕ ослабляет: у него узкая опция `verify` с бандлом
# по карте `crawler.tls.bundles` (единственный носитель — SourceTlsTrust), `verify => false`
# запрещён абсолютно и закреплён тестом. Вносить
# бандл в системный трест образа тоже запрещено — доверие российскому УЦ получил бы весь
# контейнер, включая исходящий канал к LLM-провайдеру.
#
# Креды живут только в .env (PLAYWRIGHT_MCP_PROXY_SERVER=http://user:pass@host:port)
# и во временном конфиге (mktemp, mode 600), который удаляется при выходе.
#
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

# Visible route diagnostics use the configured proxy, strict TLS and a pinned MCP.
route_check=false
if [[ ${1:-} == --route-check ]]; then
  route_check=true
  shift
fi

# Значение из .env, со снятием возможных обрамляющих кавычек.
RAW="$(grep -E '^PLAYWRIGHT_MCP_PROXY_SERVER=' "$ROOT/.env" 2>/dev/null | head -n1 | cut -d= -f2- || true)"
RAW="${RAW%\"}"; RAW="${RAW#\"}"
RAW="${RAW%\'}"; RAW="${RAW#\'}"

if [[ $route_check == true && -z $RAW ]]; then
  echo 'Маршрут проекта не настроен: показ через прокси невозможен.' >&2
  exit 1
fi

CONFIG="$(mktemp "${TMPDIR:-/tmp}/playwright-mcp-XXXXXX")"
chmod 600 "$CONFIG"
trap 'rm -f "$CONFIG"' EXIT

# Раскладываем URL на server/username/password и пишем JSON-конфиг.
# Прокси может быть не задан — тогда в конфиге остаётся только contextOptions.
PWMCP_PROXY="$RAW" PWMCP_CONFIG="$CONFIG" PWMCP_ROUTE_CHECK="$route_check" node -e '
  const fs = require("fs");
  const raw = process.env.PWMCP_PROXY;
  const routeCheck = process.env.PWMCP_ROUTE_CHECK === "true";
  const launchOptions = {};
  if (raw) {
    let proxy;
    try {
      const u = new URL(raw);
      proxy = { server: `${u.protocol}//${u.host}` };
      if (u.username) proxy.username = decodeURIComponent(u.username);
      if (u.password) proxy.password = decodeURIComponent(u.password);
    } catch {
      if (routeCheck) {
        console.error("Для проверки маршрута нужен корректный URL прокси проекта.");
        process.exit(1);
      }
      proxy = { server: raw };
    }
    if (routeCheck && /^socks5:/i.test(proxy.server) && (proxy.username || proxy.password)) {
      console.error("Playwright с Яндекс Браузером не поддерживает авторизацию SOCKS5. Запрос не отправлен.");
      process.exit(1);
    }
    launchOptions.proxy = proxy;
  }
  fs.writeFileSync(process.env.PWMCP_CONFIG, JSON.stringify({
    browser: {
      launchOptions,
      // Цепочка Минцифры у госплощадок — см. шапку файла. Послабление ограничено
      // этим launcher-ом разведки и не относится к боевому клиенту.
      contextOptions: { ignoreHTTPSErrors: !routeCheck },
    },
  }));
'

# Без exec — чтобы trap почистил временный конфиг после остановки сервера.
if [[ $route_check == true ]]; then
  npx -y @playwright/mcp@0.0.82 --config "$CONFIG" --isolated --executable-path /usr/bin/yandex-browser "$@"
else
  npx -y @playwright/mcp@latest --config "$CONFIG" "$@"
fi
