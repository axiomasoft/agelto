<?php

declare(strict_types=1);

namespace App\Enums\Procurement\Ai;

enum ScreeningDecisionReason: string
{
    case IgnoreRule = 'ignore_rule';
    case LowConfidence = 'low_confidence';
    case BorderlineConfidence = 'borderline_confidence';
    case UnknownType = 'unknown_type';
    case KnownTypeNoAnalyzer = 'known_type_no_analyzer';
    case AnalyzerAvailable = 'analyzer_available';

    public function label(): string
    {
        return match ($this) {
            self::IgnoreRule => 'Подходит под правило пропуска',
            self::LowConfidence => 'Низкая уверенность',
            self::BorderlineConfidence => 'Нужна проверка типа',
            self::UnknownType => 'Неизвестный тип документа',
            self::KnownTypeNoAnalyzer => 'Для этого типа разбор не настроен',
            self::AnalyzerAvailable => 'Доступен разбор документа',
        };
    }
}
