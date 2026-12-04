<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Stock\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Inventaires physiques (E7, US-701 à US-704). */
class InventoryController
{
    public function __construct(
        private readonly Access $access,
        private readonly InventoryService $service,
    ) {}

    /** GET /stock/inventories?status=&warehouse_id= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...InventoryService::STATUSES, 'OPEN'])],
            'warehouse_id' => ['nullable', 'integer'],
        ]);
        $userId = $this->userId($request);
        $query = DB::table('inventories as i')->join('warehouses as w', 'w.id', '=', 'i.warehouse_id')->join('users as u', 'u.id', '=', 'i.created_by')
            ->whereIn('i.warehouse_id', $this->access->warehouseIds($userId, 'stock.read') ?: [0]);
        if (($data['status'] ?? null) === 'OPEN') {
            $query->whereIn('i.status', InventoryService::OPEN);
        } elseif (isset($data['status'])) {
            $query->where('i.status', $data['status']);
        }
        if (isset($data['warehouse_id'])) {
            $query->where('i.warehouse_id', $data['warehouse_id']);
        }
        $rows = $query->orderByDesc('i.id')->limit(200)->get(['i.*', 'w.code as warehouse_code', 'w.name as warehouse_name', 'u.full_name as created_by_name']);

        return response()->json([
            'data' => $rows->map(fn ($i) => $this->summary($i))->values(),
            'can' => ['open' => $this->access->warehouseIds($userId, 'inventory.manage') !== []],
        ]);
    }

    /** GET /stock/inventories/options : entrepôts où ouvrir, produits en stock. */
    public function options(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $warehouses = $this->access->warehouseIds($userId, 'inventory.manage');

        return response()->json(['data' => [
            'warehouses' => DB::table('warehouses')->whereIn('id', $warehouses ?: [0])->orderBy('code')->get(['id', 'code', 'name', 'is_frozen'])
                ->map(fn ($w) => ['id' => (int) $w->id, 'code' => $w->code, 'name' => $w->name, 'is_frozen' => (bool) $w->is_frozen,
                    'open_inventory' => DB::table('inventories')->where('warehouse_id', $w->id)->whereIn('status', InventoryService::OPEN)->value('number')])->values(),
            'products' => DB::table('v_stock_by_product as v')->join('products as p', 'p.id', '=', 'v.product_id')
                ->whereIn('v.warehouse_id', $warehouses ?: [0])->where('v.qty_physical', '>', 0)
                ->select('v.warehouse_id', 'p.id', 'p.code', 'p.unit_code')->selectRaw('sigls.label(p.name, ?) AS name', [app()->getLocale()])
                ->orderBy('p.code')->get()->map(fn ($p) => ['warehouse_id' => (int) $p->warehouse_id, 'id' => (int) $p->id, 'code' => $p->code, 'name' => $p->name, 'unit_code' => $p->unit_code])->values(),
            'finance_threshold' => (float) config('sigls.stock.inventory_finance_threshold'),
        ]]);
    }

    /** POST /stock/inventories */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'inventory_type' => ['required', Rule::in(InventoryService::TYPES)],
            'product_ids' => ['nullable', 'array', 'max:500'],
            'product_ids.*' => ['integer'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        /** @var array{warehouse_id:int, inventory_type:string, product_ids?:list<int>|null, notes?:string|null} $data */
        $id = $this->service->open($this->userId($request), $data);

        return $this->show($request, $id, 201);
    }

