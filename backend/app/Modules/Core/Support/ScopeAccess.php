<?php

namespace App\Modules\Core\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use Illuminate\Support\Facades\DB;

/**
 * Périmètres (RG-01) des modules organisés par organisation et par site :
 * Patrimoine, Parc automobile, Maintenance, Urgences, Tableaux de bord.
 *
 * - orgIds : organisations (module actif) où l'utilisateur détient la
 *   capacité sur un périmètre quelconque de l'organisation.
 * - siteIds : sites couverts par un rôle qui donne la capacité. Un rôle
 *   PLATEFORME ou ORGANISATION couvre tous les sites de l'organisation,
 *   un rôle PROVINCE les sites de la province (dans l'organisation de
 *   l'utilisateur), un rôle SITE son site, un rôle DIRECTION ou ENTREPOT
 *   le site de sa direction ou de son entrepôt.
 *
 * Les requêtes passent par la RLS : une organisation hors de app.org_ids
 * n'est jamais renvoyée.
 */
class ScopeAccess
{
    public function __construct(private readonly Access $access) {}

    /** @return list<int> */
    public function orgIds(int $userId, string $capability, string $module): array
    {
        [$roleFilter, $bindings] = $this->roleFilter($userId, $capability);
        if ($roleFilter === null) {
            return [];
        }

        $rows = DB::select(<<<SQL
            SELECT DISTINCT o.id
              FROM organizations o
              JOIN organization_modules om ON om.organization_id = o.id AND om.module_code = ? AND om.enabled
              JOIN user_role_scopes urs ON urs.user_id = ?
              JOIN roles r ON r.id = urs.role_id
              JOIN users u ON u.id = urs.user_id AND u.status = 'ACTIF'
             WHERE o.is_active
               AND urs.valid_from <= CURRENT_DATE AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)
               {$roleFilter}
               AND (
                    urs.scope_type = 'PLATEFORME'
                 OR (urs.scope_type = 'ORGANISATION' AND urs.scope_id = o.id)
                 OR (urs.scope_type = 'PROVINCE' AND u.organization_id = o.id)
                 OR (urs.scope_type = 'SITE' AND urs.scope_id IN (SELECT id FROM sites WHERE organization_id = o.id))
                 OR (urs.scope_type = 'DIRECTION' AND urs.scope_id IN (SELECT id FROM departments WHERE organization_id = o.id))
                 OR (urs.scope_type = 'ENTREPOT' AND urs.scope_id IN (SELECT id FROM warehouses WHERE organization_id = o.id))
               )
             ORDER BY o.id
            SQL, [$module, ...$bindings]);

        return array_map(fn ($r) => (int) $r->id, $rows);
    }

    /** @return list<int> */
    public function siteIds(int $userId, string $capability, string $module): array
    {
        [$roleFilter, $bindings] = $this->roleFilter($userId, $capability);
        if ($roleFilter === null) {
            return [];
        }

        $rows = DB::select(<<<SQL
            SELECT DISTINCT s.id
              FROM sites s
              JOIN organization_modules om ON om.organization_id = s.organization_id AND om.module_code = ? AND om.enabled
              JOIN user_role_scopes urs ON urs.user_id = ?
              JOIN roles r ON r.id = urs.role_id
              JOIN users u ON u.id = urs.user_id AND u.status = 'ACTIF'
             WHERE urs.valid_from <= CURRENT_DATE AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)
               {$roleFilter}
               AND (
                    urs.scope_type = 'PLATEFORME'
                 OR (urs.scope_type = 'ORGANISATION' AND urs.scope_id = s.organization_id)
                 OR (urs.scope_type = 'PROVINCE' AND urs.scope_id = s.province_id AND s.organization_id = u.organization_id)
                 OR (urs.scope_type = 'SITE' AND urs.scope_id = s.id)
                 OR (urs.scope_type = 'DIRECTION' AND urs.scope_id IN (SELECT id FROM departments WHERE site_id = s.id))
                 OR (urs.scope_type = 'ENTREPOT' AND urs.scope_id IN (SELECT id FROM warehouses WHERE site_id = s.id))
               )
             ORDER BY s.id
            SQL, [$module, ...$bindings]);

        return array_map(fn ($r) => (int) $r->id, $rows);
    }

    /** L'utilisateur détient-il la capacité par un rôle sur le périmètre PLATEFORME ? */
    public function onPlatform(int $userId, string $capability): bool
    {
        $roles = $this->access->rolesFor($capability);
        if ($roles === []) {
            return false;
        }

        return DB::table('user_role_scopes as urs')
            ->join('roles as r', 'r.id', '=', 'urs.role_id')
            ->join('users as u', 'u.id', '=', 'urs.user_id')
            ->where('urs.user_id', $userId)->where('u.status', 'ACTIF')->where('urs.scope_type', 'PLATEFORME')
            ->where('urs.valid_from', '<=', DB::raw('CURRENT_DATE'))
            ->where(fn ($q) => $q->whereNull('urs.valid_to')->orWhere('urs.valid_to', '>=', DB::raw('CURRENT_DATE')))
            ->when($roles !== ['*'], fn ($q) => $q->whereIn('r.code', $roles))
            ->exists();
    }

    public function moduleEnabled(int $orgId, string $module): bool
    {
        return DB::table('organization_modules')
            ->where(['organization_id' => $orgId, 'module_code' => $module, 'enabled' => true])->exists();
    }

    /**
     * Vérifie la capacité sur l'organisation : 403 MODULE_INACTIF si le
     * module y est désactivé, 403 PERMISSION sinon.
     */
    public function authorizeOrg(int $userId, int $orgId, string $capability, string $module): void
    {
        if (in_array($orgId, $this->orgIds($userId, $capability, $module), true)) {
            return;
        }
        if (! $this->moduleEnabled($orgId, $module)) {
            throw ApiProblem::forbidden('MODULE_INACTIF');
        }
        throw ApiProblem::forbidden();
    }

    /** Vérifie la capacité sur le site (403 MODULE_INACTIF ou PERMISSION). */
    public function authorizeSite(int $userId, int $siteId, string $capability, string $module): void
    {
        if (in_array($siteId, $this->siteIds($userId, $capability, $module), true)) {
            return;
        }
        $orgId = DB::table('sites')->where('id', $siteId)->value('organization_id');
        if ($orgId !== null && ! $this->moduleEnabled((int) $orgId, $module)) {
            throw ApiProblem::forbidden('MODULE_INACTIF');
        }
        throw ApiProblem::forbidden();
    }

    /**
     * @return array{0:?string, 1:list<int|string>} filtre SQL sur r.code et
     *                                              ses paramètres ; null si
     *                                              aucun rôle ne donne la capacité
     */
    private function roleFilter(int $userId, string $capability): array
    {
        $roles = $this->access->rolesFor($capability);
        if ($roles === []) {
            return [null, []];
        }
        if ($roles === ['*']) {
            return ['', [$userId]];
        }

        return ['AND r.code IN ('.implode(',', array_fill(0, count($roles), '?')).')', [$userId, ...$roles]];
    }
}
