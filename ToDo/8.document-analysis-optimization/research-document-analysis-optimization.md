# Оптимизация конвейера анализа документов и смет (Agelto v2)

Инженерный синтез аудита `raw/Оптимизация LLM-конвейера анализа смет.docx`, сверенный с фактическим состоянием кодовой базы Agelto (декабрь 2026) и требованиями гибкой мульти-документной платформы с поддержкой Direct API и подписочного AgentHub CLI (`agy`/Antigravity, `grok`, `codex`, `claude`).

---

## Резюме и ключевые выводы

1. **Главные источники перерасхода в текущей схеме (3 структурных узких места):**
   - **Неоптимальный агентский режим:** отправка сырого PDF/Excel в CLI-агента с требованием вручную прочитать файл и вернуть монолитный JSON v2 целиком порождает многошаговые циклы, перерасход токенов/квот (по бенчмарку `arXiv:2611.33791v1` до `$0.44–$0.95/стр.` при оплате по API), обрывы по `max_output_tokens` (65K у Gemini / >32K платные таймауты с 13.11.2026) и тихие пропуски строк в самописных Python-скриптах.
   - **Налог на вербозную JSON-схему v2 (`strict: true`):** 23–33 обязательных поля на каждую строку (`rows[]`) и 12 полей на ресурс вынуждают модели генерировать **61–66% выходных токенов** (которые в 5× дороже входных) в виде `null`, `false`, `[]` и повторяющихся ключей (`~383 tok/стр.` minified, `~496 tok/стр.` pretty).
   - **Холостой прогон до $0-детерминизма:** мусор ЕИС и переименованные PDF-дубликаты Excel/XML проходят тяжёлый `prepare` (OCR/LibreOffice) и синхронный LLM-скрининг; нет пакетной скидки Batch API (−50%) и кэш-группировки по подтипам.
2. **Расчётный эффект оптимизации (модельный пакет 1 000 файлов ЕИС = 380 смет + 620 прочих файлов):**
   - Текущая схема (Baseline A, платный агент в P0–P1): **$868.19** (`$2.29/смета`).
   - Чистый `WindowedStructured` без агента (Baseline B): **$388.78** (`$1.02/смета`).
   - Целевая архитектура **Agelto v2**: **$20.95** (`$0.055/смета`) — снижение в **41.4× (−97.6%)** к Baseline A и в **18.6× (−94.6%)** к Baseline B.
   - **Важная поправка под реальную инфраструктуру Agelto:** аудит считал CLI-агентов по платному API-прайсу. В Agelto через **AgentHub** используются **подписочные CLI-аккаунты (`subscription_quota`: Antigravity, Grok, Codex, Claude)** с нулевой маржинальной ценой в долларах, но жёсткими квотами 5ч/7д и лимитами времени. Поэтому целевая система не «выключает» AgentHub, а **радикально оптимизирует сам агентский протокол** (pre-extracted workspace + Rust-тулкит + компактный JSON + локальная автопроверка) и даёт гибкий выбор исполнителя (Direct API или AgentHub CLI) по правилам маршрутизации и вручную на уровне каждого документа.

---

## Сверка аудита с текущим кодом Agelto

Аудит делался по внешнему описанию; ревизия кодовой базы показала, что часть рекомендаций **уже реализована**, а часть критических проблем в коде осталась незамеченной:

