<?php

declare(strict_types=1);

namespace App\Services\Procurement\ControLlm\AgentHub;

use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\WireOptions;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Transport\ProviderEndpointPolicy;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Psr\Log\LoggerInterface;

/**
 * Pure HTTP client helper for AgentHub catalog, file upload, webhook registration, and job polling.
 */
final readonly class AgentHubJobClient
{
    public function __construct(
        private WireOptions $wireOptions = new WireOptions,
        private ProviderEndpointPolicy $endpointPolicy = new ProviderEndpointPolicy,
        private ?HttpFactory $http = null,
        private ?LoggerInterface $logger = null,
    ) {}

    /** @return array<string, mixed> */
    public function catalog(AgentHubConnection $connection): array
    {
        $url = $connection->endpoint('/v1/catalog');
        $this->endpointPolicy->assertAllowed($url);

        $response = $this->request($connection)
            ->acceptJson()
            ->get($url);

        if (! $response->successful()) {
            $this->logger?->warning('AgentHub catalog fetch failed', [
                'connection' => $connection->connectionId,
                'status' => $response->status(),
            ]);
            throw new OperationDenied('agenthub_catalog_http_'.$response->status());
        }

        $decoded = json_decode($response->body(), associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new OperationDenied('agenthub_catalog_invalid_json');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @return array{boundary: string, content_type: string, body: string}
     */
    public function multipartEnvelope(
        string $fileBytes,
        string $filename,
        string $mimeType = 'application/pdf',
    ): array {
        if ($fileBytes === '') {
            throw new OperationDenied('agenthub_empty_upload');
        }

        $boundary = $this->wireOptions->boundaryPrefix.hash('sha256', $fileBytes.$filename.$mimeType);
        if (str_contains($fileBytes, $boundary)) {
            throw new OperationDenied('multipart_boundary_conflict');
        }

        $sanitized = preg_replace('/[^a-zA-Z0-9._-]/', '_', $filename);
        $safeName = is_string($sanitized) && $sanitized !== '' ? $sanitized : 'document.pdf';
        $body = '--'.$boundary."\r\n"
            .'Content-Disposition: form-data; name="file"; filename="'.$safeName."\"\r\n"
            .'Content-Type: '.$mimeType."\r\n\r\n"
            .$fileBytes."\r\n"
            .'--'.$boundary."--\r\n";

        return [
            'boundary' => $boundary,
            'content_type' => 'multipart/form-data; boundary='.$boundary,
            'body' => $body,
        ];
    }

    /** @return array<string, mixed> */
    public function uploadFile(
        AgentHubConnection $connection,
        string $fileBytes,
        string $filename,
        string $mimeType = 'application/pdf',
    ): array {
        $url = $connection->endpoint('/v1/files');
        $this->endpointPolicy->assertAllowed($url);
        $envelope = $this->multipartEnvelope($fileBytes, $filename, $mimeType);

        $response = $this->request($connection)
            ->withBody($envelope['body'], $envelope['content_type'])
            ->post($url);

        return $this->decodeResponse($response, 'agenthub_file_upload_failed');
    }

    /** @param array<string, mixed> $payload */
    public function submitJob(AgentHubConnection $connection, array $payload): Response
    {
        $url = $connection->endpoint('/v1/jobs');
        $this->endpointPolicy->assertAllowed($url);

        return $this->request($connection)
            ->withBody(CanonicalJson::encode($payload), 'application/json')
            ->post($url);
    }

    public function getJob(AgentHubConnection $connection, string $jobId): Response
    {
        $url = $connection->endpoint('/v1/jobs/'.rawurlencode($jobId));
        $this->endpointPolicy->assertAllowed($url);

        return $this->request($connection)
            ->acceptJson()
            ->get($url);
    }

    public function getReceipt(AgentHubConnection $connection, string $jobId): Response
    {
        $url = $connection->endpoint('/v1/jobs/'.rawurlencode($jobId).'/receipt');
        $this->endpointPolicy->assertAllowed($url);

        return $this->request($connection)
            ->acceptJson()
            ->get($url);
    }

    /** @return array{status: int, body: string} */
    public function registerWebhook(AgentHubConnection $connection, string $webhookUrl, string $secret): array
    {
        $url = $connection->endpoint('/v1/webhooks');
        $this->endpointPolicy->assertAllowed($url);

        $response = $this->request($connection)
            ->acceptJson()
            ->post($url, [
                'url' => $webhookUrl,
                'secret' => $secret,
            ]);

        return [
            'status' => $response->status(),
            'body' => $response->body(),
        ];
    }

    /** @return array<string, mixed> */
    private function decodeResponse(Response $response, string $errorCode): array
    {
        if (! $response->successful()) {
            throw new OperationDenied($errorCode.'_http_'.$response->status());
        }

        $decoded = json_decode($response->body(), associative: true, depth: 64, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new OperationDenied($errorCode.'_invalid_json');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function request(AgentHubConnection $connection): PendingRequest
    {
        $factory = $this->http ?? new HttpFactory;

        return $factory->createPendingRequest()
            ->withToken($connection->token())
            ->connectTimeout($this->wireOptions->connectTimeoutSeconds)
            ->timeout($this->wireOptions->totalTimeoutSeconds);
    }
}
