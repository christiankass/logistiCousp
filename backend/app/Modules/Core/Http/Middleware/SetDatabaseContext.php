<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\DatabaseContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pose le contexte PostgreSQL de la requête (app.user_id, app.org_ids,
 * app.ip, app.request_id), sur lequel s'appuient la RLS, l'audit et les
 * triggers. Sans organisation autorisée, app.org_ids est vide et la RLS
 * ne laisse lire aucune ligne métier.
 *
 * L'en-tête X-Organization-Id restreint la requête à une organisation, qui
 * doit faire partie des périmètres de l'utilisateur (sinon 403 PERIMETRE).
 */
class SetDatabaseContext
{
    public function __construct(private readonly DatabaseContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();
        $orgIds = $user ? $this->context->organizationsOf((int) $user->getAuthIdentifier()) : [];

        $requested = $request->header(config('sigls.api.organization_header'));
        if ($requested !== null && $requested !== '') {
            $requestedId = filter_var($requested, FILTER_VALIDATE_INT);
            if ($requestedId === false || ! in_array($requestedId, $orgIds, true)) {
                throw new ApiProblem('PERIMETRE', 403);
            }
            $orgIds = [$requestedId];
        }

        $request->attributes->set('organization_ids', $orgIds);

        $this->context->apply(
            userId: $user ? (int) $user->getAuthIdentifier() : null,
            organizationIds: $orgIds,
            ip: $request->ip(),
            requestId: $request->attributes->get('request_id'),
        );

        try {
            return $next($request);
        } finally {
            $this->context->reset();
        }
    }
}
