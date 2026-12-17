<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Enums\Organization\ProcurementPartyRole;
use App\Enums\Procurement\Ai\AiDocumentType;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Enums\Procurement\Ai\AnalysisStatus;
use App\Enums\Procurement\Ai\AnalysisStep;
use App\Enums\Procurement\Ai\CorrectionReason;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\PromptSuggestionKind;
use App\Enums\Procurement\Ai\PromptSuggestionStatus;
use App\Enums\Procurement\Ai\ReviewStatus;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Estimate\EstimateValidationStatus;
use App\Enums\Procurement\Estimate\TaxRegime;
use App\Enums\Procurement\Health\PlatformCheckKind;
use App\Enums\Procurement\Health\PlatformCheckVerdict;
use App\Enums\Procurement\Parsing\AutoHealMode;
use App\Enums\Procurement\Parsing\ParsingRuleActorType;
use App\Enums\Procurement\Parsing\ParsingRuleEventType;
use App\Enums\Procurement\Parsing\ParsingRuleSource;
use App\Enums\Procurement\Parsing\ParsingRuleVersionStatus;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\ProcessRunState;
use App\Enums\Procurement\Process\Core\RunKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Enums\Procurement\ProcurementEventType;
use App\Repositories\Admin\AdministratorRepository;
use App\Repositories\Procurement\Platform\PlatformCatalogRepository;
use BackedEnum;
use Closure;
use ControLlm\Domain\Enums\ComplexityTier;
use Filament\Support\Contracts\HasLabel;
use Filament\Tables\Table;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

