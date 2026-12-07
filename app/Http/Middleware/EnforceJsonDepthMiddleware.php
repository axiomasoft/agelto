<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects malformed or deeply nested JSON (> 16 levels) on Desktop Sync API routes
 * before Laravel's request JSON parsing runs with the default 512 depth limit.
 */
final class EnforceJsonDepthMiddleware
{
    private const int MAX_JSON_DEPTH = 16;

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->getMethod(), ['POST', 'PUT', 'PATCH'], true)) {
            $raw = $request->getContent();
            if ($raw !== '' && ! json_validate($raw, depth: self::MAX_JSON_DEPTH)) {
                return response()->json(
                    ['error' => 'Invalid or excessively nested JSON payload.'],
                    422,
                    ['Cache-Control' => 'no-store'],
                );
            }
        }

        return $next($request);
    }
}
