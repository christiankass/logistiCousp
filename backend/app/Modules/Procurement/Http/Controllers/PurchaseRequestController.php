<?php

namespace App\Modules\Procurement\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use App\Modules\Core\Workflow\WorkflowService;
use App\Modules\Procurement\Services\PurchaseRequestService;
use App\Modules\Procurement\Support\ProcurementAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Demandes d'achat : liste, fiche, création et modification des
 * brouillons, circuit de validation et consultation des fournisseurs
 * (docs/06-api.md, Achats).
 */
class PurchaseRequestController
{
    public const VIEWS = ['all', 'drafts', 'to_approve', 'to_order'];

    public function __construct(
        private readonly ProcurementAccess $access,
        private readonly PurchaseRequestService $service,
        private readonly WorkflowService $workflow,
    ) {}

    /** GET /purchase-requests?view=all|drafts|to_approve|to_order&status=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'status' => ['nullable', Rule::in(PurchaseRequestService::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);

        $query = $this->baseQuery()->whereIn('pr.organization_id', $this->access->readableOrgIds($userId) ?: [0]);
        switch ($data['view'] ?? 'all') {
            case 'drafts':
                $query->where('pr.status', 'BROUILLON')->whereIn('pr.organization_id', $this->access->orgIds($userId, 'purchase.create') ?: [0]);
                break;
            case 'to_approve':
                [$sql, $b] = $this->access->approverSql($userId);
                $query->whereRaw($sql, $b);
                break;
            case 'to_order':
                $query->whereIn('pr.status', PurchaseRequestService::QUOTING)
                    ->whereIn('pr.organization_id', $this->access->orgIds($userId, 'purchase.create') ?: [0]);
                break;
        }
        if (isset($data['status'])) {
            $query->where('pr.status', $data['status']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(pr.number) LIKE ?', [$like])
                ->orWhereRaw("lower(coalesce(pr.justification, '')) LIKE ?", [$like])
                ->orWhereRaw("lower(coalesce(lr.number, '')) LIKE ?", [$like]));
        }
        if ($before > 0) {
            $query->where('pr.id', '<', $before);
        }
        $rows = $query->orderByDesc('pr.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
        ]);
    }

    /** GET /purchase-requests/options : organisations, directions, entrepôts et fournisseurs proposés. */
    public function options(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $orgIds = $this->access->orgIds($userId, 'purchase.create');
        $organizations = DB::table('organizations')->whereIn('id', $orgIds ?: [0])->orderBy('code')->get(['id', 'code', 'name']);
        $departments = DB::table('departments')->whereIn('organization_id', $orgIds ?: [0])->where('is_active', true)
            ->orderBy('code')->get(['id', 'code', 'name', 'organization_id']);
        $warehouses = DB::table('warehouses as w')->join('sites as s', 's.id', '=', 'w.site_id')
            ->whereIn('w.organization_id', $orgIds ?: [0])->where('w.is_active', true)->where('s.is_active', true)
            ->orderBy('w.code')->get(['w.id', 'w.code', 'w.name', 'w.organization_id']);
        $suppliers = DB::table('suppliers')->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);

