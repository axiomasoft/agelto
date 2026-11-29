<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates;

use App\Dto\Procurement\Ai\Execution\SelectPrimaryCommand;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Exceptions\Procurement\Ai\PrimarySelectionConflict;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Models\Procurement\Ai\AnalysisRun;
use App\Models\Procurement\Estimate\Estimate;
use App\Services\Procurement\Extraction\Orchestration\SelectPrimaryEstimateAction;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

final class SelectPrimaryAction
{
    /**
     * @param  Estimate|(Closure(): Estimate)  $owner
     * @param  int|(Closure(): int)  $revision
     * @param  string|(Closure(): string)  $selectionToken
     */
    public static function make(Estimate|Closure $owner, int|Closure $revision, string|Closure $selectionToken, ?string $target = null, string $label = 'Сделать основной'): Action
    {
        return Action::make('selectPrimary')->label($label)->requiresConfirmation()
            ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Update) ?? false)
            ->visible(fn (Model $record): bool => $record instanceof AnalysisRun
                ? $record->publication_status === 'published' && ! $record->is_primary
                : $target !== null && value($owner)->documentVersion?->published_analysis_run_id !== $target)
            ->action(function (Model $record) use ($owner, $revision, $selectionToken, $target) {
                $owner = value($owner);
                $revision = value($revision);
                $token = value($selectionToken);
                $id = $target ?? ($record instanceof AnalysisRun ? $record->id : throw new \LogicException('Missing target run.'));
                $actor = auth()->id();
                $command = new SelectPrimaryCommand(ProcessUuid::derived("select-primary:{$token}:{$id}")->value,
                    $owner->document_version_id, $id, $revision, is_int($actor) ? $actor : null);
                try {
                    app(SelectPrimaryEstimateAction::class)->selectPrimary($command);
                    Notification::make()->title('Основная смета выбрана')->success()->send();
                } catch (PrimarySelectionConflict|\InvalidArgumentException $exception) {
                    Notification::make()->title($exception->getMessage())->warning()->send();
                }

                return redirect(EstimateResource::getUrl('view', ['record' => $owner]));
            });
    }
}
