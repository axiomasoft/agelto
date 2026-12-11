<?php

declare(strict_types=1);

namespace App\Enums\Platforms\Eis;

use App\Contracts\Procurement\Errors\ClassifiedFailure;
use App\Enums\Procurement\Errors\FailureNode;
use App\Enums\Procurement\Errors\FailureRecovery;
use App\Enums\Procurement\Platform\AssessmentReason;

/**
 * Причина, по которой XML-ответ ЕИС (печатная форма извещения или RSS-лента) не разобран.
 *
 * Разделяет сбой источника (обрезанный или не-XML ответ), чужой документ и реальное
 * изменение схемы: только последнее должно считаться нарушением контракта адаптера.
 */
enum EisXmlParseFailure: string implements ClassifiedFailure
{
    /** Тело пустое или не начинается с разметки (HTML-заглушка без тегов, текст ошибки). */
    case NotXml = 'not_xml';

    /** Разметка не является корректным XML: обрыв передачи, битая кодировка. */
    case Malformed = 'malformed';

    /** Корректный XML без ожидаемых узлов (`purchaseNumber`, `/rss/channel`). */
    case UnexpectedSchema = 'unexpected_schema';

    /** Корректный документ другой закупки (редирект или ошибка кэша источника). */
    case IdentityMismatch = 'identity_mismatch';

    public function node(): FailureNode
    {
        return FailureNode::Crawl;
    }

    public function recovery(): FailureRecovery
    {
        return match ($this) {
            self::NotXml, self::Malformed => FailureRecovery::Retry,
            self::UnexpectedSchema => FailureRecovery::Escalate,
            self::IdentityMismatch => FailureRecovery::Permanent,
        };
    }

    public function assessmentReason(): AssessmentReason
    {
        return match ($this) {
            self::NotXml, self::Malformed => AssessmentReason::InvalidResponse,
            self::UnexpectedSchema => AssessmentReason::SchemaMismatch,
            self::IdentityMismatch => AssessmentReason::IdentityMismatch,
        };
    }
}
