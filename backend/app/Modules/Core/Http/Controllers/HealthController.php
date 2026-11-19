<?php

namespace App\Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * GET /health : 200 si la base et Redis répondent, 503 sinon.
 * Utilisé par Docker Compose, l'orchestrateur et la supervision.
 */
class HealthController
{
    public function __invoke(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => DB::select('SELECT 1')),
            'redis' => $this->check(fn () => Redis::connection()->ping()),
        ];
        $ok = ! in_array('fail', $checks, true);

        return response()->json([
            'status' => $ok ? 'ok' : 'fail',
            'checks' => $checks,
            'version' => config('app.version'),
            'time' => now()->toIso8601ZuluString(),
        ], $ok ? 200 : 503);
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable) {
            return 'fail';
        }
    }
}
