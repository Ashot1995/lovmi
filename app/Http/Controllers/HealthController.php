<?php

namespace App\Http\Controllers;

use App\Services\HealthCheck;
use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    /** Liveness/readiness for monitoring. Exposes pass/fail per subsystem and nothing else. */
    public function __invoke(HealthCheck $health): JsonResponse
    {
        $result = $health->run();

        return response()->json([
            'status' => $result['ok'] ? 'ok' : 'degraded',
            'checks' => array_map(fn (array $check) => $check['ok'] ? 'ok' : 'fail', $result['checks']),
        ], $result['ok'] ? 200 : 503);
    }
}
