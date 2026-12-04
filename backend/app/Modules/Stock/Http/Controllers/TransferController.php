<?php

namespace App\Modules\Stock\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Stock\Services\TransferService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Transferts entre entrepôts (E6, US-601 à US-604). */
class TransferController
{
    public const VIEWS = ['all', 'outgoing', 'incoming', 'to_validate', 'late'];

    public function __construct(
        private readonly Access $access,
        private readonly TransferService $service,
    ) {}

    /** GET /stock/transfers?view=&status= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'status' => ['nullable', Rule::in(TransferService::STATUSES)],
        ]);
        $userId = $this->userId($request);
        $visible = $this->access->warehouseIds($userId, 'stock.read') ?: [0];
        $query = $this->baseQuery()->where(fn ($w) => $w->whereIn('t.source_warehouse_id', $visible)->orWhereIn('t.dest_warehouse_id', $visible));
        switch ($data['view'] ?? 'all') {
            case 'outgoing':
                $query->whereIn('t.source_warehouse_id', $visible);
                break;
            case 'incoming':
                $query->whereIn('t.dest_warehouse_id', $visible)->where('t.status', 'EXPEDIE');
                break;
            case 'to_validate':
                $query->where('t.status', 'A_VALIDER')->where('t.created_by', '<>', $userId)
                    ->whereIn('t.source_warehouse_id', $this->access->warehouseIds($userId, 'transfer.validate') ?: [0]);
                break;
            case 'late':
                $query->where('t.status', 'EXPEDIE')->where('t.shipped_at', '<', now()->subDays((int) config('sigls.stock.transfer_late_days')));
                break;
        }
        if (isset($data['status'])) {
            $query->where('t.status', $data['status']);
        }

        return response()->json([
            'data' => $query->orderByDesc('t.id')->limit(200)->get()->map(fn ($t) => $this->summary($t))->values(),
            'can' => ['create' => $this->access->warehouseIds($userId, 'transfer.create') !== []],
            'late_days' => (int) config('sigls.stock.transfer_late_days'),
        ]);
    }

    /** GET /stock/transfers/options : sources autorisées, toutes destinations actives. */
    public function options(Request $request): JsonResponse
    {
        $sources = $this->access->warehouseIds($this->userId($request), 'transfer.create');

        return response()->json(['data' => [
            'sources' => DB::table('v_transfer_warehouses')->whereIn('id', $sources ?: [0])->orderBy('code')->get(['id', 'code', 'name', 'organization_code'])
                ->map(fn ($w) => $this->warehouse($w))->values(),
            'destinations' => DB::table('v_transfer_warehouses')->orderBy('organization_code')->orderBy('code')->get(['id', 'code', 'name', 'organization_code'])
                ->map(fn ($w) => $this->warehouse($w))->values(),
        ]]);
    }

