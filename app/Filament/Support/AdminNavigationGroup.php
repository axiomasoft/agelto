<?php

declare(strict_types=1);

namespace App\Filament\Support;

use Filament\Support\Contracts\Collapsible;
use Filament\Support\Contracts\HasLabel;

/**
 * Admin panel navigation groups. Case order is the sidebar order.
 */
enum AdminNavigationGroup: string implements Collapsible, HasLabel
{
    case Procurements = 'procurements';
    case Platforms = 'platforms';
    case Processing = 'processing';
    case AiConnections = 'ai_connections';
    case AiRouting = 'ai_routing';
    case AiPrompts = 'ai_prompts';
    case AiQuality = 'ai_quality';
    case Proxy = 'proxy';
    case ProxyDiagnostics = 'proxy_diagnostics';
    case System = 'system';

    public function getLabel(): string
    {
        return match ($this) {
            self::Procurements => 'Закупки',
            self::Platforms => 'Площадки',
            self::Processing => 'Сбор и обработка',
            self::AiConnections => 'ИИ · Подключения',
            self::AiRouting => 'ИИ · Маршрутизация',
            self::AiPrompts => 'ИИ · Инструкции',
            self::AiQuality => 'ИИ · Качество',
            self::Proxy => 'Прокси',
            self::ProxyDiagnostics => 'Прокси · Диагностика',
            self::System => 'Система',
        };
    }

    public function isCollapsible(): bool
    {
        return true;
    }

    public function isCollapsed(): bool
    {
        return $this === self::ProxyDiagnostics;
    }
}
