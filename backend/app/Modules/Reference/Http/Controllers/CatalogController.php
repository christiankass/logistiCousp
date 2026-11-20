<?php

namespace App\Modules\Reference\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/** Catégories et unités du catalogue, libellés dans la langue de la requête. */
class CatalogController
{
    public function categories(): JsonResponse
    {
        $locale = app()->getLocale();
        $rows = DB::table('categories')
            ->select('id', 'parent_id', 'code', 'kind')
            ->selectRaw('sigls.label(name, ?) AS name', [$locale])
            ->orderByRaw('sigls.label(name, ?)', [$locale])
            ->get();

        return response()->json(['data' => $rows->map(fn ($c) => [
            'id' => (int) $c->id,
            'parent_id' => $c->parent_id === null ? null : (int) $c->parent_id,
            'code' => $c->code,
            'name' => $c->name,
            'kind' => $c->kind,
        ])->values()]);
    }

    public function units(): JsonResponse
    {
        $locale = app()->getLocale();
        $rows = DB::table('units')
            ->select('code')
            ->selectRaw('sigls.label(name, ?) AS name', [$locale])
            ->orderBy('code')
            ->get();

        return response()->json(['data' => $rows->map(fn ($u) => ['code' => $u->code, 'name' => $u->name])->values()]);
    }
}