    /** POST /stock/transfers */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'source_warehouse_id' => ['required', 'integer'],
            'dest_warehouse_id' => ['required', 'integer', 'different:source_warehouse_id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'submit' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.product_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'lines.*.lot_id' => ['nullable', 'integer'],
        ]);
        /** @var array{source_warehouse_id:int, dest_warehouse_id:int, notes?:string|null, submit?:bool, lines:list<array{product_id:int, quantity:float|int|string, lot_id?:int|null}>} $data */
        $id = $this->service->create($this->userId($request), $data);

        return $this->show($request, $id, 201);
    }

    /** GET /stock/transfers/{id} */
    public function show(Request $request, int $id, int $status = 200): JsonResponse
    {
        $userId = $this->userId($request);
        $t = $this->baseQuery()->where('t.id', $id)->first();
        $visible = $this->access->warehouseIds($userId, 'stock.read');
        if ($t === null || (! in_array((int) $t->source_warehouse_id, $visible, true) && ! in_array((int) $t->dest_warehouse_id, $visible, true))) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $lines = DB::table('transfer_lines as tl')->join('stock_lots as l', 'l.id', '=', 'tl.lot_id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->where('tl.transfer_id', $id)
            ->select('tl.*', 'l.lot_number', 'l.expiry_date', 'p.code as product_code', 'p.unit_code')
            ->selectRaw('sigls.label(p.name, ?) AS product_name', [app()->getLocale()])
            ->orderBy('p.code')->orderBy('tl.id')->get();
        $people = DB::table('users')->whereIn('id', array_filter([$t->validated_by, $t->shipped_by, $t->received_by]))->pluck('full_name', 'id');
        $source = (int) $t->source_warehouse_id;
        $can = fn (string $cap, int $wh) => in_array($wh, $this->access->warehouseIds($userId, $cap), true);
        $mine = (int) $t->created_by === $userId;

        return response()->json(['data' => $this->summary($t) + [
            'notes' => $t->notes, 'status_reason' => $t->status_reason,
            'validated_by' => $people[$t->validated_by] ?? null, 'shipped_by' => $people[$t->shipped_by] ?? null, 'received_by' => $people[$t->received_by] ?? null,
            'lines' => $lines->map(fn ($l) => [
                'id' => (int) $l->id, 'product' => ['code' => $l->product_code, 'name' => $l->product_name, 'unit_code' => $l->unit_code],
                'lot_number' => $l->lot_number, 'expiry_date' => $l->expiry_date, 'qty_shipped' => (float) $l->qty_shipped,
                'qty_received' => $l->qty_received === null ? null : (float) $l->qty_received, 'discrepancy_reason' => $l->discrepancy_reason,
                'unit_cost' => $l->unit_cost === null ? null : (float) $l->unit_cost,
            ])->values(),
            'can' => [
                'submit' => $t->status === 'BROUILLON' && ($mine || $can('transfer.create', $source)),
                'validate' => $t->status === 'A_VALIDER' && ! $mine && $can('transfer.validate', $source),
                'ship' => $t->status === 'VALIDE' && $can('stock.issue', $source),
                'receive' => $t->status === 'EXPEDIE' && $can('stock.receive', (int) $t->dest_warehouse_id),
                'cancel' => in_array($t->status, TransferService::CANCELLABLE, true) && ($mine || $can('transfer.validate', $source)),
            ],
            'validation_blocked' => $t->status === 'A_VALIDER' && $mine && $can('transfer.validate', $source),
        ]], $status);
    }

    /** POST /stock/transfers/{id}/submit */
    public function submit(Request $request, int $id): JsonResponse
    {
        $this->service->submit($this->userId($request), $id);

        return $this->show($request, $id);
    }

    /** POST /stock/transfers/{id}/validate */
    public function validate(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['APPROUVE', 'REJETE'])],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->service->validate($this->userId($request), $id, $data['decision'], $data['comment'] ?? null);

        return $this->show($request, $id);
    }

    /** POST /stock/transfers/{id}/ship */
    public function ship(Request $request, int $id): JsonResponse
    {
        $this->service->ship($this->userId($request), $id);

        return $this->show($request, $id);
    }

    /** POST /stock/transfers/{id}/receive */
    public function receive(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.line_id' => ['required', 'integer'],
            'lines.*.qty_received' => ['required', 'numeric', 'min:0', 'max:99999999999'],
            'lines.*.discrepancy_reason' => ['nullable', 'string', 'max:500'],
        ]);
        /** @var list<array{line_id:int, qty_received:float|int|string, discrepancy_reason?:string|null}> $lines */
        $lines = $data['lines'];
        $this->service->receive($this->userId($request), $id, $lines);

        return $this->show($request, $id);
    }

    /** POST /stock/transfers/{id}/cancel */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->cancel($this->userId($request), $id, $data['reason']);

        return $this->show($request, $id);
    }

    private function baseQuery(): Builder
    {
        return DB::table('transfers as t')
            ->join('v_transfer_warehouses as sw', 'sw.id', '=', 't.source_warehouse_id')
            ->join('v_transfer_warehouses as dw', 'dw.id', '=', 't.dest_warehouse_id')
            ->join('users as u', 'u.id', '=', 't.created_by')
            ->select('t.*', 'sw.code as source_code', 'sw.name as source_name', 'sw.organization_code as source_org',
                'dw.code as dest_code', 'dw.name as dest_name', 'dw.organization_code as dest_org', 'u.full_name as created_by_name')
            ->selectRaw('(SELECT COUNT(*) FROM sigls.transfer_lines tl WHERE tl.transfer_id = t.id) AS lines_count');
    }

    /** @return array<string, mixed> */
    private function summary(object $t): array
    {
        return [
            'id' => (int) $t->id, 'number' => $t->number, 'status' => $t->status,
            'source' => ['id' => (int) $t->source_warehouse_id, 'code' => $t->source_code, 'name' => $t->source_name, 'organization_code' => $t->source_org],
            'destination' => ['id' => (int) $t->dest_warehouse_id, 'code' => $t->dest_code, 'name' => $t->dest_name, 'organization_code' => $t->dest_org],
            'created_by' => $t->created_by_name, 'created_at' => $t->created_at, 'shipped_at' => $t->shipped_at, 'received_at' => $t->received_at,
            'lines_count' => (int) $t->lines_count,
            'late' => $t->status === 'EXPEDIE' && $t->shipped_at !== null && CarbonImmutable::parse($t->shipped_at)->lt(now()->subDays((int) config('sigls.stock.transfer_late_days'))),
        ];
    }

    /** @return array<string, mixed> */
    private function warehouse(object $w): array
    {
        return ['id' => (int) $w->id, 'code' => $w->code, 'name' => $w->name, 'organization_code' => $w->organization_code];
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
