<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Diff;

use Illuminate\Support\HtmlString;

/**
 * Безопасный read-only HTML-презентер результата `PackageDiffService` для `modalContent()` (05.4, I9).
 *
 * Все пользовательские, документные и сметные строки СТРОГО экранируются через `e()`.
 * Вывод уважает `PackageDiffCapabilities`: при отсутствии прав не выводит скрытых документов,
 * извлечённых позиций и сметных сумм.
 */
final readonly class PackageDiffPresenter
{
    public function toHtml(PackageDiffResult $diff): HtmlString
    {
        if ($diff->historyStatus === PackageHistoryStatus::NoPreviousRevision) {
            return new HtmlString(sprintf('<p>%s</p>', e($diff->historyNotice ?? PackageDiffService::NOTICE_NO_PREVIOUS_REVISION)));
        }

        $sections = [];
        $sections[] = $this->renderCardChangesSection($diff);

        if ($diff->capabilities->hasAnyPackageAccess()) {
            $sections[] = $this->renderPackageSection($diff);
        }

        return new HtmlString(implode('', $sections));
    }

    private function renderCardChangesSection(PackageDiffResult $diff): string
    {
        if ($diff->cardChanges === []) {
            return '<section><h4>Карточка закупки</h4><p>Изменений нет.</p></section>';
        }

        $items = [];
        foreach ($diff->cardChanges as $change) {
            $items[] = sprintf(
                '<li><strong>%s</strong>: %s → %s</li>',
                e($change['label']),
                e($this->displayValue($change['old'])),
                e($this->displayValue($change['new'])),
            );
        }

        return sprintf(
            '<section><h4>Карточка закупки</h4><ul>%s</ul></section>',
            implode('', $items),
        );
    }

    private function renderPackageSection(PackageDiffResult $diff): string
    {
        if ($diff->historyStatus !== PackageHistoryStatus::Available) {
            $notice = $diff->historyNotice ?? PackageDiffService::NOTICE_HISTORY_NOT_RECORDED;

            return sprintf(
                '<section><h4>Состав пакета</h4><p>%s</p></section>',
                e($notice),
            );
        }

        $parts = ['<section><h4>Состав пакета</h4>'];

        if ($diff->capabilities->canViewDocuments) {
            $parts[] = $this->renderDocumentChanges($diff);
        }

        if ($diff->capabilities->canViewEstimates && $diff->estimateChanges !== []) {
            $parts[] = $this->renderEstimateChanges($diff->estimateChanges);
        }

        if (($diff->capabilities->canViewAnalyses || $diff->capabilities->canViewEstimates) && $diff->itemChanges !== []) {
            $parts[] = $this->renderItemChanges('Изменения позиций', $diff->itemChanges);
        }

        if (($diff->capabilities->canViewAnalyses || $diff->capabilities->canViewEstimates) && $diff->operatorCorrections !== []) {
            $parts[] = $this->renderItemChanges('Корректировки разметки (без изменения исходников)', $diff->operatorCorrections);
        }

        $parts[] = '</section>';

        return implode('', $parts);
    }

    private function renderDocumentChanges(PackageDiffResult $diff): string
    {
        if ($diff->documentChanges === []) {
            return '<p>Изменений состава и байтов документов нет.</p>';
        }

        $rows = [];
        foreach ($diff->documentChanges as $docChange) {
            $title = $docChange->title !== null && $docChange->title !== ''
                ? $docChange->title
                : 'Документ #'.$docChange->documentId;

            $details = [];
            if ($docChange->oldContentHash !== null && $docChange->newContentHash !== null && $docChange->oldContentHash !== $docChange->newContentHash) {
                $details[] = sprintf(
                    'хеш %s → %s',
                    substr($docChange->oldContentHash, 0, 8),
                    substr($docChange->newContentHash, 0, 8),
                );
            }
            if ($docChange->note !== null && $docChange->note !== '') {
                $details[] = $docChange->note;
            }

            $suffix = $details !== [] ? ' ('.implode('; ', $details).')' : '';

            $rows[] = sprintf(
                '<li><strong>%s</strong>: %s%s</li>',
                e($docChange->kind->label()),
                e($title),
                e($suffix),
            );
        }

        return sprintf('<h5>Документы</h5><ul>%s</ul>', implode('', $rows));
    }

    /**
     * @param  list<PackageEstimateChange>  $estimateChanges
     */
    private function renderEstimateChanges(array $estimateChanges): string
    {
        $rows = [];
        foreach ($estimateChanges as $change) {
            $labelParts = [];
            if ($change->estimateNumber !== null && $change->estimateNumber !== '') {
                $labelParts[] = 'Смета '.$change->estimateNumber;
            } else {
                $labelParts[] = 'Смета документа #'.$change->documentId;
            }
            if ($change->documentTitle !== null && $change->documentTitle !== '') {
                $labelParts[] = $change->documentTitle;
            }

            $oldText = $change->oldAmount !== null ? $change->oldAmount.' '.$change->currency : '—';
            $newText = $change->newAmount !== null ? $change->newAmount.' '.$change->currency : '—';
            $deltaText = $change->deltaAmount !== null ? ' (Δ '.$change->deltaAmount.' '.$change->currency.')' : '';

            $rows[] = sprintf(
                '<li><strong>%s</strong>: %s → %s%s</li>',
                e(implode(' · ', $labelParts)),
                e($oldText),
                e($newText),
                e($deltaText),
            );
        }

        return sprintf('<h5>Сметные суммы</h5><ul>%s</ul>', implode('', $rows));
    }

    /**
     * @param  list<PackageItemChange>  $itemChanges
     */
    private function renderItemChanges(string $heading, array $itemChanges): string
    {
        $rows = [];
        foreach ($itemChanges as $change) {
            $details = [];
            if ($change->oldActor !== $change->newActor && ($change->oldActor !== null || $change->newActor !== null)) {
                $details[] = sprintf('сторона: %s → %s', $change->oldActor ?? '—', $change->newActor ?? '—');
            }
            if ($change->oldUnit !== $change->newUnit && ($change->oldUnit !== null || $change->newUnit !== null)) {
                $details[] = sprintf('ед.: %s → %s', $change->oldUnit ?? '—', $change->newUnit ?? '—');
            }
            if ($change->oldQuantity !== $change->newQuantity && ($change->oldQuantity !== null || $change->newQuantity !== null)) {
                $qtyDetail = sprintf('кол-во: %s → %s', $change->oldQuantity ?? '—', $change->newQuantity ?? '—');
                if ($change->quantityDelta !== null) {
                    $qtyDetail .= ' (Δ '.$change->quantityDelta.')';
                }
                $details[] = $qtyDetail;
            }
            if ($change->splitTargetRefs !== []) {
                $details[] = 'связи: '.implode(', ', $change->splitTargetRefs);
            }
            if ($change->previousDecisionStatus !== null) {
                $details[] = 'прежнее решение: '.$change->previousDecisionStatus;
            }
            if ($change->reviewReason !== null) {
                $details[] = 'причина: '.$change->reviewReason;
            }

            $suffix = $details !== [] ? ' — '.implode('; ', $details) : '';

            $rows[] = sprintf(
                '<li><strong>%s</strong>: %s%s</li>',
                e($change->kind->label()),
                e($change->name),
                e($suffix),
            );
        }

        return sprintf('<h5>%s</h5><ul>%s</ul>', e($heading), implode('', $rows));
    }

    private function displayValue(mixed $value): string
    {
        if (is_array($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? 'да' : 'нет',
            default => '—',
        };
    }
}