| Направление | Статус в коде Agelto | Что реально нужно сделать |
| --- | --- | --- |
| **НДС 22% / 20% / 10% / УСН 5–7% + компенсация, 421/пр, 210/пр** | **Готово** (`EstimateArithmeticVerifier`, `VERSION = 2026.1`, 5285 строк BCMath) | Закрыть баг потерь сумм в сводных GSFX (`ToDo/1`), добавить 5-классовый детерминированный триаж `ReaskPolicy v2` |
| **OpenAI Responses API (`store=false`, prompt cache)** | **Готово** (`OpenAiResponsesClient`) | Добавить **Batch API** (`/v1/batches` для OpenAI и Gemini Batch, −50% стоимости) и проверку `cached_tokens` |
| **Native XML/GGE/GSFX/ARPS (Track 1) и `HybridExcelTrack` (Track 2a)** | **Готово** (`NativeEstimateTrack`, `HybridExcelTrack`) | Добавить $0 Template Fingerprinter на Rust (`calamine`), чтение скрытых листов `Source`/`SmtRes` Smeta.ru, развёртку merged-шапок |
| **Compact Wire Format + Hydrator** | **Не реализовано** | Внедрить Short-Key Sparse JSON (−61.3% output) / Positional Array (−66.0% для Gemini `prefixItems`) + `WireToCanonicalHydrator` |
| **Cache-First модульные промпты (4 слоя)** | **Не реализовано** (`extraction:global` монолитный) | Расщепить `extraction:global` на 6 компактных Subtype Packs (~450–650 ток) + отдельные Agent-First инструкции |
| **Мульти-документность (ТЗ, контракты, протоколы)** | **Только в `PromptComposer` и `screening`** | В `prepare`, `ScreeningPolicy`, `AnalysisRecipeFactory`, `ExtractionHandler`, `PublicationHandler` убрать жёсткую привязку к `Estimate` и перевести на `DocumentAnalyzerRegistry` |
| **Двухслойное хранилище Raw + RFC 6902 Overlay** | **Задел** (`raw_result_ref` без overlay-патчей) | Ввести append-only Raw Store с `source_anchor`/`bbox` и таблицу `estimate_patches` (RFC 6902) |
| **OCR/Layout-стек** | **Только `ocrmypdf` + `Tesseract`** (+ Raw PDF Vision) | Внедрить автоповорот (`PP-LCNet_x1_0_doc_ori`) + локальный/hosted табличный OCR (`PaddleOCR-VL-1.8`) + $0 Pre-Screener до OCR |
| **Агентский режим (AgentHub CLI)** | **Работает, но с критическими багами и без тулкита** | Починить баги failover/repair/slicer, поддержать `attachments[]` (до 32 файлов), сделать Rust-тулкит `agelto-doc-kit`, адаптировать промпты и схему v3 |
| **Точный биллинг (`ToDo/6`) и защита баланса (`ToDo/7`)** | **ToDo/7 — на ~75%, ToDo/6 — на ~30%** | Довести строгие `ProviderErrorCode` на Gemini/AgentHub, исправить `selectable()` в авто-паузе, освободить зависшие `reserved`, разделить в UI деньги (API) и подписку (`— (подписка)` + токены) |

---

## Целевая архитектура конвейера (Agelto v2)

```mermaid
flowchart LR
    IN["Документы закупки\n(Архивы, PDF, Excel, XML, DOCX)"] --> P0["Эшелон 0 ($0, Rust/PHP)\nДедупликация, Pre-Screener,\nАвтоповорот, Native XML, Шаблоны Excel"]

    P0 -->|"69% файлов ($0)"| PUB_DIRECT["Канонический Raw + Verify"]
    P0 -->|"Пограничные / PDF / Нешаблонные"| SCR["Screening (Batch / Cache)\nТип документа + Подтип + Сложность"]

    SCR --> REG["DocumentAnalyzerRegistry\n(Estimate | TechSpec | Contract | ...)"]

    REG --> ROUTER["Routing Policy v2 + Ручной выбор\n(Direct API vs AgentHub CLI)"]

    ROUTER -->|"Track 2: Excel/Grid"| T2["column_mapper + Детерм. парсер\n(calamine / pdfplumber)"]
    ROUTER -->|"Track 3: Длинные векторные PDF / битый Excel"| T3["CodeGen + Sandbox\nили AgentHub CodeGen-First"]
    ROUTER -->|"Track 4: Сканы / Нерегулярные PDF"| T4["PaddleOCR-VL / Compact Windowed /\nGemini Vision Batch"]
    ROUTER -->|"Track 5: Подписочный AgentHub\n(Antigravity, Grok, Codex, Claude)"| T5["AgentHub CLI + agelto-doc-kit\n(Pre-extracted Reference + Локальный валидатор)"]

    T2 --> HYD["WireToCanonicalHydrator\n(Compact Wire -> Canonical v3)"]
    T3 --> HYD
    T4 --> HYD
    T5 --> HYD

    HYD --> L1["Layer 1: Immutable Raw Store\n(как напечатано + source_anchor/bbox)"]
    L1 --> VER["Verifier (421/пр + 425-ФЗ)\n+ ReaskPolicy v2 (5 классов)"]
    VER -->|"LIKELY_EXTRACTION_ERROR\n(только 1-3 строки кроп)"| REP["Micro-Repair\n(RFC 6902 diff, thinking=low)"]
    REP --> L2
    VER -->|"OK / ROUNDING / AUTHOR_ERROR"| L2["Layer 2: Curated Overlay\n(RFC 6902 Patches + Слияние ВОР/ЛСР)"]
    L2 --> UX["Витрина + Exception-First UX"]
```

