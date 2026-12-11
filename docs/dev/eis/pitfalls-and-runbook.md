---
audience: dev
type: how-to
status: living
---

# ЕИС: реестр граблей, диагностика и чек-лист онбординга RU VDS

Здесь собраны все практические проблемы, на которые мы уже наступали при настройке доступа к `zakupki.gov.ru`, а также скрытые ограничения текущей архитектуры, о которых нужно помнить перед боевым запуском на новом пуле VDS.

## 1. Реестр граблей (не наступать второй раз)

### 1. Зарубежные резидентские прокси отдают `403` до ЕИС
- **Симптом:** в браузере «Нет подключения / ERR_TUNNEL_CONNECTION_FAILED», хотя «IP российский и резидентский».
- **Причина:** входной шлюз прокси-провайдера (например, `WorldStream`, `AS49981`) сам режет `CONNECT zakupki.gov.ru:443` ответом `HTTP/1.1 403 Forbidden: access to this resource is blocked`. Никакие настройки WebRTC/браузера это не исправят.
- **Как диагностировать:** `scripts/proxy-preflight.py` (этап 1 — сырой `CONNECT`) и заголовок `X-Agelto-Proxy-Error: upstream_blocked_403` в `tools/desktop-worker/src/proxy.rs`.

### 2. «Московский» VDS с перекупленной RIPE `LEGACY`-подсетью или свежим трансфером (кейсы IHOR и Sprintbox Москва)
- **Симптом:** обычный интернет (`ya.ru`) через VDS работает, но `zakupki.gov.ru` и ЭТП (`roseltorg.ru`, `sberbank-ast.ru`) бесконечно висят по таймауту (нет даже TCP SYN-ACK).
- **Реальные причины, подтверждённые на стенде:**
  - **IHOR (`AS209641`, `132.243.26.0/24`):** статус `LEGACY`, недавний перенос через дубайского брокера (`rir_geo=AE`) и британское юрлицо `IHOR HOSTING LTD` (`as_cc=GB`).
  - **Sprintbox Москва (`AS218363`, `191.44.60.0/22`):** хотя владелец чистый `SPRINTHOST.RU LLC`, сам блок `RU-SPRINTHOST-20261115` перенесён из LACNIC/Сейшел (`rir_geo=SC`, `ip-api=TH`) только 15.11.2026 → `TCP SYN DROP` на ЕИС и ЭТП. При этом **Sprintbox Санкт-Петербург (`AS35278`, `212.116.115.0/24`, `RU-SPRINTLABS`, Xelent)** проходит `zakupki.gov.ru` за `0.10 с`!
- **Профилактика:** никогда не покупать сразу 5–10 VDS у нового хостера или в новой локации. Сначала брать **1 минимальный VDS**, прогонять `scripts/proxy-preflight.py` (обязательно `ASSIGNED PA`, `as_cc=RU`, `rir_geo=RU` и живой `HTTP 200` до ЕИС) и только потом масштабировать.

### 2.1. Ловушка split-VPN и `2ip.io` при настройке UFW `--allow-from`
- **Симптом:** локально на VDS `3proxy` работает, а с рабочей станции `curl` через новый прокси получает `Connection timed out` или `Connection reset by peer`, причём в логах `3proxy` пусто.
- **Причина:** если на рабочей станции включён split-tunneling VPN, запрос к зарубежному `https://2ip.io/` показывает IP VPN-выхода, а реальное подключение к российскому VDS идёт напрямую с домашнего/офисного IP. UFW честно дропает реальный IP.
- **Решение:** всегда передавать `--allow-from auto` в `scripts/setup-ru-vds-proxy.sh` — скрипт автоматически берёт реальный IP рабочей станции из переменной `$SSH_CLIENT` (либо можно указать несколько IP через запятую).

### 3. `3proxy` с `maxconn 1` или включённым IPv6
- **Симптом:** одиночный `curl` работает, а Яндекс Браузер либо зависает на загрузке ресурсов, либо бесконечно просит Anubis заново.
- **Причина:** браузер открывает 6+ параллельных TCP-соединений (при `maxconn 1` все остальные рвутся), а IPv6/Happy Eyeballs меняет `X-Real-IP` и сбрасывает JWT-куку Anubis.
- **Профилактика:** разворачивать прокси на VDS строго через `scripts/setup-ru-vds-proxy.sh` — он сразу задаёт `-4` (`IPv4-only`), `maxconn 256` и UFW allowlist.

