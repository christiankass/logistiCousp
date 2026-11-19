<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Exceptions\ApiProblem;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * En-tête Idempotency-Key obligatoire (docs/06-api.md §6.1) : la même clé,
 * pour le même utilisateur et la même requête, renvoie la même réponse
 * pendant 7 jours, et l'opération n'est exécutée qu'une fois.
 *
 * - clé absente ou invalide      : 400 VALIDATION ;
 * - même clé, requête différente : 422 IDEMPOTENCE_CONFLIT ;
 * - même clé, requête en cours   : 409 IDEMPOTENCE_EN_COURS ;
 * - réponse 5xx ou exception     : la clé est libérée pour permettre un nouvel essai.
 *
 * À poser sur les routes : ->middleware('idempotent').
 */
class EnsureIdempotency
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = config('sigls.idempotency.header');
        $key = (string) $request->header($header);
        if (! Str::isUuid($key)) {
            throw new ApiProblem('VALIDATION', 400, [], [[
                'field' => $header,
                'code' => $key === '' ? 'REQUIRED' : 'UUID',
                'message' => __($key === '' ? 'errors.idempotency.required' : 'errors.idempotency.uuid', ['header' => $header]),
            ]]);
        }
        $key = strtolower($key);

        $userId = auth('sanctum')->id();
        $hash = hash('sha256', implode("\n", [$request->method(), $request->path(), $request->getContent()]));

        DB::table('idempotency_keys')->where('expires_at', '<', now())->where('key', $key)->delete();

        $inserted = DB::table('idempotency_keys')->insertOrIgnore([
            'key' => $key,
            'user_id' => $userId,
            'method' => $request->method(),
            'path' => substr($request->path(), 0, 500),
            'request_hash' => $hash,
            'status' => 'PROCESSING',
            'created_at' => now(),
            'expires_at' => now()->addDays(config('sigls.idempotency.ttl_days')),
        ]);

        if ($inserted === 0) {
            return $this->replay($key, $userId, $hash);
        }

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->release($key, $userId);
            throw $e;
        }

        if ($response->getStatusCode() >= 500) {
            $this->release($key, $userId);

            return $response;
        }

        $this->query($key, $userId)->update([
            'status' => 'COMPLETED',
            'response_status' => $response->getStatusCode(),
            'response_headers' => json_encode(array_filter([
                'Content-Type' => $response->headers->get('Content-Type'),
                'Location' => $response->headers->get('Location'),
            ])),
            'response_body' => $response->getContent(),
        ]);

        return $response;
    }

    private function replay(string $key, ?int $userId, string $hash): Response
    {
        $row = $this->query($key, $userId)->first();

        if ($row === null) {
            // Libérée entre-temps par un essai en échec : on laisse rejouer le client.
            throw new ApiProblem('IDEMPOTENCE_EN_COURS', 409);
        }
        if ($row->request_hash !== $hash) {
            throw new ApiProblem('IDEMPOTENCE_CONFLIT', 422);
        }
        if ($row->status !== 'COMPLETED') {
            throw new ApiProblem('IDEMPOTENCE_EN_COURS', 409);
        }

        $headers = json_decode((string) $row->response_headers, true) ?: [];

        return response((string) $row->response_body, (int) $row->response_status, $headers + ['Idempotency-Replayed' => 'true']);
    }

    private function release(string $key, ?int $userId): void
    {
        $this->query($key, $userId)->delete();
    }

    private function query(string $key, ?int $userId): Builder
    {
        $q = DB::table('idempotency_keys')->where('key', $key);

        return $userId === null ? $q->whereNull('user_id') : $q->where('user_id', $userId);
    }
}
