<?php

namespace App\Modules\Stock\Services;

use App\Modules\Core\Exceptions\ApiProblem;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Seul point d'écriture des mouvements de stock (docs/02-architecture.md).
 * Les soldes sont tenus par le trigger apply_stock_movement : ce service
 * prépare les lots, choisit les lots FEFO et traduit les refus de la base
 * en erreurs métier.
 */
class StockService
{
    public const NO_LOT = 'SANS-LOT';

    public const RECEIPT_TYPES = ['RECEPTION', 'STOCK_INITIAL'];

    /** Type de source des sorties directes hors demande (phase 1). */
    public const DIRECT_ISSUE = 'SORTIE_DIRECTE';

    /**
     * Réception hors achat (US-401) : don, dotation ou stock initial.
     *
     * @param  array{warehouse_id:int, movement_type?:string, reason?:string|null, occurred_at?:string|null, lines:list<array<string,mixed>>}  $input
     * @return list<int> identifiants des mouvements créés
     */
    public function receive(int $userId, array $input): array
    {
        $type = $input['movement_type'] ?? 'RECEPTION';

        return $this->guard(function () use ($userId, $input, $type) {
            $warehouse = $this->lockWarehouse((int) $input['warehouse_id']);
            $ids = [];
            foreach ($input['lines'] as $i => $line) {
                $product = $this->product((int) $line['product_id'], "lines.{$i}.product_id");
                $lotId = $this->receiptLot($product, $line, $i);
                $ids[] = $this->insertMovement([
                    'organization_id' => $warehouse->organization_id,
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $product->id,
                    'lot_id' => $lotId,
                    'movement_type' => $type,
                    'direction' => 1,
                    'quantity' => $line['quantity'],
                    'unit_cost' => $line['unit_cost'] ?? null,
                    'reason' => $input['reason'] ?? null,
                    'performed_by' => $userId,
                    'occurred_at' => $input['occurred_at'] ?? now(),
                ]);
            }

            return $ids;
        });
    }

