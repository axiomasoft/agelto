<?php

declare(strict_types=1);

namespace App\Enums\Organization;

/**
 * Роль организации в закупке (OCDS parties-подход): одна организация может
 * встречаться в разных ролях в разных закупках, поэтому роль хранится в pivot
 * `prc_procurement_parties`, а не отдельными FK-колонками на каждую роль.
 */
enum ProcurementPartyRole: string
{
    case Customer = 'customer';
    case Placer = 'placer';
    case AuthorizedBody = 'authorized_body';
    case AuthorizedInstitution = 'authorized_institution';
    case SpecializedOrganization = 'specialized_organization';
    case PlatformOperator = 'platform_operator';
    case Winner = 'winner';
    case Participant = 'participant';
    case Guarantor = 'guarantor';

    public function label(): string
    {
        return match ($this) {
            self::Customer => 'Заказчик',
            self::Placer => 'Размещающая организация',
            self::AuthorizedBody => 'Уполномоченный орган',
            self::AuthorizedInstitution => 'Уполномоченное учреждение',
            self::SpecializedOrganization => 'Специализированная организация',
            self::PlatformOperator => 'Оператор электронной площадки',
            self::Winner => 'Победитель',
            self::Participant => 'Участник',
            self::Guarantor => 'Гарант',
        };
    }
}
