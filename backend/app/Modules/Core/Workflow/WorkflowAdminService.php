<?php

namespace App\Modules\Core\Workflow;

use App\Modules\Core\Exceptions\ApiProblem;
use Illuminate\Support\Facades\DB;

/**
 * Paramétrage des circuits de validation (RG-04) par l'administrateur.
 *
 * - Les tranches de montant des circuits actifs d'une même organisation,
 *   d'un même type de pièce et d'un même caractère d'urgence ne se
 *   chevauchent pas : le choix du circuit reste univoque.
 * - Une étape déjà utilisée (décision enregistrée ou pièce en attente) ne
 *   peut pas être supprimée : on la conserve ou on désactive le circuit.
 * - L'ordre des étapes suit l'ordre de la liste envoyée.
 */
class WorkflowAdminService
{
    public const DOCUMENT_TYPES = ['DEMANDE_LOGISTIQUE', 'DEMANDE_ACHAT', 'BON_COMMANDE', 'AJUSTEMENT_STOCK', 'TRANSFERT', 'REFORME', 'MISSION'];

    public const SCOPES = ['DIRECTION_DEMANDEUR', 'SITE_DEMANDEUR', 'PROVINCE_DEMANDEUR', 'ENTREPOT_SOURCE', 'ORGANISATION'];

    /**
     * @param  array{organization_id:int, document_type:string, name:string, min_amount?:float|int|string|null, max_amount?:float|int|string|null, is_emergency?:bool, is_active?:bool, steps:list<array<string, mixed>>}  $input
     */
    public function create(array $input): int
    {
        return DB::transaction(function () use ($input) {
            $definition = [
                'organization_id' => (int) $input['organization_id'],
                'document_type' => $input['document_type'],
                'name' => trim($input['name']),
                'min_amount' => (float) ($input['min_amount'] ?? 0),
                'max_amount' => isset($input['max_amount']) ? (float) $input['max_amount'] : null,
                'is_emergency' => (bool) ($input['is_emergency'] ?? false),
                'is_active' => (bool) ($input['is_active'] ?? true),
            ];
            $this->checkRange($definition, null);
            $id = (int) DB::table('workflow_definitions')->insertGetId($definition);
            $this->saveSteps($id, $input['steps']);

            return $id;
        });
    }

    /**
     * @param  array{name?:string, min_amount?:float|int|string|null, max_amount?:float|int|string|null, is_active?:bool, steps?:list<array<string, mixed>>}  $input
     */
    public function update(int $id, array $input): void
    {
        DB::transaction(function () use ($id, $input) {
            $current = DB::table('workflow_definitions')->where('id', $id)->lockForUpdate()->first();
            if ($current === null) {
                throw new ApiProblem('INTROUVABLE', 404);
            }
            $definition = [
                'organization_id' => (int) $current->organization_id,
                'document_type' => $current->document_type,
                'name' => array_key_exists('name', $input) ? trim((string) $input['name']) : $current->name,
                'min_amount' => array_key_exists('min_amount', $input) ? (float) ($input['min_amount'] ?? 0) : (float) $current->min_amount,
                'max_amount' => array_key_exists('max_amount', $input)
                    ? ($input['max_amount'] === null ? null : (float) $input['max_amount'])
                    : ($current->max_amount === null ? null : (float) $current->max_amount),
                'is_emergency' => (bool) $current->is_emergency,
                'is_active' => array_key_exists('is_active', $input) ? (bool) $input['is_active'] : (bool) $current->is_active,
            ];
            $this->checkRange($definition, $id);
            DB::table('workflow_definitions')->where('id', $id)->update($definition);
            if (isset($input['steps'])) {
                $this->saveSteps($id, $input['steps']);
            }
        });
    }

    /** Étapes encore utilisées : décisions enregistrées ou pièces en attente à cette étape. */
    public function stepInUse(int $stepId): bool
    {
        return DB::table('approvals')->where('workflow_step_id', $stepId)->exists()
            || DB::table('logistics_requests')->where('current_step_id', $stepId)->exists()
            || DB::table('purchase_requests')->where('current_step_id', $stepId)->exists();
    }

    /** @param  array<string, mixed>  $definition */
    private function checkRange(array $definition, ?int $id): void
    {
        if ($definition['max_amount'] !== null && $definition['max_amount'] <= $definition['min_amount']) {
            throw $this->rule('max_amount', 'TRANCHE_INVALIDE');
        }
        if (! $definition['is_active']) {
            return;
        }
        $overlap = DB::table('workflow_definitions')
            ->where(['organization_id' => $definition['organization_id'], 'document_type' => $definition['document_type'],
                'is_emergency' => $definition['is_emergency'], 'is_active' => true])
            ->when($id !== null, fn ($q) => $q->where('id', '<>', $id))
            ->where(fn ($q) => $q->whereNull('max_amount')->orWhere('max_amount', '>', $definition['min_amount']))
            ->when($definition['max_amount'] !== null, fn ($q) => $q->where('min_amount', '<', $definition['max_amount']))
            ->value('name');
        if ($overlap !== null) {
            throw $this->rule('min_amount', 'CHEVAUCHEMENT', ['name' => $overlap]);
        }
    }

    /** @param  list<array<string, mixed>>  $steps */
    private function saveSteps(int $workflowId, array $steps): void
    {
        if ($steps === []) {
            throw $this->rule('steps', 'ETAPES_REQUISES');
        }
        $existing = DB::table('workflow_steps')->where('workflow_id', $workflowId)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $kept = [];
        foreach ($steps as $i => $step) {
            if (isset($step['id'])) {
                if (! in_array((int) $step['id'], $existing, true)) {
                    throw $this->rule("steps.{$i}.id", 'ETAPE_INCONNUE');
                }
                $kept[] = (int) $step['id'];
            }
        }
        foreach (array_diff($existing, $kept) as $removed) {
            if ($this->stepInUse($removed)) {
                throw $this->rule('steps', 'ETAPE_UTILISEE', ['name' => (string) DB::table('workflow_steps')->where('id', $removed)->value('name')]);
            }
            DB::table('workflow_steps')->where('id', $removed)->delete();
        }
        // Ordre provisoire hors plage pour respecter UNIQUE (workflow_id, step_order).
        DB::update('UPDATE workflow_steps SET step_order = step_order + 100 WHERE workflow_id = ?', [$workflowId]);
        foreach ($steps as $i => $step) {
            $role = DB::table('roles')->where('code', $step['approver_role'])->value('id');
            if ($role === null) {
                throw $this->rule("steps.{$i}.approver_role", 'ROLE_INCONNU');
            }
            $row = [
                'workflow_id' => $workflowId, 'step_order' => $i + 1, 'name' => trim((string) $step['name']),
                'approver_role_id' => (int) $role, 'scope_resolution' => $step['scope_resolution'],
                'sla_hours' => isset($step['sla_hours']) ? (int) $step['sla_hours'] : null,
            ];
            if (isset($step['id'])) {
                DB::table('workflow_steps')->where('id', (int) $step['id'])->update($row);
            } else {
                DB::table('workflow_steps')->insert($row);
            }
        }
    }

    /** @param  array<string, string>  $params */
    private function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("app.workflow.{$code}", $params),
        ]]);
    }
}
