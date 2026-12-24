<?php

declare(strict_types=1);

namespace App\Services\Procurement\Acquisition\Diagnostics;

use App\Actions\Procurement\Network\ResetAdapterHealth;
use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Acquisition\Detail\DetailRequest;
use App\Dto\Procurement\Acquisition\Listing\ListingRequest;
use App\Dto\Procurement\Platform\Capabilities\SupportedDetailCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedListingCapability;
use App\Dto\Procurement\Platform\Capabilities\SupportedListingPartitioningCapability;
use App\Dto\Procurement\Platform\Definition\PlatformDefinition;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\DetailInput;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Network\AdapterVerdict;
use App\Enums\Procurement\Network\NetworkChangeStatus;
use App\Enums\Procurement\Network\SourceCapability;
use App\Enums\Procurement\Process\Governance\OperatorCommandStatus;
use App\Repositories\Procurement\Crawler\AdapterDiagnosticRepository;
use App\Repositories\Procurement\Crawler\DetailSnapshotRepository;
use App\Repositories\Procurement\Crawler\ListingStoreRepository;
use App\Services\Procurement\Acquisition\Listing\AcquisitionProfiles;
use App\Services\Procurement\Platform\Contracts\ListingFilterCodec;
use App\Services\Procurement\Platform\PlatformRegistry;
use App\Services\Procurement\Process\Diagnostics\ProcessOperatorCommands;
use App\Services\Procurement\Process\Infrastructure\ProcessPayloadCodec;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;

