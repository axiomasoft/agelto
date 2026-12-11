<?php

declare(strict_types=1);

namespace App\Enums\Platforms\Eis;

use App\Enums\Procurement\Platform\AssessmentReason;

/**
 * Причина, по которой XML-ответ ЕИС (печатная форма извещения или RSS-лента) не разобран.
 *
 * Разделяет сбой источника (обрезанный или не-XML ответ), чужой документ и реальное
 * изменение схемы: только последнее должно считаться нарушением контракта адаптера.
 */
enum EisXmlParseFailure: string
{
    /** Тело пустое или не начинается с разметки (HTML-заглушка без тегов, текст ошибки). */
    case NotXml = 'not_xml';

    /** Разметка не является корректным XML: обрыв передачи, битая кодировка. */
    case Malformed = 'malformed';

    /** Корректный XML без ожидаемых узлов (`purchaseNumber`, `/rss/channel`). */
    case UnexpectedSchema = 'unexpected_schema';

    /** Корректный документ другой закупки (редирект или ошибка кэша источника). */
    case IdentityMismatch = 'identity_mismatch';

    public function assessmentReason(): AssessmentReason
    {
        return match ($this) {
            self::NotXml, self::Malformed => AssessmentReason::InvalidResponse,
            self::UnexpectedSchema => AssessmentReason::SchemaMismatch,
            self::IdentityMismatch => AssessmentReason::IdentityMismatch,
        };
    }
}
