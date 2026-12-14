---
audience: dev
type: howto
status: living
---

# ЕИС: реестр граблей, диагностика и чек-лист онбординга RU VDS

Здесь собраны практические проблемы доступа к `zakupki.gov.ru` и ограничения текущей архитектуры **BrowseHub v1**, о которых нужно помнить перед запуском на пуле VDS.

## 1. Реестр граблей (не наступать второй раз)

### 1. Зарубежные резидентские прокси отдают `403` до ЕИС
- **Симптом:** в браузере `ERR_TUNNEL_CONNECTION_FAILED`, хотя «IP российский и резидентский».
- **Причина:** входной шлюз прокси-провайдера (например, `WorldStream`, `AS49981`) режет `CONNECT zakupki.gov.ru:443` ответом `HTTP/1.1 403 Forbidden: access to this resource is blocked`.
- **Диагностика:** `scripts/proxy-preflight.py` (этап 1 — сырой `CONNECT`) и заголовок `X-BrowseHub-Proxy-Error: upstream_blocked_403` в прокси-модуле `browsehub-core`.

### 2. «Московский» VDS с перекупленной RIPE `LEGACY`-подсетью или свежим трансфером (IHOR и Sprintbox Москва)
- **Симптом:** обычный интернет (`ya.ru`) работает, но `zakupki.gov.ru` и ЭТП (`roseltorg.ru`, `sberbank-ast.ru`) висят по таймауту (нет `TCP SYN-ACK`).
- **Подтверждённые кейсы:**
  - **IHOR (`AS209641`, `132.243.26.0/24`):** статус `LEGACY`, перенос через `rir_geo=AE` и `as_cc=GB`.
  - **Sprintbox Москва (`AS218363`, `191.44.60.0/22`):** блок `RU-SPRINTHOST-20261115` перенесён из LACNIC (`rir_geo=SC`, `ip-api=TH`) 15.11.2026 → `TCP SYN DROP`. При этом **Sprintbox СПб (`AS35278`, `212.116.115.0/24`, Xelent)** проходит `zakupki.gov.ru` за `0.10 с`.
- **Профилактика:** сначала брать **1 минимальный VDS**, прогонять `scripts/proxy-preflight.py` (`ASSIGNED PA`, `as_cc=RU`, `rir_geo=RU`, живой `HTTP 200` до ЕИС) и только потом масштабировать.

### 2.1. Ловушка split-VPN и `2ip.io` при настройке UFW `--allow-from`
- **Симптом:** на VDS `3proxy` работает, а с рабочей станции `curl` получает `Connection timed out` или `Connection reset by peer`.
- **Причина:** при split-tunneling VPN зарубежный `2ip.io` показывает IP VPN, а подключение к RU VDS идёт с домашнего/офисного IP — UFW дропает его.
- **Решение:** передавать `--allow-from auto` в `scripts/setup-ru-vds-proxy.sh` (берёт реальный IP из `$SSH_CLIENT`).

### 3. `3proxy` с `maxconn 1` или включённым IPv6
- **Симптом:** одиночный `curl` работает, а браузер зависает или бесконечно перепроходит PoW.
- **Причина:** браузер открывает 6+ параллельных TCP-соединений, а IPv6/Happy Eyeballs меняет `X-Real-IP` и сбрасывает JWT-куку.
- **Профилактика:** ставить `3proxy` строго через `scripts/setup-ru-vds-proxy.sh` (`-4`, `maxconn 256`, UFW allowlist).

### 4. Согласованность `allow_html` для карточек (`detail_part`) во всех слоях
- **Суть проблемы:** для `document` и `listing_csv` любой HTML — признак ошибки/WAF, а для `detail_part` (`EIS_DETAIL_TRANSPORT=desktop_browser`) полезный ответ сам является HTML.
- **Как решено:** `allow_html = (task_kind == "detail_part")` проброшен через `AgeltoBrowseHubTasks` / контроллер загрузки BrowseHub v1, `DesktopBrowserListingTransport`, `browsehub-worker` (`session_broker.rs` + loopback) и MV3 `offscreen.js`. Валидный HTML карточек пропускается, а challenge-страницы и техработы жёстко блокируются.
- **Единственный оставшийся серверный HTTP-вызов ЕИС:** разовая синхронизация дерева ОКПД2 (`Okpd2NodeSynchronizer`).

### 5. Холодный старт Session-Broker и гонка `cookie-verification`
- **Симптом:** после `profile-start <name>` команда `browsehub-worker sessions` возвращает `"sessions": []`.
- **Причина:** расширение отправляет куки в RAM брокера после первого визита на `zakupki.gov.ru` (или после первой задачи через MV3 fallback).
- **Правило:** не открывайте одновременно 2 вкладки `zakupki.gov.ru` в холодном профиле до получения JWT — вторая вкладка перезапишет cookie верификации и сломает проверку первой.