final class AdminPresentation
{
    private const array LABELS = [
        ProcurementPartyRole::class => [
            'customer' => 'Заказчик',
            'placer' => 'Размещающая организация',
            'authorized_body' => 'Уполномоченный орган',
            'authorized_institution' => 'Уполномоченное учреждение',
            'specialized_organization' => 'Специализированная организация',
            'platform_operator' => 'Оператор электронной площадки',
            'winner' => 'Победитель',
            'participant' => 'Участник',
            'guarantor' => 'Гарант',
        ],
        AcquisitionKind::class => [
            'fresh' => 'Новые закупки',
            'archive' => 'Архив за период',
            'delta' => 'Изменения закупок',
        ],
        ProcessRunState::class => [
            'requested' => 'Ожидает запуска',
            'running' => 'Выполняется',
            'waiting' => 'Ожидает продолжения',
            'completed' => 'Завершён',
            'completed_with_issues' => 'Завершён с замечаниями',
            'cancelled' => 'Отменён',
        ],
        DeferralReason::class => [
            'no_route' => 'Нет доступного подключения',
            'target_cooldown' => 'Площадка временно недоступна',
            'rate_limit' => 'Достигнут лимит запросов',
            'proxy_wait' => 'Ожидание прокси',
            'deferral_limit' => 'Исчерпан лимит отсрочек',
            'capacity_wait' => 'Ожидает свободного исполнителя',
            'status_refresh_budget' => 'Достигнут лимит обновлений статуса',
            'attempts_exhausted' => 'Исчерпан лимит попыток',
            'dependency_unavailable' => 'Недоступен необходимый сервис',
            'item_retry' => 'Запланирована повторная попытка',
            'storage_unavailable' => 'Недоступно хранилище',
            'converter_unavailable' => 'Недоступно преобразование файла',
            'provider_unavailable' => 'Недоступен провайдер ИИ',
            'provider_upload_unavailable' => 'Файл пока нельзя передать провайдеру',
            'provider_budget' => 'Достигнут бюджет провайдера',
            'waiting_remote_job' => 'Ожидает ответа внешнего сервиса',
            'waiting_reference' => 'Ожидает данные справочника',
            'lease_recovery' => 'Восстанавливается после остановки исполнителя',
            'slice_exhausted' => 'Работа продолжится в следующей попытке',
            'handler_fault' => 'Ошибка обработки',
        ],
        BlockedReason::class => [
            'deferral_limit' => 'Исчерпан лимит отсрочек',
            'paused' => 'Приостановлено оператором',
            'handler_hold' => 'Этап обработки приостановлен',
            'handler_not_activated' => 'Этап обработки ещё не включён',
            'provider_result_unknown' => 'Результат запроса к провайдеру неизвестен',
            'handler_fault_limit' => 'Исчерпан лимит ошибок, требуется ручной повтор',
            'document_quality' => 'Качество документа требует проверки',
            'converter_policy_incompatible' => 'Способ преобразования файла недоступен',
            'preparation_recipe_mismatch' => 'Изменились настройки подготовки файла',
            'policy_review' => 'Требуется проверка правил обработки',
            'pdf_extraction_route_unavailable' => 'Нет совместимого маршрута для извлечения из PDF после OCR',
            'invalid_recipe_configuration' => 'Неверные настройки обработки',
            'ai_response_invalid' => 'Ответ модели не прошёл проверку',
            'model_refusal' => 'Модель отказалась выполнить запрос',
            'model_response_incomplete' => 'Модель вернула неполный ответ',
            'unsupported_provider_outcome' => 'Неизвестный ответ провайдера',
            'extraction_incomplete' => 'Извлечение данных не завершено',
            'semantic_review_required' => 'Нужна ручная проверка результата',
            'chunk_conflict' => 'Результаты обработки частей документа расходятся',
        ],
        ItemFailureReason::class => [
            'invalid_input' => 'Невозможно обработать входные данные',
            'contract_rejected' => 'Данные не прошли проверку',
        ],
        PlatformCheckKind::class => [
            'listing_filter' => 'Фильтры поиска',
            'card_parse' => 'Чтение карточки',
            'listing_shape' => 'Структура списка',
            'estimate_fields' => 'Поля сметы',
        ],
        PlatformCheckVerdict::class => [
            'ok' => 'В норме',
            'degraded' => 'Есть отклонения',
            'broken' => 'Ошибка',
            'not_enough_data' => 'Мало данных',
        ],
        RunKind::class => [
            'profile' => 'Сбор по настройкам',
            'schedule' => 'По расписанию',
            'manual' => 'Вручную',
            'recovery' => 'Восстановление',
            'eval' => 'Проверка анализа',
        ],
        ScopeKind::class => [
            'system' => 'Вся система',
            'acquisition' => 'Сбор закупок',
            'documents' => 'Обработка документов',
            'platform' => 'Площадка',
            'provider' => 'Провайдер',
            'cohort' => 'Группа задач',
            'stage' => 'Этап обработки',
        ],
        AutoHealMode::class => [
            'disabled' => 'Выключено',
            'propose' => 'Предлагать исправления',
            'auto_promote_fallback' => 'Применять запасное правило',
        ],
        ParsingRuleVersionStatus::class => [
            'draft' => 'Черновик',
            'validated' => 'Проверена',
            'active' => 'Действует',
            'superseded' => 'Заменена',
            'rejected' => 'Отклонена',
        ],
        ParsingRuleSource::class => [
            'seed' => 'Начальные настройки',
            'manual' => 'Вручную',
            'import' => 'Импорт',
            'auto_heal' => 'Автоисправление',
            'rollback' => 'Возврат к прошлой версии',
        ],
        ParsingRuleEventType::class => [
            'created' => 'Создано правило',
            'validated' => 'Проверка пройдена',
            'validation_failed' => 'Проверка не пройдена',
            'activated' => 'Включена версия',
            'rolled_back' => 'Восстановлена версия',
            'archived' => 'Отправлено в архив',
            'drift_detected' => 'Изменилась структура данных',
            'candidate_proposed' => 'Предложено исправление',
            'candidate_verified' => 'Исправление проверено',
        ],
        ParsingRuleActorType::class => [
            'user' => 'Пользователь',
            'system' => 'Система',
            'cli' => 'Командная строка',
            'seeder' => 'Начальные настройки',
            'auto_heal' => 'Автоисправление',
        ],
        PromptSuggestionKind::class => [
            'prompt_patch' => 'Изменение инструкции',
            'correction_hint' => 'Уточнение по исправлению',
        ],
        PromptSuggestionStatus::class => [
            'pending' => 'Ожидает решения',
            'approved' => 'Одобрено',
            'rejected' => 'Отклонено',
            'applied' => 'Применено',
            'reverted' => 'Отменено',
        ],
        AnalysisInputMode::class => [
            'windowed_structured' => 'Разбор по частям',
            'attached_document_dialogue' => 'Разбор файла целиком',
        ],
        CorrectionReason::class => [
            'wrong_value' => 'Неверное значение',
            'missed_row' => 'Пропущена позиция',
            'extra_row' => 'Лишняя позиция',
            'wrong_type' => 'Неверный тип',
            'split_error' => 'Ошибка разделения',
            'other' => 'Другая причина',
        ],
        WorkState::class => [
            'ready' => 'В очереди',
            'admitted' => 'Назначено',
            'running' => 'В работе',
            'deferred' => 'Отложено',
            'blocked' => 'Приостановлено',
            'succeeded' => 'Готово',
            'failed_item' => 'Не удалось',
            'cancelled' => 'Отменено',
            'superseded' => 'Заменено новой задачей',
        ],
        StageCode::class => [
            'listing' => 'Поиск закупок',
            'detail' => 'Получение карточки',
            'status_refresh' => 'Обновление статуса закупки',
            'download' => 'Скачивание документов',
            'prepare' => 'Подготовка файлов',
            'screening' => 'Определение типа документа',
            'extraction' => 'Извлечение данных',
            'publication' => 'Публикация результата',
        ],
        DocumentStatus::class => [
            'discovered' => 'Не скачан',
            'downloaded' => 'Скачан',
            'expanded' => 'Распакован',
            'prepared' => 'Готов к анализу',
            'deduplicated_sibling' => 'Дубликат формата',
            'unprocessable' => 'Не поддерживается',
        ],
        ProcurementEventType::class => [
            'discovered' => 'Закупка найдена',
            'revision_published' => 'Опубликована редакция',
            'status_changed' => 'Изменился статус',
            'price_changed' => 'Изменилась цена',
            'dates_changed' => 'Изменились сроки',
            'document_added' => 'Добавлен документ',
            'document_replaced' => 'Заменён документ',
            'document_removed' => 'Удалён документ',
            'lot_changed' => 'Изменился лот',
            'protocol_published' => 'Опубликован протокол',
            'clarification_published' => 'Опубликовано разъяснение',
            'cancelled' => 'Закупка отменена',
            'restored' => 'Закупка восстановлена',
            'award_made' => 'Определён поставщик',
            'succeeded' => 'Закупка успешно завершена',
            'ignored' => 'Исключена из обработки',
            'document_screened' => 'Определён тип документа',
            'estimate_extracted' => 'Извлечена смета',
        ],
        AnalysisStep::class => [
            'screening' => 'Определение типа документа',
            'extraction' => 'Извлечение данных',
        ],
        AnalysisStatus::class => [
            'succeeded' => 'Завершён',
        ],
        ReviewStatus::class => [
            'unreviewed' => 'Не проверен',
            'approved' => 'Подтверждён',
            'rejected' => 'Отклонён',
        ],
        AiDocumentType::class => [
            'estimate' => 'Смета',
            'tech_spec' => 'Техническое задание',
            'contract_draft' => 'Проект договора',
            'protocol' => 'Протокол',
            'unknown' => 'Не определён',
        ],
        ScreeningDisposition::class => [
            'extract' => 'Извлечь данные',
            'retain' => 'Сохранить документ',
            'review' => 'Проверить вручную',
            'ignore' => 'Пропустить документ',
        ],
        ScreeningDecisionReason::class => [
            'ignore_rule' => 'Подходит под правило пропуска',
            'low_confidence' => 'Низкая уверенность',
            'borderline_confidence' => 'Нужна проверка типа',
            'unknown_type' => 'Неизвестный тип документа',
            'known_type_no_analyzer' => 'Для этого типа разбор не настроен',
            'analyzer_available' => 'Доступен разбор документа',
        ],
        EstimateCardinality::class => [
            'none' => 'Нет',
            'single' => 'Одна',
            'multiple' => 'Несколько',
            'unknown' => 'Не определено',
        ],
        EstimateValidationStatus::class => [
            'valid' => 'Пройдена',
            'suspicious' => 'Есть замечания',
            'invalid' => 'Есть существенные ошибки',
            'arithmetic_discrepancy_flagged' => 'Расхождение арифметики',
        ],
        ComplexityTier::class => [
            'low' => 'Низкая',
            'medium' => 'Средняя',
            'high' => 'Высокая',
            'triage' => 'Первичная',
            'any' => 'Любая',
        ],
        TaxRegime::class => [
            'osno_vat_22' => 'ОСНО, НДС 22%',
            'transitional_vat_20' => 'ОСНО (переходный), НДС 20%',
            'reduced_vat_10' => 'Льготная ставка НДС 10%',
            'usn_no_vat_compensation' => 'УСН (компенсация входного НДС)',
            'usn_vat_5' => 'УСН, НДС 5%',
            'usn_vat_7' => 'УСН, НДС 7%',
            'vat_exempt_no_compensation' => 'Без НДС (без компенсации)',
        ],
    ];

