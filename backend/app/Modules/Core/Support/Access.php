<?php

namespace App\Modules\Core\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use Illuminate\Support\Facades\DB;

/**
 * Droits de l'utilisateur : capacités (config sigls.capabilities) × périmètres
 * (RG-01). Un rôle sur une organisation, une province, un site ou un entrepôt
 * couvre les entrepôts correspondants ; un rôle PLATEFORME les couvre tous.
 *
 * Les requêtes passent par la RLS (app.org_ids) : un entrepôt hors des
 * organisations autorisées n'est jamais renvoyé.
 */
class Access
{
    /** @return list<string> rôles autorisés pour une capacité ; ['*'] = tous */
    public function rolesFor(string $capability): array
    {
        // Les codes contiennent des points : lecture du tableau, pas config("a.b.c").
        $all = (array) config('sigls.capabilities', []);

        return array_values(array_map('strval', (array) ($all[$capability] ?? [])));
    }

    /** @return list<string> capacités détenues sur au moins un périmètre */
    public function capabilitiesOf(int $userId): array
    {
        $codes = $this->activeRoleCodes($userId);
        $platformCodes = null;
        $out = [];
        foreach (array_keys((array) config('sigls.capabilities')) as $capability) {
            $roles = $this->rolesFor($capability);
            // Capacités de plateforme : seul un rôle sur le périmètre PLATEFORME les donne.
            if (in_array($capability, (array) config('sigls.platform_capabilities', []), true)) {
                $platformCodes ??= $this->activeRoleCodes($userId, true);
                if ($platformCodes !== [] && ($roles === ['*'] || array_intersect($roles, $platformCodes) !== [])) {
                    $out[] = $capability;
                }

                continue;
            }
            if ($codes !== [] && ($roles === ['*'] || array_intersect($roles, $codes) !== [])) {
                $out[] = $capability;
            }
        }

        return $out;
    }

    public function can(int $userId, string $capability): bool
    {
        return in_array($capability, $this->capabilitiesOf($userId), true);
    }

    public function authorize(int $userId, string $capability): void
    {
        if (! $this->can($userId, $capability)) {
            throw ApiProblem::forbidden();
        }
    }

    /**
     * Entrepôts couverts par un rôle qui donne la capacité, dans les
     * organisations où le module Stocks est actif.
     *
     * @return list<int>
     */
    public function warehouseIds(int $userId, string $capability): array
    {
        $roles = $this->rolesFor($capability);
        if ($roles === []) {
            return [];
        }
        $roleFilter = $roles === ['*'] ? '' : 'AND r.code IN ('.implode(',', array_fill(0, count($roles), '?')).')';
        $bindings = $roles === ['*'] ? [$userId] : [$userId, ...$roles];

        $rows = DB::select(<<<SQL
            SELECT DISTINCT w.id
              FROM warehouses w
              JOIN sites s ON s.id = w.site_id
              JOIN organization_modules om
                ON om.organization_id = w.organization_id AND om.module_code = 'STK' AND om.enabled
              JOIN user_role_scopes urs ON urs.user_id = ?
              JOIN roles r ON r.id = urs.role_id
              JOIN users u ON u.id = urs.user_id AND u.status = 'ACTIF'
             WHERE urs.valid_from <= CURRENT_DATE
               AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)
               {$roleFilter}
               AND (
                    urs.scope_type = 'PLATEFORME'
                 OR (urs.scope_type = 'ORGANISATION' AND urs.scope_id = w.organization_id)
                 OR (urs.scope_type = 'PROVINCE' AND urs.scope_id = s.province_id AND w.organization_id = u.organization_id)
                 OR (urs.scope_type = 'SITE' AND urs.scope_id = w.site_id)
                 OR (urs.scope_type = 'ENTREPOT' AND urs.scope_id = w.id)
               )
             ORDER BY w.id
            SQL, $bindings);

        return array_map(fn ($r) => (int) $r->id, $rows);
    }

    /**
     * Vérifie que l'utilisateur peut agir sur l'entrepôt :
     * 404 s'il ne le voit pas, 403 MODULE_INACTIF si le module Stocks est
     * désactivé pour son organisation, 403 PERMISSION si son rôle ne le
     * permet pas.
     */
    public function authorizeWarehouse(int $userId, int $warehouseId, string $capability): void
    {
        if (in_array($warehouseId, $this->warehouseIds($userId, $capability), true)) {
            return;
        }
        if (in_array($warehouseId, $this->warehouseIds($userId, 'stock.read'), true)) {
            throw ApiProblem::forbidden();
        }
        $orgId = DB::table('warehouses')->where('id', $warehouseId)->value('organization_id');
        if ($orgId !== null) {
            $enabled = DB::table('organization_modules')
                ->where(['organization_id' => $orgId, 'module_code' => 'STK', 'enabled' => true])->exists();
            if (! $enabled) {
                throw ApiProblem::forbidden('MODULE_INACTIF');
            }
        }

        throw new ApiProblem('INTROUVABLE', 404);
    }

    /** @return list<string> */
    private function activeRoleCodes(int $userId, bool $platformOnly = false): array
    {
        return DB::table('user_role_scopes as s')
            ->when($platformOnly, fn ($q) => $q->where('s.scope_type', 'PLATEFORME'))
            ->join('roles as r', 'r.id', '=', 's.role_id')
            ->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.user_id', $userId)
            ->where('u.status', 'ACTIF')
            ->where('s.valid_from', '<=', DB::raw('CURRENT_DATE'))
            ->where(fn ($q) => $q->whereNull('s.valid_to')->orWhere('s.valid_to', '>=', DB::raw('CURRENT_DATE')))
            ->distinct()
            ->pluck('r.code')
            ->map(fn ($c) => (string) $c)
            ->all();
    }
}