---

## 1. Compact Wire Format и улучшение единой схемы (v2 → v3)

### 1.1. Почему текущая схема v2 неэффективна и содержит дефекты

По замерам токенизации BPE (`o200k` / `SentencePiece`) на 7 типовых строках сметы 421/пр:

| Формат вывода | Токенов / строку | Экономия vs v2 minified | Надёжность one-shot | Вердикт |
| --- | ---: | ---: | --- | --- |
| Verbose JSON v2 (pretty, indent=2) | `496.3` | `+29.5%` | Высокая | Отказаться |
| Verbose JSON v2 (minified, all nulls) | `383.1` | База | Высокая | Только как внутренний канон |
| Sparse JSON (полные ключи без null) | `192.7` | `−49.7%` | Высокая | Допустимо |
| **Short-Key Sparse JSON (1–2 символа)** | **`148.4`** | **`−61.3%`** | **Высокая** | **Стандарт для OpenAI и AgentHub** |
| **Positional JSON Array (`prefixItems`)** | **`130.4`** | **`−66.0%`** | **Высокая (constrained)** | **Стандарт для Gemini 4** |
| Pipe-Delimited / TSV | `102.4` | `−73.3%` | Риск escaping кавычек/`;` | Только для промежуточных дампов |
| TOON Tabular + nested | `90.3` | `−76.4%` | Падает до 22–50% на вложенности (`arXiv:2603.03306`) | Отказаться |

**Выявленные структурные дефекты текущей схемы `agelto_attached_estimate_result.v2.schema.json`:**
1. Отсутствуют поля `repair_note` / `author_discrepancies[]`, хотя промпт `extraction:repair` прямо требует `repair_note: "source_author_discrepancy"` (конфликт с `additionalProperties: false`).
2. Отсутствует `section_id` / `section_title` на строках, при этом `AttachedDocumentExtractionHandler::mergeAuthorizedRepairTargets()` фильтрует строки по `$row['section_title']` — ремонт разделов сейчас работает вхолостую.
3. Поля `fot_curr`, `nr_*`, `sp_*` описаны в `properties`, но не включены в `required` (OpenAI Strict Mode требует 100% ключей в `required`).
4. Нет структурированных полей для ОС/ССРСС (разбивка стоимости по видам работ `construction/installation/equipment/other`, накопительные итоги глав — см. `ToDo/1.gsfx-summary-estimate.md`).
5. `source_location` — плоская строка без опционального `bbox: [x1, y1, x2, y2]` для точной локализации на сканах.
6. Нет мульти-документного конверта (`schema_version`, `document_type`, `extraction_meta`, `payload`), позволяющего в едином конвейере возвращать результаты для смет, ТЗ (`tech_spec`), проектов контрактов (`contract_draft`) и протоколов.

### 1.2. Решение: разделение Wire-формата и Канонической модели v3

- **На границе LLM (`Wire Format`):**
  - Вводится `Short-Key Sparse JSON` (опускаются все `null`, `false`, `[]`; номер страницы/листа выносится в заголовок чанка `pg` / `sh`).
  - Для Gemini 4 — опционально `Positional JSON Array` (`prefixItems`) по подтипу сметы.
