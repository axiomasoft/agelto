<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Catalog;

use App\Dto\Procurement\Acquisition\Control\AcquisitionConfiguration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Proxy\ProxySubjectType;
use App\Models\Procurement\Crawler\Crawler;
use App\Repositories\Procurement\Proxy\SubjectBindingRepository;
use App\Services\Procurement\Proxy\ProxyBindingResolver;
use Illuminate\Support\Facades\DB;
use Proxyma\Contracts\Bindings\SubjectResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;

final readonly class BindingAdapter implements SubjectResolver
{
    public function __construct(private ProxyBindingResolver $legacy, private CatalogQueries $catalog, private ConnectionScope $scope,
        private SubjectBindingRepository $subjects = new SubjectBindingRepository,
    ) {}

    public function forCrawler(Crawler $crawler): RouteProfile
    {
        return $this->activeProfile($this->legacy->forCrawler($crawler)->profileId);
    }

    public function forProcurement(?int $procurementId): RouteProfile
    {
        return $this->activeProfile($this->legacy->forProcurement($procurementId)->profileId);
    }

    /** @return array{profile_id: string, profile_version: int} */
    public function snapshotProfile(AcquisitionConfiguration $snapshot, StageCode $stage): array
    {
        return $this->mapping($snapshot->routeProfileIdForStage($stage), $snapshot->routePolicyVersionForStage($stage));
    }

    public function resolve(SubjectRef $leaf): ?SubjectChain
    {
        if (! $leaf->tenant->isSystem() || $leaf->parents !== []) {
            return null;
        }
        $db = $this->scope->connection;
        if ($leaf->type === ProxySubjectType::System->value) {
            return $leaf->id === 'network' ? new SubjectChain($leaf) : null;
        }
        if ($leaf->type === ProxySubjectType::Provider->value) {
            return $this->subjects->activeProvider($db, $leaf->id) ? new SubjectChain($leaf) : null;
        }
        if ($leaf->type === ProxySubjectType::Platform->value) {
            return $this->subjects->hasPlatform($db, $leaf->id) ? new SubjectChain($leaf) : null;
        }
        if ($leaf->type === ProxySubjectType::Registry->value) {
            $platform = $this->subjects->registryPlatform($db, $leaf->id);

            return ! is_int($platform) && ! is_string($platform) ? null : new SubjectChain($leaf, [new SubjectRef($leaf->tenant, ProxySubjectType::Platform->value, (string) $platform)]);
        }
        $row = $this->subjects->ancestry($db, $leaf->type, $leaf->id);

        if ($row === null || (! is_int($row->id) && ! is_string($row->id))
            || (! is_int($row->platform_id) && ! is_string($row->platform_id))) {
            return null;
        }

        return new SubjectChain($leaf, [
            new SubjectRef($leaf->tenant, ProxySubjectType::Platform->value, (string) $row->platform_id),
            new SubjectRef($leaf->tenant, ProxySubjectType::Registry->value, (string) $row->id),
        ]);
    }

    public function activeProfile(?ProcessUuid $source): RouteProfile
    {
        $this->scope->assertSame(DB::connection());
        if ($source === null) {
            throw new \DomainException('Missing route profile mapping.');
        }
        $id = app(ProfileResolver::class)->snapshot($source)?->string('profile_id');
        $profile = is_string($id) ? $this->catalog->findProfile(TenantKey::system(), new Uuid($id)) : null;
        if ($profile === null) {
            throw new \DomainException('Missing or retired active route profile mapping.');
        }

        return $profile;
    }

    /** @return array{profile_id: string, profile_version: int} */
    private function mapping(ProcessUuid $source, int $version): array
    {
        $this->scope->assertSame(DB::connection());
        $native = app(ProfileResolver::class)->snapshot($source);
        if ($native !== null && $native->string('profile_id') === $source->value && $native->int('policy_version') >= $version) {
            return ['profile_id' => $source->value, 'profile_version' => $native->int('policy_version')];
        }
        throw new \DomainException('Missing immutable acquisition profile mapping.');
    }
}
