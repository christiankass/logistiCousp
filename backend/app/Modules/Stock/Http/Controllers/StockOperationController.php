<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Stock\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Réceptions, sorties directes et annulations (E4). */
class StockOperationController
{
    public function __construct(
        private readonly Access $access,
        private readonly StockService $stock,
        private readonly StockController $read,
    ) {}

    /** POST /stock/receipts (US-401) */
    public function receipt(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'movement_type' => ['sometimes', Rule::in(StockService::RECEIPT_TYPES)],
            'reason' => ['nullable', 'string', 'max:500'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'lines.*.lot_number' => ['nullable', 'string', 'max:80'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.manufacture_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'lines.*.unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ]);
        $userId = $this->userId($request);
        $this->access->authorizeWarehouse($userId, (int) $data['warehouse_id'], 'stock.receive');

        /** @var array{warehouse_id:int, movement_type?:string, reason?:string|null, occurred_at?:string|null, lines:list<array<string,mixed>>} $data */
        $ids = $this->stock->receive($userId, $data);

        return $this->created($ids);
    }

    /** POST /stock/issues (US-403, US-404) */
    public function issue(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'lines.*.lot_id' => ['nullable', 'integer'],
            'lines.*.fefo_deviation_reason' => ['nullable', 'string', 'max:300'],
        ]);
        $userId = $this->userId($request);
        $this->access->authorizeWarehouse($userId, (int) $data['warehouse_id'], 'stock.issue');

        /** @var array{warehouse_id:int, reason:string, occurred_at?:string|null, lines:list<array<string,mixed>>} $data */
        $ids = $this->stock->issue($userId, $data);

        return $this->created($ids);
    }

    /** POST /stock/movements/{id}/reverse (US-405) */
    public function reverse(Request $request, int $movement): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        $userId = $this->userId($request);

        $warehouseId = DB::table('stock_movements')->where('id', $movement)->value('warehouse_id');
        if ($warehouseId === null || ! in_array((int) $warehouseId, $this->access->warehouseIds($userId, 'stock.read'), true)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeWarehouse($userId, (int) $warehouseId, 'stock.reverse');

        return $this->created([$this->stock->reverse($userId, $movement, (string) $data['reason'])]);
    }

    /** @param  list<int>  $ids */
    private function created(array $ids): JsonResponse
    {
        return response()->json(['data' => ['movements' => $this->read->movementsById($ids)]], 201);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
