# Промпт для новой сессии (Gemini 4 Neon, effort: low)

Скопируй и отправь в новой сессии:

---

```text
Ты координируешь контрольный прогон и аудит 50 самых сложных смет в Agelto через AgentHub (Grok и Gemini 4 Hydrogen, плюс точечный контроль на Gemini 4 Neon) с последующим пополнением корпуса эталонных смет (Golden Dataset).

Обязательно начни с чтения:
1. `.agents/guidelines.md`
2. `ToDo/10.agenthub-hard-estimates-benchmark/runbook.md`

Задача по шагам:
1. Проверь готовность окружения: бинарник `tools/doc-kit/target/release/agelto-doc-kit`, флаг `AGENTHUB_ATTACH_REFERENCE_BUNDLE=true`, `php artisan llm:agenthub:sync` (наличие активных целей `grok` и `agy` / `gemini-4-hydrogen` / `gemini-4-neon` и остаток 5h/7d квот), `agelto-desktop-worker doctor` (если потребуются докачки с ЕИС). Платный Direct API держи на паузе.
2. Сформируй выборку топ-50 самых сложных документов из БД командой:
   `php artisan ai:benchmark:select-hard --limit=50 --include-all-types --run-id=hard50-v1`
   Покажи мне краткую сводку по выборке (сколько PDF/сканов/изображений/Excel, сколько уже скачано локально, сколько нужно докачать) и дождись моего «ок» на старт прогона (или сразу докачай недостающие через прокси/браузер, если всё чисто).
3. Прогони выборку батчами через AgentHub CLI:
   - Прогон A: **Grok** (`grok`)
   - Прогон B: **Gemini 4 Hydrogen** (`agy`, `effort: low`)
   - Прогон C (точечно 10–15 самых тяжёлых/спорных кейсов): **Gemini 4 Neon** (`agy`) для определения границы «качество / токены» на масштабе 100K+ документов.
   Складывай все промежуточные и итоговые отчёты в `storage/app/benchmark/hard50-v1/`. Мониторинг веди тихо через таймер `schedule` раз в 2–5 минут без спама логов.
4. После завершения прогона выгрузи сводку командой:
   `php artisan ai:benchmark:report storage/app/benchmark/hard50-v1/selection.json`
   и подготовь `storage/app/benchmark/hard50-v1/AUDIT_REPORT.md` с честным сравнением Grok vs Hydrogen vs Neon (токены на смету и на строку, % valid, Row Recall, Grand-Total Match, типовые ошибки, рекомендуемая матрица маршрутизации).
5. Отбери 10–20 самых тяжёлых и показательных смет из прогона, вывери их эталонный JSON-разбор и добавь (исходники + эталонные JSON) в корпус эталонных смет (`estimates/files/`, `estimates/gold/`, `estimates/manifest.json`) с проверкой через `php artisan estimate:fixtures:verify`, чтобы база эталонов была готова для регрессии и дообучения.
6. Если в процессе найдёшь баги в `agelto` или `/home/vostrikov/projects/packages/agenthub/`, фиксируй их аккуратно, проверяй тестами, и не забывай коммитить и пушить оба репозитория при изменениях.
```
