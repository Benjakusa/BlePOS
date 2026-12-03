<?php

namespace App\Http\Controllers;

use App\Services\InfrastructureService;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return response()->json(['status' => 'healthy']);
    }

    public function ready(InfrastructureService $infrastructure): JsonResponse
    {
        $readiness = $infrastructure->readinessChecks();
        $healthy = collect($readiness['checks'])->every(fn (array $check): bool => $check['status'] === 'healthy');

        return response()->json([
            'status' => $healthy ? 'healthy' : 'unhealthy',
            'checks' => collect($readiness['checks'])->map(fn (array $check): string => $check['status'])->all(),
        ], $healthy ? Response::HTTP_OK : Response::HTTP_SERVICE_UNAVAILABLE);
    }
}
