<?php

namespace App\Modules\Core\Workflow;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Circuits de validation paramétrables (RG-04) : un circuit par
 * organisation, type de pièce et tranche de montant, avec un circuit court
 * pour les urgences (RG-50). Chaque étape désigne un rôle valideur et la
 * façon de trouver son périmètre (direction du demandeur, entrepôt source…).
 *
 * Ce service choisit le circuit, enchaîne les étapes et enregistre les
 * décisions ; le module métier vérifie qui peut décider (périmètre).
 */
class WorkflowService
{
    public const DECISIONS = ['APPROUVE', 'REJETE', 'RENVOYE'];

    /**
     * Circuit applicable : la tranche de montant la plus haute qui contient
     * le montant. Une pièce d'urgence prend le circuit d'urgence s'il existe,
     * sinon le circuit ordinaire.
     */
    public function definitionFor(int $organizationId, string $documentType, float $amount, bool $emergency = false): ?object
    {
        $find = fn (bool $isEmergency) => DB::table('workflow_definitions')
            ->where(['organization_id' => $organizationId, 'document_type' => $documentType, 'is_active' => true, 'is_emergency' => $isEmergency])
            ->where('min_amount', '<=', $amount)
            ->where(fn ($q) => $q->whereNull('max_amount')->orWhere('max_amount', '>', $amount))
            ->whereExists(fn ($q) => $q->from('workflow_steps')->whereColumn('workflow_steps.workflow_id', 'workflow_definitions.id'))
            ->orderByDesc('min_amount')->orderBy('id')
            ->first();

        return ($emergency ? $find(true) : null) ?? $find(false);
    }

    public function firstStep(int $workflowId): ?object
    {
        return $this->steps()->where('st.workflow_id', $workflowId)->orderBy('st.step_order')->first();
    }

    public function nextStep(int $stepId): ?object
    {
        $current = DB::table('workflow_steps')->where('id', $stepId)->first();
        if ($current === null) {
            return null;
        }

        return $this->steps()->where('st.workflow_id', $current->workflow_id)
            ->where('st.step_order', '>', $current->step_order)->orderBy('st.step_order')->first();
    }

    public function step(int $stepId): ?object
    {
        return $this->steps()->where('st.id', $stepId)->first();
    }

    public function isLastStep(int $stepId): bool
    {
        return $this->nextStep($stepId) === null;
    }

    /** Nombre d'étapes du circuit de l'étape. */
    public function stepCount(int $stepId): int
    {
        $workflowId = DB::table('workflow_steps')->where('id', $stepId)->value('workflow_id');

        return (int) DB::table('workflow_steps')->where('workflow_id', $workflowId)->count();
    }

    public function record(int $organizationId, string $documentType, int $documentId, int $stepId, string $decision, int $userId, ?string $comment): int
    {
        return (int) DB::table('approvals')->insertGetId([
            'organization_id' => $organizationId,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'workflow_step_id' => $stepId,
            'decision' => $decision,
            'decided_by' => $userId,
            'comment' => $comment === null || trim($comment) === '' ? null : trim($comment),
        ]);
    }

    /** @return list<object> décisions déjà prises sur la pièce, dans l'ordre */
    public function approvals(string $documentType, int $documentId): array
    {
        return DB::table('approvals as a')
            ->join('workflow_steps as st', 'st.id', '=', 'a.workflow_step_id')
            ->join('roles as r', 'r.id', '=', 'st.approver_role_id')
            ->join('users as u', 'u.id', '=', 'a.decided_by')
            ->where(['a.document_type' => $documentType, 'a.document_id' => $documentId])
            ->orderBy('a.decided_at')->orderBy('a.id')
            ->select('a.*', 'st.step_order', 'st.name as step_name', 'r.code as role_code', 'u.full_name as decided_by_name')
            ->selectRaw('sigls.label(r.name, ?) AS role_name', [app()->getLocale()])
            ->get()->all();
    }

    private function steps(): Builder
    {
        return DB::table('workflow_steps as st')
            ->join('roles as r', 'r.id', '=', 'st.approver_role_id')
            ->select('st.*', 'r.code as role_code')
            ->selectRaw('sigls.label(r.name, ?) AS role_name', [app()->getLocale()]);
    }
}