- **Внутри Agelto (`WireToCanonicalHydrator`):**
  - Детерминированно разворачивает компактный JSON в полную каноническую модель **v3** (с обратной совместимостью с `v2` для старых квитанций).
  - Добавляет в канон: `section_id`, `author_discrepancies[]`, `repair_note`, `cost_breakdown` (для ОС/ССРСС), опциональный `source_anchor` (`page/sheet/row/bbox`), и верхнеуровневый конверт для мульти-документных типов.

---

## 2. Двухрежимная архитектура инструкций и инструментов: Direct API vs AgentHub CLI

Универсальный промпт одинаково плох для обоих контуров: облачному API нельзя ссылаться на локальные утилиты, а CLI-агенту в AgentHub вредно запрещать детерминированные инструменты и заставлять его глазами переписывать 800 строк PDF в чат.

| Аспект | Direct API (`openai`, `gemini`) | AgentHub CLI (`agy`, `grok`, `codex`, `claude`) |
| --- | --- | --- |
| **Где вычисления** | В облаке провайдера | Локальный `/workspace` + временная папка `/tmp/agelto-work` |
| **Что на входе** | Компактный текстовый/табличный срез или PDF-чанк + `carry_over_context` (80 ток) | Исходный файл (`role: document`) **+ pre-extracted `reference`-пакет** (`manifest.json`, `tables.tsv`/`json`, развёрнутые шапки) + локальный тулкит `agelto-doc-kit` |
| **Инструкция** | Cache-First 4 слоя: `Tier A (core, 350 ток)` + `Tier B (subtype pack, 500 ток)` + `Tier C (compact schema)` + `Tier D (чанк)` | **Agent-First Playbook:** «Не читай большой файл глазами и не печатай >100 строк вручную; используй `agelto-doc-kit` / `reference`-данные, сформируй JSON, прогони `validate-estimate`, верни проверенный результат» |
| **Схема вывода** | Short-Key Sparse JSON / Gemini `prefixItems` | Compact JSON v3 (или канонический v3 из скрипта), проверенный локальным валидатором до ответа |
| **Экономика** | Batch API (−50%), Prefix Cache (90–95%), `thinking_level=low` | Подписочная квота (`subscription_quota`, `$0`, строгий учёт вызовов и токенов, защита от таймаутов и исчерпания 5ч/7д квоты) |

### 2.1. Единый Rust-тулкит `tools/doc-kit` (`agelto-doc-kit`)

Один статический Rust-бинарник решает сразу **две задачи** — ускоряет стадию `prepare`/детерминированный парсинг в самом Agelto и служит сверхбыстрым инструментом для агентов в AgentHub (с минимальным потреблением RAM и без Python-зависимостей на чтение бинарников):

- `inspect <file>` — мгновенный JSON-профиль документа (тип, листы/страницы, скрытые листы Smeta.ru, текстовый слой vs скан, сметные маркеры, оценка числа строк, детекция поворота).
- `excel-dump <file>` — разбор `.xlsx`/`.xls`/`.ods` через `calamine` (развёртка объединённых шапок, фильтрация пустых столбцов, сохранение координат `sheet:S:row:R` и сырых формул/ошибок `#REF!`, вывод в компактный TSV/JSONL).
- `excel-template-parse <file>` — $0 детерминированный парсер типовых выгрузок (Гранд-Смета, Smeta.ru `Source`/`SmtRes`, РИК, ГСС) с фингерпринтингом шаблона.
- `pdf-extract <file>` — извлечение текста, табличной сетки и координат (`page:P:line:L` + нормализованный `bbox` 0..1000) с группировкой по страницам.
- `validate-estimate <result.json>` — проверка схемы v3/compact + базовая арифметика 421/пр и НДС 2026 прямо в песочнице агента (возвращает компактный список расхождений по `row_index`, чтобы агент исправил пропуски за 1 шаг).

**Двойной режим доставки в AgentHub:**
1. **Если `agelto-doc-kit` установлен в окружении AgentHub** — агент вызывает его напрямую из CLI в `/workspace`.
2. **Если окружение AgentHub изолировано** — Agelto запускает `agelto-doc-kit` локально до `POST /v1/files` и прикладывает готовые артефакты (`manifest.json`, `extracted_tables.tsv` и т.д.) через `attachments[]` с `role: "reference"` (контракт `agenthub_job_request.v1.schema.json` уже поддерживает до 32 вложений!). Агент получает готовые структурированные данные и тратит минимум токенов на разбор.

