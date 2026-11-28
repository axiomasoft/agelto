<?php

declare(strict_types=1);

namespace App\Filament\Resources\Procurement\Estimates\Pages;

use App\Dto\Procurement\Ai\Execution\CandidateLaunchCommand;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\AnalysisInputMode;
use App\Filament\Resources\Procurement\Estimates\EstimateResource;
use App\Filament\Resources\Procurement\Estimates\SelectPrimaryAction;
use App\Guards\Admin\Permissions\AnalysisPermission;
use App\Models\Procurement\Estimate\Estimate;
use App\Repositories\Procurement\Ai\AnalysisPromotionRepository;
use App\Services\Procurement\Extraction\Orchestration\LaunchCandidateAnalysisAction;
use App\Services\Procurement\Extraction\Provider\AnalysisProviderConnections;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/** @extends ViewRecord<Estimate> */
class ViewEstimate extends ViewRecord
{
    protected static string $resource = EstimateResource::class;

    #[Locked]
    public string $selectionToken;

    #[Locked]
    public int $selectionRevision;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->selectionToken = ProcessUuid::random()->value;
        $this->selectionRevision = app(AnalysisPromotionRepository::class)->selectionRevision($this->getRecord()->document_version_id);
    }

    protected function getHeaderActions(): array
    {
        $estimate = $this->getRecord();

        return [
            Action::make('launchCandidate')->label('Прогнать другой моделью / агентом')
                ->authorize(fn (): bool => Auth::user()?->hasPermission(AnalysisPermission::Create) ?? false)
                ->visible($estimate->analysis_run_id !== null)
                ->schema([Select::make('profile')->label('Профиль')->required()->options(fn (): array => app(AnalysisProviderConnections::class)->profileOptions()),
                    Hidden::make('command')->default(fn (): string => ProcessUuid::random()->value)])
                ->action(function (array $data) use ($estimate): void {
                    $actor = auth()->id();
                    if (! is_string($data['command'] ?? null) || ! is_string($data['profile'] ?? null)) {
                        throw ValidationException::withMessages(['profile' => 'Выберите профиль анализа.']);
                    }
                    try {
                        app(LaunchCandidateAnalysisAction::class)->launch(new CandidateLaunchCommand($data['command'], $estimate->document_version_id,
                            $estimate->analysis_run_id, AnalysisInputMode::WindowedStructured, $data['profile'], actorId: is_int($actor) ? $actor : null));
                    } catch (\InvalidArgumentException $error) {
                        Notification::make()->title($error->getMessage())->warning()->send();

                        return;
                    }
                    Notification::make()->title('Разбор поставлен в очередь')->success()->send();
                    $this->redirect(EstimateResource::getUrl('view', ['record' => $estimate]));
                }),
            SelectPrimaryAction::make($estimate, $this->selectionRevision, $this->selectionToken, $estimate->analysis_run_id),
        ];
    }
}