    /** GET /stock/inventories/{id} */
    public function show(Request $request, int $id, int $status = 200): JsonResponse
    {
        $userId = $this->userId($request);
        $inventory = DB::table('inventories as i')->join('warehouses as w', 'w.id', '=', 'i.warehouse_id')->join('users as u', 'u.id', '=', 'i.created_by')
            ->leftJoin('users as v', 'v.id', '=', 'i.validated_by')->where('i.id', $id)
            ->first(['i.*', 'w.code as warehouse_code', 'w.name as warehouse_name', 'w.is_frozen', 'u.full_name as created_by_name', 'v.full_name as validated_by_name']);
        if ($inventory === null || ! in_array((int) $inventory->warehouse_id, $this->access->warehouseIds($userId, 'stock.read'), true)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $lines = DB::table('inventory_lines as il')->join('stock_lots as l', 'l.id', '=', 'il.lot_id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->leftJoin('users as c', 'c.id', '=', 'il.counted_by')->where('il.inventory_id', $id)
            ->select('il.*', 'l.lot_number', 'l.expiry_date', 'p.id as product_id', 'p.code as product_code', 'p.unit_code', 'c.full_name as counted_by_name')
            ->selectRaw('sigls.label(p.name, ?) AS product_name', [app()->getLocale()])
            ->orderBy('p.code')->orderByRaw('l.expiry_date NULLS LAST')->get();

        $wh = (int) $inventory->warehouse_id;
        $manage = in_array($wh, $this->access->warehouseIds($userId, 'inventory.manage'), true);
        $finance = in_array($wh, $this->access->warehouseIds($userId, 'inventory.finance'), true);
        $validate = $finance || in_array($wh, $this->access->warehouseIds($userId, 'inventory.validate'), true);
        $counting = in_array($inventory->status, ['OUVERT', 'COMPTAGE'], true);
        $summary = $this->service->summary($id);

        return response()->json(['data' => $this->summary($inventory) + [
            'notes' => $inventory->notes, 'status_reason' => $inventory->status_reason, 'submitted_at' => $inventory->submitted_at,
            'validated_by' => $inventory->validated_by_name, 'warehouse_frozen' => (bool) $inventory->is_frozen,
            'totals' => $summary,
            'finance_threshold' => (float) config('sigls.stock.inventory_finance_threshold'),
            'lines' => $lines->map(function ($l) {
                $variance = $l->qty_counted === null ? null : round((float) $l->qty_counted - (float) $l->qty_theoretical, 3);

                return [
                    'id' => (int) $l->id, 'product' => ['id' => (int) $l->product_id, 'code' => $l->product_code, 'name' => $l->product_name, 'unit_code' => $l->unit_code],
                    'lot_number' => $l->lot_number, 'expiry_date' => $l->expiry_date,
                    'qty_theoretical' => (float) $l->qty_theoretical, 'qty_counted' => $l->qty_counted === null ? null : (float) $l->qty_counted,
                    'variance' => $variance, 'variance_value' => $variance === null ? null : round($variance * (float) $l->unit_cost, 2),
                    'unit_cost' => $l->unit_cost === null ? null : (float) $l->unit_cost, 'variance_reason' => $l->variance_reason,
                    'counted_by' => $l->counted_by_name, 'counted_at' => $l->counted_at,
                ];
            })->values(),
            'can' => [
                'count' => $manage && $counting,
                'submit' => $manage && $counting,
                'validate' => $validate && $inventory->status === 'A_VALIDER' && (int) $inventory->created_by !== $userId,
                'cancel' => $manage && in_array($inventory->status, InventoryService::OPEN, true),
                'finance' => $finance,
            ],
            'validation_blocked' => $validate && $inventory->status === 'A_VALIDER' && (int) $inventory->created_by === $userId,
        ]], $status);
    }

    /** PATCH /stock/inventories/{id}/counts */
    public function count(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:2000'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.qty_counted' => ['present', 'nullable', 'numeric', 'min:0', 'max:99999999999'],
            'lines.*.variance_reason' => ['nullable', 'string', 'max:500'],
        ]);
        /** @var list<array{line_id:int, qty_counted:float|int|string|null, variance_reason?:string|null}> $lines */
        $lines = $data['lines'];
        $this->service->count($this->userId($request), $id, $lines);

        return $this->show($request, $id);
    }

    /** POST /stock/inventories/{id}/submit */
    public function submit(Request $request, int $id): JsonResponse
    {
        $this->service->submit($this->userId($request), $id);

        return $this->show($request, $id);
    }

    /** POST /stock/inventories/{id}/validate */
    public function validate(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['APPROUVE', 'RENVOYE'])],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->service->validate($this->userId($request), $id, $data['decision'], $data['comment'] ?? null);

        return $this->show($request, $id);
    }

    /** POST /stock/inventories/{id}/cancel */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->cancel($this->userId($request), $id, $data['reason']);

        return $this->show($request, $id);
    }

    /** @return array<string, mixed> */
    private function summary(object $i): array
    {
        return [
            'id' => (int) $i->id, 'number' => $i->number, 'status' => $i->status, 'inventory_type' => $i->inventory_type,
            'warehouse' => ['id' => (int) $i->warehouse_id, 'code' => $i->warehouse_code, 'name' => $i->warehouse_name],
            'created_by' => $i->created_by_name, 'started_at' => $i->started_at, 'closed_at' => $i->closed_at,
        ];
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
