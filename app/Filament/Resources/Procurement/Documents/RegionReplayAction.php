<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Documents;

use App\Models\Procurement\Document\Document;
use App\Models\User;
use App\Repositories\Procurement\Intelligence\Regions\RegionReport;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayCandidate;
use App\Services\Procurement\Intelligence\Ir\Replay\RegionReplayPublication;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;

final class RegionReplayAction
{
    public static function make(Document $document): Action
    {
        return Action::make('resumeRegion')
            ->label('Продолжить анализ по слепку')
            ->authorize(static fn (): bool => self::allowed($document))
            ->visible(static fn (): bool => self::allowed($document) && self::runs($document) !== [])
            ->modalDescription('Продолжится только выбранный прогон без скачивания и обращения к модели. Связанные сметы одного прогона публикуются вместе. Для ТЗ нужен сохранённый результат извлечения.')
            ->modalSubmitActionLabel('Продолжить')
            ->schema([Select::make('run')->label('Назначение и источник')->required()
                ->options(static fn (): array => self::allowed($document) ? self::runs($document) : [])])
            ->action(static function (array $data) use ($document): void {
                $actor = auth()->user();
                $current = DocumentResource::ownerVisibilityQuery()->with('currentVersion')->find($document->id);
                abort_unless($actor instanceof User && $current && self::allowed($current), 403);
                $version = $current->currentVersion;
                $run = $data['run'] ?? null;
                abort_unless($version && $version->document_id === $current->id && $version->id === $document->getAttribute('current_version_id')
                    && is_string($run) && isset(self::runs($current)[$run]), 409);
                try {
                    $candidate = new IrReplayCandidate($version->id, $current->id, $current->procurement_id, $version->content_hash);
                    $result = app(RegionReplayPublication::class)->targeted($candidate, $actor->id, $run);
                } catch (\Throwable) {
                    $result = 'validation_failed';
                }
                Log::info('document.region_replay', ['actor_id' => $actor->id, 'version' => $version->id, 'run' => $run, 'status' => $result]);
                if (in_array($result, ['published', 'verified'], true)) {
                    Notification::make()->title('Публикация подтверждена')->success()->send();
                } else {
                    Notification::make()->title('Публикация не подтверждена')->body(match ($result) {
                        'paused' => 'Обработка приостановлена.',
                        'inline_candidate_required' => 'Нет сохранённого результата извлечения.',
                        'checkpoint_mismatch' => 'Контрольная точка расходится с данными.',
                        default => 'Проверьте версию и состояние задания.',
                    })->warning()->send();
                }
            });
    }

    private static function allowed(Document $document): bool
    {
        $actor = auth()->user();

        return config()->boolean('intel.ir.enabled') && config()->boolean('intel.ir.region_dispatch')
            && $actor instanceof User && $document->removed_at === null && $document->deduplicated_by_document_id === null
            && $document->procurement_id !== null && DocumentResource::canViewAny() && DocumentResource::canView($document)
            && RegionReplayPublication::allowed($actor->id);
    }

    /** @return array<string,string> */
    private static function runs(Document $document): array
    {
        $report = app(RegionReport::class)->read($document);
        $roles = ['estimate' => 'Смета', 'tech_spec' => 'ТЗ', 'contract_draft' => 'Проект договора'];
        $options = [];
        foreach ($report['regions'] ?? [] as $region) {
            $run = $region['run'];
            $role = $roles[$region['analyzer']] ?? null;
            if ($run !== null && $role !== null && ! $region['current'] && $region['status'] !== 'unverified') {
                $options[$run] = ($options[$run] ?? $role).' · '.($region['addresses'][0] ?? '');
            }
        }

        return $options;
    }
}
