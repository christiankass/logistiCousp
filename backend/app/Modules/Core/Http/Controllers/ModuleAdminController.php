<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Activation des modules par organisation (plateforme commune INSP + COUSP
 * à modules activables), capacité platform.admin détenue sur le périmètre
 * PLATEFORME. Le socle (SOC) reste toujours actif : il porte la connexion
 * et l'administration. Chaque changement entre au journal d'audit (RG-03).
 */
class ModuleAdminController
{
    public const LOCKED = ['SOC'];

    /**
     * Modules qui s'appuient sur d'autres : le Parc informatique enregistre
     * son matériel dans le Patrimoine (numéro, QR, affectation, réforme).
     */
    public const DEPENDENCIES = ['INF' => ['PAT']];

    public function __construct(private readonly ScopeAccess $access) {}

    /** GET /admin/modules : matrice organisations × modules. */
    public function index(Request $request): JsonResponse
    {
        $this->authorize($request);

        return response()->json(['data' => $this->matrix()]);
    }

    /** PATCH /admin/organizations/{id}/modules/{code} {enabled} */
    public function update(Request $request, int $id, string $code): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        if (! DB::table('organizations')->where('id', $id)->exists() || ! DB::table('modules')->where('code', $code)->exists()) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $enabled = (bool) $data['enabled'];
        if (! $enabled && in_array($code, self::LOCKED, true)) {
            throw new ApiProblem('REGLE_METIER', 422, [], [[
                'field' => 'enabled', 'code' => 'MODULE_SOCLE', 'message' => __('app.modules.MODULE_SOCLE'),
            ]]);
        }

        $this->checkDependencies($id, $code, $enabled);

        $current = DB::table('organization_modules')->where(['organization_id' => $id, 'module_code' => $code])->first();
        if ($current === null) {
            DB::table('organization_modules')->insert(['organization_id' => $id, 'module_code' => $code, 'enabled' => $enabled]);
        } elseif ((bool) $current->enabled !== $enabled) {
            DB::table('organization_modules')->where(['organization_id' => $id, 'module_code' => $code])
                ->update(['enabled' => $enabled, 'enabled_at' => now()]);
        }

        $org = collect($this->matrix())->firstWhere('id', $id);

        return response()->json(['data' => $org]);
    }

    /** @return list<array<string, mixed>> */
    private function matrix(): array
    {
        $locale = app()->getLocale();
        $modules = DB::table('modules')->orderBy('code')->select('code')->selectRaw('sigls.label(name, ?) AS name', [$locale])->get();
        $states = DB::table('organization_modules')->get()->groupBy('organization_id');
        $order = ['SOC', 'REF', 'STK', 'DEM', 'ACH', 'PAT', 'INF', 'FLT', 'MNT', 'URG', 'BI'];
        $modules = $modules->sortBy(fn ($m) => array_search($m->code, $order, true) === false ? 99 : array_search($m->code, $order, true))->values();

        return DB::table('organizations')->orderBy('code')->get(['id', 'code', 'name', 'org_type', 'is_active'])
            ->map(function ($o) use ($modules, $states) {
                $rows = $states->get($o->id, collect())->keyBy('module_code');

                return [
                    'id' => (int) $o->id, 'code' => $o->code, 'name' => $o->name, 'org_type' => $o->org_type, 'is_active' => (bool) $o->is_active,
                    'modules' => $modules->map(fn ($m) => [
                        'code' => $m->code, 'name' => $m->name,
                        'enabled' => (bool) ($rows->get($m->code)->enabled ?? false),
                        'enabled_at' => isset($rows[$m->code]) ? (string) $rows[$m->code]->enabled_at : null,
                        'locked' => in_array($m->code, self::LOCKED, true),
                    ])->values()->all(),
                ];
            })->values()->all();
    }

    /** Activer un module exige ses prérequis ; désactiver un prérequis exige d'abord de couper les modules qui en dépendent. */
    private function checkDependencies(int $orgId, string $code, bool $enabled): void
    {
        $active = fn (string $m) => DB::table('organization_modules')->where(['organization_id' => $orgId, 'module_code' => $m, 'enabled' => true])->exists();
        $names = fn (array $codes) => DB::table('modules')->whereIn('code', $codes)->orderBy('code')
            ->selectRaw('sigls.label(name, ?) AS name', [app()->getLocale()])->pluck('name')->implode(', ');

        $missing = $enabled ? array_values(array_filter(self::DEPENDENCIES[$code] ?? [], fn ($m) => ! $active($m))) : [];
        if ($missing !== []) {
            throw new ApiProblem('REGLE_METIER', 422, [], [[
                'field' => 'enabled', 'code' => 'MODULE_PREREQUIS', 'message' => __('app.modules.MODULE_PREREQUIS', ['modules' => $names($missing)]),
            ]]);
        }
        $dependents = $enabled ? [] : array_values(array_filter(
            array_keys(array_filter(self::DEPENDENCIES, fn ($deps) => in_array($code, $deps, true))),
            fn ($m) => $active($m),
        ));
        if ($dependents !== []) {
            throw new ApiProblem('REGLE_METIER', 422, [], [[
                'field' => 'enabled', 'code' => 'MODULE_DEPENDANT', 'message' => __('app.modules.MODULE_DEPENDANT', ['modules' => $names($dependents)]),
            ]]);
        }
    }

    private function authorize(Request $request): void
    {
        if (! $this->access->onPlatform((int) $request->user()?->getAuthIdentifier(), 'platform.admin')) {
            throw ApiProblem::forbidden();
        }
    }
}
