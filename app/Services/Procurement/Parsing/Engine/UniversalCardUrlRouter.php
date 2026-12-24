<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Engine;

use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Parsing\Rules\CardRoutesRule;
use App\Enums\Procurement\Platform\CardTab;
use App\Services\Procurement\Platform\Contracts\CardUrlRouter;
use InvalidArgumentException;

/**
 * Универсальный маршрутизатор URL вкладок детальной карточки закупки.
 */
final class UniversalCardUrlRouter implements CardUrlRouter
{
    public function buildUrl(CardRoutesRule $routes, string $tab, string $baseUrl, string $regNumber): ?string
    {
        $template = match ($tab) {
            CardTab::CommonInfo->value, 'common_info' => $routes->commonInfoPath,
            CardTab::Documents->value => $routes->documentsPath,
            CardTab::EventJournal->value, 'event_journal', 'journal' => $routes->journalPath,
            CardTab::SupplierResults->value, 'supplier_results' => $routes->supplierResultsPath,
            'lot' => $routes->lotPath,
            default => null,
        };

        if ($template === null || trim($template) === '') {
            return null;
        }

        $baseSafe = new SafeUrl($baseUrl);
        $resolved = trim(str_replace('{regNumber}', rawurlencode($regNumber), $template));

        if (str_starts_with($resolved, 'https://')) {
            $candidate = $resolved;
            $result = $resolved;
        } elseif (str_starts_with($resolved, '/') && ! str_starts_with($resolved, '//')) {
            $candidate = $baseSafe->origin->value().$resolved;
            $result = rtrim($baseUrl, '/').$resolved;
        } else {
            throw new InvalidArgumentException('Card route URL must be https:// or a relative path starting with "/".');
        }

        $candidateSafe = new SafeUrl($candidate);
        if (! $candidateSafe->origin->equals($baseSafe->origin)) {
            throw new InvalidArgumentException('Card route URL origin mismatch.');
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    public function availableTabs(CardRoutesRule $routes): array
    {
        $tabs = [];

        if ($routes->commonInfoPath !== null) {
            $tabs[] = CardTab::CommonInfo->value;
        }
        if ($routes->documentsPath !== null) {
            $tabs[] = CardTab::Documents->value;
        }
        if ($routes->journalPath !== null) {
            $tabs[] = CardTab::EventJournal->value;
        }
        if ($routes->supplierResultsPath !== null) {
            $tabs[] = CardTab::SupplierResults->value;
        }
        if ($routes->lotPath !== null) {
            $tabs[] = 'lot';
        }

        return $tabs;
    }
}