    /**
     * Sortie directe motivée avec allocation FEFO (US-403, US-404).
     * Sans lot imposé, la quantité est prise lot par lot, du plus proche de
     * la péremption au plus lointain. Un lot imposé qui n'est pas le premier
     * FEFO exige un motif de déviation (RG-13).
     *
     * @param  array{warehouse_id:int, reason:string, occurred_at?:string|null, lines:list<array<string,mixed>>}  $input
     * @return list<int>
     */
    public function issue(int $userId, array $input): array
    {
        return $this->guard(function () use ($userId, $input) {
            $warehouse = $this->lockWarehouse((int) $input['warehouse_id']);
            if ($warehouse->is_frozen) {
                throw new ApiProblem('ENTREPOT_GELE', 409);
            }

            $ids = [];
            foreach ($input['lines'] as $i => $line) {
                $product = $this->product((int) $line['product_id'], "lines.{$i}.product_id");
                $wanted = self::milli($line['quantity']);

                // Verrouillage des soldes du produit dans un ordre stable (lot_id),
                // puis lecture à jour des lots candidats FEFO.
                DB::select('SELECT id FROM stock_balances WHERE warehouse_id = ? AND product_id = ? ORDER BY lot_id FOR UPDATE',
                    [$warehouse->id, $product->id]);
                $candidates = DB::select('SELECT * FROM fefo_candidates(?, ?)', [$product->id, $warehouse->id]);
                $available = array_sum(array_map(fn ($c) => self::milli($c->qty_available), $candidates));

                $allocation = [];
                if (! empty($line['lot_id'])) {
                    $lotId = (int) $line['lot_id'];
                    $chosen = null;
                    foreach ($candidates as $c) {
                        if ((int) $c->lot_id === $lotId) {
                            $chosen = $c;
                        }
                    }
                    if ($chosen === null) {
                        throw new ApiProblem('LOT_NON_DISPONIBLE', 409, [], [[
                            'field' => "lines.{$i}.lot_id", 'code' => 'LOT_NON_DISPONIBLE',
                            'message' => __('stock.lot_not_available'),
                        ]]);
                    }
                    if ((int) $candidates[0]->lot_id !== $lotId && trim((string) ($line['fefo_deviation_reason'] ?? '')) === '') {
                        throw new ApiProblem('REGLE_METIER', 422, [], [[
                            'field' => "lines.{$i}.fefo_deviation_reason", 'code' => 'RG-13',
                            'message' => __('stock.rules.RG-13', ['lot' => $candidates[0]->lot_number]),
                        ]]);
                    }
                    if (self::milli($chosen->qty_available) < $wanted) {
                        $this->insufficient($product, $warehouse, $i, self::milli($chosen->qty_available), $wanted);
                    }
                    $allocation[] = [$chosen, $wanted];
                } else {
                    if ($available < $wanted) {
                        $this->insufficient($product, $warehouse, $i, $available, $wanted);
                    }
                    $remaining = $wanted;
                    foreach ($candidates as $c) {
                        if ($remaining <= 0) {
                            break;
                        }
                        $take = min(self::milli($c->qty_available), $remaining);
                        $allocation[] = [$c, $take];
                        $remaining -= $take;
                    }
                }

                $reason = (string) $input['reason'];
                if (! empty($line['fefo_deviation_reason'])) {
                    $reason .= ' — FEFO : '.trim((string) $line['fefo_deviation_reason']);
                }

                foreach ($allocation as [$candidate, $qty]) {
                    $cost = DB::table('stock_balances')->where('id', $candidate->balance_id)->value('avg_unit_cost');
                    $ids[] = $this->insertMovement([
                        'organization_id' => $warehouse->organization_id,
                        'warehouse_id' => $warehouse->id,
                        'product_id' => $product->id,
                        'lot_id' => $candidate->lot_id,
                        'movement_type' => 'SORTIE_DEMANDE',
                        'direction' => -1,
                        'quantity' => self::fromMilli($qty),
                        'unit_cost' => $cost,
                        'source_type' => self::DIRECT_ISSUE,
                        'reason' => mb_substr($reason, 0, 1000),
                        'performed_by' => $userId,
                        'occurred_at' => $input['occurred_at'] ?? now(),
                    ]);
                }
            }

            return $ids;
        });
    }

    /** Annulation motivée d'un mouvement (US-405, RG-11). */
    public function reverse(int $userId, int $movementId, string $reason): int
    {
        return $this->guard(function () use ($userId, $movementId, $reason) {
            $original = DB::table('stock_movements')->where('id', $movementId)->first();
            if ($original === null) {
                throw new ApiProblem('INTROUVABLE', 404);
            }
            $this->lockWarehouse((int) $original->warehouse_id);
            if ($original->movement_type === 'ANNULATION'
                || DB::table('stock_movements')->where('reversal_of_id', $movementId)->exists()) {
                throw new ApiProblem('ETAT_INVALIDE', 409, [], [[
                    'field' => 'movement', 'code' => 'ETAT_INVALIDE',
                    'message' => __($original->movement_type === 'ANNULATION' ? 'stock.cannot_reverse_reversal' : 'stock.already_reversed'),
                ]]);
            }

            return $this->insertMovement([
                'organization_id' => $original->organization_id,
                'warehouse_id' => $original->warehouse_id,
                'product_id' => $original->product_id,
                'lot_id' => $original->lot_id,
                'movement_type' => 'ANNULATION',
                'direction' => -1 * (int) $original->direction,
                'quantity' => $original->quantity,
                'unit_cost' => $original->unit_cost,
                'source_type' => $original->source_type,
                'source_id' => $original->source_id,
                'reversal_of_id' => $original->id,
                'reason' => $reason,
                'performed_by' => $userId,
                'occurred_at' => now(),
            ]);
        });
    }

