<?php

namespace App\Modules\Procurement\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use App\Modules\Procurement\Services\PurchaseOrderService;
use App\Modules\Procurement\Support\ProcurementAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Bons de commande et réceptions (livraisons fournisseur).
 */
class PurchaseOrderController
{
    public const VIEWS = ['all', 'to_validate', 'to_receive'];

    public function __construct(
        private readonly ProcurementAccess $access,
        private readonly PurchaseOrderService $service,
    ) {}

    /** GET /purchase-orders?view=all|to_validate|to_receive&status=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'status' => ['nullable', Rule::in(PurchaseOrderService::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);
        $receiving = $this->access->receivingWarehouseIds($userId) ?: [0];

        $query = $this->baseQuery()->where(fn ($w) => $w
            ->whereIn('po.organization_id', $this->access->readableOrgIds($userId) ?: [0])
            ->orWhereIn('po.delivery_warehouse_id', $receiving));
        switch ($data['view'] ?? 'all') {
            case 'to_validate':
                $query->where('po.status', 'A_VALIDER')->where('po.created_by', '<>', $userId)
                    ->whereIn('po.organization_id', $this->access->orgIds($userId, 'purchase.validate') ?: [0]);
                break;
            case 'to_receive':
                $query->whereIn('po.status', PurchaseOrderService::RECEIVABLE)->whereIn('po.delivery_warehouse_id', $receiving);
                break;
        }
        if (isset($data['status'])) {
            $query->where('po.status', $data['status']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(po.number) LIKE ?', [$like])->orWhereRaw('lower(s.name) LIKE ?', [$like]));
        }
        if ($before > 0) {
            $query->where('po.id', '<', $before);
        }
        $rows = $query->orderByDesc('po.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
        ]);
    }

    /** GET /purchase-orders/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockVisible($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /purchase-orders { purchase_request_id, supplier_id?, delivery_warehouse_id, expected_date?, lines? } */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purchase_request_id' => ['required', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
            'delivery_warehouse_id' => ['required', 'integer'],
            'expected_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'lines' => ['sometimes', 'array', 'max:100'],
            'lines.*.purchase_request_item_id' => ['required', 'integer'],
            'lines.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
            'lines.*.quantity' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
        ]);
        /** @var array{purchase_request_id:int, supplier_id?:int|null, delivery_warehouse_id:int, expected_date?:string|null, lines?:list<array{purchase_request_item_id:int, unit_price?:float|int|string|null, quantity?:float|int|string|null}>} $data */
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->create($userId, $data), 201);
    }

    /** POST /purchase-orders/{id}/approve { decision: APPROUVE|REJETE, comment? } */
    public function approve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['APPROUVE', 'REJETE'])],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->service->approve($this->userId($request), $id, (string) $data['decision'], $data['comment'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /purchase-orders/{id}/send */
    public function send(Request $request, int $id): JsonResponse
    {
        $this->service->send($this->userId($request), $id);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /purchase-orders/{id}/cancel { reason } */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->cancel($this->userId($request), $id, (string) $data['reason']);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /purchase-orders/{id}/close { reason } */
    public function close(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->close($this->userId($request), $id, (string) $data['reason']);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /deliveries { purchase_order_id, supplier_delivery_note?, comment?, lines } */
    public function receive(Request $request): JsonResponse
    {
        $data = $request->validate([
            'purchase_order_id' => ['required', 'integer'],
            'supplier_delivery_note' => ['nullable', 'string', 'max:80'],
            'comment' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:100'],
            'lines.*.purchase_order_item_id' => ['required', 'integer'],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'lines.*.qty_rejected' => ['nullable', 'numeric', 'min:0', 'max:99999999999'],
            'lines.*.rejection_reason' => ['nullable', 'string', 'max:300'],
            'lines.*.lot_number' => ['nullable', 'string', 'max:80'],
            'lines.*.expiry_date' => ['nullable', 'date_format:Y-m-d'],
            'lines.*.manufacture_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        /** @var array{purchase_order_id:int, supplier_delivery_note?:string|null, comment?:string|null, lines:list<array<string, mixed>>} $data */
        $userId = $this->userId($request);
        $this->service->receive($userId, $data);

        return $this->respond($userId, (int) $data['purchase_order_id'], 201);
    }

    /** GET /deliveries/{id} : renvoie au bon de commande de la livraison. */
    public function delivery(Request $request, int $id): JsonResponse
    {
        $poId = DB::table('deliveries')->where('id', $id)->value('purchase_order_id');
        if ($poId === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $this->show($request, (int) $poId);
    }

    public function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->detail($userId, $id)], $status);
    }

    /** @return array<string, mixed> */
    private function detail(int $userId, int $id): array
    {
        $row = $this->baseQuery()->where('po.id', $id)->first();
        $locale = app()->getLocale();
        $orgId = (int) $row->organization_id;

        $items = DB::table('purchase_order_items as i')->join('products as p', 'p.id', '=', 'i.product_id')
            ->where('i.purchase_order_id', $id)->orderBy('i.id')
            ->select('i.*', 'p.code as product_code', 'p.unit_code', 'p.is_lot_tracked', 'p.is_perishable', 'p.requires_qc')
            ->selectRaw('sigls.label(p.name, ?) AS product_name', [$locale])
            ->get();
        $deliveries = DB::table('deliveries as d')->join('users as u', 'u.id', '=', 'd.received_by')
            ->where('d.purchase_order_id', $id)->orderBy('d.id')
            ->get(['d.id', 'd.number', 'd.status', 'd.supplier_delivery_note', 'd.received_at', 'u.full_name']);
        $lines = DB::table('delivery_items as di')->join('stock_lots as l', 'l.id', '=', 'di.lot_id')
            ->join('products as p', 'p.id', '=', 'di.product_id')
            ->whereIn('di.delivery_id', $deliveries->pluck('id')->all() ?: [0])->orderBy('di.id')
            ->select('di.*', 'l.lot_number', 'l.expiry_date', 'l.status as lot_status', 'p.code as product_code')
            ->get()->groupBy('delivery_id');

        $status = $row->status;
        $canCreate = $this->access->can($userId, $orgId, 'purchase.create');

        return $this->summary($row) + [
            'expected_date' => $row->expected_date,
            'status_reason' => $row->status_reason,
            'validated_by' => $row->validated_by === null ? null : ['id' => (int) $row->validated_by, 'full_name' => $row->validated_by_name],
            'validated_at' => $this->iso($row->validated_at),
            'sent_at' => $this->iso($row->sent_at),
            'closed_at' => $this->iso($row->closed_at),
            'items' => $items->map(fn ($i) => [
                'id' => (int) $i->id,
                'product' => [
                    'id' => (int) $i->product_id, 'code' => $i->product_code, 'name' => $i->product_name, 'unit_code' => $i->unit_code,
                    'is_lot_tracked' => (bool) $i->is_lot_tracked, 'is_perishable' => (bool) $i->is_perishable, 'requires_qc' => (bool) $i->requires_qc,
                ],
                'qty_ordered' => (float) $i->qty_ordered,
                'qty_received' => (float) $i->qty_received,
                'qty_remaining' => round((float) $i->qty_ordered - (float) $i->qty_received, 3),
                'unit_price' => (float) $i->unit_price,
            ])->values(),
            'deliveries' => $deliveries->map(fn ($d) => [
                'id' => (int) $d->id, 'number' => $d->number, 'status' => $d->status,
                'supplier_delivery_note' => $d->supplier_delivery_note, 'received_at' => $this->iso($d->received_at),
                'received_by_name' => $d->full_name,
                'lines' => ($lines[$d->id] ?? collect())->map(fn ($l) => [
                    'purchase_order_item_id' => $l->purchase_order_item_id === null ? null : (int) $l->purchase_order_item_id,
                    'product_code' => $l->product_code, 'lot_number' => $l->lot_number, 'expiry_date' => $l->expiry_date,
                    'lot_status' => $l->lot_status, 'quantity' => (float) $l->quantity, 'qty_rejected' => (float) $l->qty_rejected,
                    'rejection_reason' => $l->rejection_reason,
                ])->values(),
            ])->values(),
            'can' => [
                'validate' => $status === 'A_VALIDER' && (int) $row->created_by !== $userId && $this->access->can($userId, $orgId, 'purchase.validate'),
                'send' => $status === 'VALIDE' && $canCreate,
                'cancel' => in_array($status, PurchaseOrderService::CANCELLABLE, true) && $canCreate,
                'close' => $status === 'PARTIELLEMENT_RECU' && $canCreate,
                'receive' => in_array($status, PurchaseOrderService::RECEIVABLE, true) && $this->access->canReceiveAt($userId, (int) $row->delivery_warehouse_id),
            ],
        ];
    }

    private function baseQuery(): Builder
    {
        return DB::table('purchase_orders as po')
            ->join('organizations as o', 'o.id', '=', 'po.organization_id')
            ->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->join('warehouses as w', 'w.id', '=', 'po.delivery_warehouse_id')
            ->join('users as u', 'u.id', '=', 'po.created_by')
            ->leftJoin('users as v', 'v.id', '=', 'po.validated_by')
            ->leftJoin('purchase_requests as pr', 'pr.id', '=', 'po.purchase_request_id')
            ->select('po.*', 'o.code as org_code', 's.code as supplier_code', 's.name as supplier_name', 'w.code as wh_code', 'w.name as wh_name',
                'u.full_name as created_by_name', 'v.full_name as validated_by_name', 'pr.number as pr_number')
            ->selectRaw('(SELECT count(*) FROM purchase_order_items i WHERE i.purchase_order_id = po.id) AS items_count');
    }

    /** @return array<string, mixed> */
    private function summary(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'number' => $r->number,
            'status' => $r->status,
            'total_amount' => (float) $r->total_amount,
            'currency' => $r->currency,
            'organization' => ['id' => (int) $r->organization_id, 'code' => $r->org_code],
            'supplier' => ['id' => (int) $r->supplier_id, 'code' => $r->supplier_code, 'name' => $r->supplier_name],
            'delivery_warehouse' => ['id' => (int) $r->delivery_warehouse_id, 'code' => $r->wh_code, 'name' => $r->wh_name],
            'purchase_request' => $r->purchase_request_id === null ? null : ['id' => (int) $r->purchase_request_id, 'number' => $r->pr_number],
            'created_by' => ['id' => (int) $r->created_by, 'full_name' => $r->created_by_name],
            'items_count' => (int) $r->items_count,
            'expected_date' => $r->expected_date,
            'created_at' => $this->iso($r->created_at),
        ];
    }

    private function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc()->toIso8601ZuluString();
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
