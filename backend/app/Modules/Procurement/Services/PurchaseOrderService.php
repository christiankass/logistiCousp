<?php

namespace App\Modules\Procurement\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Procurement\Support\ProcurementAccess;
use App\Modules\Stock\Services\StockService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Bons de commande et réceptions (module ACH).
 *
 * Cycle du bon : A_VALIDER (créé depuis une demande d'achat approuvée)
 * → VALIDE (par un autre utilisateur que son auteur, RG-02) → ENVOYE au
 * fournisseur → PARTIELLEMENT_RECU / RECU au fil des livraisons ; un bon
 * partiellement reçu peut être CLOTURE (reliquat abandonné). ANNULE tant
 * que rien n'est reçu ; la demande d'achat redevient alors commandable.
 *
 * Une réception validée crée les lots et les mouvements RECEPTION via
 * StockService (seul point d'écriture du stock) et ne peut pas dépasser
 * le reste à recevoir (RG-31).
 */
class PurchaseOrderService
{
    public const STATUSES = ['A_VALIDER', 'VALIDE', 'ENVOYE', 'PARTIELLEMENT_RECU', 'RECU', 'CLOTURE', 'ANNULE'];

    public const RECEIVABLE = ['ENVOYE', 'PARTIELLEMENT_RECU'];

    public const CANCELLABLE = ['A_VALIDER', 'VALIDE', 'ENVOYE'];

    public function __construct(
        private readonly ProcurementAccess $access,
        private readonly PurchaseRequestService $requests,
        private readonly StockService $stock,
    ) {}

    /**
     * Bon de commande issu d'une demande d'achat approuvée. Le fournisseur
     * est celui de l'offre retenue ; sans offre retenue (sous le seuil
     * RG-30 seulement), il est choisi directement.
     *
     * @param  array{purchase_request_id:int, supplier_id?:int|null, delivery_warehouse_id:int, expected_date?:string|null, lines?:list<array{purchase_request_item_id:int, unit_price?:float|int|string|null, quantity?:float|int|string|null}>}  $input
     */
    public function create(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $pr = $this->requests->lockVisible($userId, (int) $input['purchase_request_id']);
            $orgId = (int) $pr->organization_id;
            $this->access->authorize($userId, $orgId, 'purchase.create');
            if (! in_array($pr->status, PurchaseRequestService::QUOTING, true)) {
                throw $this->requests->invalidState('not_orderable');
            }

            $quotation = DB::table('quotations')->where(['purchase_request_id' => $pr->id, 'is_selected' => true])->first();
            if ($quotation === null && $this->requests->requiresCompetition($pr)) {
                throw new ApiProblem('REGLE_METIER', 422, [], [[
                    'field' => 'quotation_id', 'code' => 'RG-30',
                    'message' => __('procurement.rules.RG-30_selection', ['min' => (int) config('sigls.procurement.min_quotations', 3)]),
                ]]);
            }
            if ($quotation === null && DB::table('quotations')->where('purchase_request_id', $pr->id)->exists()) {
                throw $this->requests->rule('quotation_id', 'OFFRE_A_RETENIR');
            }
            $supplierId = $quotation !== null ? (int) $quotation->supplier_id : (int) ($input['supplier_id'] ?? 0);
            $supplier = DB::table('suppliers')->where('id', $supplierId)->first();
            if ($supplier === null || ! $supplier->is_active) {
                throw $this->requests->rule('supplier_id', 'FOURNISSEUR_INVALIDE');
            }
            $warehouseId = (int) $input['delivery_warehouse_id'];
            $warehouseOk = DB::table('warehouses as w')->join('sites as s', 's.id', '=', 'w.site_id')
                ->where(['w.id' => $warehouseId, 'w.organization_id' => $orgId, 'w.is_active' => true, 's.is_active' => true])->exists();
            if (! $warehouseOk) {
                throw $this->requests->rule('delivery_warehouse_id', 'ENTREPOT_INVALIDE');
            }

            $prItems = DB::table('purchase_request_items')->where('purchase_request_id', $pr->id)->orderBy('id')->get()->keyBy('id');
            $given = [];
            foreach ($input['lines'] ?? [] as $i => $line) {
                $itemId = (int) $line['purchase_request_item_id'];
                if (! $prItems->has($itemId)) {
                    throw $this->requests->rule("lines.{$i}.purchase_request_item_id", 'LIGNE_INCONNUE');
                }
                $given[$itemId] = $line;
            }

            $poId = (int) DB::table('purchase_orders')->insertGetId([
                'organization_id' => $orgId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'BC'])->n,
                'purchase_request_id' => $pr->id,
                'quotation_id' => $quotation?->id,
                'supplier_id' => $supplier->id,
                'delivery_warehouse_id' => $warehouseId,
                'status' => 'A_VALIDER',
                'currency' => $quotation->currency ?? $pr->currency,
                'expected_date' => $input['expected_date'] ?? null,
                'created_by' => $userId,
            ]);
            $total = 0;
            foreach ($prItems as $itemId => $item) {
                $line = $given[$itemId] ?? [];
                $qty = isset($line['quantity']) ? StockService::milli($line['quantity']) : StockService::milli($item->quantity);
                if ($qty <= 0) {
                    continue; // ligne non commandée
                }
                $price = $line['unit_price'] ?? $item->estimated_unit_price;
                if ($price === null) {
                    throw $this->requests->rule("lines.{$itemId}.unit_price", 'PRIX_REQUIS');
                }
                DB::table('purchase_order_items')->insert([
                    'purchase_order_id' => $poId,
                    'product_id' => $item->product_id,
                    'qty_ordered' => StockService::fromMilli($qty),
                    'unit_price' => $price,
                ]);
                $total += (int) round($qty * (float) $price / 10); // centimes
            }
            if (! DB::table('purchase_order_items')->where('purchase_order_id', $poId)->exists()) {
                throw $this->requests->rule('lines', 'LIGNES_REQUISES');
            }
            DB::table('purchase_orders')->where('id', $poId)->update(['total_amount' => number_format($total / 100, 2, '.', '')]);
            DB::table('purchase_requests')->where('id', $pr->id)->update(['status' => 'COMMANDEE']);

            return $poId;
        });
    }

    /** Validation (ou rejet motivé) du bon par un autre utilisateur que son auteur (RG-02). */
    public function approve(int $userId, int $id, string $decision, ?string $comment): void
    {
        $this->guard(function () use ($userId, $id, $decision, $comment) {
            $po = $this->lockVisible($userId, $id);
            if ($po->status !== 'A_VALIDER') {
                throw $this->requests->invalidState('po_not_to_validate');
            }
            if ((int) $po->created_by === $userId) {
                throw ApiProblem::forbidden('SEPARATION_TACHES');
            }
            $this->access->authorize($userId, (int) $po->organization_id, 'purchase.validate');
            $comment = $comment === null || trim($comment) === '' ? null : trim($comment);
            if ($decision === 'APPROUVE') {
                DB::table('purchase_orders')->where('id', $id)->update([
                    'status' => 'VALIDE', 'validated_by' => $userId, 'validated_at' => now(),
                ]);

                return;
            }
            if ($comment === null || mb_strlen($comment) < 3) {
                throw $this->requests->rule('comment', 'MOTIF_REQUIS');
            }
            $this->cancelLocked($po, $comment);
        });
    }

    /** Envoi au fournisseur : le bon devient réceptionnable. */
    public function send(int $userId, int $id): void
    {
        $this->guard(function () use ($userId, $id) {
            $po = $this->lockVisible($userId, $id);
            $this->access->authorize($userId, (int) $po->organization_id, 'purchase.create');
            if ($po->status !== 'VALIDE') {
                throw $this->requests->invalidState('po_not_validated');
            }
            DB::table('purchase_orders')->where('id', $id)->update(['status' => 'ENVOYE', 'sent_at' => now()]);
        });
    }

    public function cancel(int $userId, int $id, string $reason): void
    {
        $this->guard(function () use ($userId, $id, $reason) {
            $po = $this->lockVisible($userId, $id);
            $this->access->authorize($userId, (int) $po->organization_id, 'purchase.create');
            if (! in_array($po->status, self::CANCELLABLE, true)) {
                throw $this->requests->invalidState('po_not_cancellable');
            }
            $this->cancelLocked($po, trim($reason));
        });
    }

    /** Clôture d'un bon partiellement reçu : le reliquat est abandonné. */
    public function close(int $userId, int $id, string $reason): void
    {
        $this->guard(function () use ($userId, $id, $reason) {
            $po = $this->lockVisible($userId, $id);
            $this->access->authorize($userId, (int) $po->organization_id, 'purchase.create');
            if ($po->status !== 'PARTIELLEMENT_RECU') {
                throw $this->requests->invalidState('po_not_closable');
            }
            DB::table('purchase_orders')->where('id', $id)->update([
                'status' => 'CLOTURE', 'closed_at' => now(), 'status_reason' => trim($reason),
            ]);
        });
    }

    /**
     * Réception d'une livraison (RG-31) : pour chaque ligne, la quantité
     * acceptée entre en stock (lot créé ou complété, en quarantaine si le
     * produit exige un contrôle qualité) ; la quantité refusée est tracée
     * avec son motif et reste à recevoir.
     *
     * @param  array{purchase_order_id:int, supplier_delivery_note?:string|null, comment?:string|null, lines:list<array<string, mixed>>}  $input
     */
    public function receive(int $userId, array $input): int
    {
        return $this->guard(function () use ($userId, $input) {
            $po = $this->lockVisible($userId, (int) $input['purchase_order_id']);
            if (! in_array($po->status, self::RECEIVABLE, true)) {
                throw $this->requests->invalidState('po_not_receivable');
            }
            if (! $this->access->canReceiveAt($userId, (int) $po->delivery_warehouse_id)) {
                throw ApiProblem::forbidden();
            }

            $poItems = DB::table('purchase_order_items')->where('purchase_order_id', $po->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $lines = [];
            $seen = [];
            foreach ($input['lines'] as $i => $line) {
                $itemId = (int) $line['purchase_order_item_id'];
                if (! $poItems->has($itemId)) {
                    throw $this->requests->rule("lines.{$i}.purchase_order_item_id", 'LIGNE_INCONNUE');
                }
                if (isset($seen[$itemId])) {
                    throw $this->requests->rule("lines.{$i}.purchase_order_item_id", 'LIGNE_EN_DOUBLE');
                }
                $seen[$itemId] = true;
                $item = $poItems[$itemId];
                $accepted = StockService::milli($line['quantity']);
                $remaining = StockService::milli($item->qty_ordered) - StockService::milli($item->qty_received);
                if ($accepted > $remaining) {
                    throw new ApiProblem('REGLE_METIER', 422, [], [[
                        'field' => "lines.{$i}.quantity", 'code' => 'RG-31', 'remaining' => $remaining / 1000,
                        'message' => __('procurement.rules.RG-31', ['remaining' => $this->qty($remaining)]),
                    ]]);
                }
                $rejected = StockService::milli($line['qty_rejected'] ?? 0);
                $reason = trim((string) ($line['rejection_reason'] ?? ''));
                if ($rejected > 0 && mb_strlen($reason) < 3) {
                    throw $this->requests->rule("lines.{$i}.rejection_reason", 'MOTIF_REFUS_REQUIS');
                }
                $lines[] = [
                    'purchase_order_item_id' => $itemId,
                    'product_id' => (int) $item->product_id,
                    'quantity' => StockService::fromMilli($accepted),
                    'qty_rejected' => StockService::fromMilli($rejected),
                    'rejection_reason' => $rejected > 0 ? $reason : null,
                    'unit_cost' => $item->unit_price,
                    'lot_number' => $line['lot_number'] ?? null,
                    'expiry_date' => $line['expiry_date'] ?? null,
                    'manufacture_date' => $line['manufacture_date'] ?? null,
                ];
            }

            $orgId = (int) $po->organization_id;
            $deliveryId = (int) DB::table('deliveries')->insertGetId([
                'organization_id' => $orgId,
                'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$orgId, 'BR'])->n,
                'purchase_order_id' => $po->id,
                'origin_type' => 'ACHAT',
                'warehouse_id' => $po->delivery_warehouse_id,
                'supplier_delivery_note' => $this->text($input['supplier_delivery_note'] ?? null),
                'status' => 'VALIDEE',
                'received_by' => $userId,
            ]);
            $number = (string) DB::table('deliveries')->where('id', $deliveryId)->value('number');
            $reference = mb_substr(trim($number.' / '.$po->number.' '.($this->text($input['comment'] ?? null) ?? '')), 0, 1000);

            $this->stock->receiveDelivery($userId, (int) $po->delivery_warehouse_id, (int) $po->supplier_id, $lines, $reference,
                function (int $i, int $lotId) use ($lines, $deliveryId) {
                    $line = $lines[$i];

                    return (int) DB::table('delivery_items')->insertGetId([
                        'delivery_id' => $deliveryId,
                        'purchase_order_item_id' => $line['purchase_order_item_id'],
                        'product_id' => $line['product_id'],
                        'lot_id' => $lotId,
                        'quantity' => $line['quantity'],
                        'qty_rejected' => $line['qty_rejected'],
                        'rejection_reason' => $line['rejection_reason'],
                        'unit_cost' => $line['unit_cost'],
                    ]);
                });

            foreach ($lines as $line) {
                DB::update('UPDATE purchase_order_items SET qty_received = qty_received + ? WHERE id = ?',
                    [$line['quantity'], $line['purchase_order_item_id']]);
            }
            $open = DB::table('purchase_order_items')->where('purchase_order_id', $po->id)
                ->whereColumn('qty_received', '<', 'qty_ordered')->exists();
            DB::table('purchase_orders')->where('id', $po->id)->update(['status' => $open ? 'PARTIELLEMENT_RECU' : 'RECU']);

            return $deliveryId;
        });
    }

    public function lockVisible(int $userId, int $id): object
    {
        $po = DB::table('purchase_orders')->where('id', $id)->lockForUpdate()->first();
        if ($po === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $readable = in_array((int) $po->organization_id, $this->access->readableOrgIds($userId), true)
            || $this->access->canReceiveAt($userId, (int) $po->delivery_warehouse_id);
        if (! $readable) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $po;
    }

    /** Annulation : la demande d'achat redevient commandable (consultation conservée). */
    private function cancelLocked(object $po, string $reason): void
    {
        DB::table('purchase_orders')->where('id', $po->id)->update(['status' => 'ANNULE', 'status_reason' => $reason, 'closed_at' => now()]);
        if ($po->purchase_request_id !== null) {
            $hasQuotes = DB::table('quotations')->where('purchase_request_id', $po->purchase_request_id)->exists();
            DB::table('purchase_requests')->where('id', $po->purchase_request_id)->where('status', 'COMMANDEE')
                ->update(['status' => $hasQuotes ? 'EN_CONSULTATION' : 'APPROUVEE']);
        }
    }

    private function text(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : $value;
    }

    private function qty(int $milli): string
    {
        $fr = app()->getLocale() === 'fr';
        $text = number_format($milli / 1000, 3, $fr ? ',' : '.', $fr ? ' ' : ',');

        return rtrim(rtrim($text, '0'), ',.');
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
            $message = $e->getMessage();

            throw match (true) {
                $state === '23514' && str_contains($message, 'qty_received') => new ApiProblem('REGLE_METIER', 422, [], [[
                    'field' => 'lines', 'code' => 'RG-31', 'message' => __('procurement.rules.RG-31_generic'),
                ]]),
                $state === '23514' && str_contains($message, 'validated_by') => ApiProblem::forbidden('SEPARATION_TACHES'),
                default => $e,
            };
        }
    }
}