    /**
     * Réservation FEFO d'une ligne de demande (RG-21, sigls.reserve_fefo) :
     * verrouille les soldes, réserve lot par lot et lève STOCK_INSUFFISANT
     * (SQLSTATE P0002) si la quantité n'est pas couverte. À appeler dans la
     * transaction de l'appelant, qui décide du tout ou rien.
     */
    public function reserveForRequestItem(int $itemId, int $warehouseId, int $milli, int $userId, string $ttl, int $priority, string $deliveryDate): void
    {
        DB::select('SELECT sigls.reserve_fefo(?, ?, ?, ?, ?::interval, ?::smallint, ?::date)', [
            $itemId, $warehouseId, self::fromMilli($milli), $userId, $ttl, $priority, $deliveryDate,
        ]);
    }

    /**
     * Expédition d'une demande (RG-23) : chaque réservation active est
     * consommée puis devient une sortie SORTIE_DEMANDE du même lot.
     *
     * @return array<int, int> quantité expédiée (millièmes) par ligne de demande
     */
    public function consumeRequestReservations(int $requestId, string $reference, int $userId): array
    {
        $reservations = DB::table('stock_reservations as r')
            ->join('request_items as ri', 'ri.id', '=', 'r.request_item_id')
            ->join('stock_balances as b', 'b.id', '=', 'r.balance_id')
            ->where('ri.request_id', $requestId)->where('r.status', 'ACTIVE')
            ->orderBy('b.warehouse_id')->orderBy('ri.product_id')->orderBy('b.lot_id')
            ->select('r.id', 'r.quantity', 'r.request_item_id', 'b.warehouse_id', 'b.product_id', 'b.lot_id', 'b.avg_unit_cost', 'b.organization_id')
            ->lockForUpdate()->get();

        $shipped = [];
        foreach ($reservations as $r) {
            DB::table('stock_reservations')->where('id', $r->id)->update(['status' => 'CONSOMMEE']);
            $this->insertMovement([
                'organization_id' => $r->organization_id,
                'warehouse_id' => $r->warehouse_id,
                'product_id' => $r->product_id,
                'lot_id' => $r->lot_id,
                'movement_type' => 'SORTIE_DEMANDE',
                'direction' => -1,
                'quantity' => $r->quantity,
                'unit_cost' => $r->avg_unit_cost,
                'source_type' => 'REQUEST_ITEM',
                'source_id' => $r->request_item_id,
                'reason' => $reference,
                'performed_by' => $userId,
                'occurred_at' => now(),
            ]);
            $itemId = (int) $r->request_item_id;
            $shipped[$itemId] = ($shipped[$itemId] ?? 0) + self::milli($r->quantity);
        }

        return $shipped;
    }

    /** Libère les réservations actives d'une demande (annulation). */
    public function releaseRequestReservations(int $requestId): void
    {
        $active = DB::table('stock_reservations as r')
            ->join('request_items as ri', 'ri.id', '=', 'r.request_item_id')
            ->where('ri.request_id', $requestId)->where('r.status', 'ACTIVE')
            ->orderBy('r.balance_id')->pluck('r.id');
        foreach ($active as $id) {
            DB::table('stock_reservations')->where('id', $id)->update(['status' => 'LIBEREE']);
        }
    }