---

## 3. Двухслойная модель данных и ReaskPolicy v2

### 3.1. Layer 1 (Immutable Raw) vs Layer 2 (Curated Overlay на RFC 6902)

- **Layer 1 (`raw_extraction_runs`, `raw_estimate_items`):** строго append-only (триггер `BEFORE UPDATE OR DELETE`). Хранит ровно напечатанные в документе значения, сырые формулы (`#REF!`), `source_anchor` (`page/bbox` или `sheet/row/col`) и `ocr_confidence`.
- **Layer 2 (`estimate_discrepancies`, `estimate_patches`, `curated_estimates`):**
  - Типизированные обратимые патчи **RFC 6902** (`test` + `replace`/`add`/`remove`) с источником (`verifier`, `micro_repair`, `human_operator`) и кодом причины (`ocr_digit_misread`, `systematic_col_swap`, `source_author_discrepancy`).
  - Ошибки авторов сметы никогда не переписывают Layer 1 — они фиксируются флагом `source_author_discrepancy` и выверенным значением в Layer 2.
  - Мультиисточниковое слияние в закупке по иерархии доверия: `Native XML/GGE/GSFX (100) > Verified Excel (90) > Verified Vector PDF (80) > Verified OCR PDF (70)` + кросс-сверка ВОР ↔ ЛСР.

### 3.2. ReaskPolicy v2: 5-классовый детерминированный триаж ($0 до LLM)

| Класс расхождения | Детерминированный критерий | Действие ($0) | Вызов LLM? |
| --- | --- | --- | --- |
| `1. ROUNDING_DRIFT` | `|Δ| ≤ 0.05 ₽` построчно или `≤ 0.50 ₽` на раздел | Авто-допуск | Нет |
| `2. SYSTEMATIC_COL_SWAP` | Сдвиг граф 9/10/11 (БИМ vs РИМ) или `×1000` в >50% строк | Авто-патч перестановки + перепроверка | Нет |
| `3. SIGN_OR_RETURNABLE` | `Sum − 2·x_i = Subtotal` или возвратная сумма попала в итог | Авто-патч на цифре / 1 кроп на скане | Только скан |
| `4. PROBABLE_AUTHOR_ERROR` | Цифровой источник (`ocr_ratio = 0`, Excel/XML), но `q × p ≠ total` | Флаг `source_author_discrepancy` в Layer 2 | Нет (−40–50% ремонтов) |
| `5. LIKELY_EXTRACTION_ERROR` | Скан (`ocr_conf < 0.88`), пропуск строки на стыке, OCR-подмена (`3↔8`, `1↔7`) | Локализация 1–3 строк (`bbox ±150 px`) | Микро-ремонт кропа (`thinking=low`, RFC 6902 diff) |

### 3.3. Нормативные требования 2026 года (контроль в `EstimateArithmeticVerifier`)

- **ФЗ № 425-ФЗ (с 01.01.2026):** базовая ставка НДС **22%** (расчётная `22/122`), переходная **20%** (до 2026), льготные **10% / 0%**, УСН спецставки **5% / 7%** без вычета входного НДС, каскадная компенсация входного НДС:
  - упрощённая: `(МАТ + ОБ) × 0.22`
  - полная (Письмо Минстроя № 15026-ИП/09, актуал. 22%): `(МАТ + ОБ + (ЭМ − ЗПМ) + НР × 0.1712 + СП × 0.15) × 0.22`
- **Приказ Минстроя № 42/пр (30.01.2026)** к Методике 421/пр (КАЦ `ТЦ_...`, п. 42 округление: ЛСР в рублях до 2 знаков, ОС/ССРСС в тыс. руб. до 2 знаков; возвратные суммы справочно за итогом).
- **Приказ Минстроя № 210/пр (в силе с 20.10.2026)** к Методике № 774/пр (нормативы СП).

---

## 4. Юнит-экономика и матрица маршрутизации (Routing Policy v2)

### 4.1. Сравнение затрат на модельный пакет (1 000 распакованных файлов ЕИС)

