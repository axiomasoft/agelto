<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Process\Outcomes;

enum BlockedReason: string
{
    case DeferralLimit = 'deferral_limit';
    case Paused = 'paused';
    case HandlerHold = 'handler_hold';
    case HandlerNotActivated = 'handler_not_activated';
    case ProviderResultUnknown = 'provider_result_unknown';
    case HandlerFaultLimit = 'handler_fault_limit';
    case DocumentQuality = 'document_quality';
    case ConverterPolicyIncompatible = 'converter_policy_incompatible';
    case PreparationRecipeMismatch = 'preparation_recipe_mismatch';
    case PolicyReview = 'policy_review';
    case PdfExtractionRouteUnavailable = 'pdf_extraction_route_unavailable';
    case InvalidRecipeConfiguration = 'invalid_recipe_configuration';
    case AiResponseInvalid = 'ai_response_invalid';
    case ModelRefusal = 'model_refusal';
    case ModelResponseIncomplete = 'model_response_incomplete';
    case UnsupportedProviderOutcome = 'unsupported_provider_outcome';
    case ExtractionIncomplete = 'extraction_incomplete';
    case SemanticReviewRequired = 'semantic_review_required';
    case ChunkConflict = 'chunk_conflict';

    public function label(): string
    {
        return match ($this) {
            self::DeferralLimit => 'Исчерпан лимит отсрочек',
            self::Paused => 'Приостановлено оператором',
            self::HandlerHold => 'Этап обработки приостановлен',
            self::HandlerNotActivated => 'Этап обработки ещё не включён',
            self::ProviderResultUnknown => 'Результат запроса к провайдеру неизвестен',
            self::HandlerFaultLimit => 'Исчерпан лимит ошибок, требуется ручной повтор',
            self::DocumentQuality => 'Качество документа требует проверки',
            self::ConverterPolicyIncompatible => 'Способ преобразования файла недоступен',
            self::PreparationRecipeMismatch => 'Изменились настройки подготовки файла',
            self::PolicyReview => 'Требуется проверка правил обработки',
            self::PdfExtractionRouteUnavailable => 'Нет совместимого маршрута для извлечения из PDF после OCR',
            self::InvalidRecipeConfiguration => 'Неверные настройки обработки',
            self::AiResponseInvalid => 'Ответ модели не прошёл проверку',
            self::ModelRefusal => 'Модель отказалась выполнить запрос',
            self::ModelResponseIncomplete => 'Модель вернула неполный ответ',
            self::UnsupportedProviderOutcome => 'Неизвестный ответ провайдера',
            self::ExtractionIncomplete => 'Извлечение данных не завершено',
            self::SemanticReviewRequired => 'Нужна ручная проверка результата',
            self::ChunkConflict => 'Результаты обработки частей документа расходятся',
        };
    }
}