### 4. Согласованность `allow_html` для карточек (`detail_part`) во всех 4 слоях
- **Суть проблемы:** для документов (`document`) и CSV (`listing_csv`) любой HTML в ответе — признак ошибки/WAF, а для карточек (`detail_part` при `EIS_DETAIL_TRANSPORT=desktop_browser`) сам полезный ответ — это HTML.
- **Как решено в коде:** флаг `allow_html = (task_kind == "detail_part")` проброшен сквозь **все 4 слоя**: `DesktopDownloadController::upload()`, `DesktopBrowserListingTransport`, `agelto-desktop-worker` (`session_broker.rs` + loopback `ingest.rs`) и MV3-расширение `offscreen.js` (начиная с **`v1.2.2`**). Во всех слоях валидный HTML карточек пропускается, а маркеры `#anubis_challenge` и страницы техработ по-прежнему жёстко блокируются.
- **Грабли при обновлении:** если на станции осталась старая версия MV3 (`v1.2.1` и ниже), то при fallback в браузер `offscreen.js` отвергнет HTML карточки как `html_payload_received`. Всегда обновляйте `.crx` до `>= v1.2.2` при использовании `EIS_DETAIL_TRANSPORT=desktop_browser`.
- **Единственный оставшийся серверный HTTP-вызов ЕИС:** редкая разовая синхронизация дерева ОКПД2 (`Okpd2NodeSynchronizer`), не участвующая в ежедневном сборе закупок.

### 5. Холодный старт Session-Broker и гонка `cookie-verification`
- **Симптом:** после `profile-start <name>` команда `agelto-desktop-worker sessions` возвращает `"sessions": []`.
- **Причина:** расширение отправляет куки в RAM-хранилище брокера после первого реального визита на `zakupki.gov.ru` (или после первой задачи, выполненной через MV3 fallback). При рестарте демона RAM-кэш очищается намеренно, но сохранённая в `--user-data-dir` кука браузера синхронизируется заново при первом событии/визите.
- **Правило:** не открывайте одновременно 2 вкладки `zakupki.gov.ru` в «холодном» профиле до получения JWT — вторая вкладка перезапишет `techaro.lol-anubis-cookie-verification-*` и сломает проверку первой.

### 6. Delayed update `external_crx` в Яндекс Браузере
- **Симптом:** обновили `manifest.json`, пересобрали `.crx`, прогнали `sudo install-yandex-policy.sh`, перезапустили профиль один раз — а `agelto-desktop-worker profiles` всё ещё показывает старую версию (`1.2.0` вместо `1.2.1`).
- **Причина:** при первом старте Chromium только распаковывает новую папку (`1.2.1_0`) рядом со старой (`1.2.0_0`), оставляя активным старый service worker до следующего перезапуска.
- **Решение:** при каждом обновлении `.crx` поднимать `version` в `tools/desktop-worker/extension/manifest.json`. Ожидаемая версия читается из этого манифеста (`expected_extension_version()` в `src/profiles.rs`). На станции, где пакет уже стоит через локальный `external_crx`, публикуйте только файл: `sudo tools/desktop-worker/packaging/install-yandex-policy.sh --crx-only --crx public/desktop-extension/agelto-extension.crx`. Полный запуск без `--crx-only` перезаписывает managed-политику. Затем перезапускайте активные профили **дважды** и проверяйте `extensionUpToDate: true`.

### 7. Рассинхрон пулов Proxyma, старые профили и потолок `origin_budget`
- **Старые заблокированные профили (`eis-1..5`):** если их оставить в `prc_desktop_profile_bindings`, `agelto-desktop-worker doctor` будет постоянно предупреждать о `browser_disconnected`. После ввода новых VDS нерабочие прокси лучше полностью убрать из `resources/proxies/list.json` и таблицы привязок.
- **Пулы маршрутов:** убедитесь, что каждый новый VDS добавлен во все нужные профили Proxyma (`eis.audit`, `eis-listing`, `eis-detail`, `eis-download`), а `EIS_LISTING_DESKTOP_ROUTE_PROFILE` в `.env` совпадает с пулом рабочей станции.
- **Потолок `origin_budget`:** в `config/platforms/eis.php` сейчас задано `origin_budget: 50 req/min, max_inflight: 5` (ровно на 5 VDS по `10 req/min`). Если развернёте 10–15 VDS, не забудьте поднять `origin_budget` пропорционально (`N × 10 req/min`, `max_inflight: N`).