| Статья затрат (380 смет + 620 прочих файлов) | Baseline A (Текущая) | Baseline B (0% Agent) | Target v2 (API) | Снижение vs A |
| --- | ---: | ---: | ---: | ---: |
| Отсев мусора, дедупликация, XML, шаблоны Excel ($0) | `$0.00` (155 ф.) | `$0.00` (155 ф.) | `$0.00` (690 ф.) | — |
| Стадия 2: LLM-скрининг (`gpt-6-luna`) | `$0.70` (845 ф.) | `$0.70` (845 ф.) | `$0.06` (240 ф. Batch) | `−91.4%` |
| Excel: `HybridExcelTrack` + CodeGen | `$85.14` (155 ф.) | `$79.89` (155 ф.) | `$0.40` (60 ф.) | `−99.5%` |
| PDF-сметы: векторные, сканы, гиганты (180 ф.) | `$702.35` | `$258.19` | `$12.63` (177 ф.) | `−98.2%` |
| Агентский контур (при оплате по API / квотный лимит) | *(вкл. выше: $611.10)* | `$0.00` | `$7.50` (3 ф.) / `$0` подписка | `−98.8%` |
| Стадия 3.5: Ремонт (`ReaskPolicy`) + потери | `$80.00` | `$50.00` | `$0.36` (45 микро-кропов) | `−99.6%` |
| **ИТОГО за 1 000 файлов ЕИС** | **`$868.19`** | **`$388.78`** | **`$20.95`** | **`−97.6% (41.4×)`** |
| **Средняя цена 1 сметы (380 смет)** | **`$2.285`** | **`$1.023`** | **`$0.055`** | **`−97.6% (41.4×)`** |

> **Примечание по подписочным CLI-агентам (AgentHub):** при запуске через подписки (`agy`, `grok`, `codex`, `claude`) денежная цена = `$0`, но оптимизация (pre-extracted `reference`, `agelto-doc-kit`, Compact Wire Format, отсечение 69% файлов в Эшелоне 0) напрямую **увеличивает пропускную способность в 5–10×** в рамках 5-часовых и 7-дневных квот подписки и кратно снижает таймауты.

### 4.2. Контрольные риски и даты

- **12 января 2027 г.:** Google включает платную запись в контекстный кэш для `gemini-4-hydrogen` / `gemini-4-neon` — к этому сроку очереди Horizon должны группировать батчи по `subtype` (≥2–3 повтора на префикс).
- **Порог 272K контекста у OpenAI GPT-6:** превышение скачкообразно даёт `2×` на весь вход и `1.5×` на весь вывод; в чанкере и агентском режиме нужен жёсткий потолок `<200K` входных токенов на один вызов.
- **Сворачивание OpenAI Flex на `gpt-6.2-sol` / `gpt-6.2-astra`:** для них скидка −50% доступна только через Batch API (у `gpt-6-luna`, `gpt-6.1-terra`, `gemini-4-*` работают и Batch, и Flex).

---

## 5. Eval-контур и метрики качества

- **PR-Gate (30 документов, <3 мин):** стратифицированный набор по всем подтипам и ловушкам (БИМ/РИМ 12-графка со сдвигом граф, `#REF!`, перевёрнутый скан со штампом, вычитаемые ресурсы, возвратные суммы, КАЦ `ТЦ_...`, ВОР П11.1, УСН 5% + компенсация 22%, смета с реальной ошибкой автора, GSFX ССР).
- **Full Regression Set (200–300 документов):** автопополнение из очереди исключений оператора.
- **4 оси метрик:**
  1. Структура таблицы: `TEDS-S`, `GriTS-Topology`.
  2. Полнота и точность: `Row Recall`, `Order-Insensitive Leaf Value F1`, `Numeric Exact Match ±0.01 ₽`.
  3. Доменная точность Layer 2: `Grand-Total Match Rate`, `Author-Discrepancy Precision/Recall`, `VAT Regime F1`.
  4. Экономика: `Success-Normalized Cost` (для API) и `Tokens / Verified Estimate` (для подписок AgentHub), `Cache Hit Ratio`.