    /**
     * Entrée en stock d'une livraison fournisseur (module ACH, RG-31) :
     * prépare les lots (avec leur fournisseur) puis appelle $link pour
     * chaque ligne, qui enregistre la ligne de livraison et renvoie son
     * identifiant ; le mouvement RECEPTION porte cette source
     * (DELIVERY_ITEM). À appeler dans la transaction de l'appelant.
     *
     * @param  list<array<string, mixed>>  $lines  product_id, quantity, unit_cost, lot_number, expiry_date, manufacture_date
     * @param  \Closure(int $index, int $lotId): int  $link
     * @return list<int> identifiants des mouvements créés
     */
    public function receiveDelivery(int $userId, int $warehouseId, ?int $supplierId, array $lines, string $reference, \Closure $link): array
    {
        $warehouse = $this->lockWarehouse($warehouseId);
        $ids = [];
        foreach ($lines as $i => $line) {
            $product = $this->product((int) $line['product_id'], "lines.{$i}.product_id");
            $lotId = $this->receiptLot($product, $line, $i, $supplierId);
            $sourceId = $link($i, $lotId);
            $ids[] = $this->insertMovement([
                'organization_id' => $warehouse->organization_id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $product->id,
                'lot_id' => $lotId,
                'movement_type' => 'RECEPTION',
                'direction' => 1,
                'quantity' => $line['quantity'],
                'unit_cost' => $line['unit_cost'] ?? null,
                'source_type' => 'DELIVERY_ITEM',
                'source_id' => $sourceId,
                'reason' => $reference,
                'performed_by' => $userId,
                'occurred_at' => $line['occurred_at'] ?? now(),
            ]);
        }

        return $ids;
    }

    /** @param  array<string, mixed>  $row */
    private function insertMovement(array $row): int
    {
        return (int) DB::table('stock_movements')->insertGetId($row);
    }

    /**
     * RG-50 : préemption pour une opération d'urgence. Si le disponible ne
     * couvre pas la quantité, les réservations ordinaires (priorité > 1)
     * des demandes encore APPROUVEE (jamais EN_PREPARATION) sont libérées,
     * les plus récentes d'abord, demande par demande. Le stock est ensuite
     * retenu pour l'opération (priorité 1), lot par lot en FEFO. Sans
     * $preempt, seul le disponible est retenu. À appeler dans la
     * transaction de l'appelant.
     *
     * @return array{held:int, released_requests:list<int>} quantité retenue (millièmes) et demandes privées de leur réservation
     */
    public function preemptForOperation(int $operationId, int $warehouseId, int $productId, int $milli, int $userId, string $ttl, bool $preempt = true): array
    {
        $warehouse = $this->lockWarehouse($warehouseId);
        if ($warehouse->is_frozen) {
            throw new ApiProblem('ENTREPOT_GELE', 409);
        }
        DB::select('SELECT id FROM stock_balances WHERE warehouse_id = ? AND product_id = ? ORDER BY lot_id FOR UPDATE', [$warehouseId, $productId]);
        $available = $this->availableMilli($productId, $warehouseId);

        $released = [];
        if ($preempt && $available < $milli) {
            $victims = DB::select(<<<'SQL'
                SELECT lr.id, SUM(r.quantity) AS qty
                  FROM stock_reservations r
                  JOIN stock_balances b ON b.id = r.balance_id
                  JOIN request_items ri ON ri.id = r.request_item_id
                  JOIN logistics_requests lr ON lr.id = ri.request_id
                 WHERE r.status = 'ACTIVE' AND r.priority > 1 AND b.warehouse_id = ? AND b.product_id = ?
                   AND lr.status = 'APPROUVEE'
                 GROUP BY lr.id
                 ORDER BY MAX(r.created_at) DESC, lr.id DESC
                SQL, [$warehouseId, $productId]);
            foreach ($victims as $victim) {
                if ($available >= $milli) {
                    break;
                }
                DB::table('logistics_requests')->where('id', $victim->id)->lockForUpdate()->first();
                $this->releaseRequestReservations((int) $victim->id);
                DB::table('request_items')->where('request_id', $victim->id)->update(['qty_reserved' => 0]);
                $released[] = (int) $victim->id;
                $available += self::milli($victim->qty);
            }
            $available = $this->availableMilli($productId, $warehouseId);
        }

        $held = 0;
        $wanted = min($milli, $available);
        foreach (DB::select('SELECT * FROM fefo_candidates(?, ?)', [$productId, $warehouseId]) as $c) {
            if ($held >= $wanted) {
                break;
            }
            $take = min(self::milli($c->qty_available), $wanted - $held);
            DB::table('stock_reservations')->insert([
                'organization_id' => $warehouse->organization_id, 'balance_id' => $c->balance_id, 'emergency_operation_id' => $operationId,
                'quantity' => self::fromMilli($take), 'priority' => 1, 'expires_at' => DB::raw("now() + interval '{$ttl}'"), 'created_by' => $userId,
            ]);
            $held += $take;
        }

        return ['held' => $held, 'released_requests' => $released];
    }