    /** @var array<class-string<BackedEnum>, array<string, string>> */
    private const array COLORS = [
        DocumentStatus::class => [
            'discovered' => 'gray',
            'downloaded' => 'info',
            'expanded' => 'info',
            'prepared' => 'primary',
            'deduplicated_sibling' => 'gray',
            'unprocessable' => 'warning',
        ],
        ScreeningDisposition::class => [
            'extract' => 'success',
            'retain' => 'info',
            'review' => 'warning',
            'ignore' => 'gray',
        ],
        WorkState::class => [
            'ready' => 'gray',
            'admitted' => 'gray',
            'running' => 'info',
            'deferred' => 'warning',
            'blocked' => 'danger',
            'succeeded' => 'success',
            'failed_item' => 'danger',
            'cancelled' => 'gray',
            'superseded' => 'gray',
        ],
        EstimateValidationStatus::class => [
            'valid' => 'success',
            'suspicious' => 'warning',
            'invalid' => 'danger',
            'arithmetic_discrepancy_flagged' => 'danger',
        ],
        AnalysisStatus::class => [
            'succeeded' => 'success',
        ],
        ReviewStatus::class => [
            'unreviewed' => 'gray',
            'approved' => 'success',
            'rejected' => 'danger',
        ],
        AiDocumentType::class => [
            'estimate' => 'success',
            'tech_spec' => 'info',
            'contract_draft' => 'primary',
            'protocol' => 'warning',
            'unknown' => 'gray',
        ],
        ProcessRunState::class => [
            'requested' => 'gray',
            'running' => 'info',
            'waiting' => 'warning',
            'completed' => 'success',
            'completed_with_issues' => 'warning',
            'cancelled' => 'gray',
        ],
        ComplexityTier::class => [
            'low' => 'success',
            'medium' => 'warning',
            'high' => 'danger',
            'triage' => 'info',
            'any' => 'gray',
        ],
        TaxRegime::class => [
            'osno_vat_22' => 'info',
            'transitional_vat_20' => 'gray',
            'reduced_vat_10' => 'success',
            'usn_no_vat_compensation' => 'warning',
            'usn_vat_5' => 'primary',
            'usn_vat_7' => 'primary',
            'vat_exempt_no_compensation' => 'gray',
        ],
    ];

