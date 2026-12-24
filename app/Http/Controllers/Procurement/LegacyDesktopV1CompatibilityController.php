<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Enums\Procurement\Document\DesktopTaskError;
use App\Repositories\Procurement\BrowseHub\BrowseHubTaskReadRepository;
use App\Services\Procurement\BrowseHub\LegacyDesktopMetrics;
use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Configuration\CentrifugoOptions;
use BrowseHub\Configuration\TasksOptions;
use BrowseHub\Errors\BrowseHubErrorCode;
use BrowseHub\Infrastructure\Eloquent\Workstation;
use BrowseHub\Infrastructure\Repositories\WorkstationRepository;
use BrowseHub\Laravel\Http\Controllers\ControlProxyController;
use BrowseHub\Laravel\Http\Controllers\TaskController;
use BrowseHub\Laravel\Http\Controllers\WorkstationSyncController;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Validation\Factory as ValidatorFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Temporary rolling-upgrade compatibility controller for legacy `/api/desktop/v1/*` workers (PR 4.3 -> PR 5.1).
 */
final readonly class LegacyDesktopV1CompatibilityController
{
    /** @var array<string, string> */
    private const array NO_STORE = ['Cache-Control' => 'no-store'];

    public function __construct(
        private WorkstationSyncService $sync,
        private WorkstationRepository $workstations,
        private BrowseHubTaskReadRepository $tasks,
        private WorkstationSyncController $syncController,
        private TaskController $taskController,
        private ControlProxyController $controlProxyController,
        private CentrifugoOptions $centrifugoOptions,
        private TasksOptions $tasksOptions,
        private RateLimiter $rateLimiter,
        private ValidatorFactory $validator,
    ) {}

    public static function metricCount(string $route): ?int
    {
        return app(LegacyDesktopMetrics::class)->count($route);
    }

    public function config(Request $request): JsonResponse
    {
        $response = $this->syncController->config($request);
        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data)) {
            return $response;
        }

        $workstation = is_array($data['workstation'] ?? null) ? $data['workstation'] : [];
        $profiles = [];
        if (is_array($data['profiles'] ?? null)) {
            foreach ($data['profiles'] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $profileName = is_string($item['profile_name'] ?? null) ? $item['profile_name'] : '';
                $namespace = is_string($item['namespace'] ?? null) ? $item['namespace'] : 'default';
                $routeRef = $item['route_ref'] ?? null;
                $desiredGen = $item['desired_generation'] ?? null;

                $mapped = [
                    'profile_name' => $profileName,
                    'profile' => $profileName,
                    'platform_code' => $namespace,
                    'namespace' => $namespace,
                    'driver_kind' => $item['driver_kind'] ?? null,
                    'desired_running' => $item['desired_running'] ?? null,
                    'auto_managed' => $item['auto_managed'] ?? false,
                    'mode' => $item['mode'] ?? 'blocked',
                    'route_id' => $routeRef,
                    'route_ref' => $routeRef,
                    'route_key' => $item['route_key'] ?? null,
                    'desired_generation' => $desiredGen,
                    'generation' => $desiredGen,
                    'binding_revision' => $item['binding_revision'] ?? null,
                    'force_revoke' => $item['force_revoke'] ?? false,
                    'block_reason' => $item['block_reason'] ?? null,
                ];
                if (array_key_exists('proxy', $item)) {
                    $mapped['proxy'] = $item['proxy'];
                }
                $profiles[] = $mapped;
            }
        }

        return response()->json([
            'workstation_id' => $workstation['id'] ?? null,
            'workstation_name' => $workstation['name'] ?? null,
            'route_profile_key' => $workstation['route_pool_key'] ?? null,
            'server_time' => $data['server_time'] ?? null,
            'profiles' => $profiles,
        ], 200, self::NO_STORE);
    }

    public function ack(Request $request): JsonResponse
    {
        if (is_array($request->input('profiles'))) {
            return $this->syncController->ack($request);
        }

        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if (! $workstation instanceof Workstation) {
            return response()->json(['error' => 'Unauthorized workstation.'], 401, self::NO_STORE);
        }
        if (! $workstation->enabled) {
            return response()->json([
                'error' => 'Workstation is disabled.',
                'code' => BrowseHubErrorCode::WorkstationDisabled->wireCode(),
            ], 403, self::NO_STORE);
        }

        /** @var array<string, mixed> $validated */
        $validated = $this->validator->make($request->all(), [
            'profile' => ['nullable', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'profile_name' => ['required_without:profile', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'desired_generation' => ['nullable', 'max:128'],
            'applied_generation' => ['nullable', 'max:128'],
            'status' => ['nullable', 'string', 'max:32'],
            'apply_status' => ['required_without:status', 'string', 'max:32'],
            'error' => ['nullable', 'string', 'max:255'],
            'apply_error' => ['nullable', 'string', 'max:255'],
            'applied_at' => ['nullable', 'string', 'max:64'],
            'extension_version' => ['nullable', 'string', 'max:32'],
        ])->validate();

        $profileName = is_string($validated['profile_name'] ?? null)
            ? $validated['profile_name']
            : (is_string($validated['profile'] ?? null) ? $validated['profile'] : '');
        $status = is_string($validated['apply_status'] ?? null)
            ? $validated['apply_status']
            : (is_string($validated['status'] ?? null) ? $validated['status'] : '');
        $error = is_string($validated['apply_error'] ?? null)
            ? $validated['apply_error']
            : (is_string($validated['error'] ?? null) ? $validated['error'] : null);

        $binding = $this->workstations->findBinding($workstation->id, $profileName);
        $appliedGen = self::normalizeGeneration($validated['applied_generation'] ?? null);
        $explicitDesired = self::normalizeGeneration($validated['desired_generation'] ?? null);
        if ($explicitDesired !== null) {
            $desiredGen = $explicitDesired;
        } elseif ($appliedGen !== null) {
            $desiredGen = $appliedGen;
        } elseif ($binding === null) {
            $desiredGen = 'b0';
        } elseif ($binding->apply_status === 'pending_sync' && $binding->desired_generation !== $binding->applied_generation) {
            // Do not fabricate the newer desired_generation when a legacy worker omits both generations during a rotation.
            $desiredGen = $binding->applied_generation ?? 'b0';
        } else {
            $desiredGen = $binding->desired_generation ?? 'b0';
        }

        $forwarded = Request::create('/', 'POST', [
            'profiles' => [[
                'profile_name' => $profileName,
                'route_ref' => $binding?->route_ref,
                'desired_generation' => $desiredGen,
                'applied_generation' => $appliedGen,
                'apply_status' => $status,
                'apply_error' => $error,
                'applied_at' => $validated['applied_at'] ?? null,
                'extension_version' => $validated['extension_version'] ?? null,
            ]],
        ], server: $this->forwardedServer($request));

        return $this->syncController->ack($forwarded);
    }

    public function next(Request $request): Response|JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if (! $workstation instanceof Workstation) {
            return response()->json(['error' => 'Unauthorized workstation.'], 401, self::NO_STORE);
        }
        if (! $workstation->enabled) {
            return response()->json([
                'error' => 'Workstation is disabled.',
                'code' => BrowseHubErrorCode::WorkstationDisabled->wireCode(),
            ], 403, self::NO_STORE);
        }

        /** @var array{profile_name: string, route_profile_key: string, lease_seconds?: int|numeric-string|null} $validated */
        $validated = $this->validator->make($request->all(), [
            'profile_name' => ['required', 'string', 'regex:/^[a-z0-9-]{1,48}$/'],
            'route_profile_key' => ['required', 'string', 'min:1', 'max:128'],
            'lease_seconds' => ['nullable', 'integer', 'min:60', 'max:'.$this->tasksOptions->maxLeaseSeconds],
        ])->validate();

        $payload = [
            'profile_name' => $validated['profile_name'],
            'route_pool_key' => $validated['route_profile_key'],
            'allowed_operations' => ['fetch_binary', 'fetch_text'],
        ];
        if (isset($validated['lease_seconds'])) {
            $payload['lease_seconds'] = (int) $validated['lease_seconds'];
        }

        $forwarded = Request::create('/', 'POST', $payload, server: $this->forwardedServer($request));

        // Пустой опрос не требует попытки захвата и второй проверки всего каталога.
        // Сохраняем 409 для устаревшей привязки даже на пустой очереди.
        $response = $this->tasks->mayHaveWork() ? $this->taskController->next($forwarded) : null;
        if ($response === null || $response->getStatusCode() === 204) {
            // V1 distinguishes an empty queue from a profile that cannot service this pool.
            $eligibility = $this->sync->checkClaimEligibility(
                $workstation->id,
                $validated['profile_name'],
                $validated['route_profile_key'],
            );
            if (! $eligibility['eligible']) {
                return response()->json([
                    'error' => 'Profile is not eligible for this pool.',
                    'code' => $eligibility['reason'],
                ], 409, self::NO_STORE);
            }

            return response()->noContent(204, self::NO_STORE);
        }

        if ($response->getStatusCode() !== 200 || ! $response instanceof JsonResponse) {
            return $response;
        }

        $body = $response->getData(true);
        $task = is_array($body) && is_array($body['task'] ?? null) ? $body['task'] : null;
        if ($task === null) {
            return $response;
        }

        $taskId = is_string($task['id'] ?? null) ? $task['id'] : '';
        $link = $taskId !== ''
            ? $this->tasks->linkForTask($taskId)
            : null;

        return response()->json([
            'task' => [
                'id' => $taskId,
                'task_kind' => $link?->string('task_kind') ?? 'document',
                'document_id' => $link?->nullableInt('document_id'),
                'source_url' => $task['target_url'] ?? null,
                'referer_url' => $task['referer_url'] ?? null,
                'expected_filename' => $task['expected_filename'] ?? null,
                'allowed_redirect_hosts' => $task['allowed_redirect_hosts'] ?? [],
                'max_bytes' => $task['max_bytes'] ?? null,
                'lease_until' => $task['lease_until'] ?? null,
                'lease_attempt' => $task['lease_attempt'] ?? null,
                'preferred_tier' => 'mv3_loopback',
                's3_multipart_enabled' => $task['s3_multipart_enabled'] ?? false,
                's3_part_size_bytes' => $task['s3_part_size_bytes'] ?? null,
                'context_payload' => $task['context_payload'] ?? [],
            ],
        ], 200, self::NO_STORE);
    }

    public function heartbeat(Request $request, string $task): JsonResponse
    {
        $this->normalizeLeaseNumbers($request);
        $this->copyLegacyLeaseAttemptHeader($request);

        return $this->taskController->heartbeat($request, $task);
    }

    public function fail(Request $request, string $task): JsonResponse
    {
        $this->normalizeLeaseNumbers($request);
        $this->copyLegacyLeaseAttemptHeader($request);

        $errorCode = $request->input('error_code');
        if (is_string($errorCode) && $request->has('retryable')) {
            $rawRetryable = $request->input('retryable');
            $parsedRetryable = is_bool($rawRetryable)
                ? $rawRetryable
                : (filter_var($rawRetryable, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false);
            $request->merge([
                'retryable' => DesktopTaskError::shouldRequeue($errorCode, $parsedRetryable),
            ]);
        }

        return $this->taskController->fail($request, $task);
    }

    public function upload(Request $request, string $task): JsonResponse
    {
        $this->copyLegacyLeaseAttemptHeader($request);

        $response = $this->taskController->upload($request, $task);
        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data)) {
            return $response;
        }

        return response()->json([
            'task_id' => $data['task_id'] ?? $task,
            'blob_id' => $data['artifact_ref'] ?? null,
            'size_bytes' => $data['size_bytes'] ?? null,
            'sha256' => $data['sha256'] ?? null,
            'detected_extension' => $data['detected_extension'] ?? null,
        ], 200, self::NO_STORE);
    }

    public function multipartStart(Request $request, string $task): JsonResponse
    {
        $this->normalizeLeaseNumbers($request);
        $this->copyLegacyLeaseAttemptHeader($request);

        return $this->taskController->multipartStart($request, $task);
    }

    public function multipartComplete(Request $request, string $task): JsonResponse
    {
        $this->normalizeLeaseNumbers($request);
        $this->copyLegacyLeaseAttemptHeader($request);

        $response = $this->taskController->multipartComplete($request, $task);
        if ($response->getStatusCode() !== 200) {
            return $response;
        }

        $data = $response->getData(true);
        if (! is_array($data)) {
            return $response;
        }

        return response()->json([
            'task_id' => $data['task_id'] ?? $task,
            'blob_id' => $data['artifact_ref'] ?? null,
            'size_bytes' => $data['size_bytes'] ?? null,
            'sha256' => $data['sha256'] ?? null,
            'detected_extension' => $data['detected_extension'] ?? null,
        ], 200, self::NO_STORE);
    }

    public function rpc(Request $request): JsonResponse
    {
        if (! $this->isTrustedProxy($request)) {
            return response()->json([], 403, self::NO_STORE);
        }

        $method = $request->input('method');
        if (is_string($method) && str_starts_with($method, 'browsehub:')) {
            $token = $this->centrifugoOptions->proxyToken->reveal();
            if ($token === '') {
                $legacyToken = config('services.desktop_centrifugo.proxy_token');
                $token = is_string($legacyToken) ? $legacyToken : '';
            }
            if ($token !== '' && ! $request->headers->has('X-BrowseHub-Control-Proxy')) {
                $request->headers->set('X-BrowseHub-Control-Proxy', $token);
            }

            return $this->controlProxyController->rpc($request);
        }

        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if (! $workstation instanceof Workstation || ! $workstation->enabled || $request->input('user') !== $workstation->id) {
            return $this->rpcResult(401, ['error' => 'Unauthorized workstation.']);
        }

        $rateKey = 'browsehub-control-rpc:'.$workstation->id;
        if ($this->rateLimiter->tooManyAttempts($rateKey, $this->centrifugoOptions->rpcRateLimitPerMinute)) {
            return $this->rpcResult(429, ['error' => 'Too many requests.'], $this->rateLimiter->availableIn($rateKey));
        }
        $this->rateLimiter->hit($rateKey);

        if (! in_array($method, ['desktop:config', 'desktop:next'], true)) {
            return $this->rpcResult(404, ['error' => 'Unknown desktop RPC method.']);
        }

        $data = $request->input('data', []);
        if (! is_array($data)) {
            return $this->rpcResult(422, ['error' => 'RPC data must be an object.']);
        }

        $command = Request::create('/', 'POST', $data, server: $this->forwardedServer($request));

        try {
            $response = match ($method) {
                'desktop:config' => $this->config($command),
                'desktop:next' => $this->next($command),
            };
        } catch (ValidationException $exception) {
            return $this->rpcResult(422, ['error' => 'Invalid RPC parameters.', 'errors' => $exception->errors()]);
        }

        $body = $response instanceof JsonResponse ? $response->getData(true) : null;

        return $this->rpcResult($response->getStatusCode(), is_array($body) ? $body : null);
    }

    /** Legacy clients also send decimal strings. Leave invalid and overflowing values for validation. */
    private function normalizeLeaseNumbers(Request $request): void
    {
        foreach (['lease_attempt', 'lease_seconds', 'bytes_transferred'] as $field) {
            $value = $request->input($field);
            if (! is_string($value) || ! ctype_digit($value)) {
                continue;
            }
            $parsed = filter_var($value, FILTER_VALIDATE_INT);
            if ($parsed === false) {
                continue;
            }
            if ($field === 'lease_attempt' && $parsed > 2_147_483_647) {
                continue;
            }
            $request->merge([$field => $parsed]);
        }
    }

    private function copyLegacyLeaseAttemptHeader(Request $request): void
    {
        if ($request->headers->has('X-BrowseHub-Lease-Attempt')) {
            return;
        }

        $legacy = $request->header('X-Desktop-Lease-Attempt');
        if (is_string($legacy) && trim($legacy) !== '') {
            $request->headers->set('X-BrowseHub-Lease-Attempt', trim($legacy));
        }
    }

    private function isTrustedProxy(Request $request): bool
    {
        $expected = $this->centrifugoOptions->proxyToken->reveal();
        if ($expected === '') {
            $legacy = config('services.desktop_centrifugo.proxy_token');
            $expected = is_string($legacy) ? $legacy : '';
        }

        if ($expected === '') {
            return false;
        }

        $browseHubHeader = (string) $request->header('X-BrowseHub-Control-Proxy', '');
        $desktopHeader = (string) $request->header('X-Desktop-Control-Proxy', '');

        return ($browseHubHeader !== '' && hash_equals($expected, $browseHubHeader))
            || ($desktopHeader !== '' && hash_equals($expected, $desktopHeader));
    }

    /** @param array<array-key, mixed>|null $body */
    private function rpcResult(int $status, ?array $body, ?int $retryAfter = null): JsonResponse
    {
        return response()->json([
            'result' => [
                'data' => [
                    'status' => $status,
                    'body' => $body,
                    'retry_after' => $retryAfter,
                ],
            ],
        ], 200, self::NO_STORE);
    }

    private static function normalizeGeneration(mixed $value): ?string
    {
        if (is_int($value)) {
            return 'b'.$value;
        }

        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (ctype_digit($trimmed)) {
            return 'b'.$trimmed;
        }

        return $trimmed;
    }

    /** @return array<string, mixed> */
    private function forwardedServer(Request $request): array
    {
        $server = [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.(string) $request->bearerToken(),
            'HTTP_X_BROWSEHUB_PROTOCOL' => '1',
        ];
        foreach (['REMOTE_ADDR', 'HTTP_USER_AGENT', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP'] as $key) {
            $value = $request->server->get($key);
            if (is_string($value) && $value !== '') {
                $server[$key] = $value;
            }
        }

        return $server;
    }
}
