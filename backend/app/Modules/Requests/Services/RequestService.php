<?php

namespace App\Modules\Requests\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Notifier;
use App\Modules\Core\Workflow\WorkflowService;
use App\Modules\Requests\Support\RequestAccess;
use App\Modules\Stock\Services\StockService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Cycle de vie d'une demande logistique (RG-20 à RG-24, docs/05-algorithmes.md §5.2) :
 * brouillon, soumission dans le circuit de validation, décisions par étape,
 * réservation FEFO tout ou rien à l'approbation finale, préparation,
 * expédition (sorties de stock), réception et clôture.
 *
 * Les transitions sont vérifiées ici et en base (trigger
 * check_request_transition, qui les historise avec leur motif).
 */
class RequestService
{
    public const DOCUMENT_TYPE = 'DEMANDE_LOGISTIQUE';

    public const PRIORITIES = ['NORMALE', 'HAUTE', 'URGENTE'];

    public const STATUSES = [
        'BROUILLON', 'SOUMISE', 'EN_VALIDATION', 'APPROUVEE', 'EN_PREPARATION', 'EXPEDIEE',
        'LIVREE', 'PARTIELLEMENT_SERVIE', 'CLOTUREE', 'REJETEE', 'ANNULEE',
    ];

    public const CANCELLABLE = ['BROUILLON', 'SOUMISE', 'APPROUVEE'];

    public function __construct(
        private readonly RequestAccess $access,
        private readonly WorkflowService $workflow,
        private readonly StockService $stock,
        private readonly Notifier $notifier,
    ) {}

