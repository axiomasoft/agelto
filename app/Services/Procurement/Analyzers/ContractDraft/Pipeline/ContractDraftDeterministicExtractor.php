<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft\Pipeline;

use App\Services\Procurement\Analyzers\ContractDraft\Contract\ExplicitContractTerms;
use App\Services\Procurement\Analyzers\ContractDraft\Contract\ValidatedContractDraftProposal;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;
use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentPart;

/**
 * Детерминированный извлекатель условий проекта договора (`contract-draft-proposal/1`)
 * и секции графика (`schedule`, `section_role_id = 5`) из `FragmentManifest` (05.2b, S05).
 *
 * Гарантирует:
 * - статус документа (`draft`/`template`/`signed`/`unknown`) фиксируется явно без выдачи проекта за факт исполнения;
 * - условные оговорки («если предусмотрено заявкой») всегда получают `is_conditional = true`, `polarity = conditional`;
 * - аванс от этапа («аванс 15% от этапа 1») сохраняет `payment_base = stage`, без вычисления суммы от общей цены контракта;
 * - срок окончания подачи заявок никогда не попадает в `schedule[]` как поставка (фиксируется в `issues[]` с `non_delivery_deadline`);
 * - относительный срок («в течение 7 рабочих дней после передачи») без даты события сохраняет `date_precision = relative`, `start_date = null`, `end_date = null`;
 * - конфликтующие сроки одного этапа без замещения помечаются `null_reason = conflict` и `issues[]` `conflicting_dates`.
 */