final readonly class AdapterDiagnosticRunner
{
    public function __construct(private AdapterDiagnosticRepository $diagnostics,
        private PlatformRegistry $platforms,
        private ResetAdapterHealth $resetHealth,
        private AcquisitionProfiles $profiles,
        private ProcessPayloadCodec $payloads,
        private ProcessOperatorCommands $operators,
        private DetailSnapshotRepository $details,
        private ProfileResolver $routes,
        private AcquisitionDiagnostic $diagnostic,
    ) {}

    /**
     * @return array{ok: bool, reset_info: ?string, level: 'info'|'warn'|'error'|null, message: ?string}
     */
    public function diagnose(
        string $platformArg,
        mixed $capability,
        bool $dryRun,
        mixed $crawlerId,
        mixed $procurementId,
        bool $releaseInput,
        mixed $resetVersion,
        mixed $actorId,
        mixed $reason,
    ): array {
        if ($dryRun) {
            throw new \InvalidArgumentException('Полная проверка требует сохранения канонического факта; --dry-run доступен пассивным проверкам.');
        }
        if (! in_array($capability, [SourceCapability::Listing->value, SourceCapability::Detail->value], true)) {
            throw new \InvalidArgumentException('--adapter: listing или detail.');
        }
        if ($platformArg === '') {
            throw new \InvalidArgumentException('Код площадки должен быть непустой строкой.');
        }
        $platform = $this->diagnostics->platform($platformArg);
        $code = $platform->getAttribute('code');
        if (! is_string($code)) {
            throw new \LogicException('Platform code is unavailable.');
        }
        $definition = $this->platforms->get(new PlatformCode($code));
        $supported = $capability === SourceCapability::Listing->value ? $definition->listing : $definition->detail;
        if (! $supported instanceof SupportedListingCapability && ! $supported instanceof SupportedDetailCapability) {
            throw new \InvalidArgumentException('Capability is unsupported.');
        }
        $firstEndpoint = $supported->endpoints[0] ?? throw new \LogicException('Missing capability endpoint.');
        $endpoint = $definition->endpoints->get($firstEndpoint);
        $contract = $definition->sourceTargets->targets[$endpoint->targetKey]->adapterContract
            ?? throw new \LogicException('Missing adapter contract.');

        $resetInfo = null;
        if ($resetVersion !== null) {
            $version = self::positiveOption('reset-version', $resetVersion);
            $actor = $this->diagnostics->actor(self::positiveOption('actor-id', $actorId));
            if (! is_string($reason) || trim($reason) === '') {
                throw new \InvalidArgumentException('--reason обязателен для ручного восстановления.');
            }
            $result = $this->resetHealth->execute($actor, $contract, $version, $reason);
            if (! in_array($result->status, [NetworkChangeStatus::Applied, NetworkChangeStatus::Unchanged], true)) {
                return [
                    'ok' => false,
                    'reset_info' => null,
                    'level' => 'error',
                    'message' => 'Восстановление отклонено: '.$result->status->value,
                ];
            }
            $resetInfo = 'Контракт передан на проверку: '.$result->status->value;
        }
        if ($crawlerId === null && $procurementId === null) {
            if ($resetVersion !== null) {
                return ['ok' => true, 'reset_info' => $resetInfo, 'level' => null, 'message' => null];
            }
            throw new \InvalidArgumentException('Выберите вход: --crawler-id для listing, --procurement-id для detail.');
        }

        if ($capability === SourceCapability::Listing->value && $procurementId === null) {
            [$request, $route, $hash] = $this->prepareListing($definition, $platform->id, $crawlerId);
        } elseif ($capability === SourceCapability::Detail->value && $crawlerId === null) {
            [$request, $route, $hash] = $this->prepareDetail($platform->id, $procurementId, $releaseInput, $actorId, $reason);
        } else {
            throw new \InvalidArgumentException('Тип входа не соответствует выбранному контракту.');
        }

        $validated = $this->diagnostic->fetch($definition, $platform->id, $request, $route, $hash);
        if ($validated->receipt?->verdict !== AdapterVerdict::Accepted) {
            return [
                'ok' => false,
                'reset_info' => $resetInfo,
                'level' => 'warn',
                'message' => 'Получен частичный результат; полный контракт не подтверждён.',
            ];
        }

        return [
            'ok' => true,
            'reset_info' => $resetInfo,
            'level' => 'info',
            'message' => 'Полный контракт принят; данные и курсоры acquisition не изменены.',
        ];
    }

    /**
     * @return array{0: ListingRequest, 1: ProfileBindings, 2: ContentHash}
     */
    private function prepareListing(PlatformDefinition $definition, int $platformId, mixed $crawlerId): array
    {
        $crawler = $this->diagnostics->crawler(self::positiveOption('crawler-id', $crawlerId), $platformId);
        $launch = $this->profiles->preparer($crawler)->prepare($crawler, $crawler->listing_kind, null, null);
        $partitioning = $definition->partitioning;
        if (! $partitioning instanceof SupportedListingPartitioningCapability) {
            throw new \InvalidArgumentException('Missing listing partitioner.');
        }
        $codec = app($partitioning->implementation);
        if (! $codec instanceof ListingFilterCodec) {
            throw new \LogicException('Missing listing filter codec.');
        }
        $window = $launch->plan->windows[0] ?? throw new \InvalidArgumentException('No bounded listing window to validate.');
        $request = new ListingRequest($launch->registry, $codec->restoreFilter($launch->filter), $window->cursor, [], $launch->kind);
        $settings = AcquisitionConfiguration::decode($launch->configuration);
        $route = $this->routes->profile($settings->routeProfileId);
        $hash = ContentHash::of($launch->filter->payloadHash->hex.$window->cursor->payloadHash->hex);

        return [$request, $route, $hash];
    }

    /**
     * @return array{0: DetailRequest, 1: ProfileBindings, 2: ContentHash}
     */
    private function prepareDetail(int $platformId, mixed $procurementId, bool $releaseInput, mixed $actorId, mixed $reason): array
    {
        $procurement = $this->diagnostics->procurement(self::positiveOption('procurement-id', $procurementId), $platformId);
        $work = $this->diagnostics->latestDetailRequest($procurement->id);
        $input = $this->payloads->decodeInput(new VersionedPayload($work->string('input'), $work->int('input_schema_version')));
        if (! $input instanceof DetailInput) {
            throw new \LogicException('Invalid detail work input.');
        }
        if ($releaseInput) {
            $actor = $this->diagnostics->actor(self::positiveOption('actor-id', $actorId));
            if (! is_string($reason) || trim($reason) === '') {
                throw new \InvalidArgumentException('--reason обязателен для повтора входа.');
            }
            $result = $this->operators->retryFailedItem(
                $actor,
                new WorkId(new ProcessUuid($work->string('id'))),
                $work->int('transition_seq'),
                ListingStoreRepository::id('diagnostic-retry:'.$work->string('id').':'.$work->int('transition_seq')),
                $reason,
            );
            if (! in_array($result->status, [OperatorCommandStatus::Applied, OperatorCommandStatus::Duplicate], true)) {
                throw new \InvalidArgumentException('Process rejected the item retry: '.$result->status->value);
            }
        }
        $request = $this->details->request($procurement->id, $input->intentId);
        $settings = AcquisitionConfiguration::decode(new VersionedPayload($work->string('configuration'), $work->int('configuration_schema_version')));
        $route = $this->routes->profile($settings->routeProfileId);
        $hash = (new WorkIdentity($input))->key();

        return [$request, $route, $hash];
    }

    private static function positiveOption(string $name, mixed $value): int
    {
        if (! is_string($value) || preg_match('/^[1-9][0-9]{0,17}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('--'.$name.' должен быть положительным целым числом.');
        }

        return (int) $value;
    }
}
