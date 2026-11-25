<?php

namespace App\Modules\Requests\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use Illuminate\Support\Facades\DB;

/**
 * Qui voit et qui peut agir sur une demande logistique (RG-01, RG-02, RG-04).
 *
 * - Lecture : le demandeur, et tout rôle dont le périmètre couvre la demande
 *   (organisation, province ou site de destination, direction, entrepôt
 *   préféré ou source). Un brouillon n'est visible que de son auteur.
 * - Validation : le rôle de l'étape en cours, sur le périmètre que l'étape
 *   désigne (scope_resolution), jamais l'auteur de la demande.
 * - Préparation et expédition : request.execute sur chaque entrepôt source.
 *
 * Les fragments SQL portent sur l'alias « lr » (logistics_requests).
 */
class RequestAccess
{
    public const MODULE = 'DEM';

    public function __construct(private readonly Access $access) {}

    /**
     * Condition SQL « la demande lr est visible ».
     *
     * @return array{0:string, 1:list<int|string>}
     */
    public function visibleSql(int $userId): array
    {
        [$cover, $bindings] = $this->coverSql($userId, null, true);

        return [
            $this->moduleSql()." AND (lr.requester_id = ? OR (lr.status <> 'BROUILLON' AND ({$cover})))",
            [$userId, ...$bindings],
        ];
    }

    /**
     * Condition SQL « l'utilisateur peut décider sur l'étape en cours ».
     *
     * @return array{0:string, 1:list<int|string>}
     */
    public function approverSql(int $userId): array
    {
        $sql = <<<'SQL'
            lr.status = 'EN_VALIDATION' AND lr.requester_id <> ? AND EXISTS (
              SELECT 1
                FROM workflow_steps st
                JOIN user_role_scopes urs ON urs.role_id = st.approver_role_id AND urs.user_id = ?
                JOIN users uu ON uu.id = urs.user_id AND uu.status = 'ACTIF'
                LEFT JOIN warehouses pw ON pw.id = lr.preferred_warehouse_id
                LEFT JOIN sites pws ON pws.id = pw.site_id
               WHERE st.id = lr.current_step_id
                 AND urs.valid_from <= CURRENT_DATE AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)
                 AND (
                      urs.scope_type = 'PLATEFORME'
                   OR (urs.scope_type = 'ORGANISATION' AND urs.scope_id = lr.organization_id)
                   OR (st.scope_resolution = 'DIRECTION_DEMANDEUR' AND urs.scope_type = 'DIRECTION' AND urs.scope_id = lr.department_id)
                   OR (st.scope_resolution = 'SITE_DEMANDEUR' AND (
                          (urs.scope_type = 'SITE' AND urs.scope_id = lr.destination_site_id)
                       OR (urs.scope_type = 'PROVINCE' AND uu.organization_id = lr.organization_id
                           AND urs.scope_id = (SELECT province_id FROM sites WHERE id = lr.destination_site_id))))
                   OR (st.scope_resolution = 'PROVINCE_DEMANDEUR' AND urs.scope_type = 'PROVINCE' AND uu.organization_id = lr.organization_id
                       AND urs.scope_id = (SELECT province_id FROM sites WHERE id = lr.destination_site_id))
                   OR (st.scope_resolution = 'ENTREPOT_SOURCE' AND (
                          (urs.scope_type = 'ENTREPOT' AND urs.scope_id = pw.id)
                       OR (urs.scope_type = 'SITE' AND urs.scope_id = pw.site_id)
                       OR (urs.scope_type = 'PROVINCE' AND uu.organization_id = lr.organization_id AND urs.scope_id = pws.province_id)))
                 )
            )
            SQL;