final readonly class ContractDraftDeterministicExtractor
{
    /** @var array<string, string> */
    private const array RUSSIAN_MONTHS = [
        'январ' => '01',
        'феврал' => '02',
        'март' => '03',
        'апрел' => '04',
        'ма' => '05',
        'июн' => '06',
        'июл' => '07',
        'август' => '08',
        'сентябр' => '09',
        'октябр' => '10',
        'ноябр' => '11',
        'декабр' => '12',
    ];

    /**
     * @return array<string, mixed>
     */
    public function extract(FragmentManifest $manifest): array
    {
        $documentStatus = $this->detectDocumentStatus($manifest);
        $terms = [];
        $schedule = [];
        $review = [];
        $issues = [];

        $explicit = ExplicitContractTerms::read($manifest);
        $termCounter = 0;
        $scheduleCounter = 0;

        foreach ($manifest->parts as $part) {
            if ($part->isContextOnly) {
                continue;
            }

            foreach ($explicit[$part->id] ?? [] as $term) {
                $terms[] = ExplicitContractTerms::proposal($term, 'term_'.(++$termCounter));
            }
            $lines = preg_split('/\R+/u', $part->text) ?: [$part->text];
            foreach ($lines as $rawLine) {
                $line = trim($rawLine);
                if ($line === '') {
                    continue;
                }

                $quote = mb_substr($line, 0, 400, 'UTF-8');
                $clauseRef = $this->extractClauseRef($line);

                // 1. Окончание подачи заявок -> issue non_delivery_deadline, НИКОГДА в график поставки.
                if ($this->isBidSubmissionLine($line)) {
                    $issues[] = [
                        'reason' => 'non_delivery_deadline',
                        'fragment_id' => $part->id,
                        'note' => 'Срок окончания подачи заявок исключён из графика поставок и работ.',
                    ];

                    continue;
                }

                // 2. Сторона поставки (заказчик / подрядчик)
                $supplyTerm = $this->extractSupplySideTerm($line, $quote, $part, $clauseRef, $termCounter);
                if ($supplyTerm !== null) {
                    $termCounter++;
                    $terms[] = $supplyTerm;
                    $supplyId = is_string($supplyTerm['id'] ?? null) ? $supplyTerm['id'] : '';
                    if ($supplyId !== '') {
                        $review[] = [
                            'text' => $this->reviewTextForSupplyTerm($supplyTerm),
                            'ref_ids' => [$supplyId],
                        ];
                    }
                }

                // 3. Аванс / платёж
                $paymentTerm = $this->extractPaymentTerm($line, $quote, $part, $clauseRef, $termCounter);
                if ($paymentTerm !== null) {
                    $termCounter++;
                    $terms[] = $paymentTerm;
                    $paymentId = is_string($paymentTerm['id'] ?? null) ? $paymentTerm['id'] : '';
                    if ($paymentId !== '') {
                        $review[] = [
                            'text' => $this->reviewTextForPaymentTerm($paymentTerm),
                            'ref_ids' => [$paymentId],
                        ];
                    }
                }

                // 4. Приёмка / гарантия / место исполнения
                $extraTerms = $this->extractAdditionalTerms($line, $quote, $part, $clauseRef, $termCounter);
                foreach ($extraTerms as $extraTerm) {
                    $termCounter++;
                    $terms[] = $extraTerm;
                    $extraId = is_string($extraTerm['id'] ?? null) ? $extraTerm['id'] : '';
                    if ($extraId !== '') {
                        $review[] = [
                            'text' => $this->reviewTextForGenericTerm($extraTerm),
                            'ref_ids' => [$extraId],
                        ];
                    }
                }

                // 5. График поставок / работ (`schedule`, `section_role_id = 5`)
                $scheduleEntry = $this->extractScheduleEntry($line, $quote, $part, $scheduleCounter);
                if ($scheduleEntry !== null) {
                    $scheduleCounter++;
                    $schedule[] = $scheduleEntry;
                    if (($scheduleEntry['date_precision'] ?? null) === 'relative' && ($scheduleEntry['depends_on_event'] ?? null) !== null) {
                        $issues[] = [
                            'reason' => 'relative_term_without_anchor',
                            'fragment_id' => $part->id,
                            'note' => 'Для календарной даты отсутствует дата события отсчёта.',
                        ];
                    }
                    $schedId = is_string($scheduleEntry['id'] ?? null) ? $scheduleEntry['id'] : '';
                    if ($schedId !== '') {
                        $review[] = [
                            'text' => $this->reviewTextForSchedule($scheduleEntry),
                            'ref_ids' => [$schedId],
                        ];
                    }
                }
            }
        }

        if ((count($terms) > 64 || count($schedule) > 64) && ($manifest->parts[0]->sourceAddress ?? null) !== null) {
            throw new \OverflowException('Contract region exceeds the proposal schema limit.');
        }

        $terms = array_slice($terms, 0, 64);
        $schedule = array_slice($schedule, 0, 64);

        // Обнаружение конфликтующих сроков одного этапа без замещения.
        [$schedule, $conflictIssues] = $this->markScheduleConflicts($schedule);
        foreach ($conflictIssues as $ci) {
            $issues[] = $ci;
        }

        if ($terms === [] && $schedule === [] && $issues === [] && $manifest->parts !== []) {
            $issues[] = [
                'reason' => 'no_requirement',
                'fragment_id' => $manifest->parts[0]->id,
                'note' => 'Условия договора и графика не обнаружены во фрагментах документа.',
            ];
        }

        $keptIds = [];
        foreach ($terms as $entry) {
            if (is_string($entry['id'] ?? null) && $entry['id'] !== '') {
                $keptIds[$entry['id']] = true;
            }
        }
        foreach ($schedule as $entry) {
            if (is_string($entry['id'] ?? null) && $entry['id'] !== '') {
                $keptIds[$entry['id']] = true;
            }
        }
        $review = array_values(array_filter(
            $review,
            static function (array $item) use ($keptIds): bool {
                foreach ($item['ref_ids'] as $refId) {
                    if (! isset($keptIds[$refId])) {
                        return false;
                    }
                }

                return true;
            },
        ));

        return [
            'schema' => ValidatedContractDraftProposal::SCHEMA_VERSION,
            'document_status' => $documentStatus,
            'terms' => $terms,
            'schedule' => $schedule,
            'review' => array_slice($review, 0, 32),
            'issues' => array_slice($this->deduplicateIssues($issues), 0, 32),
        ];
    }

    private function detectDocumentStatus(FragmentManifest $manifest): string
    {
        $combined = implode("\n", array_map(static fn (FragmentPart $p): string => $p->text, $manifest->parts));

        if (preg_match('/проект\s+(?:государственного\s+|муниципального\s+)?(?:контракта|договора)|черновик\s+договора/iu', $combined) === 1) {
            return 'draft';
        }
        if (preg_match('/типовая\s+форма\s+(?:контракта|договора)|шаблон\s+договора/iu', $combined) === 1) {
            return 'template';
        }
        if (preg_match('/подписан\s+сторонами|заключ[её]нный\s+(?:контракт|договор)/iu', $combined) === 1) {
            return 'signed';
        }

        return 'draft';
    }

    private function extractClauseRef(string $line): ?string
    {
        if (preg_match('/(?:^|\s)(?:п\.?\s*|пункт\s+)(\d+(?:\.\d+)*)/iu', $line, $m) === 1) {
            return 'п. '.$m[1];
        }

        return null;
    }

    private function isBidSubmissionLine(string $line): bool
    {
        return preg_match('/окончани[ея]\s+подачи\s+заявок|срок\s+подачи\s+заявок|дата\s+окончания\s+срока\s+подачи\s+заявок/iu', $line) === 1;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractSupplySideTerm(string $line, string $quote, FragmentPart $part, ?string $clauseRef, int $counter): ?array
    {
        $isCustomerSupply = preg_match('/(?:оборудование|шкаф[а-яё]*|материал[а-яё]*|труб[а-яё]*|товар[а-яё]*)\s+(?:переда[её]т|поставляет|предоставляет)\s+заказчик|поставка\s+заказчика|силами\s+заказчика/iu', $line) === 1;
        $isContractorSupply = preg_match('/(?:оборудование|шкаф[а-яё]*|материал[а-яё]*|труб[а-яё]*|товар[а-яё]*)\s+(?:переда[её]т|поставляет|предоставляет)\s+(?:подрядчик|поставщик|исполнитель)|поставка\s+(?:подрядчика|поставщика)/iu', $line) === 1;

        if (! $isCustomerSupply && ! $isContractorSupply) {
            return null;
        }

        $isConditional = $this->isConditionalLine($line);
        $condition = $this->extractConditionText($line);

        return [
            'id' => 'term_'.($counter + 1),
            'clause_ref' => $clauseRef,
            'category' => 'supply_side',
            'obligated_party' => $isCustomerSupply ? 'customer' : 'contractor',
            'action' => $isCustomerSupply ? 'Передача оборудования/материалов заказчиком' : 'Поставка оборудования/материалов подрядчиком',
            'recipient' => $isCustomerSupply ? 'подрядчик' : 'заказчик',
            'condition' => $condition,
            'is_conditional' => $isConditional,
            'exception' => null,
            'trigger_event' => null,
            'duration_value' => null,
            'calendar_kind' => 'unspecified',
            'payment_percent' => null,
            'payment_amount' => null,
            'payment_base' => 'unspecified',
            'acceptance_document' => null,
            'location' => null,
            'item_ref' => null,
            'polarity' => $isConditional ? 'conditional' : 'affirmed',
            'provenance_tier' => 'text',
            'null_reason' => null,
            'evidence' => [
                ['fragment_id' => $part->id, 'quote' => $quote],
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractPaymentTerm(string $line, string $quote, FragmentPart $part, ?string $clauseRef, int $counter): ?array
    {
        if (preg_match('/аванс[^\d]{0,30}(\d+(?:[.,]\d+)?)\s*%/iu', $line, $m) !== 1) {
            return null;
        }

        $percent = str_replace(',', '.', $m[1]);
        $paymentBase = 'unspecified';
        if (preg_match('/от\s+(?:стоимости\s+|цены\s+)?этапа\s*\d*/iu', $line) === 1) {
            $paymentBase = 'stage';
        } elseif (preg_match('/от\s+(?:общей\s+)?цены\s+(?:контракта|договора)/iu', $line) === 1) {
            $paymentBase = 'contract_total';
        } elseif (preg_match('/от\s+(?:стоимости\s+)?позиции/iu', $line) === 1) {
            $paymentBase = 'item';
        }

        $isConditional = $this->isConditionalLine($line);
        $condition = $this->extractConditionText($line);

        return [
            'id' => 'term_'.($counter + 1),
            'clause_ref' => $clauseRef,
            'category' => 'payment',
            'obligated_party' => 'customer',
            'action' => "Выплата аванса {$percent}%",
            'recipient' => 'подрядчик',
            'condition' => $condition,
            'is_conditional' => $isConditional,
            'exception' => null,
            'trigger_event' => null,
            'duration_value' => null,
            'calendar_kind' => 'unspecified',
            'payment_percent' => $percent,
            'payment_amount' => null,
            'payment_base' => $paymentBase,
            'acceptance_document' => null,
            'location' => null,
            'item_ref' => null,
            'polarity' => $isConditional ? 'conditional' : 'affirmed',
            'provenance_tier' => 'text',
            'null_reason' => null,
            'evidence' => [
                ['fragment_id' => $part->id, 'quote' => $quote],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function extractAdditionalTerms(string $line, string $quote, FragmentPart $part, ?string $clauseRef, int $counter): array
    {
        $result = [];
        $isConditional = $this->isConditionalLine($line);
        $condition = $this->extractConditionText($line);

        // Самостоятельные условия без даты отсчёта. Не приписываем сроку
        // календарную дату, а фиксированной сумме — процент или базу расчёта.
        $clause = preg_split('/[.;]\h+(?=\p{Lu})/u', $line, 2)[0] ?? $line;
        if (preg_match('/^срок\h+(?:поставки|выполнения\h+работ|монтажа|оказания\h+услуг)\h*[:—–-]\h*([1-9]\d{0,3})\h*(календарн\p{L}+|рабоч\p{L}+)?\h*(?:день|дня|дней)\h*[.;]?$/iuD', $clause, $m)
            && (int) $m[1] <= 3650) {
            $calendar = mb_strtolower($m[2] ?? '');
            $result[] = [
                'id' => 'term_'.(++$counter), 'clause_ref' => $clauseRef,
                'category' => 'term', 'obligated_party' => 'unknown', 'action' => $clause,
                'is_conditional' => false, 'duration_value' => (int) $m[1],
                'calendar_kind' => match (true) {
                    str_starts_with($calendar, 'рабоч') => 'working_days',
                    str_starts_with($calendar, 'календарн') => 'calendar_days',
                    default => 'unspecified',
                },
                'polarity' => 'affirmed', 'provenance_tier' => 'text', 'null_reason' => null,
                'evidence' => [['fragment_id' => $part->id, 'quote' => $quote]],
            ];
        }
        if (preg_match('/^(?:штраф|неустойка)(?:\h+за\h+[\p{L}\h-]{1,100})?\h*[:—–-]\h*((?:0|[1-9]\d{0,11})(?:[,.]\d{1,2})?)\h*(?:руб(?:ль|ля|лей)?|₽)\h*[.;]?$/iuD', $line, $m)) {
            $result[] = [
                'id' => 'term_'.(++$counter), 'clause_ref' => $clauseRef,
                'category' => 'liability', 'obligated_party' => 'unknown', 'action' => $line,
                'is_conditional' => false, 'payment_amount' => str_replace(',', '.', $m[1]),
                'polarity' => 'affirmed', 'provenance_tier' => 'text', 'null_reason' => null,
                'evidence' => [['fragment_id' => $part->id, 'quote' => $quote]],
            ];
        }

        if (preg_match('/при[её]мк[аи]\s+.*?(КС-2|УПД|акт[а-яё\s]{0,40}при[её]м[а-яё-]*)/iu', $line, $m) === 1) {
            $counter++;
            $result[] = [
                'id' => 'term_'.$counter,
                'clause_ref' => $clauseRef,
                'category' => 'acceptance',
                'obligated_party' => 'customer',
                'action' => 'Приёмка результатов исполнения',
                'recipient' => 'подрядчик',
                'condition' => $condition,
                'is_conditional' => $isConditional,
                'exception' => null,
                'trigger_event' => null,
                'duration_value' => null,
                'calendar_kind' => 'unspecified',
                'payment_percent' => null,
                'payment_amount' => null,
                'payment_base' => 'unspecified',
                'acceptance_document' => trim($m[1]),
                'location' => null,
                'item_ref' => null,
                'polarity' => $isConditional ? 'conditional' : 'affirmed',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    ['fragment_id' => $part->id, 'quote' => $quote],
                ],
            ];
        }

        if (preg_match('/гарантийн[а-яё]+\s+срок[^\d]{0,20}(\d+)\s*(мес[а-яё.]*|год[а-яё]*|лет)/iu', $line, $m) === 1) {
            $counter++;
            $value = (int) $m[1];
            $unit = mb_strtolower($m[2], 'UTF-8');
            $months = str_starts_with($unit, 'г') || str_starts_with($unit, 'л') ? $value * 12 : $value;
            $result[] = [
                'id' => 'term_'.$counter,
                'clause_ref' => $clauseRef,
                'category' => 'warranty',
                'obligated_party' => 'contractor',
                'action' => "Гарантийный срок {$months} мес.",
                'recipient' => 'заказчик',
                'condition' => $condition,
                'is_conditional' => $isConditional,
                'exception' => null,
                'trigger_event' => null,
                'duration_value' => $months,
                'calendar_kind' => 'months',
                'payment_percent' => null,
                'payment_amount' => null,
                'payment_base' => 'unspecified',
                'acceptance_document' => null,
                'location' => null,
                'item_ref' => null,
                'polarity' => $isConditional ? 'conditional' : 'affirmed',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    ['fragment_id' => $part->id, 'quote' => $quote],
                ],
            ];
        }

        if (preg_match('/место\s+(?:поставки|выполнения\s+работ|исполнения)\s*[:—–-]\s*([^.;]+)/iu', $line, $m) === 1) {
            $counter++;
            $result[] = [
                'id' => 'term_'.$counter,
                'clause_ref' => $clauseRef,
                'category' => 'location',
                'obligated_party' => 'contractor',
                'action' => 'Место исполнения обязательств',
                'recipient' => 'заказчик',
                'condition' => $condition,
                'is_conditional' => $isConditional,
                'exception' => null,
                'trigger_event' => null,
                'duration_value' => null,
                'calendar_kind' => 'unspecified',
                'payment_percent' => null,
                'payment_amount' => null,
                'payment_base' => 'unspecified',
                'acceptance_document' => null,
                'location' => mb_substr(trim($m[1]), 0, 240, 'UTF-8'),
                'item_ref' => null,
                'polarity' => $isConditional ? 'conditional' : 'affirmed',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    ['fragment_id' => $part->id, 'quote' => $quote],
                ],
            ];
        }

        // Условное обязательство по заявке без попадания в категории выше
        if ($result === [] && $isConditional && preg_match('/поставк|монтаж|выполн|пусконалад|передач|оплат|работ|услуг/iu', $line) === 1
            && preg_match('/(?:переда[её]т|поставляет|предоставляет)\s+(?:заказчик|подрядчик)|аванс/iu', $line) !== 1) {
            $counter++;
            $result[] = [
                'id' => 'term_'.$counter,
                'clause_ref' => $clauseRef,
                'category' => 'obligation',
                'obligated_party' => preg_match('/заказчик/iu', $line) === 1 ? 'customer' : (preg_match('/подрядчик|поставщик|исполнитель/iu', $line) === 1 ? 'contractor' : 'unknown'),
                'action' => mb_substr($line, 0, 200, 'UTF-8'),
                'recipient' => null,
                'condition' => $condition,
                'is_conditional' => true,
                'exception' => null,
                'trigger_event' => null,
                'duration_value' => null,
                'calendar_kind' => 'unspecified',
                'payment_percent' => null,
                'payment_amount' => null,
                'payment_base' => 'unspecified',
                'acceptance_document' => null,
                'location' => null,
                'item_ref' => null,
                'polarity' => 'conditional',
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    ['fragment_id' => $part->id, 'quote' => $quote],
                ],
            ];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function extractScheduleEntry(string $line, string $quote, FragmentPart $part, int $counter): ?array
    {
        $hasStageOrScheduleCue = preg_match('/этап\s*\d+|график|поставк[аи]\s+в\s+|монтаж\s+в\s+течение|срок\s+(?:поставки|выполнения\s+работ|монтажа)/iu', $line) === 1;
        if (! $hasStageOrScheduleCue) {
            return null;
        }

        $stageNumber = null;
        if (preg_match('/этап[а-яё]*\s*(\d+)/iu', $line, $sm) === 1) {
            $stageNumber = $sm[1];
        }
        $stageKey = $stageNumber !== null ? 'stage_'.$stageNumber : 'stage_'.($counter + 1);
        $stageLabel = $stageNumber !== null ? 'Этап '.$stageNumber : 'Срок исполнения';

        $dateRole = match (true) {
            preg_match('/монтаж/iu', $line) === 1 => 'installation',
            preg_match('/поставк/iu', $line) === 1 => 'delivery',
            preg_match('/завершен|окончани[ея]\s+работ/iu', $line) === 1 => 'completion',
            preg_match('/при[её]мк/iu', $line) === 1 => 'acceptance',
            default => 'stage_milestone',
        };

        // Относительный срок от события (например: «в течение 7 рабочих дней после передачи»)
        if (preg_match('/в\s+течение\s+(\d+)\s*(рабочих|календарных)?\s*дн[еяй]+\s*(?:после|с\s+момента|от)\s+([^.;,]+)/iu', $line, $rm) === 1) {
            $days = max(1, (int) $rm[1]);
            $kindWord = mb_strtolower($rm[2], 'UTF-8');
            $calendarKind = str_starts_with($kindWord, 'рабоч') ? 'working_days' : ($kindWord !== '' ? 'calendar_days' : 'unspecified');
            $triggerEvent = trim($rm[3]);

            return [
                'id' => 'sched_'.($counter + 1),
                'stage_key' => $stageKey,
                'stage_label' => $stageLabel,
                'depends_on_event' => $triggerEvent,
                'start_date' => null,
                'end_date' => null,
                'date_precision' => 'relative',
                'duration_value' => $days,
                'calendar_kind' => $calendarKind,
                'date_role' => $dateRole,
                'item_ref' => null,
                'conflict_with_ids' => [],
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    ['fragment_id' => $part->id, 'quote' => $quote],
                ],
            ];
        }

        // Конкретная календарная дата ДД.ММ.ГГГГ
        if (preg_match('/(\d{2})\.(\d{2})\.(\d{4})/u', $line, $dm) === 1) {
            $isoDate = "{$dm[3]}-{$dm[2]}-{$dm[1]}";

            return [
                'id' => 'sched_'.($counter + 1),
                'stage_key' => $stageKey,
                'stage_label' => $stageLabel,
                'depends_on_event' => null,
                'start_date' => null,
                'end_date' => $isoDate,
                'date_precision' => 'day',
                'duration_value' => null,
                'calendar_kind' => 'unspecified',
                'date_role' => $dateRole,
                'item_ref' => null,
                'conflict_with_ids' => [],
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    ['fragment_id' => $part->id, 'quote' => $quote],
                ],
            ];
        }

        // Месяц (например: «Поставка в мае, этап 2» или «в мае 2027»)
        $monthInfo = $this->extractRussianMonth($line);
        if ($monthInfo !== null) {
            return [
                'id' => 'sched_'.($counter + 1),
                'stage_key' => $stageKey,
                'stage_label' => $stageLabel,
                'depends_on_event' => null,
                'start_date' => $monthInfo,
                'end_date' => $monthInfo,
                'date_precision' => 'month',
                'duration_value' => null,
                'calendar_kind' => 'months',
                'date_role' => $dateRole,
                'item_ref' => null,
                'conflict_with_ids' => [],
                'provenance_tier' => 'text',
                'null_reason' => null,
                'evidence' => [
                    ['fragment_id' => $part->id, 'quote' => $quote],
                ],
            ];
        }

        return null;
    }

    private function extractRussianMonth(string $line): ?string
    {
        $year = null;
        if (preg_match('/\b(20\d{2})\b/u', $line, $ym) === 1) {
            $year = $ym[1];
        }

        $lower = mb_strtolower($line, 'UTF-8');
        foreach (self::RUSSIAN_MONTHS as $stem => $mm) {
            $pattern = $stem === 'ма'
                ? '/(?:^|[^\p{L}])(?:в\s+)?ма[ейя](?:[^\p{L}]|$)/u'
                : '/(?:^|[^\p{L}])(?:в\s+)?'.$stem.'[а-яё]*(?:[^\p{L}]|$)/u';
            if (preg_match($pattern, $lower) === 1) {
                return $year !== null ? "{$year}-{$mm}" : "month-{$mm}";
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $schedule
     * @return array{0: list<array<string, mixed>>, 1: list<array{reason: string, fragment_id: string, note: string}>}
     */
    private function markScheduleConflicts(array $schedule): array
    {
        /** @var array<string, list<int>> $groups */
        $groups = [];
        foreach ($schedule as $index => $entry) {
            $stageKey = is_string($entry['stage_key'] ?? null) ? $entry['stage_key'] : '';
            $dateRole = is_string($entry['date_role'] ?? null) ? $entry['date_role'] : '';
            $key = $stageKey.'|'.$dateRole;
            $groups[$key][] = $index;
        }

        $issues = [];
        foreach ($groups as $indices) {
            if (count($indices) < 2) {
                continue;
            }
            $signatures = [];
            foreach ($indices as $i) {
                $e = $schedule[$i] ?? [];
                $startStr = is_string($e['start_date'] ?? null) ? $e['start_date'] : '';
                $endStr = is_string($e['end_date'] ?? null) ? $e['end_date'] : '';
                $durStr = is_int($e['duration_value'] ?? null) ? (string) $e['duration_value'] : '';
                $calStr = is_string($e['calendar_kind'] ?? null) ? $e['calendar_kind'] : '';
                $signatures[] = $startStr.'|'.$endStr.'|'.$durStr.'|'.$calStr;
            }
            if (count(array_unique($signatures)) <= 1) {
                continue;
            }

            $allIds = array_map(static fn (int $i): string => is_string($schedule[$i]['id'] ?? null) ? $schedule[$i]['id'] : '', $indices);
            foreach ($indices as $i) {
                $selfId = is_string($schedule[$i]['id'] ?? null) ? $schedule[$i]['id'] : '';
                $row = $schedule[$i] ?? [];
                $row['null_reason'] = 'conflict';
                $row['conflict_with_ids'] = array_slice(array_values(array_filter(
                    $allIds,
                    static fn (string $id): bool => $id !== $selfId,
                )), 0, 8);
                $schedule[$i] = $row;
                $evidence = is_array($row['evidence'] ?? null) ? $row['evidence'] : [];
                $firstFrag = is_array($evidence[0] ?? null) && is_string($evidence[0]['fragment_id'] ?? null)
                    ? $evidence[0]['fragment_id']
                    : '';
                if ($firstFrag !== '') {
                    $issues[] = [
                        'reason' => 'conflicting_dates',
                        'fragment_id' => $firstFrag,
                        'note' => 'Два различных срока без подтверждённого замещения требуют уточнения.',
                    ];
                }
            }
        }

        return [$schedule, $issues];
    }

    private function isConditionalLine(string $line): bool
    {
        return preg_match('/если\s+предусмотрено\s+заявк|при\s+наличии\s+заявк|по\s+отдельной\s+заявк|в\s+случае\s+направления\s+заявк/iu', $line) === 1;
    }

    private function extractConditionText(string $line): ?string
    {
        if (preg_match('/(если\s+предусмотрено\s+заявк[а-яё]*|при\s+наличии\s+заявк[а-яё]*|по\s+отдельной\s+заявк[а-яё]*|в\s+случае\s+направления\s+заявк[а-яё]*)/iu', $line, $m) === 1) {
            return trim($m[1]);
        }

        return null;
    }

    /** @param array<string, mixed> $term */
    private function reviewTextForSupplyTerm(array $term): string
    {
        $prefix = ($term['is_conditional'] ?? false) === true ? 'Условно: ' : '';

        return ($term['obligated_party'] ?? null) === 'customer'
            ? "{$prefix}Оборудование передаёт заказчик (по проекту договора)."
            : "{$prefix}Поставка выполняется подрядчиком (по проекту договора).";
    }

    /** @param array<string, mixed> $term */
    private function reviewTextForPaymentTerm(array $term): string
    {
        $percent = is_string($term['payment_percent'] ?? null) ? $term['payment_percent'] : '';
        $base = match ($term['payment_base'] ?? 'unspecified') {
            'stage' => 'от этапа',
            'contract_total' => 'от цены контракта',
            'item' => 'от позиции',
            default => 'база не указана',
        };

        return "Аванс {$percent}% ({$base}, по проекту договора).";
    }

    /** @param array<string, mixed> $term */
    private function reviewTextForGenericTerm(array $term): string
    {
        $action = is_string($term['action'] ?? null) ? $term['action'] : 'Условие проекта договора';

        return mb_substr($action, 0, 380, 'UTF-8');
    }

    /** @param array<string, mixed> $entry */
    private function reviewTextForSchedule(array $entry): string
    {
        $stage = is_string($entry['stage_label'] ?? null) ? $entry['stage_label'] : 'Этап';
        if (($entry['date_precision'] ?? null) === 'relative') {
            $days = is_int($entry['duration_value'] ?? null) ? (string) $entry['duration_value'] : '';
            $cal = ($entry['calendar_kind'] ?? null) === 'working_days' ? 'рабочих дней' : 'календарных дней';
            $dep = is_string($entry['depends_on_event'] ?? null) ? $entry['depends_on_event'] : 'события';

            return "{$stage}: в течение {$days} {$cal} после {$dep} (календарная дата не вычисляется).";
        }
        $date = is_string($entry['end_date'] ?? null)
            ? $entry['end_date']
            : (is_string($entry['start_date'] ?? null) ? $entry['start_date'] : 'срок не указан');
        $dateRole = is_string($entry['date_role'] ?? null) ? $entry['date_role'] : 'other';

        return "{$stage}: {$date} ({$dateRole}).";
    }

    /**
     * @param  list<array{reason: string, fragment_id: string, note: ?string}>  $issues
     * @return list<array{reason: string, fragment_id: string, note: ?string}>
     */
    private function deduplicateIssues(array $issues): array
    {
        $seen = [];
        $unique = [];
        foreach ($issues as $issue) {
            $key = $issue['reason'].'|'.$issue['fragment_id'].'|'.($issue['note'] ?? '');
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $unique[] = $issue;
        }

        return $unique;
    }
}
