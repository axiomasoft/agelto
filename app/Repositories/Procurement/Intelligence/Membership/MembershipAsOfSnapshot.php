<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Membership;

use DateTimeImmutable;

/**
 * Снимок состава корневых документов пакета закупки на заданную дату `asOf` (05.4, D05).
 *
 * `historyAvailable === false` означает, что на дату `$asOf` журнал `H3-min`
 * (`intel_package_membership_events`) ещё не содержал событий по этой закупке —
 * вызывающий код обязан честно сообщить «состав пакета на эту дату не зафиксирован»,
 * а не интерпретировать отсутствие событий как пустой пакет с последующим «добавлено N документов».
 */
final readonly class MembershipAsOfSnapshot
{
    /**
     * @param  list<PackageDocumentMember>  $members
     */
    public function __construct(
        public int $procurementId,
        public DateTimeImmutable $asOf,
        public bool $historyAvailable,
        public ?DateTimeImmutable $firstEventAt,
        public array $members,
        public bool $intelUnavailable = false,
    ) {}

    /**
     * @return array<int, PackageDocumentMember>
     */
    public function membersByDocumentId(): array
    {
        $map = [];
        foreach ($this->members as $member) {
            $map[$member->documentId] = $member;
        }

        return $map;
    }

    /**
     * @return list<int>
     */
    public function documentIds(): array
    {
        $ids = [];
        foreach ($this->members as $member) {
            $ids[] = $member->documentId;
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    public function versionIds(): array
    {
        $ids = [];
        foreach ($this->members as $member) {
            if ($member->documentVersionId !== null) {
                $ids[$member->documentVersionId] = $member->documentVersionId;
            }
        }

        return array_values($ids);
    }
}