### 8. Пустые 0-байтные ответы Varnish (`HTTP 200`, `Content-Length: 0`)
- **Симптом:** вкладка документов или CSV возвращает `200 OK`, но тело пустое.
- **Причина:** холодный кэш Varnish на стороне ЕИС (~20–25% первых обращений к редким карточкам).
- **Как обработано:** в `EisListingSource`, `EisDetailSource` и `session_broker.rs` уже встроен короткий retry (`EIS_VARNISH_EMPTY_RETRY_SECONDS=4`), не путать с отсутствием документов или баном.

### 9. Инфраструктурные и эксплуатационные мелочи на dev-хосте
- **PHP на хосте vs контейнер:** `php artisan` на хосте может падать по `composer/platform_check` (контейнер требует PHP `>= 8.6`). Все artisan-команды запускать через `docker exec agelto_dev-app-1 php artisan ...`, тесты — через `make core-test-file TEST_FILE=...`.
- **Остановка демона:** никогда не останавливать `agelto-desktop-worker daemon` через `pkill -f "agelto-desktop-worker daemon"` из оболочки — команда может совпасть сама с собой. Читать PID строго из `~/.local/state/agelto/desktop/jobs.sync.lock`.
- **Запуск профилей:** никогда не вызывать `profile-open` из процесса агента — использовать только `profile-start` / `profile-stop` / `profiles` / `doctor` через запущенный демон (`~/.config/agelto/desktop-worker.env` или `systemd --user`).
- **Секреты вне Git:** никогда не коммитить `resources/proxies/list.json`, `*.pem`, `*.crx` (приватный ключ расширения лежит только в `~/.config/agelto/agelto-extension.pem`).

## 2. Пошаговый чек-лист онбординга новых RU VDS

```bash
# 0. ДО установки прокси — быстрая проверка самого IP по RIPEstat/RDAP и живой curl с VDS:
#    Проверяем, что ASSIGNED PA, as_cc=RU, rir_geo=RU и zakupki.gov.ru отдаёт HTTP 200 (не timeout!).
#    Если timeout (как на IHOR или Sprintbox Москва) — сразу удаляем VM и берём другую локацию/хостера.

# 1. На новом чистом Ubuntu/Debian VDS (от root; --allow-from auto сам возьмёт IP из $SSH_CLIENT):
scp scripts/setup-ru-vds-proxy.sh root@<VDS_IP>:/root/
ssh root@<VDS_IP> "bash /root/setup-ru-vds-proxy.sh --prefix vds-<provider> --allow-from auto"
# Скрипт сам выберет режим (нативный systemd 3proxy при <900 МБ RAM или Docker),
# включит IPv4-only, maxconn 256, UFW default DROP и напечатает JSON-сниппет для list.json.

# 2. На нашей станции — обязательный preflight ДО добавления в пул:
python3 scripts/proxy-preflight.py "socks5://agelto:<PASS>@<VDS_IP>:1080"
# Критерий допуска: [PASS] (или [WARN] только из-за 5xx на rus-ssl), ASSIGNED PA, as_cc=RU, rir_geo=RU, eis=200 (anubis_d<=5).

# 3. Добавить прошедший узел в resources/proxies/list.json (enabled: true),
#    зарегистрировать endpoint + route в Proxyma, включить route во все пулы
#    (eis.audit, default, eis-listing, eis-detail, eis-download) и привязать к ws-local.
#    Примечание: EisCrawlerProxySeeder (с EIS_PROXY_SEED_OPERATOR=1) рассчитан на чистый каталог
#    (revision=0); при добавлении узла в уже существующий пул обновляйте через CatalogCommands
#    с чтением текущей revision и DesktopWorkstationSyncService::bindProfile().

# 4. Запустить новый профиль через демон и проверить состояние (не использовать profile-open!):
./tools/desktop-worker/target/release/agelto-desktop-worker profile-start <profile-name>
./tools/desktop-worker/target/release/agelto-desktop-worker profiles
./tools/desktop-worker/target/release/agelto-desktop-worker doctor
docker exec agelto_dev-app-1 php artisan desktop:workstation status
# Ожидаем для нового профиля: connected=true, extensionUpToDate=true, apply_status=applied, in_sync=true.

# 5. В открытом окне профиля один раз зайти на https://zakupki.gov.ru/
#    и убедиться, что Session-Broker подхватил живую сессию:
./tools/desktop-worker/target/release/agelto-desktop-worker sessions
```
