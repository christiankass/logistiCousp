<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Workflow\WorkflowService;
use App\Modules\Procurement\Support\ProcurementAccess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Demandes d'achat (module ACH) : brouillon, circuit de validation (RG-04),
 * consultation des fournisseurs et choix motivé d'une offre (RG-30).
 *
 * Les brouillons créés par le module Demandes pour les quantités non
 * servies (RG-24) sont repris ici : tout utilisateur qui a purchase.create
 * sur l'organisation peut les compléter puis les soumettre.
 */
class PurchaseRequestService
{
    public const DOCUMENT_TYPE = 'DEMANDE_ACHAT';

    public const STATUSES = ['BROUILLON', 'SOUMISE', 'EN_VALIDATION', 'APPROUVEE', 'EN_CONSULTATION', 'COMMANDEE', 'REJETEE', 'ANNULEE'];

    public const CANCELLABLE = ['BROUILLON', 'APPROUVEE', 'EN_CONSULTATION'];

    /** Statuts où l'on enregistre et compare des offres. */
    public const QUOTING = ['APPROUVEE', 'EN_CONSULTATION'];

    public function __construct(
        private readonly ProcurementAccess $access,
        private readonly WorkflowService $workflow,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     */
    public function create(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $orgId = (int) $input['organization_id'];
            $this->access->authorize($userId, $orgId, 'purchase.create');
            $fields = $this->headerFields($orgId, $input);

            $id = (int) DB::table('purchase_requests')->insertGetId($fields + [
                'organization_id' => $orgId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'DA'])->n,
                'created_by' => $userId,
            ]);
            $this->replaceItems($id, $input['items']);

            if (! empty($input['submit'])) {
                $this->submitLocked($id);
            }

