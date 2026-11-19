<?php

namespace App\Modules\Core\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
            'database' => $this->check('database', fn () => DB::select('SELECT 1')),
            'redis' => $this->check('redis', fn () => Redis::connection()->ping()),
        ];
        $ok = ! in_array('fail', $checks, true);

        return response()->json([
            'status' => $ok ? 'ok' : 'fail',
            'checks' => $checks,
            'version' => config('app.version'),
            'time' => now()->toIso8601ZuluString(),
        ], $ok ? 200 : 503);
    }

    private function check(string $name, callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (Throwable $e) {
            // La cause reste dans les journaux, jamais dans la réponse publique.
            Log::warning("Sonde de santé en échec / health probe failed: {$name}", ['error' => $e->getMessage()]);

            return 'fail';
        }
    }
}
