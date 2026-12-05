<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un compte dont le mot de passe doit être changé (première connexion, ou
 * mot de passe fixé par un administrateur) n'a accès qu'à son profil, au
 * changement de mot de passe et à la déconnexion : toute autre route
 * authentifiée répond 403 MOT_DE_PASSE_A_CHANGER.
 */
class EnsurePasswordChanged
{
    /** Routes autorisées avant le changement de mot de passe. */
    public const ALLOWED = ['core.me', 'core.auth.password', 'core.auth.logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = auth('sanctum')->user();
        if ($user instanceof User && $user->must_change_password
            && ! in_array($request->route()?->getName(), self::ALLOWED, true)) {
            throw new ApiProblem('MOT_DE_PASSE_A_CHANGER', 403);
        }

        return $next($request);
    }
}