            return $id;
        });
    }

    /**
     * Modification d'un brouillon (lignes remplacées si fournies). Les lignes
     * liées à une demande logistique gardent ce lien si leur produit reste.
     *
     * @param  array<string, mixed>  $input
     */
    public function update(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $pr = $this->lockDraft($userId, $id);
            $fields = $this->headerFields((int) $pr->organization_id, $input + [
                'department_id' => $pr->department_id,
                'justification' => $pr->justification,
                'budget_line' => $pr->budget_line,
                'currency' => $pr->currency,
            ]);
            DB::table('purchase_requests')->where('id', $id)->update($fields);
            if (isset($input['items'])) {
                $links = DB::table('purchase_request_items')->where('purchase_request_id', $id)
                    ->whereNotNull('request_item_id')->pluck('request_item_id', 'product_id')->all();
                DB::table('purchase_request_items')->where('purchase_request_id', $id)->delete();
                $this->replaceItems($id, $input['items'], $links);
            }
        });
    }

    /** Soumission : entrée dans le circuit de validation DEMANDE_ACHAT (RG-04). */
    public function submit(int $userId, int $id): void
    {
        $this->guard(function () use ($userId, $id) {
            $this->lockDraft($userId, $id);
            $this->submitLocked($id);
        });
    }

    /** @param  array{decision:string, comment?:string|null}  $input */
    public function decide(int $userId, int $id, array $input): void
    {
        $this->guard(function () use ($userId, $id, $input) {
            $pr = $this->lockVisible($userId, $id);
            if ($pr->status !== 'EN_VALIDATION' || $pr->current_step_id === null) {
                throw $this->invalidState('not_in_validation');
            }
            if ((int) $pr->created_by === $userId) {
                throw ApiProblem::forbidden('SEPARATION_TACHES'); // RG-02
            }
            if (! $this->access->canDecide($userId, $id)) {
                throw ApiProblem::forbidden();
            }
            $comment = $this->text($input['comment'] ?? null);
            $decision = $input['decision'];
            if ($decision !== 'APPROUVE' && ($comment === null || mb_strlen($comment) < 3)) {
                throw $this->rule('comment', 'MOTIF_REQUIS');
            }
            $stepId = (int) $pr->current_step_id;
            $this->workflow->record((int) $pr->organization_id, self::DOCUMENT_TYPE, $id, $stepId, $decision, $userId, $comment);

            $update = match (true) {
                $decision === 'REJETE' => ['status' => 'REJETEE', 'current_step_id' => null],
                $decision === 'RENVOYE' => ['status' => 'BROUILLON', 'current_step_id' => null],
                ($next = $this->workflow->nextStep($stepId)) !== null => ['current_step_id' => $next->id],
                default => ['status' => 'APPROUVEE', 'current_step_id' => null, 'approved_at' => now()],
            };
            DB::table('purchase_requests')->where('id', $id)->update($update);
        });
    }

    public function cancel(int $userId, int $id, string $reason): void
    {
        $this->guard(function () use ($userId, $id, $reason) {
            $pr = $this->lockVisible($userId, $id);
            $this->access->authorize($userId, (int) $pr->organization_id, 'purchase.create');
            if (! in_array($pr->status, self::CANCELLABLE, true)) {
                throw $this->invalidState('not_cancellable');
            }
            DB::table('purchase_requests')->where('id', $id)->update(['status' => 'ANNULEE', 'cancel_reason' => trim($reason)]);
        });
    }

    /**
     * Offre d'un fournisseur (une par fournisseur). La première offre fait
     * passer la demande approuvée en consultation.
     *
     * @param  array{supplier_id:int, total_amount:float|int|string, currency?:string|null, delivery_days?:int|null, valid_until?:string|null}  $input
     */
    public function addQuotation(int $userId, int $id, array $input): int
    {
        return $this->guard(function () use ($userId, $id, $input) {
            $pr = $this->lockQuoting($userId, $id);
            $supplier = DB::table('suppliers')->where('id', (int) $input['supplier_id'])->first();
            if ($supplier === null || ! $supplier->is_active) {
                throw $this->rule('supplier_id', 'FOURNISSEUR_INVALIDE');
            }
            if (DB::table('quotations')->where(['purchase_request_id' => $id, 'supplier_id' => $supplier->id])->exists()) {
                throw $this->rule('supplier_id', 'OFFRE_EN_DOUBLE');
            }
            $quotationId = (int) DB::table('quotations')->insertGetId([
                'purchase_request_id' => $id,
                'supplier_id' => $supplier->id,
                'total_amount' => $input['total_amount'],
                'currency' => $input['currency'] ?? $pr->currency,
                'delivery_days' => $input['delivery_days'] ?? null,
                'valid_until' => $input['valid_until'] ?? null,
            ]);
            if ($pr->status === 'APPROUVEE') {
                DB::table('purchase_requests')->where('id', $id)->update(['status' => 'EN_CONSULTATION']);
            }

            return $quotationId;
        });
    }

    public function deleteQuotation(int $userId, int $id, int $quotationId): void
    {
        $this->guard(function () use ($userId, $id, $quotationId) {
            $this->lockQuoting($userId, $id);
            $deleted = DB::table('quotations')->where(['id' => $quotationId, 'purchase_request_id' => $id])->delete();
            if ($deleted === 0) {
                throw new ApiProblem('INTROUVABLE', 404);
            }
            if (! DB::table('quotations')->where('purchase_request_id', $id)->exists()) {
                DB::table('purchase_requests')->where('id', $id)->update(['status' => 'APPROUVEE']);
            }
        });
    }

    /**
     * Choix motivé d'une seule offre (RG-30). Au-delà du seuil, trois offres
     * au minimum doivent avoir été reçues.
     */
    public function selectQuotation(int $userId, int $id, int $quotationId, string $reason): void
    {
        $this->guard(function () use ($userId, $id, $quotationId, $reason) {
            $pr = $this->lockQuoting($userId, $id);
            $quotation = DB::table('quotations')->where(['id' => $quotationId, 'purchase_request_id' => $id])->first();
            if ($quotation === null) {
                throw new ApiProblem('INTROUVABLE', 404);
            }
            if ($this->requiresCompetition($pr)) {
                $count = DB::table('quotations')->where('purchase_request_id', $id)->count();
                $min = (int) config('sigls.procurement.min_quotations', 3);
                if ($count < $min) {
                    throw new ApiProblem('REGLE_METIER', 422, [], [[
                        'field' => 'quotation_id', 'code' => 'RG-30',
                        'message' => __('procurement.rules.RG-30', ['min' => $min, 'count' => $count]),
                    ]]);
                }
            }
            DB::table('quotations')->where('purchase_request_id', $id)->where('is_selected', true)
                ->update(['is_selected' => false, 'selection_reason' => null]);
            DB::table('quotations')->where('id', $quotationId)->update(['is_selected' => true, 'selection_reason' => trim($reason)]);
        });
    }

    /** RG-30 : montant estimé au-delà du seuil paramétré. */
    public function requiresCompetition(object $pr): bool
    {
        return (float) $pr->estimated_amount >= (float) config('sigls.procurement.quotation_threshold', 5000);
    }

    /** Demande d'achat visible, verrouillée ; sinon 404. */
    public function lockVisible(int $userId, int $id): object
    {
        $pr = DB::table('purchase_requests')->where('id', $id)->lockForUpdate()->first();
        if ($pr === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeRead($userId, (int) $pr->organization_id);

        return $pr;
    }

    private function lockDraft(int $userId, int $id): object
    {
        $pr = $this->lockVisible($userId, $id);
        $this->access->authorize($userId, (int) $pr->organization_id, 'purchase.create');
        if ($pr->status !== 'BROUILLON') {
            throw $this->invalidState('not_draft');
        }

        return $pr;
    }

    private function lockQuoting(int $userId, int $id): object
    {
        $pr = $this->lockVisible($userId, $id);
        $this->access->authorize($userId, (int) $pr->organization_id, 'purchase.create');
        if (! in_array($pr->status, self::QUOTING, true)) {
            throw $this->invalidState('not_quoting');
        }

        return $pr;
    }

    private function submitLocked(int $id): void
    {
        $pr = DB::table('purchase_requests')->where('id', $id)->lockForUpdate()->first();
        if (! DB::table('purchase_request_items')->where('purchase_request_id', $id)->exists()) {
            throw $this->rule('items', 'LIGNES_REQUISES');
        }
        $amount = $this->refreshAmount($id);
        $definition = $this->workflow->definitionFor((int) $pr->organization_id, self::DOCUMENT_TYPE, $amount);
        if ($definition === null) {
            throw $this->rule('workflow', 'RG-04');
        }
        $step = $this->workflow->firstStep((int) $definition->id);
        DB::table('purchase_requests')->where('id', $id)->update(['status' => 'SOUMISE', 'submitted_at' => now()]);
        DB::table('purchase_requests')->where('id', $id)->update(['status' => 'EN_VALIDATION', 'current_step_id' => $step?->id]);
    }

    private function refreshAmount(int $id): float
    {
        $amount = (float) DB::selectOne(
            'SELECT COALESCE(SUM(quantity * COALESCE(estimated_unit_price, 0)), 0) AS a FROM purchase_request_items WHERE purchase_request_id = ?',
            [$id],
        )->a;
        DB::table('purchase_requests')->where('id', $id)->update(['estimated_amount' => round($amount, 2)]);

        return $amount;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<int|string, int|string>  $links  request_item_id par produit, à conserver
     */
    private function replaceItems(int $id, array $items, array $links = []): void
    {
        $seen = [];
        foreach ($items as $i => $line) {
            $productId = (int) $line['product_id'];
            $product = DB::table('products')->where('id', $productId)->first();
            if ($product === null || ! $product->is_active) {
                throw $this->rule("items.{$i}.product_id", 'PRODUIT_INVALIDE');
            }
            if (isset($seen[$productId])) {
                throw $this->rule("items.{$i}.product_id", 'PRODUIT_EN_DOUBLE');
            }
            $seen[$productId] = true;
            DB::table('purchase_request_items')->insert([
                'purchase_request_id' => $id,
                'product_id' => $productId,
                'quantity' => $line['quantity'],
                'estimated_unit_price' => $line['estimated_unit_price'] ?? $product->reference_price,
                'request_item_id' => $links[$productId] ?? null,
            ]);
        }
        $this->refreshAmount($id);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function headerFields(int $orgId, array $input): array
    {
        $departmentId = isset($input['department_id']) ? (int) $input['department_id'] : null;
        if ($departmentId !== null && ! DB::table('departments')->where(['id' => $departmentId, 'organization_id' => $orgId])->exists()) {
            throw $this->rule('department_id', 'DIRECTION_INVALIDE');
        }

        return [
            'department_id' => $departmentId,
            'justification' => $this->text($input['justification'] ?? null),
            'budget_line' => $this->text($input['budget_line'] ?? null),
            'currency' => $input['currency'] ?? 'USD',
        ];
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    public function rule(string $field, string $code): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __('procurement.rules.'.$code),
        ]]);
    }

    public function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __('procurement.state.'.$key),
        ]]);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $operation
     * @return T
     */
    private function guard(\Closure $operation): mixed
    {
        try {
            return DB::transaction($operation, 3);
        } catch (QueryException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            if ($state === '23505' && str_contains($e->getMessage(), 'quotations')) {
                throw $this->rule('supplier_id', 'OFFRE_EN_DOUBLE');
            }
            throw $e;
        }
    }
}
