<?php

declare(strict_types=1);

namespace App\Services\Procurement\Analyzers\TechSpec\Contract;

/**
 * Коды ошибок двухслойной валидации предложения `tech-spec-proposal/2` (S03, 02.2b).
 */
enum ProposalErrorCode: string
{
    case SchemaInvalid = 'schema_invalid';
    case UnknownFragment = 'unknown_fragment';
    case DanglingRef = 'dangling_ref';
    case IdCollision = 'id_collision';
    case InputChanged = 'input_changed';
    case UnsupportedKind = 'unsupported_kind';
    case UnsupportedValue = 'unsupported_value';
    case ActorConflict = 'actor_conflict';
    case BoundMismatch = 'bound_mismatch';
    case ScopeMismatch = 'scope_mismatch';
    case ReviewUnsupported = 'review_unsupported';
    case CoverageGap = 'coverage_gap';

    public function layer(): string
    {
        return match ($this) {
            self::SchemaInvalid => 'schema',
            self::UnknownFragment,
            self::DanglingRef,
            self::IdCollision,
            self::InputChanged => 'manifest',
            self::UnsupportedKind,
            self::UnsupportedValue,
            self::ActorConflict,
            self::BoundMismatch,
            self::ScopeMismatch,
            self::ReviewUnsupported,
            self::CoverageGap => 'semantic',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::SchemaInvalid => 'Нарушение JSON Schema предложения',
            self::UnknownFragment => 'Ссылка на неизвестный фрагмент манифеста',
            self::DanglingRef => 'Ссылка на несуществующее утверждение',
            self::IdCollision => 'Конфликт идентификаторов утверждений',
            self::InputChanged => 'Изменение содержимого представления после формирования манифеста',
            self::UnsupportedKind => 'Неподдерживаемый на фазе 02 вид значения (value_kind)',
            self::UnsupportedValue => 'Неподтверждённое значение или цитата в фрагменте',
            self::ActorConflict => 'Конфликт стороны поставки/выполнения с источником',
            self::BoundMismatch => 'Несоответствие границы или оператора сравнения источнику',
            self::ScopeMismatch => 'Несоответствие области действия утверждения',
            self::ReviewUnsupported => 'Фраза обзора не подтверждена ссылаемыми утверждениями',
            self::CoverageGap => 'Неполный охват документа или обрыв ответа',
        };
    }
}
