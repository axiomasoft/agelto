<?php

declare(strict_types=1);

namespace App\Http\Controllers\Procurement;

use App\Services\Procurement\Proxyma\Catalog\DesktopWorkstationSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final readonly class DesktopWorkstationSyncController
{
    public function __construct(private DesktopWorkstationSyncService $sync) {}

    public function config(Request $request): JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return response()->json(['error' => 'Unauthorized workstation.'], 401);
        }

        return response()->json(
            $this->sync->desiredConfigForWorkstation($workstation['id']),
            200,
            ['Cache-Control' => 'no-store'],
        );
    }

    public function ack(Request $request): JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return response()->json(['error' => 'Unauthorized workstation.'], 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'profile' => ['required', 'string', 'max:48'],
            'applied_generation' => ['nullable', 'string', 'max:128'],
            'status' => ['required', 'string', 'max:32'],
            'error' => ['nullable', 'string', 'max:255'],
        ]);

        $profile = is_string($validated['profile'] ?? null) ? $validated['profile'] : '';
        $appliedGeneration = is_string($validated['applied_generation'] ?? null) ? $validated['applied_generation'] : null;
        $status = is_string($validated['status'] ?? null) ? $validated['status'] : '';
        $error = is_string($validated['error'] ?? null) ? $validated['error'] : null;

        try {
            $result = $this->sync->recordAck(
                $workstation['id'],
                $profile,
                $appliedGeneration,
                $status,
                $error,
            );
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }

        return response()->json($result, 200, ['Cache-Control' => 'no-store']);
    }

    public function capture(Request $request): JsonResponse
    {
        $workstation = $this->sync->authenticateWorkstation((string) $request->bearerToken());
        if ($workstation === null) {
            return response()->json(['error' => 'Unauthorized workstation.'], 401);
        }

        /** @var array<string, mixed> $validated */
        $validated = $request->validate([
            'work_uuid' => ['required', 'uuid'],
            'work_revision' => ['required', 'integer', 'min:1'],
            'profile_name' => ['required', 'string', 'max:48'],
            'route_id' => ['nullable', 'uuid'],
            'applied_generation' => ['nullable', 'string', 'max:128'],
            'schema_name' => ['required', 'string', 'max:64'],
            'reg_number' => ['required', 'string', 'regex:/^\d{19}$/'],
            'event_kind' => ['required', 'string', 'in:finished,verification_failed,source_unavailable'],
            'payload' => ['required', 'array'],
        ]);

        try {
            $result = $this->sync->ingestCapture($workstation['id'], $validated);
        } catch (\DomainException $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json($result, 200, ['Cache-Control' => 'no-store']);
    }
}