    public static function analysisTrackLabel(?string $track): string
    {
        return match ($track) {
            'track_1_native' => 'Track 1 · Нативный XML/GSFX ($0)',
            'track_2a_hybrid_excel' => 'Track 2a · Гибридный Excel',
            'track_2a_smeta_ru_structured' => 'Track 2a · Smeta.ru Excel',
            'track_2b_excel_llm' => 'Track 2b · Excel LLM',
            'track_3_llm' => 'Track 3 · LLM',
            'non_estimate' => 'Не смета',
            null, '' => '—',
            default => $track,
        };
    }

    public static function analysisTrackColor(?string $track): string
    {
        return match ($track) {
            'track_1_native' => 'success',
            'track_2a_hybrid_excel', 'track_2a_smeta_ru_structured' => 'info',
            'track_2b_excel_llm' => 'warning',
            'track_3_llm' => 'primary',
            'non_estimate' => 'gray',
            default => 'gray',
        };
    }

    public static function workReason(string $reason): string
    {
        return self::LABELS[BlockedReason::class][$reason]
            ?? self::LABELS[DeferralReason::class][$reason]
            ?? self::LABELS[ItemFailureReason::class][$reason]
            ?? $reason;
    }

    public static function branchReason(?string $reason): ?string
    {
        if ($reason === null || trim($reason) === '') {
            return null;
        }

        return match (trim($reason)) {
            'second_opinion_unavailable' => 'Нет доступной альтернативной модели для сверки',
            'second_opinion_failed' => 'Дополнительная сверка завершилась ошибкой',
            'second_opinion_conflict' => 'Расхождение между основной и проверяющей моделями',
            'second_opinion_still_uncertain' => 'Обе модели не уверены в результате',
            'consensus_borderline_estimate' => 'Пограничная смета подтверждена двумя моделями',
            'second_opinion_resolved_conflict' => 'Конфликт снят после дополнительной сверки',
            'low_confidence' => 'Низкая уверенность классификации',
            'borderline_confidence' => 'Пограничная уверенность (кандидат в сметы)',
            'reask_exhausted' => 'Исчерпаны попытки автоматического исправления',
            'budget_pricing_unavailable' => 'Недоступен расчёт бюджета для повторного прогона',
            'model_unreadable_fields' => 'Модель отметила нечитаемые поля или строки',
            'arithmetic_discrepancy_flagged' => 'Расхождение арифметики сметы',
            'suspicious' => 'Есть замечания проверки сметы',
            'invalid' => 'Есть существенные ошибки проверки сметы',
            default => trim($reason),
        };
    }

