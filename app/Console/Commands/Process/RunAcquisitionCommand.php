<?php

declare(strict_types=1);

namespace App\Console\Commands\Process;

use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\AcquisitionKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Guards\Admin\Permissions\Procurement\ProcessControlPermission;
use App\Repositories\Admin\AdministratorRepository;
use App\Repositories\Procurement\Crawler\ProfileBindingRepository;
use App\Services\Procurement\Acquisition\Listing\AcquisitionProfiles;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionScheduler;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'process:run')]
#[Signature('process:run {profile : Profile ID or name} {--kind=fresh} {--command-id=} {--from=} {--to=}
    {--user= : Check the launching operator and record the requester}
    {--collection-version= : Require this enabled acquisition version and collection-only controls}
    {--preview : Print the prepared profile and window as JSON without allocating work}
    {--expect-profile-version= : Require the profile revision returned by preview}')]
final class RunAcquisitionCommand extends Command
{
    public function handle(AcquisitionProfiles $profiles, AcquisitionScheduler $scheduler): int
    {
        try {
            $operator = $this->option('user');
            $actor = null;
            if ($operator !== null || $this->input->hasParameterOption('--user')) {
                $actor = is_string($operator) ? app(AdministratorRepository::class)->actor($operator) : null;
                if (! $actor?->hasPermission(ProcessControlPermission::LaunchRun, panelId: 'admin')) {
                    throw new \InvalidArgumentException('Acquisition launch is not permitted.');
                }
            }
            $version = $this->option('collection-version');
            if ($version !== null || $this->input->hasParameterOption('--collection-version')) {
                if ($actor === null || ! is_string($version) || (int) $version < 1 || (string) (int) $version !== $version) {
                    throw new \InvalidArgumentException('Collection requires an operator and a positive acquisition version.');
                }
            }
            $identifier = (string) $this->argument('profile');
            $profile = app(ProfileBindingRepository::class)->requireProfile($identifier);
            $kind = AcquisitionKind::from((string) $this->option('kind'));
            $command = new ProcessUuid((string) ($this->option('command-id') ?? Str::uuid()));
            $from = $this->option('from');
            $through = $this->option('to');
            $launch = $profiles->prepare($profile, $kind, is_string($from) ? new \DateTimeImmutable($from) : null,
                is_string($through) ? new \DateTimeImmutable($through) : null);
            $expected = $this->option('expect-profile-version');
            if ($expected !== null && $expected !== (string) $launch->profileVersion) {
                throw new \InvalidArgumentException('Acquisition profile version differs from the preview.');
            }
            if ($this->option('preview')) {
                $settings = AcquisitionConfiguration::decode($launch->configuration);
                $routes = [];
                foreach ([StageCode::Listing, StageCode::Detail, StageCode::StatusRefresh] as $stage) {
                    $routes[$stage->value] = [
                        'route_profile_id' => $settings->routeProfileIdForStage($stage)->value,
                        'route_policy_version' => $settings->routePolicyVersionForStage($stage),
                    ];
                }
                $windows = $launch->plan->windows;
                $last = $launch->plan->continuation ?? ($windows === [] ? null : $windows[array_key_last($windows)]);
                $this->output->writeln(json_encode([
                    'profile_id' => $launch->profileId,
                    'name' => $profile->name,
                    'profile_version' => $launch->profileVersion,
                    'registry' => $launch->registry,
                    'kind' => $kind->value,
                    'stage_route_profiles' => $routes,
                    'profile_filter' => $profile->filter?->toArray(),
                    'from' => $windows[0]->start ?? $launch->plan->continuation?->start,
                    'to' => $last?->end,
                    'planned_windows' => count($windows),
                    'has_continuation' => $launch->plan->continuation !== null,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }
            $id = $scheduler->manual($launch, $command, $actor?->id, $version === null ? null : (int) $version);
            $this->line('run='.$id->value.' command='.$command->value);

            return self::SUCCESS;
        } catch (ModelNotFoundException) {
            $this->error('Acquisition profile not found.');

            return self::FAILURE;
        } catch (OutboundUnavailable|\DomainException $exception) {
            $this->error('Не удалось подготовить сетевой профиль запуска: '.$exception->getMessage().' (проверьте Proxyma route profiles и php artisan platform:sync-catalog)');

            return self::FAILURE;
        } catch (\InvalidArgumentException|\ValueError|\DateMalformedStringException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }
}
