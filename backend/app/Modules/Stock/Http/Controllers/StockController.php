<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Cursor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Lecture du stock : soldes par entrepôt (par produit ou par lot), fiche de
 * stock (mouvements) et lots candidats FEFO. Les vues SQL ne portent pas la
 * RLS : chaque requête est explicitement limitée aux entrepôts visibles.
 */
class StockController
{
    public const MOVEMENT_TYPES = [
        'RECEPTION', 'SORTIE_DEMANDE', 'SORTIE_URGENCE', 'TRANSFERT_SORTIE', 'TRANSFERT_ENTREE',
        'AJUSTEMENT_POSITIF', 'AJUSTEMENT_NEGATIF', 'PERTE', 'DESTRUCTION', 'RETOUR', 'STOCK_INITIAL', 'ANNULATION',
    ];

    public function __construct(private readonly Access $access) {}

    /** GET /stock/balances?warehouse_id=&product_id=&q=&by=lot */
    public function balances(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'by' => ['nullable', 'in:product,lot'],
            'only_in_stock' => ['nullable', 'in:0,1,true,false'],
        ]);
        $locale = app()->getLocale();
        $byLot = ($data['by'] ?? 'product') === 'lot';
        $warehouses = $this->visibleWarehouses($request, $data['warehouse_id'] ?? null);

        $query = DB::table($byLot ? 'v_stock_by_lot as v' : 'v_stock_by_product as v')
            ->join('warehouses as w', 'w.id', '=', 'v.warehouse_id')
            ->join('products as p', 'p.id', '=', 'v.product_id')
            ->leftJoin('stock_thresholds as t', fn ($j) => $j->on('t.warehouse_id', '=', 'v.warehouse_id')->on('t.product_id', '=', 'v.product_id'))
            ->whereIn('v.warehouse_id', $warehouses === [] ? [0] : $warehouses)
            ->select('v.*', 'w.code as warehouse_code', 'w.name as warehouse_name', 'p.code as product_code', 'p.unit_code', 't.min_qty')
            ->selectRaw('sigls.label(p.name, ?) AS product_name', [$locale]);

        if (isset($data['product_id'])) {
            $query->where('v.product_id', (int) $data['product_id']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            foreach (preg_split('/\s+/', mb_strtolower($q)) ?: [] as $word) {
                $query->whereRaw("lower(p.code || ' ' || (p.name->>'fr') || ' ' || (p.name->>'en')) LIKE ?", ['%'.addcslashes($word, '%_\\').'%']);
            }
        }
        if (in_array($data['only_in_stock'] ?? '0', ['1', 'true'], true)) {
            $query->where('v.qty_physical', '>', 0);
        }
        $query->orderBy('w.code')->orderBy('p.code');
        if ($byLot) {
            $query->orderByRaw('v.expiry_date ASC NULLS LAST')->orderBy('v.lot_id');
        }

        $rows = $query->limit(2000)->get()->map(function ($r) use ($byLot) {
            $available = (float) $r->qty_available;
            $min = $r->min_qty === null ? null : (float) $r->min_qty;
            $row = [
                'warehouse' => ['id' => (int) $r->warehouse_id, 'code' => $r->warehouse_code, 'name' => $r->warehouse_name],
                'product' => ['id' => (int) $r->product_id, 'code' => $r->product_code, 'name' => $r->product_name, 'unit_code' => $r->unit_code],
                'qty_physical' => (float) $r->qty_physical,
                'qty_reserved' => (float) $r->qty_reserved,
                'qty_available' => $available,
                'min_qty' => $min,
                'alert' => $available <= 0 ? 'CRITIQUE' : ($min !== null && $available <= $min ? 'ATTENTION' : null),
            ];
            if ($byLot) {
                $row += [
                    'lot' => ['id' => (int) $r->lot_id, 'lot_number' => $r->lot_number, 'expiry_date' => $r->expiry_date, 'status' => $r->lot_status],
                    'qty_blocked' => (float) $r->qty_blocked,
                    'avg_unit_cost' => (float) $r->avg_unit_cost,
                    'stock_value' => round((float) $r->qty_physical * (float) $r->avg_unit_cost, 2),
                ];
            } else {
                $row += ['stock_value' => round((float) $r->stock_value, 2), 'next_expiry' => $r->next_expiry];
            }

            return $row;
        });

        return response()->json(['data' => $rows->values()]);
    }

    /** GET /stock/movements : fiche de stock (US-406), filtres produit, lot, type, période. */
    public function movements(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'lot_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::in(self::MOVEMENT_TYPES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);

        $query = $this->movementQuery()->whereIn('m.warehouse_id', $this->visibleWarehouses($request, $data['warehouse_id'] ?? null) ?: [0]);
        foreach (['product_id', 'lot_id'] as $field) {
            if (isset($data[$field])) {
                $query->where('m.'.$field, (int) $data[$field]);
            }
        }
        if (isset($data['type'])) {
            $query->where('m.movement_type', $data['type']);
        }
        // Bornes de période à l'heure de Kinshasa (affichage des sites de l'ouest).
        if (isset($data['from'])) {
            $query->whereRaw("m.occurred_at >= (?::date)::timestamp AT TIME ZONE 'Africa/Kinshasa'", [$data['from']]);
        }
        if (isset($data['to'])) {
            $query->whereRaw("m.occurred_at < ((?::date) + 1)::timestamp AT TIME ZONE 'Africa/Kinshasa'", [$data['to']]);
        }
        if ($before > 0) {
            $query->where('m.id', '<', $before);
        }

        $rows = $query->orderByDesc('m.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($m) => $this->presentMovement($m))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
        ]);
    }

    /** GET /stock/fefo?product_id=&warehouse_id= : lots proposés pour une sortie (RG-13). */
    public function fefo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'warehouse_id' => ['required', 'integer'],
            'delivery_date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $this->visibleWarehouses($request, (int) $data['warehouse_id']);

        $rows = DB::select('SELECT * FROM fefo_candidates(?, ?, ?::date)', [
            (int) $data['product_id'], (int) $data['warehouse_id'], $data['delivery_date'] ?? now()->toDateString(),
        ]);

        return response()->json(['data' => array_map(fn ($c) => [
            'lot_id' => (int) $c->lot_id,
            'lot_number' => $c->lot_number,
            'expiry_date' => $c->expiry_date,
            'qty_available' => (float) $c->qty_available,
        ], $rows)]);
    }

    /**
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    public function movementsById(array $ids): array
    {
        return $this->movementQuery()->whereIn('m.id', $ids === [] ? [0] : $ids)->orderBy('m.id')->get()
            ->map(fn ($m) => $this->presentMovement($m))->values()->all();
    }

    /**
     * Entrepôts lisibles, éventuellement restreints à un seul (404 s'il
     * n'est pas visible).
     *
     * @return list<int>
     */
    private function visibleWarehouses(Request $request, mixed $warehouseId): array
    {
        $userId = (int) $request->user()?->getAuthIdentifier();
        $ids = $this->access->warehouseIds($userId, 'stock.read');
        if ($warehouseId === null) {
            return $ids;
        }
        if (! in_array((int) $warehouseId, $ids, true)) {
            $this->access->authorizeWarehouse($userId, (int) $warehouseId, 'stock.read');
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return [(int) $warehouseId];
    }

    private function movementQuery(): Builder
    {
        return DB::table('stock_movements as m')
            ->join('warehouses as w', 'w.id', '=', 'm.warehouse_id')
            ->join('products as p', 'p.id', '=', 'm.product_id')
            ->join('stock_lots as l', 'l.id', '=', 'm.lot_id')
            ->join('users as u', 'u.id', '=', 'm.performed_by')
            ->leftJoin('stock_movements as r', 'r.reversal_of_id', '=', 'm.id')
            ->select('m.*', 'w.code as warehouse_code', 'w.name as warehouse_name', 'p.code as product_code', 'p.unit_code',
                'l.lot_number', 'l.expiry_date', 'u.full_name as performer', 'r.id as reversed_by_id')
            ->selectRaw('sigls.label(p.name, ?) AS product_name', [app()->getLocale()]);
    }

    /** @return array<string, mixed> */
    private function presentMovement(object $m): array
    {
        return [
            'id' => (int) $m->id,
            'movement_type' => $m->movement_type,
            'direction' => (int) $m->direction,
            'quantity' => (float) $m->quantity,
            'unit_cost' => $m->unit_cost === null ? null : (float) $m->unit_cost,
            'reason' => $m->reason,
            'source_type' => $m->source_type,
            'occurred_at' => $this->iso($m->occurred_at),
            'recorded_at' => $this->iso($m->recorded_at),
            'warehouse' => ['id' => (int) $m->warehouse_id, 'code' => $m->warehouse_code, 'name' => $m->warehouse_name],
            'product' => ['id' => (int) $m->product_id, 'code' => $m->product_code, 'name' => $m->product_name, 'unit_code' => $m->unit_code],
            'lot' => ['id' => (int) $m->lot_id, 'lot_number' => $m->lot_number, 'expiry_date' => $m->expiry_date],
            'performed_by' => ['id' => (int) $m->performed_by, 'full_name' => $m->performer],
            'reversal_of_id' => $m->reversal_of_id === null ? null : (int) $m->reversal_of_id,
            'reversed_by_id' => $m->reversed_by_id === null ? null : (int) $m->reversed_by_id,
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toIso8601ZuluString();
    }
}