    /**
     * Libère le stock retenu pour une opération sur un produit et un
     * entrepôt (avant de le réserver pour une demande de l'opération).
     *
     * @return int quantité libérée (millièmes)
     */
    public function releaseOperationHold(int $operationId, int $warehouseId, int $productId): int
    {
        $holds = DB::table('stock_reservations as r')->join('stock_balances as b', 'b.id', '=', 'r.balance_id')
            ->where(['r.emergency_operation_id' => $operationId, 'r.status' => 'ACTIVE', 'b.warehouse_id' => $warehouseId, 'b.product_id' => $productId])
            ->whereNull('r.request_item_id')->orderBy('r.balance_id')->get(['r.id', 'r.quantity']);
        $total = 0;
        foreach ($holds as $h) {
            DB::table('stock_reservations')->where('id', $h->id)->update(['status' => 'LIBEREE']);
            $total += self::milli($h->quantity);
        }

        return $total;
    }

    private function availableMilli(int $productId, int $warehouseId): int
    {
        return array_sum(array_map(fn ($c) => self::milli($c->qty_available), DB::select('SELECT * FROM fefo_candidates(?, ?)', [$productId, $warehouseId])));
    }

    private function lockWarehouse(int $id): object
    {
        $warehouse = DB::selectOne(
            'SELECT w.*, s.is_active AS site_active FROM warehouses w JOIN sites s ON s.id = w.site_id WHERE w.id = ? FOR UPDATE OF w',
            [$id],
        );
        if ($warehouse === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        if (! $warehouse->is_active || ! $warehouse->site_active) {
            throw new ApiProblem('ETAT_INVALIDE', 409, [], [[
                'field' => 'warehouse_id', 'code' => 'ETAT_INVALIDE', 'message' => __('stock.warehouse_inactive'),
            ]]);
        }

        return $warehouse;
    }

    private function product(int $id, string $field): object
    {
        $product = DB::table('products')->where('id', $id)->first();
        if ($product === null || ! $product->is_active) {
            throw new ApiProblem('VALIDATION', 400, [], [[
                'field' => $field, 'code' => 'PRODUIT_INVALIDE', 'message' => __('stock.product_invalid'),
            ]]);
        }

        return $product;
    }

    /**
     * Lot de la ligne de réception : lot technique SANS-LOT pour un produit
     * non suivi par lot ; sinon lot existant (même date de péremption) ou
     * nouveau lot, en QUARANTAINE si le produit exige un contrôle qualité.
     *
     * @param  array<string, mixed>  $line
     */
    private function receiptLot(object $product, array $line, int $i, ?int $supplierId = null): int
    {
        $rule = fn (string $code, string $field, array $params = []) => new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => "lines.{$i}.{$field}", 'code' => $code, 'message' => __('stock.rules.'.$code, $params),
        ]]);

        if (! $product->is_lot_tracked) {
            $number = self::NO_LOT;
            $expiry = null;
        } else {
            $number = trim((string) ($line['lot_number'] ?? ''));
            $expiry = $line['expiry_date'] ?? null;
            if ($number === '' || strtoupper($number) === self::NO_LOT) {
                throw $rule('LOT_REQUIS', 'lot_number');
            }
            if ($product->is_perishable && $expiry === null) {
                throw $rule('PEREMPTION_REQUISE', 'expiry_date');
            }
        }
        if ($expiry !== null && $expiry < now()->toDateString()) {
            throw $rule('LOT_EXPIRE', 'expiry_date');
        }

        DB::table('stock_lots')->insertOrIgnore([
            'product_id' => $product->id,
            'lot_number' => $number,
            'expiry_date' => $expiry,
            'manufacture_date' => $line['manufacture_date'] ?? null,
            'unit_cost' => $line['unit_cost'] ?? null,
            'currency' => $product->currency,
            'supplier_id' => $supplierId,
            'status' => $product->requires_qc && $number !== self::NO_LOT ? 'QUARANTAINE' : 'LIBERE',
        ]);
        $lot = DB::table('stock_lots')->where(['product_id' => $product->id, 'lot_number' => $number])->lockForUpdate()->first();

        if ($lot !== null && $expiry !== null && $lot->expiry_date !== null && $lot->expiry_date !== $expiry) {
            throw $rule('LOT_PEREMPTION_DIFFERENTE', 'expiry_date', ['lot' => $number, 'date' => $lot->expiry_date]);
        }

        return (int) $lot?->id;
    }

    private function insufficient(object $product, object $warehouse, int $i, int $available, int $wanted): never
    {
        $name = json_decode((string) $product->name, true);
        $label = $name[app()->getLocale()] ?? $name['fr'] ?? $product->code;

        throw new ApiProblem('STOCK_INSUFFISANT', 409, [], [[
            'field' => "lines.{$i}.quantity", 'code' => 'STOCK_INSUFFISANT', 'available' => $available / 1000,
            'message' => __('stock.insufficient', [
                'product' => $label, 'available' => $this->qty($available), 'requested' => $this->qty($wanted), 'warehouse' => $warehouse->code,
            ]),
        ]]);
    }

    /** Quantité affichée dans la langue de la requête (ex. 1 234,5 ou 1,234.5). */
    private function qty(int $milli): string
    {
        $fr = app()->getLocale() === 'fr';
        $text = number_format($milli / 1000, 3, $fr ? ',' : '.', $fr ? ' ' : ',');

        return rtrim(rtrim($text, '0'), ',.');
    }

    /** Quantité NUMERIC(14,3) en millièmes entiers, pour calculer sans arrondi flottant. */
    public static function milli(mixed $value): int
    {
        return (int) round(((float) $value) * 1000);
    }

    public static function fromMilli(int $milli): string
    {
        return number_format($milli / 1000, 3, '.', '');
    }

    /**
     * Exécute l'opération dans une transaction et traduit les refus des
     * triggers et contraintes (RG-10, RG-11, RG-13, RG-14, RG-17).
     *
     * @template T
     *
     * @param  \Closure(): T  $operation
     * @return T
     */
    private function guard(\Closure $operation): mixed
    {
        try {
            return DB::transaction($operation);
        } catch (QueryException $e) {
            $state = (string) ($e->errorInfo[0] ?? $e->getCode());
            $message = $e->getMessage();

            throw match (true) {
                $state === '23514' && str_contains($message, 'balance_') => new ApiProblem('STOCK_INSUFFISANT', 409, [], [[
                    'field' => 'quantity', 'code' => 'STOCK_INSUFFISANT', 'message' => __('stock.balance_would_be_negative'),
                ]]),
                $state === '23505' && str_contains($message, 'reversal_of_id') => new ApiProblem('ETAT_INVALIDE', 409, [], [[
                    'field' => 'movement', 'code' => 'ETAT_INVALIDE', 'message' => __('stock.already_reversed'),
                ]]),
                $state === 'P0001' && str_contains($message, 'gelé') => new ApiProblem('ENTREPOT_GELE', 409),
                $state === 'P0001' && str_contains($message, 'sortie interdite') => new ApiProblem('LOT_NON_DISPONIBLE', 409),
                default => $e,
            };
        }
    }
}
