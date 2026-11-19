<?php

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Support\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Langue de la réponse : Accept-Language (fr ou en), à défaut la langue
 * préférée de l'utilisateur, à défaut la langue par défaut (fr).
 */
class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $locale = Locales::fromAcceptLanguage($request->header('Accept-Language'))
            ?? auth('sanctum')->user()?->preferredLocale()
            ?? config('sigls.default_locale');

        app()->setLocale($locale);

        $response = $next($request);
        $response->headers->set('Content-Language', $locale);
        $response->setVary(array_unique([...$response->getVary(), 'Accept-Language']));

        return $response;
    }
}