        return response()->json(['data' => [
            'organizations' => $organizations->map(fn ($o) => ['id' => (int) $o->id, 'code' => $o->code, 'name' => $o->name])->values(),
            'departments' => $departments->map(fn ($d) => ['id' => (int) $d->id, 'code' => $d->code, 'name' => $d->name, 'organization_id' => (int) $d->organization_id])->values(),
            'warehouses' => $warehouses->map(fn ($w) => ['id' => (int) $w->id, 'code' => $w->code, 'name' => $w->name, 'organization_id' => (int) $w->organization_id])->values(),
            'suppliers' => $suppliers->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name])->values(),
            'currencies' => (array) config('sigls.procurement.currencies'),
            'quotation_threshold' => (float) config('sigls.procurement.quotation_threshold'),
            'min_quotations' => (int) config('sigls.procurement.min_quotations'),
        ]]);
    }

    /** GET /purchase-requests/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        $this->findVisible($userId, $id);

        return $this->respond($userId, $id);
    }

    /** POST /purchase-requests */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->create($userId, $data), 201);
    }

    /** PATCH /purchase-requests/{id} (brouillon uniquement) */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $userId = $this->userId($request);
        $this->service->update($userId, $id, $data);

        return $this->respond($userId, $id);
    }

    /** POST /purchase-requests/{id}/submit */
    public function submit(Request $request, int $id): JsonResponse
    {
        $this->service->submit($this->userId($request), $id);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /purchase-requests/{id}/decisions { decision, comment } */
    public function decide(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(WorkflowService::DECISIONS)],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        /** @var array{decision:string, comment?:string|null} $data */
        $this->service->decide($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /purchase-requests/{id}/cancel { reason } */
    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->cancel($this->userId($request), $id, (string) $data['reason']);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /purchase-requests/{id}/quotations */
    public function addQuotation(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'total_amount' => ['required', 'numeric', 'min:0', 'max:99999999999999'],
            'currency' => ['nullable', Rule::in((array) config('sigls.procurement.currencies'))],
            'delivery_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
        ]);
        /** @var array{supplier_id:int, total_amount:float|int|string, currency?:string|null, delivery_days?:int|null, valid_until?:string|null} $data */
        $this->service->addQuotation($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id, 201);
    }

    /** DELETE /purchase-requests/{id}/quotations/{quotation} */
    public function deleteQuotation(Request $request, int $id, int $quotation): JsonResponse
    {
        $this->service->deleteQuotation($this->userId($request), $id, $quotation);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /purchase-requests/{id}/quotations/{quotation}/select { reason } */
    public function selectQuotation(Request $request, int $id, int $quotation): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->selectQuotation($this->userId($request), $id, $quotation, (string) $data['reason']);

        return $this->respond($this->userId($request), $id);
    }

    public function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->detail($userId, $id)], $status);
    }

    private function findVisible(int $userId, int $id): object
    {
        $row = DB::table('purchase_requests')->where('id', $id)->first();
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeRead($userId, (int) $row->organization_id);

        return $row;
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'organization_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'department_id' => ['nullable', 'integer'],
            'justification' => ['nullable', 'string', 'max:2000'],
            'budget_line' => ['nullable', 'string', 'max:50'],
            'currency' => ['sometimes', Rule::in((array) config('sigls.procurement.currencies'))],
            'submit' => ['sometimes', 'boolean'],
            'items' => [$req, 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'items.*.estimated_unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999999999'],
        ];
    }

    /** @return array<string, mixed> */
    private function detail(int $userId, int $id): array
    {
        $row = $this->baseQuery()->where('pr.id', $id)->first();
        $locale = app()->getLocale();
        $orgId = (int) $row->organization_id;

        $items = DB::table('purchase_request_items as i')
            ->join('products as p', 'p.id', '=', 'i.product_id')
            ->leftJoin('request_items as ri', 'ri.id', '=', 'i.request_item_id')
            ->where('i.purchase_request_id', $id)->orderBy('i.id')
            ->select('i.*', 'p.code as product_code', 'p.unit_code', 'ri.request_id as origin_request_id')
            ->selectRaw('sigls.label(p.name, ?) AS product_name', [$locale])
            ->get();
        $quotations = DB::table('quotations as q')->join('suppliers as s', 's.id', '=', 'q.supplier_id')
            ->where('q.purchase_request_id', $id)->orderBy('q.total_amount')->orderBy('q.id')
            ->get(['q.*', 's.code as supplier_code', 's.name as supplier_name']);
        $orders = DB::table('purchase_orders as po')->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.purchase_request_id', $id)->orderBy('po.id')
            ->get(['po.id', 'po.number', 'po.status', 'po.total_amount', 'po.currency', 's.name as supplier_name']);
        $step = $row->current_step_id === null ? null : $this->workflow->step((int) $row->current_step_id);
        $approvals = $this->workflow->approvals(PurchaseRequestService::DOCUMENT_TYPE, $id);

        $canCreate = $this->access->can($userId, $orgId, 'purchase.create');
        $status = $row->status;
        $quoting = in_array($status, PurchaseRequestService::QUOTING, true);
        $competition = $this->service->requiresCompetition($row);

        return $this->summary($row) + [
            'justification' => $row->justification,
            'budget_line' => $row->budget_line,
            'cancel_reason' => $row->cancel_reason,
            'approved_at' => $this->iso($row->approved_at),
            'current_step' => $step === null ? null : [
                'id' => (int) $step->id, 'order' => (int) $step->step_order, 'count' => $this->workflow->stepCount((int) $step->id),
                'role' => ['code' => $step->role_code, 'name' => $step->role_name],
            ],
            'requires_competition' => $competition,
            'min_quotations' => $competition ? (int) config('sigls.procurement.min_quotations') : 0,
            'items' => $items->map(fn ($i) => [
                'id' => (int) $i->id,
                'product' => ['id' => (int) $i->product_id, 'code' => $i->product_code, 'name' => $i->product_name, 'unit_code' => $i->unit_code],
                'quantity' => (float) $i->quantity,
                'estimated_unit_price' => $i->estimated_unit_price === null ? null : (float) $i->estimated_unit_price,
                'origin_request_id' => $i->origin_request_id === null ? null : (int) $i->origin_request_id,
            ])->values(),
            'quotations' => $quotations->map(fn ($q) => [
                'id' => (int) $q->id,
                'supplier' => ['id' => (int) $q->supplier_id, 'code' => $q->supplier_code, 'name' => $q->supplier_name],
                'total_amount' => (float) $q->total_amount, 'currency' => $q->currency,
                'delivery_days' => $q->delivery_days === null ? null : (int) $q->delivery_days,
                'valid_until' => $q->valid_until, 'is_selected' => (bool) $q->is_selected,
                'selection_reason' => $q->selection_reason, 'received_at' => $this->iso($q->received_at),
            ])->values(),
            'purchase_orders' => $orders->map(fn ($o) => [
                'id' => (int) $o->id, 'number' => $o->number, 'status' => $o->status,
                'total_amount' => (float) $o->total_amount, 'currency' => $o->currency, 'supplier_name' => $o->supplier_name,
            ])->values(),
            'decisions' => array_map(fn ($a) => [
                'decision' => $a->decision, 'comment' => $a->comment, 'at' => $this->iso($a->decided_at),
                'by' => ['id' => (int) $a->decided_by, 'full_name' => $a->decided_by_name],
                'step' => ['order' => (int) $a->step_order, 'role' => ['code' => $a->role_code, 'name' => $a->role_name]],
            ], $approvals),
            'can' => [
                'edit' => $canCreate && $status === 'BROUILLON',
                'submit' => $canCreate && $status === 'BROUILLON',
                'decide' => $status === 'EN_VALIDATION' && $this->access->canDecide($userId, $id),
                'quote' => $canCreate && $quoting,
                'order' => $canCreate && $quoting,
                'cancel' => $canCreate && in_array($status, PurchaseRequestService::CANCELLABLE, true),
            ],
        ];
    }

    private function baseQuery(): Builder
    {
        return DB::table('purchase_requests as pr')
            ->join('organizations as o', 'o.id', '=', 'pr.organization_id')
            ->join('users as u', 'u.id', '=', 'pr.created_by')
            ->leftJoin('departments as d', 'd.id', '=', 'pr.department_id')
            ->leftJoin('logistics_requests as lr', 'lr.id', '=', 'pr.origin_request_id')
            ->select('pr.*', 'o.code as org_code', 'u.full_name as created_by_name', 'd.code as dept_code', 'd.name as dept_name', 'lr.number as origin_number')
            ->selectRaw('(SELECT count(*) FROM purchase_request_items i WHERE i.purchase_request_id = pr.id) AS items_count')
            ->selectRaw('(SELECT count(*) FROM quotations q WHERE q.purchase_request_id = pr.id) AS quotations_count');
    }

    /** @return array<string, mixed> */
    private function summary(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'number' => $r->number,
            'status' => $r->status,
            'estimated_amount' => (float) $r->estimated_amount,
            'currency' => $r->currency,
            'organization' => ['id' => (int) $r->organization_id, 'code' => $r->org_code],
            'department' => $r->department_id === null ? null : ['id' => (int) $r->department_id, 'code' => $r->dept_code, 'name' => $r->dept_name],
            'origin_request' => $r->origin_request_id === null ? null : ['id' => (int) $r->origin_request_id, 'number' => $r->origin_number],
            'created_by' => ['id' => (int) $r->created_by, 'full_name' => $r->created_by_name],
            'items_count' => (int) $r->items_count,
            'quotations_count' => (int) $r->quotations_count,
            'created_at' => $this->iso($r->created_at),
            'submitted_at' => $this->iso($r->submitted_at),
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
