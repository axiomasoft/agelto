<?php

declare(strict_types=1);

namespace App\Dto\Procurement\Details;

use App\Enums\Procurement\BidStatus;

/**
 * Итоги вкладки `supplier-results` карточки закупки ЕИС (`SupplierResultsParser::parse()`):
 * протокол, построчные заявки участников и итог (победитель + цена). Пустая вкладка
 * (незавершённая закупка) → все поля `null`/`[]`, `SupplierResultsProcessor` делает no-op.
 */
final readonly class SupplierResultsData
{
    /** @var list<AwardData> */
    public array $awards;

    /**
     * @param  list<BidData>  $bids
     * @param  list<AwardData>  $awards
     */
    public function __construct(
        public ?ProtocolData $protocol,
        public array $bids,
        public ?AwardData $award,
        array $awards = [],
    ) {
        $this->awards = $awards !== []
            ? $awards
            : ($award !== null ? [$award] : []);
    }

    /**
     * Проверяет наличие неоднозначности (более одного победителя внутри ОДНОГО лота).
     * Разные победители на разных явных лотах не являются неоднозначностью.
     */
    public function hasMultipleWinners(): bool
    {
        $winnersByLot = [];

        foreach ($this->bids as $bid) {
            if ($bid->status !== BidStatus::Winner) {
                continue;
            }
            $lotKey = self::lotScopeKey($bid->lotGuid, $bid->lotNumber);
            $winnersByLot[$lotKey] = ($winnersByLot[$lotKey] ?? 0) + 1;
            if ($winnersByLot[$lotKey] > 1) {
                return true;
            }
        }

        return false;
    }

    public static function lotScopeKey(?string $lotGuid, ?int $lotNumber): string
    {
        $normalizedGuid = $lotGuid !== null ? trim($lotGuid) : '';
        if ($normalizedGuid !== '') {
            return 'guid:'.$normalizedGuid;
        }
        if ($lotNumber !== null) {
            return 'num:'.$lotNumber;
        }

        return 'default';
    }
}