    /**
     * Nouvelle demande au statut BROUILLON (ou soumise aussitôt).
     *
     * @param  array<string, mixed>  $input
     */
    public function create(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $department = $this->departmentFor($userId, (int) $input['department_id']);
            $orgId = (int) $department->organization_id;
            $fields = $this->headerFields($orgId, $department, $input);

            $id = (int) DB::table('logistics_requests')->insertGetId($fields + [
                'organization_id' => $orgId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'DEM'])->n,
                'requester_id' => $userId,
                'department_id' => $department->id,
            ]);
            $this->replaceItems($id, $input['items']);

            if (! empty($input['submit'])) {
                $this->submitLocked($userId, $id);
            }

            return $id;
        });
    }

    /**
     * Modification d'un brouillon par son auteur (lignes remplacées si fournies).
     *
     * @param  array<string, mixed>  $input
     */
    public function update(int $userId, int $requestId, array $input, ?int $version): void
    {
        $this->guard(function () use ($userId, $requestId, $input, $version) {
            $request = $this->lockOwnDraft($userId, $requestId, $version);
            $department = isset($input['department_id']) && (int) $input['department_id'] !== (int) $request->department_id
                ? $this->departmentFor($userId, (int) $input['department_id'])
                : DB::table('departments')->where('id', $request->department_id)->first();
            if ((int) $department->organization_id !== (int) $request->organization_id) {
                throw $this->rule('department_id', 'ORGANISATION_DIFFERENTE');
            }

            $fields = $this->headerFields((int) $request->organization_id, $department, $input + [
                'destination_site_id' => $request->destination_site_id,
                'preferred_warehouse_id' => $request->preferred_warehouse_id,
                'priority' => $request->priority,
                'needed_by' => $request->needed_by,
                'justification' => $request->justification,
                'allow_partial' => $request->allow_partial,
            ]);
            if (isset($input['items'])) {
                DB::table('request_items')->where('request_id', $requestId)->delete();
                $this->replaceItems($requestId, $input['items']);
            }
            DB::table('logistics_requests')->where('id', $requestId)->update($fields + ['department_id' => $department->id]);
            $this->refreshAmount($requestId);
        });
    }

    /** Soumission : entrée dans le circuit de validation (RG-04). */
    public function submit(int $userId, int $requestId, ?int $version): void
    {
        $this->guard(function () use ($userId, $requestId, $version) {
            $this->lockOwnDraft($userId, $requestId, $version);
            $this->submitLocked($userId, $requestId);
        });
    }

    /**
     * Décision du valideur de l'étape en cours. À la dernière étape,
     * l'approbation réserve le stock FEFO, tout ou rien (RG-21).
     *
     * @param  array{decision:string, comment?:string|null, allow_partial?:bool, allocation?:list<array{item_id:int, warehouse_id:int, quantity:float|int|string}>}  $input
     */
    public function decide(int $userId, int $requestId, array $input, ?int $version): void
    {
        try {
            $this->guard(function () use ($userId, $requestId, $input, $version) {
                $request = $this->access->findVisible($userId, $requestId, true);
                $this->checkVersion($request, $version);
                if ($request->status !== 'EN_VALIDATION' || $request->current_step_id === null) {
                    throw $this->invalidState('not_in_validation');
                }
                if ((int) $request->requester_id === $userId) {
                    throw ApiProblem::forbidden('SEPARATION_TACHES'); // RG-02
                }
                if (! $this->access->canDecide($userId, $requestId)) {
                    throw ApiProblem::forbidden();
                }

                $stepId = (int) $request->current_step_id;
                $comment = isset($input['comment']) ? trim((string) $input['comment']) : null;
                $decision = $input['decision'];
                if ($decision !== 'APPROUVE' && ($comment === null || mb_strlen($comment) < 3)) {
                    throw $this->rule('comment', 'MOTIF_REQUIS');
                }
                $this->workflow->record((int) $request->organization_id, self::DOCUMENT_TYPE, $requestId, $stepId, $decision, $userId, $comment);

                if ($decision === 'REJETE') {
                    $this->transition($requestId, 'REJETEE', $comment, ['current_step_id' => null, 'closed_at' => now()]);

                    return;
                }
                if ($decision === 'RENVOYE') {
                    $this->transition($requestId, 'BROUILLON', $comment, ['current_step_id' => null]);

                    return;
                }

                $next = $this->workflow->nextStep($stepId);
                if ($next !== null) {
                    // Niveau suivant : le statut reste EN_VALIDATION.
                    DB::table('logistics_requests')->where('id', $requestId)->update(['current_step_id' => $next->id]);
                    $this->notifyApprovers($requestId);

                    return;
                }
                $this->approveAndReserve($userId, $request, $input);
            });
        } catch (ApiProblem $e) {
            if ($e->problemCode !== 'STOCK_CHANGED') {
                throw $e;
            }
            // Transaction annulée : aucune réservation partielle ne subsiste.
            // Nouvelle proposition calculée sur le stock à jour.
            $request = DB::table('logistics_requests')->where('id', $requestId)->first();
            throw new ApiProblem('STOCK_CHANGED', 409, [], $e->errors, ['proposal' => $this->availability($request)]);
        }
    }

    /** APPROUVEE → EN_PREPARATION ; les réservations expirées sont refaites si possible. */
    public function prepare(int $userId, int $requestId, ?int $version): void
    {
        $this->guard(function () use ($userId, $requestId, $version) {
            $request = $this->lockForExecution($userId, $requestId, $version, 'APPROUVEE');
            $this->topUpReservations($userId, $request);
            $this->transition($requestId, 'EN_PREPARATION', null);
        });
    }

    /**
     * Expédition (RG-23) : les réservations sont consommées et deviennent des
     * sorties SORTIE_DEMANDE, lot par lot ; une expédition est créée.
     *
     * @param  array{carrier?:string|null, waybill_number?:string|null, comment?:string|null}  $input
     * @return int identifiant de l'expédition
     */
    public function ship(int $userId, int $requestId, array $input, ?int $version): int
    {
        return $this->guard(function () use ($userId, $requestId, $input, $version) {
            $request = $this->lockForExecution($userId, $requestId, $version, 'EN_PREPARATION');
            $this->topUpReservations($userId, $request);

            $shipped = $this->stock->consumeRequestReservations($requestId, (string) $request->number, $userId);
            if ($shipped === []) {
                throw $this->invalidState('nothing_to_ship');
            }
            foreach ($shipped as $itemId => $milli) {
                DB::update('UPDATE request_items SET qty_shipped = qty_shipped + ?, qty_reserved = qty_reserved - ? WHERE id = ?',
                    [StockService::fromMilli($milli), StockService::fromMilli($milli), $itemId]);
            }

            $shipmentId = (int) DB::table('shipments')->insertGetId([
                'organization_id' => $request->organization_id,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$request->organization_id, 'EXP'])->n,
                'request_id' => $requestId,
                'carrier' => $this->text($input['carrier'] ?? null),
                'waybill_number' => $this->text($input['waybill_number'] ?? null),
                'status' => 'EN_TRANSIT',
                'dispatched_at' => now(),
            ]);
            $this->transition($requestId, 'EXPEDIEE', $this->text($input['comment'] ?? null));

            return $shipmentId;
        });
    }

    /**
     * Confirmation de réception par le bénéficiaire (RG-23). Un écart avec
     * l'expédié exige un motif. La demande est clôturée si tout ce qui était
     * demandé est reçu, sinon elle reste PARTIELLEMENT_SERVIE (reliquat).
     *
     * @param  array{lines?:list<array{item_id:int, qty_received:float|int|string, reason?:string|null}>, comment?:string|null}  $input
     */
    public function receive(int $userId, int $requestId, array $input, ?int $version): void
    {
        $this->guard(function () use ($userId, $requestId, $input, $version) {
            $request = $this->access->findVisible($userId, $requestId, true);
            $this->checkVersion($request, $version);
            if ($request->status !== 'EXPEDIEE') {
                throw $this->invalidState('not_shipped');
            }
            if (! $this->access->canReceive($userId, $request)) {
                throw ApiProblem::forbidden();
            }

            $items = DB::table('request_items')->where('request_id', $requestId)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $given = [];
            foreach ($input['lines'] ?? [] as $i => $line) {
                $itemId = (int) $line['item_id'];
                if (! $items->has($itemId)) {
                    throw $this->rule("lines.{$i}.item_id", 'LIGNE_INCONNUE');
                }
                $given[$itemId] = [$i, $line];
            }

            $gaps = [];
            $complete = true;
            foreach ($items as $itemId => $item) {
                $shipped = StockService::milli($item->qty_shipped);
                [$i, $line] = $given[$itemId] ?? [null, null];
                $received = $line === null ? $shipped : StockService::milli($line['qty_received']);
                if ($received > $shipped) {
                    throw $this->rule("lines.{$i}.qty_received", 'RECU_SUPERIEUR_EXPEDIE');
                }
                if ($received < $shipped) {
                    $reason = $this->text($line['reason'] ?? null);
                    if ($reason === null) {
                        throw $this->rule("lines.{$i}.reason", 'MOTIF_ECART_REQUIS');
                    }
                    $gaps[] = DB::table('products')->where('id', $item->product_id)->value('code').' : '
                        .StockService::fromMilli($shipped - $received).' ('.$reason.')';
                }
                if ($received < StockService::milli($item->qty_requested)) {
                    $complete = false;
                }
                DB::table('request_items')->where('id', $itemId)->update(['qty_received' => StockService::fromMilli($received)]);
            }

            DB::table('shipments')->where('request_id', $requestId)->where('status', 'EN_TRANSIT')->update([
                'status' => $gaps === [] ? 'LIVREE' : 'LIVREE_AVEC_ECART',
                'delivered_at' => now(),
                'received_by_name' => DB::table('users')->where('id', $userId)->value('full_name'),
            ]);

            $comment = $this->text($input['comment'] ?? null);
            $reason = trim(implode(' ; ', array_filter([$comment, $gaps === [] ? null : __('requests.gap_prefix').' '.implode(' ; ', $gaps)])));
            $this->transition($requestId, 'LIVREE', $reason === '' ? null : mb_substr($reason, 0, 2000));
            if ($complete) {
                $this->transition($requestId, 'CLOTUREE', null, ['closed_at' => now()]);
            } else {
                $this->transition($requestId, 'PARTIELLEMENT_SERVIE', null);
            }
        });
    }

    /** Annulation motivée ; les réservations sont libérées. */
    public function cancel(int $userId, int $requestId, string $reason, ?int $version): void
    {
        $this->guard(function () use ($userId, $requestId, $reason, $version) {
            $request = $this->access->findVisible($userId, $requestId, true);
            $this->checkVersion($request, $version);
            if (! in_array($request->status, self::CANCELLABLE, true)) {
                throw $this->invalidState('not_cancellable');
            }
            if ((int) $request->requester_id !== $userId && ! $this->access->canManage($userId, $requestId)) {
                throw ApiProblem::forbidden();
            }
            $this->releaseReservations($requestId);
            $this->transition($requestId, 'ANNULEE', $reason, ['current_step_id' => null, 'closed_at' => now()]);
        });
    }

    /** Clôture d'une demande partiellement servie : le reliquat est abandonné. */
    public function close(int $userId, int $requestId, ?string $reason, ?int $version): void
    {
        $this->guard(function () use ($userId, $requestId, $reason, $version) {
            $request = $this->access->findVisible($userId, $requestId, true);
            $this->checkVersion($request, $version);
            if (! in_array($request->status, ['PARTIELLEMENT_SERVIE', 'LIVREE'], true)) {
                throw $this->invalidState('not_closable');
            }
            if ((int) $request->requester_id !== $userId && ! $this->access->canManage($userId, $requestId)) {
                throw ApiProblem::forbidden();
            }
            $this->transition($requestId, 'CLOTUREE', $this->text($reason), ['closed_at' => now()]);
        });
    }

    /**
     * Proposition d'allocation par ligne (docs/05-algorithmes.md §5.1) :
     * entrepôt préféré s'il couvre tout, puis entrepôts de la province de
     * destination, puis entrepôts centraux, sinon celui qui en a le plus.
     * Le choix final reste humain.
     *
     * @return list<array<string, mixed>>
     */
    public function availability(object $request): array
    {
        $date = $request->needed_by ?? now()->toDateString();
        $province = DB::table('sites')->where('id', $request->destination_site_id)->value('province_id');
        $warehouses = DB::table('warehouses as w')
            ->join('sites as s', 's.id', '=', 'w.site_id')
            ->join('organization_modules as om', fn ($j) => $j->on('om.organization_id', '=', 'w.organization_id')
                ->where('om.module_code', '=', 'STK')->where('om.enabled', '=', true))
            ->where('w.organization_id', $request->organization_id)->where('w.is_active', true)->where('s.is_active', true)
            ->orderBy('w.code')
            ->get(['w.id', 'w.code', 'w.name', 'w.warehouse_type', 'w.is_frozen', 's.province_id']);

        $items = DB::table('request_items as ri')
            ->join('products as p', 'p.id', '=', 'ri.product_id')
            ->where('ri.request_id', $request->id)->orderBy('ri.id')
            ->select('ri.id', 'ri.product_id', 'ri.qty_requested', 'p.code', 'p.unit_code')
            ->selectRaw('sigls.label(p.name, ?) AS name', [app()->getLocale()])
            ->get();

        $out = [];
        foreach ($items as $item) {
            $wanted = StockService::milli($item->qty_requested);
            $stock = [];
            foreach ($warehouses as $w) {
                $available = $w->is_frozen ? 0 : StockService::milli(DB::selectOne(
                    'SELECT COALESCE(SUM(qty_available), 0) AS q FROM sigls.fefo_candidates(?, ?, ?::date)',
                    [$item->product_id, $w->id, $date],
                )->q);
                $stock[] = ['w' => $w, 'available' => $available];
            }

            $covers = fn (array $s) => $s['available'] >= $wanted;
            $choice = null;
            foreach ([
                fn (array $s) => (int) $s['w']->id === (int) $request->preferred_warehouse_id,
                fn (array $s) => (int) $s['w']->province_id === (int) $province,
                fn (array $s) => $s['w']->warehouse_type === 'CENTRAL',
            ] as $rank) {
                foreach ($stock as $s) {
                    if ($rank($s) && $covers($s)) {
                        $choice = $s;
                        break 2;
                    }
                }
            }
            if ($choice === null) {
                foreach ($stock as $s) {
                    if ($s['available'] > 0 && ($choice === null || $s['available'] > $choice['available'])) {
                        $choice = $s;
                    }
                }
            }

            $out[] = [
                'item_id' => (int) $item->id,
                'product' => ['id' => (int) $item->product_id, 'code' => $item->code, 'name' => $item->name, 'unit_code' => $item->unit_code],
                'qty_requested' => (float) $item->qty_requested,
                'proposal' => $choice === null ? null : [
                    'warehouse_id' => (int) $choice['w']->id,
                    'quantity' => min($wanted, $choice['available']) / 1000,
                ],
                'warehouses' => array_map(fn (array $s) => [
                    'id' => (int) $s['w']->id, 'code' => $s['w']->code, 'name' => $s['w']->name,
                    'is_frozen' => (bool) $s['w']->is_frozen, 'qty_available' => $s['available'] / 1000,
                ], $stock),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------

    /** @param  array<string, mixed>  $input */
    private function approveAndReserve(int $userId, object $request, array $input): void
    {
        $requestId = (int) $request->id;
        $items = DB::table('request_items')->where('request_id', $requestId)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $allowPartial = (bool) $request->allow_partial || ! empty($input['allow_partial']);

        $allocation = $input['allocation'] ?? null;
        if ($allocation === null) {
            $allocation = [];
            foreach ($this->availability($request) as $line) {
                if ($line['proposal'] !== null) {
                    $allocation[] = ['item_id' => $line['item_id']] + $line['proposal'];
                }
            }
        }

        $allowedWarehouses = DB::table('warehouses as w')
            ->join('sites as s', 's.id', '=', 'w.site_id')
            ->where('w.organization_id', $request->organization_id)->where('w.is_active', true)->where('s.is_active', true)
            ->pluck('w.id')->map(fn ($id) => (int) $id)->all();

        $plan = [];
        foreach ($allocation as $i => $line) {
            $itemId = (int) $line['item_id'];
            $warehouseId = (int) $line['warehouse_id'];
            $qty = StockService::milli($line['quantity']);
            if (! $items->has($itemId)) {
                throw $this->rule("allocation.{$i}.item_id", 'LIGNE_INCONNUE');
            }
            if (isset($plan[$itemId])) {
                throw $this->rule("allocation.{$i}.item_id", 'UN_ENTREPOT_PAR_LIGNE');
            }
            if (! in_array($warehouseId, $allowedWarehouses, true)) {
                throw $this->rule("allocation.{$i}.warehouse_id", 'ENTREPOT_INVALIDE');
            }
            if ($qty > StockService::milli($items[$itemId]->qty_requested)) {
                throw $this->rule("allocation.{$i}.quantity", 'QUANTITE_SUPERIEURE_DEMANDE');
            }
            $plan[$itemId] = [$warehouseId, $qty];
        }

        $short = [];
        foreach ($items as $itemId => $item) {
            $qty = $plan[$itemId][1] ?? 0;
            if ($qty < StockService::milli($item->qty_requested)) {
                $short[$itemId] = StockService::milli($item->qty_requested) - $qty;
            }
        }
        if (array_sum(array_map(fn ($p) => $p[1], $plan)) === 0) {
            throw $this->rule('allocation', 'RIEN_A_SERVIR');
        }
        if ($short !== [] && ! $allowPartial) {
            throw $this->rule('allocation', 'RG-21');
        }

        // Ordre global (entrepôt, produit) : pas d'interblocage entre deux approbations.
        uksort($plan, fn ($a, $b) => [$plan[$a][0], $items[$a]->product_id] <=> [$plan[$b][0], $items[$b]->product_id]);
        [$ttl, $priority] = $this->reservationTerms($request);
        $operation = $request->emergency_operation_id === null ? null : (int) $request->emergency_operation_id;
        foreach ($plan as $itemId => [$warehouseId, $qty]) {
            if ($qty > 0) {
                // Le stock retenu pour l'opération (préemption) sert d'abord ses propres demandes.
                $held = $operation === null ? 0 : $this->stock->releaseOperationHold($operation, $warehouseId, (int) $items[$itemId]->product_id);
                $this->stock->reserveForRequestItem($itemId, $warehouseId, $qty, $userId, $ttl, $priority, $request->needed_by ?? now()->toDateString());
                if ($held > $qty) {
                    $this->stock->preemptForOperation($operation, $warehouseId, (int) $items[$itemId]->product_id, $held - $qty, $userId, $ttl, false);
                }
            }
        }
        foreach ($items as $itemId => $item) {
            DB::table('request_items')->where('id', $itemId)->update([
                'qty_approved' => StockService::fromMilli($plan[$itemId][1] ?? 0),
                'source_warehouse_id' => $plan[$itemId][0] ?? $item->source_warehouse_id,
            ]);
        }

        $this->transition($requestId, 'APPROUVEE', $this->text($input['comment'] ?? null), [
            'current_step_id' => null, 'approved_at' => now(), 'allow_partial' => $allowPartial,
        ]);
        if ($short !== []) {
            $this->createProcurementNeed($userId, $request, $items->all(), $short);
        }
    }

    /**
     * RG-24 : les quantités non servies deviennent un besoin
     * d'approvisionnement (demande d'achat en brouillon liée à la demande).
     *
     * @param  array<int, object>  $items
     * @param  array<int, int>  $short  quantité manquante (millièmes) par ligne
     */
    private function createProcurementNeed(int $userId, object $request, array $items, array $short): void
    {
        $orgId = (int) $request->organization_id;
        $prId = (int) DB::table('purchase_requests')->insertGetId([
            'organization_id' => $orgId,
            'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'DA'])->n,
            'origin_request_id' => $request->id,
            'department_id' => $request->department_id,
            'created_by' => $userId,
        ]);
        $total = 0.0;
        foreach ($short as $itemId => $milli) {
            $price = DB::table('products')->where('id', $items[$itemId]->product_id)->value('reference_price');
            DB::table('purchase_request_items')->insert([
                'purchase_request_id' => $prId,
                'product_id' => $items[$itemId]->product_id,
                'quantity' => StockService::fromMilli($milli),
                'estimated_unit_price' => $price,
                'request_item_id' => $itemId,
            ]);
            $total += ($milli / 1000) * (float) ($price ?? 0);
        }
        DB::table('purchase_requests')->where('id', $prId)->update(['estimated_amount' => round($total, 2)]);
    }

    /**
     * RG-50 : demande privée de sa réservation par une préemption
     * d'urgence. Elle revient à la dernière étape de son circuit, où le
     * valideur décide à nouveau sur le stock disponible.
     */
    public function returnToArbitration(int $requestId, string $reason): void
    {
        $step = DB::table('approvals as a')->join('workflow_steps as st', 'st.id', '=', 'a.workflow_step_id')
            ->where(['a.document_type' => self::DOCUMENT_TYPE, 'a.document_id' => $requestId])
            ->orderByDesc('a.id')->value('st.workflow_id');
        $last = $step === null ? null : DB::table('workflow_steps')->where('workflow_id', $step)->orderByDesc('step_order')->value('id');
        $this->transition($requestId, 'EN_VALIDATION', $reason, ['current_step_id' => $last, 'approved_at' => null]);
    }

    /** Refait les réservations expirées (RG-22) avant préparation ou expédition. */
    private function topUpReservations(int $userId, object $request): void
    {
        [$ttl, $priority] = $this->reservationTerms($request);
        $items = DB::table('request_items')->where('request_id', $request->id)
            ->orderBy('source_warehouse_id')->orderBy('product_id')->lockForUpdate()->get();
        foreach ($items as $item) {
            $missing = StockService::milli($item->qty_approved ?? 0) - StockService::milli($item->qty_reserved) - StockService::milli($item->qty_shipped);
            if ($missing > 0 && $item->source_warehouse_id !== null) {
                $this->stock->reserveForRequestItem((int) $item->id, (int) $item->source_warehouse_id, $missing, $userId, $ttl, $priority, now()->toDateString());
            }
        }
    }

    private function releaseReservations(int $requestId): void
    {
        $this->stock->releaseRequestReservations($requestId);
        DB::table('request_items')->where('request_id', $requestId)->update(['qty_reserved' => 0]);
    }

    /** @return array{0:string, 1:int} durée de réservation (intervalle SQL) et priorité */
    private function reservationTerms(object $request): array
    {
        $emergency = $request->emergency_operation_id !== null;
        $hours = (int) config($emergency ? 'sigls.requests.emergency_reservation_ttl_hours' : 'sigls.requests.reservation_ttl_hours');
        $priorities = (array) config('sigls.requests.priorities');

        return [$hours.' hours', (int) ($emergency ? $priorities['URGENCE'] : ($priorities[$request->priority] ?? 5))];
    }

    private function submitLocked(int $userId, int $requestId): void
    {
        $request = DB::table('logistics_requests')->where('id', $requestId)->lockForUpdate()->first();
        if (! DB::table('request_items')->where('request_id', $requestId)->exists()) {
            throw $this->rule('items', 'LIGNES_REQUISES');
        }
        $amount = $this->refreshAmount($requestId);
        $definition = $this->workflow->definitionFor((int) $request->organization_id, self::DOCUMENT_TYPE, $amount, $request->emergency_operation_id !== null);
        if ($definition === null) {
            throw $this->rule('workflow', 'RG-04');
        }
        $step = $this->workflow->firstStep((int) $definition->id);

        $this->transition($requestId, 'SOUMISE', null, ['submitted_at' => now()]);
        $this->transition($requestId, 'EN_VALIDATION', null, ['current_step_id' => $step?->id]);
    }

    private function refreshAmount(int $requestId): float
    {
        $amount = (float) DB::selectOne(
            'SELECT COALESCE(SUM(ri.qty_requested * COALESCE(p.reference_price, 0)), 0) AS a
               FROM request_items ri JOIN products p ON p.id = ri.product_id WHERE ri.request_id = ?',
            [$requestId],
        )->a;
        DB::table('logistics_requests')->where('id', $requestId)->update(['estimated_amount' => round($amount, 2)]);

        return $amount;
    }

    /** @param  list<array<string, mixed>>  $items */
    private function replaceItems(int $requestId, array $items): void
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
            DB::table('request_items')->insert([
                'request_id' => $requestId,
                'product_id' => $productId,
                'qty_requested' => $line['qty_requested'],
                'comment' => $this->text($line['comment'] ?? null),
            ]);
        }
        $this->refreshAmount($requestId);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function headerFields(int $orgId, object $department, array $input): array
    {
        $siteId = isset($input['destination_site_id']) ? (int) $input['destination_site_id'] : (int) ($department->site_id ?? 0);
        $site = DB::table('sites')->where(['id' => $siteId, 'organization_id' => $orgId, 'is_active' => true])->first();
        if ($site === null) {
            throw $this->rule('destination_site_id', 'SITE_INVALIDE');
        }
        $warehouseId = isset($input['preferred_warehouse_id']) ? (int) $input['preferred_warehouse_id'] : null;
        if ($warehouseId !== null && ! DB::table('warehouses')->where(['id' => $warehouseId, 'organization_id' => $orgId, 'is_active' => true])->exists()) {
            throw $this->rule('preferred_warehouse_id', 'ENTREPOT_INVALIDE');
        }

        // Demande rattachée à une opération d'urgence en cours de la même organisation (RG-50, RG-51).
        $operation = isset($input['emergency_operation_id']) ? (int) $input['emergency_operation_id'] : null;
        if ($operation !== null && ! DB::table('emergency_operations')->where(['id' => $operation, 'organization_id' => $orgId])
            ->whereIn('status', ['PREPARATION', 'ACTIVE', 'DESESCALADE'])->exists()) {
            throw $this->rule('emergency_operation_id', 'URGENCE_INVALIDE');
        }

        return [
            'emergency_operation_id' => $operation,
            'destination_site_id' => $site->id,
            'preferred_warehouse_id' => $warehouseId,
            'priority' => $input['priority'] ?? 'NORMALE',
            'needed_by' => $input['needed_by'] ?? null,
            'justification' => $this->text($input['justification'] ?? null),
            'allow_partial' => (bool) ($input['allow_partial'] ?? false),
        ];
    }

    private function departmentFor(int $userId, int $departmentId): object
    {
        foreach ($this->access->departmentsForCreation($userId) as $d) {
            if ((int) $d->id === $departmentId) {
                return $d;
            }
        }
        $orgId = DB::table('departments')->where('id', $departmentId)->value('organization_id');
        if ($orgId !== null && ! $this->access->moduleEnabled((int) $orgId)) {
            throw ApiProblem::forbidden('MODULE_INACTIF');
        }
        throw ApiProblem::forbidden();
    }

    private function lockOwnDraft(int $userId, int $requestId, ?int $version): object
    {
        $request = $this->access->findVisible($userId, $requestId, true);
        $this->checkVersion($request, $version);
        if ((int) $request->requester_id !== $userId) {
            throw ApiProblem::forbidden();
        }
        if ($request->status !== 'BROUILLON') {
            throw $this->invalidState('not_draft');
        }

        return $request;
    }

    private function lockForExecution(int $userId, int $requestId, ?int $version, string $status): object
    {
        $request = $this->access->findVisible($userId, $requestId, true);
        $this->checkVersion($request, $version);
        if ($request->status !== $status) {
            throw $this->invalidState($status === 'APPROUVEE' ? 'not_approved' : 'not_in_preparation');
        }
        if (! $this->access->canExecute($userId, $requestId)) {
            throw ApiProblem::forbidden();
        }

        return $request;
    }

    private function checkVersion(object $request, ?int $version): void
    {
        if ($version !== null && $version !== (int) $request->version) {
            throw new ApiProblem('VERSION', 409, [], [], ['current_version' => (int) $request->version]);
        }
    }

    /**
     * Changement de statut ; le trigger vérifie la transition (RG-20) et
     * l'historise avec l'auteur et le motif.
     *
     * @param  array<string, mixed>  $extra
     */
    private function transition(int $requestId, string $to, ?string $reason, array $extra = []): void
    {
        DB::select("SELECT set_config('app.transition_reason', ?, true)", [$reason ?? '']);
        DB::table('logistics_requests')->where('id', $requestId)->update(['status' => $to] + $extra);
        DB::select("SELECT set_config('app.transition_reason', '', true)");
        $this->notifyTransition($requestId, $to, $reason);
    }

    /** Notifications du circuit : valideurs de l'étape en cours, puis demandeur à chaque décision. */
    private function notifyTransition(int $requestId, string $to, ?string $reason): void
    {
        if ($to === 'EN_VALIDATION') {
            $this->notifyApprovers($requestId);

            return;
        }
        $template = ['APPROUVEE' => 'approved', 'REJETEE' => 'rejected', 'BROUILLON' => 'returned', 'EXPEDIEE' => 'shipped'][$to] ?? null;
        if ($template === null) {
            return;
        }
        $request = DB::table('logistics_requests')->where('id', $requestId)->first(['number', 'requester_id']);
        $this->notifier->send([(int) $request->requester_id], 'VALIDATION', "request.{$template}",
            ['number' => $request->number, 'reason' => $reason ?? '—'], "/requests/{$requestId}",
            $to === 'REJETEE' ? 'ATTENTION' : 'INFO');
    }

    /** Prévient les utilisateurs qui peuvent décider sur l'étape en cours (périmètre compris). */
    public function notifyApprovers(int $requestId): void
    {
        $request = DB::table('logistics_requests as lr')->join('users as u', 'u.id', '=', 'lr.requester_id')
            ->join('sites as s', 's.id', '=', 'lr.destination_site_id')->join('workflow_steps as st', 'st.id', '=', 'lr.current_step_id')
            ->where('lr.id', $requestId)->where('lr.status', 'EN_VALIDATION')
            ->first(['lr.number', 'lr.current_step_id', 'lr.emergency_operation_id', 'u.full_name', 's.name as site', 'st.name as step', 'st.approver_role_id']);
        if ($request === null) {
            return;
        }
        $approvers = DB::table('user_role_scopes')->where('role_id', $request->approver_role_id)->distinct()->orderBy('user_id')->pluck('user_id')
            ->map(fn ($id) => (int) $id)->filter(fn (int $id) => $this->access->canDecide($id, $requestId))->values()->all();
        $this->notifier->send($approvers, 'VALIDATION', 'request.to_validate',
            ['number' => $request->number, 'requester' => $request->full_name, 'destination' => $request->site, 'step' => $request->step],
            "/requests/{$requestId}", $request->emergency_operation_id !== null ? 'CRITIQUE' : 'ATTENTION');
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function rule(string $field, string $code): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __('requests.rules.'.$code),
        ]]);
    }

    private function invalidState(string $key): ApiProblem
    {
        return new ApiProblem('ETAT_INVALIDE', 409, [], [[
            'field' => 'status', 'code' => 'ETAT_INVALIDE', 'message' => __('requests.state.'.$key),
        ]]);
    }

    /**
     * Transaction avec reprise sur interblocage, et traduction des refus de
     * la base en erreurs métier.
     *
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
            $message = $e->getMessage();

            throw match (true) {
                $state === 'P0002' && str_contains($message, 'STOCK_INSUFFISANT') => new ApiProblem('STOCK_CHANGED', 409, [], [[
                    'field' => 'allocation', 'code' => 'STOCK_INSUFFISANT', 'message' => __('requests.stock_changed'),
                ]]),
                $state === '23514' && str_contains($message, 'balance_') => new ApiProblem('STOCK_INSUFFISANT', 409, [], [[
                    'field' => 'quantity', 'code' => 'STOCK_INSUFFISANT', 'message' => __('stock.balance_would_be_negative'),
                ]]),
                $state === 'P0001' && str_contains($message, 'Transition') => $this->invalidState('transition'),
                $state === 'P0001' && str_contains($message, 'gelé') => new ApiProblem('ENTREPOT_GELE', 409),
                $state === 'P0001' && str_contains($message, 'sortie interdite') => new ApiProblem('LOT_NON_DISPONIBLE', 409),
                default => $e,
            };
        }
    }
}
