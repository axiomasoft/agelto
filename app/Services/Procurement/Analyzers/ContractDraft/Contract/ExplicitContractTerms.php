<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\ContractDraft\Contract;

use App\Services\Procurement\Analyzers\TechSpec\Input\FragmentManifest;

/**
 * Именованные стороны и рублёвая таблица без пересчёта валют, процентов и масштабов.
 * У каждой суммы два доказательства в порядке «значение, шапка».
 */
final class ExplicitContractTerms
{
    /**
     * @param  array<string,mixed>  $term
     * @return array<string,mixed>
     */
    public static function proposal(array $term, string $id): array
    {
        return [
            ...$term, 'id' => $id, 'obligated_party' => 'unknown',
            'polarity' => 'affirmed', 'is_conditional' => false, 'provenance_tier' => 'text', 'null_reason' => null,
        ];
    }

    /** @return array<string,list<array<string,mixed>>> */
    public static function read(FragmentManifest $manifest): array
    {
        $result = [];
        $header = null;
        $previous = null;
        foreach ($manifest->parts as $part) {
            $address = $part->sourceAddress;
            if ($address === null || $part->isContextOnly || ! preg_match('~^(page:\d+/block:)(\d+)$~D', $address, $location)) {
                $header = null;

                continue;
            }
            if ($previous !== $location[1].((int) $location[2] - 1)) {
                $header = null;
            }
            $previous = $address;
            $text = trim($part->text);
            if (preg_match('/^(?:условие|показатель|наименование)\t(?:сумма|размер),?\h*(?:руб\.?|₽)$/iuD', $text)) {
                $header = ['fragment_id' => $part->id, 'quote' => $text];

                continue;
            }
            $evidence = ['fragment_id' => $part->id, 'quote' => $text];
            if ($header !== null && preg_match('/^(цена\h+(?:договора|контракта)|обеспечение\h+исполнения(?:\h+(?:договора|контракта))?)\t((?:0|[1-9]\d{0,11})(?:[.,]\d{1,2})?)$/iuD', $text, $match)) {
                $result[$part->id][] = [
                    'category' => str_starts_with(mb_strtolower($match[1]), 'цена') ? 'amount' : 'security',
                    'action' => $match[1], 'payment_amount' => str_replace(',', '.', $match[2]),
                    'currency' => 'RUB', 'evidence' => [$evidence, $header],
                ];

                continue;
            }
            $header = null;
            if (str_contains($text, "\t")) {
                continue;
            }
            foreach (preg_split('/[.;]\h+/u', $text) ?: [] as $sentence) {
                if (preg_match('/^((?i:заказчик|подрядчик|исполнитель))\h*(?:[—–:]|\h-\h)\h*([\p{Lu}«][\p{L}0-9«»\h-]{1,119})[.;]?$/uD', $sentence, $party)) {
                    $result[$part->id][] = [
                        'category' => mb_strtolower($party[1]) === 'заказчик' ? 'customer' : 'contractor',
                        'action' => $party[1], 'party_name' => trim($party[2]),
                        'evidence' => [['fragment_id' => $part->id, 'quote' => $sentence]],
                    ];
                }
            }
        }

        return $result;
    }
}
