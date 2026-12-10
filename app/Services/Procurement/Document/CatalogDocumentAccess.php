<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Acquisition\Fetch\FetchBlocked;
use App\Dto\Procurement\Document\Download\DocumentFetchPlan;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Inputs\DownloadInput;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\TrafficClass;
use App\Repositories\Procurement\Network\SourceCatalogRepository;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Platform\Contracts\DocumentAccessResolver;
use App\Services\Procurement\Platform\Contracts\DocumentRefererResolver;
use App\Services\Procurement\Platform\PlatformRegistry;
use Illuminate\Support\Str;

/** Pure HTTP descriptor resolution; a signed-reference adapter may replace this narrow port. */
final readonly class CatalogDocumentAccess implements DocumentAccessResolver
{
    public function __construct(
        private SourceCatalogRepository $catalog,
        private ?PlatformRegistry $platforms = null,
    ) {}

    public function resolve(DownloadInput $input, ExecutionContext $execution, bool $refresh = false): DocumentFetchPlan|FetchBlocked
    {
        return $this->resolveDescriptor($input, $refresh);
    }

    public function resolveDescriptor(DownloadInput $input, bool $refresh = false): DocumentFetchPlan|FetchBlocked
    {
        $row = LedgerRow::one("SELECT d.title,d.platform_id,d.access_descriptor::text AS descriptor,d.access_schema_version,
            p.detail_url AS procurement_detail_url,
            p.source_identity_value AS procurement_identity_value,
            p.procedure_type AS procurement_procedure_type,
            p.procedure_type_raw AS procurement_procedure_type_raw,
            pl.code AS platform_code,
            encode(i.access_policy_hash,'hex') AS access_hash FROM prc_documents d
            LEFT JOIN prc_procurements p ON p.id=d.procurement_id
            LEFT JOIN prc_platforms pl ON pl.id=d.platform_id
            JOIN prc_operation_intents i ON i.id=?
            WHERE d.id=? AND i.subject_kind='prc_documents' AND i.subject_id=d.id::text AND i.stage='download'",
            [$input->acquisitionIntentId->value, $input->documentId]);
        if ($row === null || $row->int('access_schema_version') !== 1 || $row->string('access_hash') !== $input->accessPolicyHash->hex) {
            throw new \LogicException('Document descriptor/input binding mismatch.');
        }
        if ($refresh) {
            // No guessed source endpoint or silent scraping fallback. Adapter owns signed refresh.
            return new FetchBlocked(NetworkBlockedReason::PolicyReview);
        }
        $descriptor = json_decode($row->string('descriptor'), true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($descriptor) || count($descriptor) !== 2 || ! isset($descriptor['url']) || ! is_string($descriptor['url'])
            || ! array_key_exists('expires_at', $descriptor) || ($descriptor['expires_at'] !== null && ! is_string($descriptor['expires_at']))) {
            throw new \InvalidArgumentException('Unsupported document descriptor schema.');
        }
        $url = new SafeUrl($descriptor['url']);
        $host = strtolower((string) parse_url($url->reveal(), PHP_URL_HOST));
        if (in_array($host, [
            'lk.zakupki.gov.ru',
            'eruz.zakupki.gov.ru',
            'int.zakupki.gov.ru',
            'int44-ttls-cert.zakupki.gov.ru',
        ], true)) {
            return new FetchBlocked(NetworkBlockedReason::PolicyReview);
        }
        $target = $this->catalog->targetForCall($row->int('platform_id'), null, 'download', $url->origin->value());
        if ($target === null) {
            return new FetchBlocked(NetworkBlockedReason::ConfigurationHold);
        }
        $policy = json_decode($target->string('endpoint_policy'), true, 16, JSON_THROW_ON_ERROR);
        if (! is_array($policy) || ! isset($policy['profiles']) || ! is_array($policy['profiles'])) {
            throw new \LogicException('Download target lacks endpoint policy.');
        }
        $profiles = array_values(array_filter($policy['profiles'], static fn (mixed $p): bool => is_array($p) && ($p['response_kind'] ?? null) === 'binary'));
        if (count($profiles) !== 1) {
            throw new \LogicException('Download target requires exactly one binary profile.');
        }
        $profile = RequestProfile::fromArray($profiles[0]);

        $platformCode = $row->nullableString('platform_code');
        $refererUrl = $row->nullableString('procurement_detail_url');
        if ($refererUrl !== null) {
            $refererUrl = trim($refererUrl);
            if ($refererUrl === '' || preg_match('/[\r\n\x00]/', $refererUrl) === 1 || ! filter_var($refererUrl, FILTER_VALIDATE_URL)) {
                $refererUrl = null;
            }
        }
        if ($refererUrl === null) {
            $refererUrl = $this->resolvePlatformRefererUrl(
                platformCode: $platformCode,
                identityValue: $row->nullableString('procurement_identity_value'),
                procedureType: $row->nullableString('procurement_procedure_type'),
                procedureTypeRaw: $row->nullableString('procurement_procedure_type_raw'),
            );
        }

        return new DocumentFetchPlan(
            new OutboundRequestPlan(
                new ProcessUuid((string) Str::uuid()),
                new ProcessUuid($target->string('id')),
                'GET',
                $url,
                $profile,
                TrafficClass::Download,
                IdempotencyClass::ReadOnly,
            ),
            $row->string('title'),
            refererUrl: $refererUrl,
            platform: $platformCode !== null && $platformCode !== '' ? new PlatformCode($platformCode) : null,
        );
    }

    private function resolvePlatformRefererUrl(
        ?string $platformCode,
        ?string $identityValue,
        ?string $procedureType,
        ?string $procedureTypeRaw,
    ): ?string {
        if ($platformCode === null) {
            return null;
        }
        $registry = $this->platforms ?? app(PlatformRegistry::class);
        foreach ($registry->all() as $definition) {
            if ($definition->code->value !== $platformCode || $definition->documentRefererResolver === null) {
                continue;
            }
            $resolver = app($definition->documentRefererResolver);
            if (! $resolver instanceof DocumentRefererResolver) {
                throw new \LogicException('Invalid document referer resolver for platform: '.$platformCode);
            }

            $trimmedIdentity = $identityValue !== null ? trim($identityValue) : '';
            if ($trimmedIdentity === '') {
                return $resolver->defaultRefererUrl();
            }

            return $resolver->canonicalCardUrl($trimmedIdentity, $procedureType, $procedureTypeRaw);
        }

        return null;
    }
}