### 6. Delayed update `external_crx` в Яндекс Браузере
- **Симптом:** обновили `.crx`, перезапустили профиль один раз — а `browsehub-worker profiles` показывает старую версию.
- **Причина:** при первом старте Chromium только распаковывает новую версию рядом со старой, переключая активный service worker только на **втором** перезапуске.
- **Решение:** при обновлении `.crx` поднимать `--version` в `pack-extension.sh`. На станции с уже установленной политикой `/etc/opt/yandex/browser/policies/managed/browsehub-extension.json` публикуйте только файл:
  ```bash
  sudo ~/projects/packages/browsehub/worker/packaging/install-yandex-policy.sh \
    --extension-id dppclpdomednagohpngppiegpldkpofa \
    --crx-only \
    --crx public/browsehub-extension/browsehub-extension.crx
  ```
  (для первичной установки используйте `--dev-unpacked --crx ...`). Затем перезапустите активные профили **дважды** и проверьте `extensionUpToDate: true`.

### 7. Рассинхрон пулов Proxyma, старые профили и потолок `origin_budget`
- **Старые отключённые профили (`eis-1..5`, `direct-local`):** на стенде `ws-local` актуальные рабочие профили — `vds-sprintbox`, `vds-sprintbox-2..6` и `vds-vintera` (`namespace=eis`, `driver_kind=yandex_mv3`, `expected_status=applied`), а `eis-1..5` переведены в `blocked`/`disabled`. Нерабочие прокси держите отключёнными в `resources/proxies/list.json` и `bh_profile_bindings`, иначе `browsehub-worker doctor` будет отмечать их как disconnected.
- **Пулы маршрутов:** убедитесь, что каждый новый VDS добавлен во все нужные профили Proxyma (`eis.audit`, `eis-listing`, `eis-detail`, `eis-download`), а `EIS_LISTING_DESKTOP_ROUTE_PROFILE` в `.env` совпадает с пулом рабочей станции.
- **Потолок `origin_budget`:** в `config/platforms/eis.php` задано `origin_budget: 50 req/min, max_inflight: 5`. При расширении живого пула (7+ VDS) поднимайте `origin_budget` пропорционально (`N × 10 req/min`, `max_inflight: N`).

### 8. Пустые 0-байтные ответы Varnish (`HTTP 200`, `Content-Length: 0`)
- **Симптом:** вкладка документов или CSV возвращает `200 OK` с пустым телом (холодный кэш Varnish ~20–25% первых обращений).
- **Как обработано:** в `EisListingSource`, `EisDetailSource` и `session_broker.rs` встроен короткий retry (`EIS_VARNISH_EMPTY_RETRY_SECONDS=4`).

### 9. Инфраструктурные и эксплуатационные мелочи на dev-хосте
- **PHP на хосте vs контейнер:** все artisan-команды запускать через `docker exec agelto_dev-app-1 php artisan ...`, тесты — через `make core-test-file TEST_FILE=...`.
- **Остановка демона:** не останавливайте `browsehub-worker daemon` через `pkill -f "browsehub-worker daemon"` из оболочки — команда может совпасть сама с собой. Проверяйте PID через `systemd --user` или lock-файл в `BROWSEHUB_STATE_DIR` (`~/.local/state/browsehub/`).
- **Запуск профилей:** никогда не вызывайте `profile-open` из процесса агента — только `profile-start` / `profile-stop` / `profiles` / `doctor`.
- **Секреты вне Git:** никогда не коммитить `resources/proxies/list.json`, `*.pem`, `*.crx`.

## 2. Пошаговый чек-лист онбординга новых RU VDS

```bash
# 0. ДО установки прокси — быстрая проверка IP (ASSIGNED PA, as_cc=RU, rir_geo=RU, без timeout до ЕИС).

# 1. На новом чистом Ubuntu/Debian VDS (от root; --allow-from auto берёт IP из $SSH_CLIENT):
scp scripts/setup-ru-vds-proxy.sh root@<VDS_IP>:/root/
ssh root@<VDS_IP> "bash /root/setup-ru-vds-proxy.sh --prefix vds-<provider> --allow-from auto"

# 2. На рабочей станции — обязательный preflight ДО добавления в пул:
python3 scripts/proxy-preflight.py "socks5://agelto:<PASS>@<VDS_IP>:1080"
# Критерий допуска: [PASS] (или [WARN] только на rus-ssl), ASSIGNED PA, as_cc=RU, rir_geo=RU, eis=200.

# 3. Добавить узел в resources/proxies/list.json, зарегистрировать endpoint + route в Proxyma,
#    включить в пулы (eis.audit, default, eis-listing, eis-detail, eis-download) и привязать к ws-local:
docker exec agelto_dev-app-1 php artisan browsehub:workstation bind \
  --workstation=<WS_UUID> --profile=vds-<provider> --namespace=eis --route=<ROUTE_UUID> --driver=yandex_mv3

# 4. Запустить новый профиль через демон и проверить состояние (не использовать profile-open!):
browsehub-worker profile-start vds-<provider>
browsehub-worker profiles
browsehub-worker doctor
docker exec agelto_dev-app-1 php artisan browsehub:workstation status
# Ожидаем: connected=true, extensionUpToDate=true, apply_status=applied, in_sync=true.

# 5. В открытом окне профиля один раз зайти на https://zakupki.gov.ru/ и проверить Session-Broker:
browsehub-worker sessions
```
