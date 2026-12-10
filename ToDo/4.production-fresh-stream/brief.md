# Задача 4: Готовность свежего продакшен-потока (`UPDATE_DATE`)

## Контекст
После обкатки на архиве в продакшене будет работать профиль свежего потока (сортировка по дате обновления): система должна стабильно дозабирать изменения (новый статус, новый документ) и автоматически передавать новые документы в разбор без зависаний и пропусков.

## Выявленные блокеры из аудита
1. **Starvation в `RefreshRepository::due(100)`** (`app/Repositories/Procurement/Crawler/RefreshRepository.php`):
   - Запрос выбирает `ORDER BY p.id LIMIT 100` без исключения закупок, у которых уже есть `active`/`pending` intent или карантин/блокировка. Если первые 100 закупок застряли, весь фоновый рефреш встаёт.
2. **Устаревание `expected_head_generation` в `ListingFinalizer::detailIntent()`** (`app/Repositories/Procurement/Crawler/ListingFinalizer.php`):
   - При новом `fingerprint` во время активного `detail` создаётся `pending` intent и работа с устаревшим `expectedHeadGeneration` в `input_payload`, из-за чего после активации она списывается в `Superseded` без повторного скачивания карточки.
3. **Head-of-line starvation в `AnalysisFeeder::reconcile()`** (`app/Services/Procurement/Extraction/Orchestration/AnalysisFeeder.php`):
   - `LIMIT 50` при `v.current_analysis_run_id IS NULL`: если первые 50 кандидатов падают на `OperationDenied` или отсутствующем файле, остальной бэклог запирается навсегда.
4. **Same-day обновления документов в CSV ЕИС**:
   - Учесть дневную точность `Дата обновления` (`updatedAtDayPrecision`), чтобы добавление нового документа в тот же день без смены цены/этапа не терялось надолго.

## Цель
Устранить все 4 проблемы, покрыть тестами в изолированном контуре и убедиться, что цепочка «свежее обновление → detail → новый документ → download → prepare → screening → extraction → publication» работает без ручного вмешательства.
