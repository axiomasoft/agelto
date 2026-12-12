<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Procurement\BrowseHub\LegacyDesktopMetrics;
use App\Services\Procurement\BrowseHub\LegacyDesktopWindow;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ObserveDesktopTraffic
{
    public function __construct(private LegacyDesktopMetrics $metrics) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $rpc = $request->is('api/*/v1/centrifugo/rpc');
        $legacy = $request->is('api/desktop/v1/*');
        if ($rpc && $legacy) {
            // До проверки глубины JSON не запускаем стандартный разбор Request.
            $body = json_decode($request->getContent(), true, 16);
            $method = is_array($body) ? ($body['method'] ?? null) : null;
            $legacy = ! is_string($method) || ! str_starts_with($method, 'browsehub:');
            if ($legacy) {
                $this->metrics->record(match ($method) {
                    'desktop:next', 'desktop:config' => $method,
                    default => 'desktop:other',
                });
            }
        } elseif ($legacy) {
            $name = $request->route()?->getName();
            if (is_string($name)) {
                $this->metrics->record(substr($name, strlen('desktop.v1.')));
            }
        }

        $response = $next($request);
        if (! $legacy && $response->isSuccessful()) {
            $status = $response->getStatusCode();
            if ($rpc) {
                $status = $response instanceof JsonResponse ? data_get($response->getData(true), 'result.data.status') : null;
            }
            if (in_array($status, [200, 204], true) && ! $request->is('*/centrifugo/connect')) {
                $this->metrics->record(LegacyDesktopWindow::TRAFFIC);
            }
        }

        return $response;
    }
}
