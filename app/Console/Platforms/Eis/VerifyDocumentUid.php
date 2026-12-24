<?php

declare(strict_types=1);

namespace App\Console\Platforms\Eis;

use App\Dto\Procurement\Network\Http\HttpRequestPayload;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Process\Authority\ControlScopeKey;
use App\Enums\Procurement\Network\TrafficClass;
use App\Enums\Procurement\Process\Governance\ScopeKind;
use App\Exceptions\Procurement\Network\OutboundUnavailable;
use App\Models\Procurement\Platform\Registry;
use App\Repositories\Platforms\Eis\EisCatalogRepository;
use App\Services\Platforms\Eis\Card\DocumentsParser;
use App\Services\Platforms\Eis\Card\EisCardUrlBuilder;
use App\Services\Procurement\Network\Contracts\StandaloneOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileResolver;
use App\Support\Time\Monotonic;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Sleep;
use Symfony\Component\Console\Attribute\AsCommand;

#[Description('Performs the owner-authorized bounded B2 EIS attachment uid verification')]
#[AsCommand(name: 'crawler:verify-document-uid')]
#[Signature('crawler:verify-document-uid {--input= : Authorized live-check scope JSON} {--output= : Sanitized verification JSON}')]
final class VerifyDocumentUid extends Command
{
    public function handle(
        EisCardUrlBuilder $urls,
        DocumentsParser $documents,
        ProfileResolver $proxies,
        StandaloneOutbound $outbound,
    ): int {
        try {
            $carriers = $this->loadCarriers($this->resolvePathOption($this->option('input'), 'input'));
            $registry = $this->registry();
            $templates = $this->extractTemplateTypes(is_array($registry->settings) ? $registry->settings : null);
            $numbers = $carriers['numbers'];
            $ceiling = $carriers['ceiling'];
            $intervalMs = $carriers['interval_ms'];
            $maxErrors = $carriers['max_errors'];
            $a1MaxPages = $carriers['a1_max_pages'];

            if ($a1MaxPages + (count($numbers) * count($templates)) > $ceiling) {
                throw new \RuntimeException('Authorized A1+B2 worst-case requests exceed the total request ceiling.');
            }

            $captures = [];
            $evidenceIds = [];
            $requestCount = 0;
            $consecutiveErrors = 0;
            $stopReasons = [];
            $stop = false;

            foreach ($numbers as $registryNumber) {
                foreach ($templates as $procedureType) {
                    if ($requestCount >= $ceiling - $a1MaxPages) {
                        $stopReasons[] = 'request-ceiling-reached';
                        $stop = true;

                        break;
                    }

                    if ($requestCount > 0) {
                        Sleep::for($intervalMs)->milliseconds();
                    }

                    $url = $urls->buildUrl(registry: $registry->code, procedureUrlType: $procedureType, tab: 'documents', registryNumber: $registryNumber);

                    if ($url === null) {
                        continue;
                    }

                    $requestCount++;
                    $evidenceId = sprintf('b2-card-%s-%02d', $registryNumber, $requestCount);

                    try {
                        [$response, $metadata] = $this->request(registry: $registry, url: $url, proxies: $proxies, outbound: $outbound);
                        $consecutiveErrors = $response->serverError() ? $consecutiveErrors + 1 : 0;
                        $collected = $this->collectFromHtml($documents, $response->body(), $registryNumber, $response->successful());

                        $captures[] = $this->buildCapture(
                            evidenceId: $evidenceId,
                            registryNumber: $registryNumber,
                            procedureType: $procedureType,
                            url: $url,
                            httpStatus: $response->status(),
                            metadata: $metadata,
                            validators: [
                                'etag' => $response->header('ETag'),
                                'last_modified' => $response->header('Last-Modified'),
                            ],
                            snapshotStatus: $collected['snapshot_status'],
                            documents: $collected['documents'],
                        );
                        $evidenceIds[] = $evidenceId;

                        if ($response->status() === 429 && trim((string) $response->header('Retry-After')) === '') {
                            $stopReasons[] = 'http-429-without-retry-window';
                            $stop = true;

                            break;
                        }

                        if ($consecutiveErrors >= $maxErrors) {
                            $stopReasons[] = 'three-consecutive-transport-errors';
                            $stop = true;

                            break;
                        }

                        if ($collected['matched']) {
                            break;
                        }
                    } catch (OutboundUnavailable $exception) {
                        $consecutiveErrors++;
                        $captures[] = $this->buildTransportErrorCapture(
                            evidenceId: $evidenceId,
                            registryNumber: $registryNumber,
                            procedureType: $procedureType,
                            url: $url,
                            transportError: $exception->outcome->reason->value,
                        );
                        $evidenceIds[] = $evidenceId;

                        if ($consecutiveErrors >= $maxErrors) {
                            $stopReasons[] = 'three-consecutive-transport-errors';
                            $stop = true;

                            break;
                        }
                    }
                }

                if ($stop) {
                    break;
                }
            }

            $artifact = $this->buildVerdict(
                authoritySha: $carriers['authority_sha'],
                scopeSha: $carriers['scope_sha'],
                requestCount: $requestCount,
                captures: $captures,
                stopReasons: $stopReasons,
                evidenceIds: $evidenceIds,
            );

            $this->writeArtifact($this->resolvePathOption($this->option('output'), 'output'), $artifact);
            $this->info(sprintf('B2 verification complete: %d request(s), branch=%s.', $requestCount, $artifact['branch']));

            return self::SUCCESS;
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /** @return array{0: Response, 1: array{duration_ms: int, wait_ms: int, proxy_source: string|null}} */
    private function request(Registry $registry, string $url, ProfileResolver $proxies, StandaloneOutbound $outbound): array
    {
        $platform = app(EisCatalogRepository::class)->registryPlatform($registry);
        $startedAt = Monotonic::nanoseconds();
        $platformCode = $platform->getAttribute('code');
        if (! is_string($platformCode)) {
            throw new \LogicException('Platform code is unavailable.');
        }
        $response = $outbound->request(callerCode: 'diagnostic.uid_verification', platformId: $platform->id,
            providerKey: null, capability: 'detail', url: new SafeUrl($url),
            trafficClass: TrafficClass::Diagnostic, routePolicy: $proxies->profile(),
            controls: [ScopeKind::System->value, ScopeKind::Acquisition->value, ControlScopeKey::platform(ScopeKind::Acquisition, $platformCode)->value], deadlineSeconds: 90,
            payload: new HttpRequestPayload([
                'user-agent' => config()->string('outbound.http.user_agent'), 'referer' => 'https://zakupki.gov.ru/',
            ]), sendLimit: 1);

        return [$response, ['duration_ms' => (int) ((Monotonic::nanoseconds() - $startedAt) / 1_000_000),
            'wait_ms' => 0, 'proxy_source' => null]];
    }

    private function registry(): Registry
    {
        return app(EisCatalogRepository::class)->registry44();
    }

    /**
     * @return array{
     *     numbers: list<string>,
     *     ceiling: int,
     *     interval_ms: int,
     *     max_errors: int,
     *     a1_max_pages: int,
     *     authority_sha: string,
     *     scope_sha: string,
     * }
     */
    private function loadCarriers(string $input): array
    {
        $scopeBytes = file_get_contents($input);
        $authorityPath = dirname($input).'/P4-live-authorization.json';
        $authorityBytes = file_get_contents($authorityPath);

        if (! is_string($scopeBytes) || ! is_string($authorityBytes)) {
            throw new \RuntimeException('Cannot read P4 live authorization/scope carriers.');
        }

        $scope = $this->expectObject(json_decode($scopeBytes, true, flags: JSON_THROW_ON_ERROR), 'scope');
        $authority = $this->expectObject(json_decode($authorityBytes, true, flags: JSON_THROW_ON_ERROR), 'authorization');
        $scopeSha = hash('sha256', $scopeBytes);

        if (($authority['decision'] ?? null) !== 'authorized'
            || ! in_array('perform-read-only-a1-b2-live-eis-probes', (array) ($authority['authorized_actions'] ?? []), true)
            || ($authority['scope_sha256'] ?? null) !== $scopeSha
            || CarbonImmutable::parse($this->expectNonEmptyString($authority['expires_at'] ?? null, 'authorization.expires_at'))->isPast()) {
            throw new \RuntimeException('P4 live authorization is missing, expired, or does not bind the supplied scope.');
        }

        $evidencePolicy = $this->expectObject($scope['evidence_policy'] ?? null, 'evidence_policy');

        if (($evidencePolicy['store_response_bodies'] ?? null) !== false
            || ($evidencePolicy['store_credentials'] ?? null) !== false
            || ($evidencePolicy['store_signed_query_parameters'] ?? null) !== false
            || ($evidencePolicy['sanitize_urls'] ?? null) !== true) {
            throw new \RuntimeException('Scope evidence policy is not fail-closed.');
        }

        $numbers = $this->expectStringList(
            $this->expectObject($scope['b2'] ?? null, 'b2')['procurement_registry_numbers'] ?? null,
            'b2.procurement_registry_numbers',
        );
        $policy = $this->expectObject($scope['request_policy'] ?? null, 'request_policy');

        return [
            'numbers' => $numbers,
            'ceiling' => $this->expectPositiveInt($policy['total_request_ceiling'] ?? null, 'request_policy.total_request_ceiling'),
            'interval_ms' => $this->expectPositiveInt($policy['minimum_interval_ms'] ?? null, 'request_policy.minimum_interval_ms'),
            'max_errors' => $this->expectPositiveInt($policy['max_consecutive_transport_errors'] ?? null, 'request_policy.max_consecutive_transport_errors'),
            'a1_max_pages' => $this->expectPositiveInt($this->expectObject($scope['a1'] ?? null, 'a1')['max_pages'] ?? null, 'a1.max_pages'),
            'authority_sha' => hash('sha256', $authorityBytes),
            'scope_sha' => $scopeSha,
        ];
    }

    /**
     * @param  array<string, mixed>|null  $settings
     * @return list<string>
     */
    private function extractTemplateTypes(?array $settings): array
    {
        $templates = $settings['card_url_templates'] ?? null;

        if (! is_array($templates) || $templates === []) {
            throw new \RuntimeException('EIS registry has no card URL templates.');
        }

        return array_values(array_filter(array_keys($templates), 'is_string'));
    }

    /**
     * @return array{
     *     matched: bool,
     *     snapshot_status: string|null,
     *     documents: list<array{
     *         uid: string|null,
     *         url: string,
     *         title: string,
     *         validators: array{etag: null, last_modified: null},
     *         byte_sha256: null,
     *     }>,
     * }
     */
    private function collectFromHtml(
        DocumentsParser $documents,
        string $body,
        string $registryNumber,
        bool $successful,
    ): array {
        $snapshot = $successful && str_contains($body, $registryNumber)
            ? $documents->parse($body)
            : null;
        $documentFacts = [];

        if ($snapshot !== null) {
            foreach ($snapshot->documents as $document) {
                $documentFacts[] = [
                    'uid' => $document->externalId,
                    'url' => $this->sanitizeUrl($this->expectNonEmptyString($document->sourceUrl, 'document.source_url'), ['uid']),
                    'title' => $document->title,
                    'validators' => ['etag' => null, 'last_modified' => null],
                    'byte_sha256' => null,
                ];
            }
        }

        return [
            'matched' => $snapshot !== null,
            'snapshot_status' => $snapshot?->status->value,
            'documents' => $documentFacts,
        ];
    }

    /**
     * @param  array{duration_ms: int, wait_ms: int, proxy_source: string|null}  $metadata
     * @param  array{etag: string, last_modified: string}  $validators
     * @param  list<array<string, mixed>>  $documents
     * @return array<string, mixed>
     */
    private function buildCapture(
        string $evidenceId,
        string $registryNumber,
        string $procedureType,
        string $url,
        int $httpStatus,
        array $metadata,
        array $validators,
        ?string $snapshotStatus,
        array $documents,
    ): array {
        return [
            'evidence_id' => $evidenceId,
            'registry_number' => $registryNumber,
            'procedure_url_type' => $procedureType,
            'request_url' => $this->sanitizeUrl($url, ['regNumber']),
            'collected_at' => now()->toIso8601String(),
            'http_status' => $httpStatus,
            'duration_ms' => $metadata['duration_ms'],
            'wait_ms' => $metadata['wait_ms'],
            'proxy_source' => $metadata['proxy_source'],
            'response_validators' => $validators,
            'snapshot_status' => $snapshotStatus,
            'documents' => $documents,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTransportErrorCapture(
        string $evidenceId,
        string $registryNumber,
        string $procedureType,
        string $url,
        string $transportError,
    ): array {
        return [
            'evidence_id' => $evidenceId,
            'registry_number' => $registryNumber,
            'procedure_url_type' => $procedureType,
            'request_url' => $this->sanitizeUrl($url, ['regNumber']),
            'collected_at' => now()->toIso8601String(),
            'transport_error' => $transportError,
            'documents' => [],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $captures
     * @param  list<string>  $stopReasons
     * @param  list<string>  $evidenceIds
     * @return array{schema_version: string, git_anchor: string, authority_sha256: string, scope_sha256: string, pairs: list<mixed>, branch: string, revalidation_required: bool, revalidation_validation: list<mixed>, verdict: array<string, mixed>, evidence_ids: list<string>}
     */
    private function buildVerdict(
        string $authoritySha,
        string $scopeSha,
        int $requestCount,
        array $captures,
        array $stopReasons,
        array $evidenceIds,
    ): array {
        $version = config('app.version');

        return [
            'schema_version' => 'p4-b2-live-verification/v1',
            'git_anchor' => is_string($version) && $version !== '' ? $version : 'n/a',
            'authority_sha256' => $authoritySha,
            'scope_sha256' => $scopeSha,
            'pairs' => [],
            'branch' => 'insufficient_evidence',
            'revalidation_required' => true,
            'revalidation_validation' => [],
            'verdict' => [
                'status' => 'no_complete_replacement_pairs_in_authorized_scope',
                'request_count' => $requestCount,
                'captures' => $captures,
                'stop_reasons' => array_values(array_unique($stopReasons)),
                'limitation' => 'Current attachment snapshots do not provide before/after byte evidence; absence of a counterexample is not an EIS uid immutability guarantee.',
            ],
            'evidence_ids' => $evidenceIds,
        ];
    }

    /** @param array<string, mixed> $artifact */
    private function writeArtifact(string $output, array $artifact): void
    {
        $encoded = json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

        if (file_put_contents($output, $encoded, LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write verification artifact: {$output}");
        }
    }

    private function resolvePathOption(mixed $rawOption, string $name): string
    {
        $path = $this->expectNonEmptyString($rawOption, "--{$name}");

        return str_starts_with($path, '/') ? $path : base_path($path);
    }

    /** @param list<string> $allowedQueryKeys */
    private function sanitizeUrl(string $url, array $allowedQueryKeys): string
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new \UnexpectedValueException('Evidence URL must be absolute.');
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        $sanitizedQuery = [];

        foreach ($allowedQueryKeys as $key) {
            if (isset($query[$key]) && is_string($query[$key])) {
                $sanitizedQuery[$key] = $query[$key];
            }
        }

        $result = strtolower((string) $parts['scheme']).'://'.strtolower((string) $parts['host']).($parts['path'] ?? '');

        return $sanitizedQuery === [] ? $result : $result.'?'.http_build_query($sanitizedQuery);
    }

    private function expectNonEmptyString(mixed $value, string $key): string
    {
        if (! is_string($value) || $value === '') {
            throw new \UnexpectedValueException("{$key} must be a non-empty string.");
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private function expectObject(mixed $value, string $key): array
    {
        if (! is_array($value)) {
            throw new \UnexpectedValueException("{$key} must be an object.");
        }

        foreach (array_keys($value) as $arrayKey) {
            if (! is_string($arrayKey)) {
                throw new \UnexpectedValueException("{$key} must be an object.");
            }
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return list<string> */
    private function expectStringList(mixed $value, string $key): array
    {
        if (! is_array($value) || $value === []) {
            throw new \UnexpectedValueException("{$key} must be a non-empty string list.");
        }

        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                throw new \UnexpectedValueException("{$key} must be a non-empty string list.");
            }
        }

        return array_values($value);
    }

    private function expectPositiveInt(mixed $value, string $key): int
    {
        if (! is_int($value) || $value < 1) {
            throw new \UnexpectedValueException("{$key} must be a positive integer.");
        }

        return $value;
    }
}