    /** @param class-string<BackedEnum> $type */
    public static function label(string $type, BackedEnum|string $state): string
    {
        $case = $state instanceof BackedEnum ? $state : $type::tryFrom($state);
        $value = $state instanceof BackedEnum ? $state->value : $state;

        $label = $case instanceof HasLabel ? $case->getLabel() : null;

        return ($label instanceof Htmlable ? $label->toHtml() : $label)
            ?? self::LABELS[$type][$value]
            ?? (string) $value;
    }

    /**
     * @param  class-string<BackedEnum>  $type
     * @return Closure(BackedEnum|string): string
     */
    public static function formatter(string $type): Closure
    {
        return static fn (BackedEnum|string $state): string => self::label($type, $state);
    }

    /**
     * @param  class-string<BackedEnum>  $type
     * @return array<int|string, string>
     */
    public static function options(string $type): array
    {
        $options = [];

        foreach ($type::cases() as $case) {
            $options[$case->value] = self::label($type, $case);
        }

        return $options;
    }

    /** @param class-string<BackedEnum> $type */
    public static function color(string $type, BackedEnum|string|null $state): string
    {
        if ($state === null) {
            return 'gray';
        }

        $value = $state instanceof BackedEnum ? $state->value : $state;

        return self::COLORS[$type][$value] ?? 'gray';
    }

    /**
     * @param  class-string<BackedEnum>  $type
     * @return Closure(BackedEnum|string|null): string
     */
    public static function colorFormatter(string $type): Closure
    {
        return static fn (BackedEnum|string|null $state): string => self::color($type, $state);
    }

    public static function scopeKeyLabel(string $scopeKey): string
    {
        $fixed = [
            'system' => 'Вся система',
            'acquisition' => 'Сбор закупок (все этапы)',
            'documents' => 'Обработка документов (все этапы)',
            'monitoring' => 'Мониторинг',
        ];

        if (isset($fixed[$scopeKey])) {
            return $fixed[$scopeKey];
        }

        $parts = explode(':', $scopeKey, 3);
        if (count($parts) === 3) {
            [$domain, $kind, $target] = $parts;
            $domainLabel = match ($domain) {
                'acquisition' => 'Сбор закупок',
                'documents' => 'Обработка документов',
                default => $domain,
            };

            if ($kind === 'stage') {
                return $domainLabel.' · '.self::label(StageCode::class, $target);
            }

            if ($kind === 'platform') {
                return $domainLabel.' · '.self::platformLabel($target);
            }
        }

        return $scopeKey;
    }

    private const string CACHE_BINDING = self::class.'.cache';

    public static function clearCaches(): void
    {
        app()->forgetInstance(self::CACHE_BINDING);
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** @return array<int|string, string> */
    public static function platformSelectOptions(?string $search = null, int $limit = 50): array
    {
        $pattern = is_string($search) && trim($search) !== '' ? '%'.self::escapeLike(trim($search)).'%' : null;

        return app(PlatformCatalogRepository::class)->search($pattern, $limit);
    }

    public static function platformSelectLabel(mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }

        $name = app(PlatformCatalogRepository::class)->name((int) $value);

        return is_string($name) && $name !== '' ? $name : null;
    }

    /** @param iterable<int|string, string> $scopeKeys */
    public static function preloadPlatformScopeKeys(iterable $scopeKeys): void
    {
        $targets = [];

        foreach ($scopeKeys as $scopeKey) {
            $parts = explode(':', $scopeKey, 3);
            if (count($parts) === 3 && $parts[1] === 'platform' && $parts[2] !== '') {
                $targets[] = $parts[2];
            }
        }

        self::preloadPlatformTargets($targets);
    }