        return [$this->moduleSql().' AND '.$sql, [$userId, $userId]];
    }

    /**
     * Condition SQL « un rôle de la capacité couvre la demande ».
     *
     * @return array{0:string, 1:list<int|string>}
     */
    public function coverSql(int $userId, ?string $capability, bool $withWarehouses = false): array
    {
        $roles = $capability === null ? ['*'] : $this->access->rolesFor($capability);
        if ($roles === []) {
            return ['FALSE', []];
        }
        $roleFilter = $roles === ['*'] ? '' : 'AND ro.code IN ('.implode(',', array_fill(0, count($roles), '?')).')';
        $warehouses = $withWarehouses
            ? "OR (urs.scope_type = 'ENTREPOT' AND (urs.scope_id = lr.preferred_warehouse_id
                   OR urs.scope_id IN (SELECT ri.source_warehouse_id FROM request_items ri WHERE ri.request_id = lr.id)))"
            : '';

        $sql = <<<SQL
            EXISTS (
              SELECT 1
                FROM user_role_scopes urs
                JOIN roles ro ON ro.id = urs.role_id
                JOIN users uu ON uu.id = urs.user_id AND uu.status = 'ACTIF'
               WHERE urs.user_id = ? {$roleFilter}
                 AND urs.valid_from <= CURRENT_DATE AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)
                 AND (
                      urs.scope_type = 'PLATEFORME'
                   OR (urs.scope_type = 'ORGANISATION' AND urs.scope_id = lr.organization_id)
                   OR (urs.scope_type = 'PROVINCE' AND uu.organization_id = lr.organization_id
                       AND urs.scope_id = (SELECT province_id FROM sites WHERE id = lr.destination_site_id))
                   OR (urs.scope_type = 'SITE' AND urs.scope_id = lr.destination_site_id)
                   OR (urs.scope_type = 'DIRECTION' AND urs.scope_id = lr.department_id)
                   {$warehouses}
                 )
            )
            SQL;

        return [$sql, $roles === ['*'] ? [$userId] : [$userId, ...$roles]];
    }

    /** Demande visible, sinon 404 (on ne révèle pas son existence). */
    public function findVisible(int $userId, int $requestId, bool $lock = false): object
    {
        [$sql, $bindings] = $this->visibleSql($userId);
        $row = DB::selectOne(
            "SELECT lr.* FROM logistics_requests lr WHERE lr.id = ? AND {$sql}".($lock ? ' FOR UPDATE OF lr' : ''),
            [$requestId, ...$bindings],
        );
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $row;
    }

    public function canDecide(int $userId, int $requestId): bool
    {
        [$sql, $bindings] = $this->approverSql($userId);

        return DB::selectOne("SELECT 1 AS ok FROM logistics_requests lr WHERE lr.id = ? AND {$sql}", [$requestId, ...$bindings]) !== null;
    }

    public function covers(int $userId, int $requestId, string $capability): bool
    {
        [$sql, $bindings] = $this->coverSql($userId, $capability);

        return DB::selectOne("SELECT 1 AS ok FROM logistics_requests lr WHERE lr.id = ? AND {$sql}", [$requestId, ...$bindings]) !== null;
    }

    public function canReceive(int $userId, object $request): bool
    {
        return (int) $request->requester_id === $userId || $this->covers($userId, (int) $request->id, 'request.receive');
    }

    public function canManage(int $userId, int $requestId): bool
    {
        return $this->covers($userId, $requestId, 'request.manage');
    }

    /** Préparer et expédier : request.execute sur tous les entrepôts sources de la demande. */
    public function canExecute(int $userId, int $requestId): bool
    {
        $sources = DB::table('request_items')->where('request_id', $requestId)
            ->where('qty_approved', '>', 0)->whereNotNull('source_warehouse_id')
            ->distinct()->pluck('source_warehouse_id')->map(fn ($id) => (int) $id)->all();
        if ($sources === []) {
            return false;
        }

        return array_diff($sources, $this->access->warehouseIds($userId, 'request.execute')) === [];
    }

    /**
     * Directions pour lesquelles l'utilisateur peut créer une demande, dans
     * les organisations où le module DEM est actif.
     *
     * @return list<object>
     */
    public function departmentsForCreation(int $userId): array
    {
        $roles = $this->access->rolesFor('request.create');
        if ($roles === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($roles), '?'));

        return DB::select(<<<SQL
            SELECT d.id, d.code, d.name, d.organization_id, d.site_id, o.code AS organization_code
              FROM departments d
              JOIN organizations o ON o.id = d.organization_id
              JOIN organization_modules om ON om.organization_id = d.organization_id AND om.module_code = 'DEM' AND om.enabled
             WHERE d.is_active AND EXISTS (
               SELECT 1
                 FROM user_role_scopes urs
                 JOIN roles ro ON ro.id = urs.role_id
                 JOIN users uu ON uu.id = urs.user_id AND uu.status = 'ACTIF'
                WHERE urs.user_id = ? AND ro.code IN ({$in})
                  AND urs.valid_from <= CURRENT_DATE AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)
                  AND (
                       urs.scope_type = 'PLATEFORME'
                    OR (urs.scope_type = 'ORGANISATION' AND urs.scope_id = d.organization_id)
                    OR (urs.scope_type = 'DIRECTION' AND urs.scope_id = d.id)
                    OR (urs.scope_type = 'SITE' AND urs.scope_id = d.site_id)
                    OR (urs.scope_type = 'PROVINCE' AND uu.organization_id = d.organization_id
                        AND urs.scope_id = (SELECT province_id FROM sites WHERE id = d.site_id))
                  )
             )
             ORDER BY o.code, d.code
            SQL, [$userId, ...$roles]);
    }

    public function moduleEnabled(int $organizationId): bool
    {
        return DB::table('organization_modules')
            ->where(['organization_id' => $organizationId, 'module_code' => self::MODULE, 'enabled' => true])->exists();
    }

    private function moduleSql(): string
    {
        return "EXISTS (SELECT 1 FROM organization_modules om WHERE om.organization_id = lr.organization_id AND om.module_code = 'DEM' AND om.enabled)";
    }
}
