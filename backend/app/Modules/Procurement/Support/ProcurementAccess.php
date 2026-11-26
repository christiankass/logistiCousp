<?php

namespace App\Modules\Procurement\Support;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use Illuminate\Support\Facades\DB;

/**
 * Qui voit et qui peut agir dans le module Approvisionnement (RG-01, RG-02, RG-04).
 *
 * - Lecture, préparation des demandes d'achat, consultations et bons de
 *   commande : une capacité détenue sur un périmètre de l'organisation
 *   (plateforme, organisation, province, site, direction ou entrepôt),
 *   dans les organisations où le module ACH est actif.
 * - Validation d'une demande d'achat : le rôle de l'étape en cours, sur
 *   l'organisation (ou la direction pour DIRECTION_DEMANDEUR), jamais son
 *   auteur.
 * - Réception : purchase.receive sur l'entrepôt de livraison du bon.
 *
 * Les fragments SQL portent sur l'alias « pr » (purchase_requests).
 */
class ProcurementAccess
{
    public const MODULE = 'ACH';

    public function __construct(private readonly Access $access) {}

    /**
     * Organisations (module ACH actif) où l'utilisateur détient la capacité.
     *
     * @return list<int>
     */
    public function orgIds(int $userId, string $capability): array
    {
        $roles = $this->access->rolesFor($capability);
        if ($roles === []) {
            return [];
        }
        $roleFilter = $roles === ['*'] ? '' : 'AND r.code IN ('.implode(',', array_fill(0, count($roles), '?')).')';
        $bindings = $roles === ['*'] ? [$userId] : [$userId, ...$roles];

        $rows = DB::select(<<<SQL
            SELECT DISTINCT o.id
              FROM organizations o
              JOIN organization_modules om ON om.organization_id = o.id AND om.module_code = 'ACH' AND om.enabled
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
            SQL, $bindings);

        return array_map(fn ($r) => (int) $r->id, $rows);
    }

    public function can(int $userId, int $orgId, string $capability): bool
    {
        return in_array($orgId, $this->orgIds($userId, $capability), true);
    }

    /**
     * Vérifie la capacité sur l'organisation : 403 MODULE_INACTIF si le
     * module ACH y est désactivé, 403 PERMISSION sinon.
     */
    public function authorize(int $userId, int $orgId, string $capability): void
    {
        if ($this->can($userId, $orgId, $capability)) {
            return;
        }
        if (! $this->moduleEnabled($orgId)) {
            throw ApiProblem::forbidden('MODULE_INACTIF');
        }
        throw ApiProblem::forbidden();
    }

    /** Pièce lisible (organisation visible), sinon 404 : on ne révèle pas son existence. */
    public function authorizeRead(int $userId, int $orgId): void
    {
        if (! $this->can($userId, $orgId, 'purchase.read') && ! $this->can($userId, $orgId, 'purchase.create')) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
    }

    /** @return list<int> organisations dont l'utilisateur voit les pièces d'achat */
    public function readableOrgIds(int $userId): array
    {
        return array_values(array_unique([...$this->orgIds($userId, 'purchase.read'), ...$this->orgIds($userId, 'purchase.create')]));
    }

    /**
     * Condition SQL « l'utilisateur peut décider sur l'étape en cours de la
     * demande d'achat pr » (jamais son auteur, RG-02).
     *
     * @return array{0:string, 1:list<int>}
     */
    public function approverSql(int $userId): array
    {
        $sql = <<<'SQL'
            pr.status = 'EN_VALIDATION' AND pr.created_by <> ?
            AND EXISTS (SELECT 1 FROM organization_modules om WHERE om.organization_id = pr.organization_id AND om.module_code = 'ACH' AND om.enabled)
            AND EXISTS (
              SELECT 1
                FROM workflow_steps st
                JOIN user_role_scopes urs ON urs.role_id = st.approver_role_id AND urs.user_id = ?
                JOIN users uu ON uu.id = urs.user_id AND uu.status = 'ACTIF'
               WHERE st.id = pr.current_step_id
                 AND urs.valid_from <= CURRENT_DATE AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)
                 AND (
                      urs.scope_type = 'PLATEFORME'
                   OR (urs.scope_type = 'ORGANISATION' AND urs.scope_id = pr.organization_id)
                   OR (st.scope_resolution = 'DIRECTION_DEMANDEUR' AND urs.scope_type = 'DIRECTION' AND urs.scope_id = pr.department_id)
                 )
            )
            SQL;

        return [$sql, [$userId, $userId]];
    }

    public function canDecide(int $userId, int $purchaseRequestId): bool
    {
        [$sql, $bindings] = $this->approverSql($userId);

        return DB::selectOne("SELECT 1 AS ok FROM purchase_requests pr WHERE pr.id = ? AND {$sql}", [$purchaseRequestId, ...$bindings]) !== null;
    }

    /** @return list<int> entrepôts où l'utilisateur peut réceptionner une livraison */
    public function receivingWarehouseIds(int $userId): array
    {
        return $this->access->warehouseIds($userId, 'purchase.receive');
    }

    public function canReceiveAt(int $userId, int $warehouseId): bool
    {
        return in_array($warehouseId, $this->receivingWarehouseIds($userId), true);
    }

    public function moduleEnabled(int $orgId): bool
    {
        return DB::table('organization_modules')
            ->where(['organization_id' => $orgId, 'module_code' => self::MODULE, 'enabled' => true])->exists();
    }

    /** Fournisseurs : référentiel commun aux organisations (gestion par supplier.manage). */
    public function canManageSuppliers(int $userId): bool
    {
        return $this->orgIds($userId, 'supplier.manage') !== [];
    }
}
