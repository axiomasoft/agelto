<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Repositories\Procurement\Document\DesktopCentrifugoOutbox;
use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/** Серверные прокси Centrifugo для управляющих RPC desktop-worker. */
final readonly class DesktopControlProxyController
{
    private const array NO_STORE = ['Cache-Control' => 'no-store'];

    public function __construct(
        private DesktopWorkstationSyncService $sync,
        private DesktopWorkstationSyncController $workstations,
        private DesktopDownloadController $downloads,
    ) {}

    public function connect(Request $request): JsonResponse
    {
        if (! $this->isTrustedProxy($request)) {
            return response()->json([], 403, self::NO_STORE);
        }

        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return response()->json(['error' => ['code' => 103, 'message' => 'permission denied']], 200, self::NO_STORE);
        }

        $result = ['user' => $workstation['id']];
        if (DesktopCentrifugoOutbox::enabled()) {
            $result['channels'] = [DesktopCentrifugoOutbox::channel($workstation['id'])];
        }

        return response()->json(['result' => $result], 200, self::NO_STORE);
    }

    public function rpc(Request $request): JsonResponse
    {
        if (! $this->isTrustedProxy($request)) {
            return response()->json([], 403, self::NO_STORE);
        }

        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null || $request->input('user') !== $workstation['id']) {
            return $this->result(401, ['error' => 'Unauthorized workstation.']);
        }

        $rateKey = 'desktop-control-rpc:'.$workstation['id'];
        if (RateLimiter::tooManyAttempts($rateKey, 240)) {
            return $this->result(429, ['error' => 'Too many requests.'], RateLimiter::availableIn($rateKey));
        }
        RateLimiter::hit($rateKey);

        $method = $request->input('method');
        if (! in_array($method, ['desktop:config', 'desktop:next'], true)) {
            return $this->result(404, ['error' => 'Unknown desktop RPC method.']);
        }
        $data = $request->input('data', []);
        if (! is_array($data)) {
            return $this->result(422, ['error' => 'RPC data must be an object.']);
        }

        $command = Request::create('/', 'POST', $data, server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$request->bearerToken(),
        ]);

        try {
            $response = match ($method) {
                'desktop:config' => $this->workstations->config($command),
                'desktop:next' => $this->downloads->next($command),
            };
        } catch (ValidationException $exception) {
            return $this->result(422, ['error' => 'Invalid RPC parameters.', 'errors' => $exception->errors()]);
        }

        $body = $response instanceof JsonResponse ? $response->getData(true) : null;

        return $this->result($response->getStatusCode(), is_array($body) ? $body : null);
    }

    private function isTrustedProxy(Request $request): bool
    {
        $expected = config('services.desktop_centrifugo.proxy_token');

        return is_string($expected) && $expected !== ''
            && hash_equals($expected, (string) $request->header('X-Desktop-Control-Proxy'));
    }

    /** @param array<array-key, mixed>|null $body */
    private function result(int $status, ?array $body, ?int $retryAfter = null): JsonResponse
    {
        return response()->json(['result' => ['data' => [
            'status' => $status,
            'body' => $body,
            'retry_after' => $retryAfter,
        ]]], 200, self::NO_STORE);
    }
}
