<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Support\Locales;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/v1/meta : nom de l'application et langues, dans la langue demandée.
 */
class MetaController
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'name' => __('app.name'),
            'description' => __('app.description'),
            'version' => config('app.version'),
            'locale' => app()->getLocale(),
            'locales' => array_map(fn (string $l) => [
                'code' => $l,
                'label' => __('app.locales.'.$l),
            ], Locales::supported()),
        ]);
    }
}
