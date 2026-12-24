<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Panel;

use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Proxy\ProxyPanel;
use App\Enums\Procurement\Proxy\ProxySlot;
use App\Enums\Procurement\Proxy\ProxySubjectType;
use App\Guards\Admin\Permissions\System\ProxyPermission;
use App\Models\Procurement\Crawler\Crawler;
use App\Models\Procurement\Platform\Platform;
use App\Repositories\Procurement\Proxy\PanelTargetRepository;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Filament\Actions\ConfigureProxymaAction;

final readonly class SettingsSections
{
    public function __construct(private PanelTargetRepository $records = new PanelTargetRepository) {}

    /** @return list<Component> */
    public function forRecord(?Model $record): array
    {
        if (! $record?->exists || (! $record instanceof Crawler && ! $record instanceof Platform)) {
            return [TextEntry::make('save_first')->hiddenLabel()->state('Сначала сохраните запись владельца.')];
        }
        if (! (Auth::user()?->hasPermission(permission: ProxyPermission::View, panelId: 'admin') ?? false)) {
            return [];
        }
        $id = $record->getKey();
        if (! is_int($id) && ! is_string($id)) {
            throw new \LogicException('Invalid settings owner identity.');
        }
        $platform = $record instanceof Crawler ? $record->registry?->platform_id : $id;
        $subject = new SubjectRef(TenantKey::system(), $record instanceof Crawler ? ProxySubjectType::Crawler->value : ProxySubjectType::Platform->value, (string) $id);
        $targets = $this->records->forSettings($platform);
        $actions = [];
        foreach ($targets as $target) {
            if (! is_string($target->target_id) || ! is_string($target->target_key) || ! is_string($target->capability)) {
                throw new \LogicException('Invalid target mapping projection.');
            }
            $slots = match ($target->capability) {
                SourceCapability::Listing->value => [ProxyPanel::Acquisition->value, [ProxySlot::Listing->value]],
                SourceCapability::Detail->value => [ProxyPanel::Acquisition->value, [ProxySlot::Detail->value, ProxySlot::StatusRefresh->value]],
                SourceCapability::Download->value => [ProxyPanel::Document->value, [ProxySlot::Download->value]],
                SourceCapability::ReferenceSync->value => [ProxyPanel::Reference->value, [ProxySlot::Reference->value]],
                default => null,
            };
            if ($slots === null) {
                continue;
            }
            foreach ($slots[1] as $slot) {
                $actions[] = ConfigureProxymaAction::make(fn (): SubjectRef => $subject, $slots[0], $slot,
                    new Uuid($target->target_id), 'proxyma_'.str_replace('-', '', $target->target_id).'_'.$slot)
                    ->label($target->target_key.' · '.$slot);
            }
        }

        return $actions === [] ? [TextEntry::make('unmapped')->hiddenLabel()->state('Нет актуального target mapping. Настройки недоступны.')]
            : [Actions::make($actions)];
    }
}
