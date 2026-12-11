# Промпт для Opus 5.5 — Ревью и улучшение плана `agenthub` (Ядро + Capability Pack `document-analysis`)

> **Как использовать:** скопируй содержимое ниже в сессию Opus 5.5 (рабочая директория: `/home/vostrikov/projects/agelto/agelto`, доп. доступ к `/home/vostrikov/projects/packages/agenthub` — только для точечной сверки).

---

```markdown
Ты — Principal Rust & Security Architect, проводишь финальное ревью и доработку механического плана рефакторинга `agenthub` (модульное ядро + подключаемый блок-песочница анализа документов `document-analysis`).

## Строгие правила экономии ресурсов и области работы
1. **НЕ сканируй репозиторий** (запрещены `find`, широкий `grep`, обход `crates/` целиком). Вся инвентаризация файлов, строк и незакоммиченных правок уже проведена на Neon и зафиксирована в плане.
2. Прочитай **ровно 2 файла**:
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/01-agenthub-capability-packs.md`
   - `/home/vostrikov/projects/agelto/agelto/ToDo/11.modular-packages-refactoring/05-cross-package-contracts.md` (только Разделы 1 и 2)
3. Точечный `read_file` исходников (`/home/vostrikov/projects/packages/agenthub/...` или `agelto/tools/doc-kit/...`) делай **только** при конкретном подозрении на дефект/пропуск (лимит: не более 4 точечных чтений).
4. **НЕ меняй** исходный код Rust/Docker/SQL. Все найденные улучшения и исправления вноси **прямо в `01-agenthub-capability-packs.md`**. Если нужно изменить межпакетный контракт в `05-cross-package-contracts.md` — **не редактируй `05` сейчас** (избегаем конфликта с параллельным агентом), а выведи точный diff-блок в своём итоговом отчёте.

## Сжатая карта контекста (уже проверено по коду)
- `/home/vostrikov/projects/packages/agenthub` — Rust virtual workspace (сейчас 7 crates -> целевые 9 crates, edition 2024, MSRV 1.99.1, `calamine = "=0.26.1"` под `load_merged_regions`, `embacle = "=0.48.1"`).
- В репо 18 незакоммиченных файлов: 13 чистых `[INFRA_KEEP]` (`0008_cli_account_concurrency.sql`, `lease.rs`, `process.rs` disjoint `credentials` dir, `pool_tier.rs`, `grok.rs` `extract_last_json_object`, `preflight.rs`, `jobs.rs` `role=reference`, `docker-compose.yml` `CAP_SYS_ADMIN` и др.) и 5 доменных/смешанных (`magic.rs` gsfx/docx->Txt хак, `worker.rs` глотание `IngestError::Invalid`, `SKILL.md` со сметами, `Dockerfile` с `python3/jq/poppler-utils` в базовом слое, `docker-compose.local.yml`).
- Философия цели: `agenthub-core` (`runtime-core` без `python3`/`jq`/`poppler-utils`) — компактная оболочка CLI-агентов; `document-analysis` (`agenthub-pack-document-analysis` + `agenthub-doc-kit` + `runtime-document-analysis` + опц. `docling-ocr` + нейтральный `workspace-document-tools/SKILL.md`) — самостоятельный переиспользуемый блок-песочница анализа документов для ЛЮБОГО проекта.
- Расширяемость хост-проектом без форка `agenthub`: (1) `[[ingest.zip_profiles]]` (`.gsfx` в `agelto` конфигом); (2) `[capability_packs.<id>]` RO bind в `bwrap` (`agelto-estimates-kit`); (3) композируемые скиллы (`tenant-skills` + per-job `extra_skills[]` v1.1); (4) `validators: Vec<ValidatorSpec>` (`json_schema` + `external_command` в `BwrapProfile::Validator` `--unshare-net --seccomp`).
- Из `agelto/tools/doc-kit` универсальные `pdf.rs`, `excel.rs`, generic `inspect`/`prepare-reference` выносятся в `agenthub-doc-kit` (`calamine.workspace = true`), а сметная классификация/шаблоны и `validate-estimate` (переведённый на `rust_decimal`) остаются в `agelto/tools/estimates-kit`.

## Что именно тебе нужно проверить и улучшить в `01-agenthub-capability-packs.md`
1. **Безопасность песочницы и изоляции (`bwrap`, `seccomp`, `workspace`, `warm_registry`):**
   - Проверь `PackMount`, `BwrapProfile::Validator`, `extra_skills[]` и `validator_config.json` на скрытые дыры: path traversal, symlink escape, конфликт `PATH` или `disjoint_directories`, отравление кэша warm-сессий (`tool_policy_hash` / `session_compatibility_hash` / `effective_preset_hash`), prompt injection через `repair_prompt_template` или `extra_skills`.
   - Проверь, достаточно ли `sandbox-probe inner-compute <port>` с RO-маунтом `/opt/bin/agenthub-probe` в `runtime-core` и не конфликтует ли он с `disjoint_directories` или `CgroupMode::StrictV2`.
2. **Универсальность и композируемость блока `document-analysis` для чужих проектов:**
   - Легко ли встроить `document-analysis` (и `agenthub-doc-kit`) в совершенно другой проект (например, юридический SaaS, финтех, поддержку, парсинг PDF/DOCX/XLSX) как в Docker, так и bare-metal systemd?
   - Можно ли сделать границы между `agenthub-ingest`, `agenthub-pack-document-analysis` и `agenthub-doc-kit` ещё чище и проще (без дублирования парсинга Excel/PDF между `workbook_normalizer` и `agenthub-doc-kit`)?
3. **Механичность и полнота Rust-рефакторинга:**
   - Проверь `IngestSpec.zip_profiles`, `NormalizerRegistry`, `PostIngestHook` (`docling-ocr`), `DetectedFormat::OpaqueContainer` (unit variant + `container_profile_id`), `SkillResolver` (включая `lifecycle.rs`, `execution.rs`, `PresetCompiler`), `migrations/0009_*` (FK `execution_jobs -> agent_presets`, обратная совместимость с `structured-document-auditor`), `routes/documents.rs` и `Dockerfile` (per-package `-p` в virtual workspace).
   - Убедись, что порядок PR-0A -> PR-0B -> PR 1.1 -> PR 1.2 -> PR 1.3 -> PR 1.4 не содержит некомпилируемых промежуточных состояний и скрытых циклических зависимостей между 9 крейтами.
4. **Обратная совместимость с `controllm` и `agelto`:**
   - Проверь, что все клиенты `v1` (`POST /v1/jobs`, `pass_through=true`, `role=reference`, `custom_json_schema`) не сломаются ни на одном PR, а переход с `document-audit-rules` -> `workspace-document-tools` + `estimate-audit-rules` пройдёт плавно.

## Формат вывода
1. Внеси все конкретные исправления и улучшения напрямую в `ToDo/11.modular-packages-refactoring/01-agenthub-capability-packs.md`.
2. В финальном ответе (на русском, кратко, до 40 строк) выдай:
   - Список внесённых правок с тегами `[CRITICAL]`, `[SECURITY]`, `[ARCHITECTURE]`, `[MECHANICAL]`;
   - Точный блок предложений для `05-cross-package-contracts.md` (если нужен, иначе «не требуется»);
   - Вердикт готовности к механическому исполнению: `READY` или `NEEDS_FOLLOWUP`.
```