    public static function preloadTablePlatformScopeKeys(Table $table): void
    {
        $records = $table->getRecords();
        $cache = self::cache();

        if ($cache->preloadedScopeRecordSets->offsetExists($records)) {
            return;
        }

        $cache->preloadedScopeRecordSets[$records] = true;

        $items = ($records instanceof Paginator || $records instanceof CursorPaginator)
            ? $records->items()
            : $records;

        $scopeKeys = [];
        foreach ($items as $record) {
            $scopeKey = match (true) {
                $record instanceof Model => $record->getAttribute('scope_key'),
                is_array($record) => $record['scope_key'] ?? null,
                default => null,
            };

            if (is_string($scopeKey) && $scopeKey !== '') {
                $scopeKeys[] = $scopeKey;
            }
        }

        self::preloadPlatformScopeKeys($scopeKeys);
    }

    public static function userName(int|string|null $userId): ?string
    {
        if (! is_numeric($userId)) {
            return null;
        }

        $id = (int) $userId;
        $cache = self::cache();

        if (! array_key_exists($id, $cache->users)) {
            $name = app(AdministratorRepository::class)->name($id);
            $cache->users[$id] = is_string($name) && $name !== '' ? $name : "#{$id}";
        }

        return $cache->users[$id];
    }

    private static function platformLabel(string $target): string
    {
        $cache = self::cache();

        if (! array_key_exists($target, $cache->platforms)) {
            self::preloadPlatformTargets([$target]);
        }

        return $cache->platforms[$target] ?? $target;
    }

    /** @param iterable<int, string> $targets */
    private static function preloadPlatformTargets(iterable $targets): void
    {
        $cache = self::cache();
        $missing = [];
        $ids = [];

        foreach ($targets as $target) {
            if ($target === '' || array_key_exists($target, $cache->platforms)) {
                continue;
            }

            $missing[$target] = $target;

            $intId = filter_var($target, FILTER_VALIDATE_INT);
            if ($intId !== false && $intId > 0) {
                $ids[] = $intId;
            }
        }

        if ($missing === []) {
            return;
        }

        $codes = array_values($missing);
        $ids = array_values(array_unique($ids));

        $platforms = app(PlatformCatalogRepository::class)->scopeLabels($codes, $ids);

        foreach ($platforms as $platform) {
            $name = $platform->name;
            $short = str_contains($name, '(ЕИС)') ? 'ЕИС' : $name;
            $cache->platforms[$platform->code] = $short;
            $cache->platforms[(string) $platform->id] = $short;
        }

        foreach ($missing as $target) {
            if (! array_key_exists($target, $cache->platforms)) {
                $cache->platforms[$target] = $target;
            }
        }
    }

    /** Форматирует JSON/массив замечаний для читаемого показа без `\uXXXX`-экранирования. */
    public static function prettyJson(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            return is_string($encoded) && $encoded !== '' ? $encoded : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '' || $trimmed === '[]' || $trimmed === '{}' || $trimmed === 'null') {
            return null;
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            if ($decoded === [] || $decoded === null) {
                return null;
            }

            if (is_array($decoded)) {
                $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

                return is_string($encoded) && $encoded !== '' ? $encoded : $trimmed;
            }

            return (string) $decoded;
        }

        if (str_contains($trimmed, ', ')) {
            $wrapped = json_decode('['.$trimmed.']', true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($wrapped) && $wrapped !== []) {
                $encoded = json_encode($wrapped, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

                return is_string($encoded) && $encoded !== '' ? $encoded : $trimmed;
            }
        }

        return $trimmed;
    }

    /** Оборачивает отформатированный текст/JSON в безопасный `<pre>` со скроллом. */
    public static function jsonPreBlock(?string $content): ?HtmlString
    {
        if ($content === null || trim($content) === '') {
            return null;
        }

        return new HtmlString('<pre class="max-h-96 overflow-auto whitespace-pre-wrap rounded-lg bg-gray-950/5 p-4 font-mono text-xs dark:bg-white/5">'.e($content).'</pre>');
    }

    private static function cache(): AdminPresentationCache
    {
        if (! app()->bound(self::CACHE_BINDING)) {
            app()->scoped(self::CACHE_BINDING, static fn (): AdminPresentationCache => new AdminPresentationCache);
        }

        /** @var AdminPresentationCache $cache */
        $cache = app(self::CACHE_BINDING);

        return $cache;
    }
}
