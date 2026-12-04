<?php

namespace App\Modules\Requests\Http\Controllers;

use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Cursor;
use App\Modules\Core\Workflow\WorkflowService;
use App\Modules\Requests\Services\RequestService;
use App\Modules\Requests\Support\RequestAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Demandes logistiques : liste, fiche, historique, disponibilités, et
 * création ou modification des brouillons (docs/06-api.md §6.2).
 */
class RequestController
{
    public const VIEWS = ['all', 'mine', 'to_approve', 'to_execute'];

    public function __construct(
        private readonly RequestAccess $access,
        private readonly Access $core,
        private readonly RequestService $service,
        private readonly WorkflowService $workflow,
    ) {}

    /** GET /requests?view=mine|to_approve|to_execute&status=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'status' => ['nullable', Rule::in(RequestService::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);

        [$visible, $bindings] = $this->access->visibleSql($userId);
        $query = $this->baseQuery()->whereRaw($visible, $bindings);

        switch ($data['view'] ?? 'all') {
            case 'mine':
                $query->where('lr.requester_id', $userId);
                break;
            case 'to_approve':
                [$sql, $b] = $this->access->approverSql($userId);
                $query->whereRaw($sql, $b);
                break;
            case 'to_execute':
                $warehouses = $this->core->warehouseIds($userId, 'request.execute') ?: [0];
                $query->whereIn('lr.status', ['APPROUVEE', 'EN_PREPARATION'])
                    ->whereExists(fn ($q) => $q->from('request_items as ri')->whereColumn('ri.request_id', 'lr.id')
                        ->where('ri.qty_approved', '>', 0)->whereIn('ri.source_warehouse_id', $warehouses));
                break;
        }
        if (isset($data['status'])) {
            $query->where('lr.status', $data['status']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(lr.number) LIKE ?', [$like])->orWhereRaw("lower(coalesce(lr.justification, '')) LIKE ?", [$like]));
        }
        if ($before > 0) {
            $query->where('lr.id', '<', $before);
        }

        $rows = $query->orderByDesc('lr.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
        ]);
    }

    /** GET /requests/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        $this->access->findVisible($userId, $id);

        return $this->respond($userId, $id);
    }

    /** GET /requests/options : directions, sites et entrepôts proposés à la création. */
    public function options(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $departments = $this->access->departmentsForCreation($userId);
        $orgIds = array_values(array_unique(array_map(fn ($d) => (int) $d->organization_id, $departments)));

        $sites = DB::table('sites')->whereIn('organization_id', $orgIds ?: [0])->where('is_active', true)
            ->orderBy('code')->get(['id', 'code', 'name', 'organization_id']);
        $warehouses = DB::table('warehouses')->whereIn('organization_id', $orgIds ?: [0])->where('is_active', true)
            ->orderBy('code')->get(['id', 'code', 'name', 'organization_id', 'site_id']);

        return response()->json(['data' => [
            'departments' => array_map(fn ($d) => [
                'id' => (int) $d->id, 'code' => $d->code, 'name' => $d->name,
                'organization' => ['id' => (int) $d->organization_id, 'code' => $d->organization_code],
                'site_id' => $d->site_id === null ? null : (int) $d->site_id,
            ], $departments),
            'sites' => $sites->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name, 'organization_id' => (int) $s->organization_id])->values(),
            'warehouses' => $warehouses->map(fn ($w) => ['id' => (int) $w->id, 'code' => $w->code, 'name' => $w->name, 'organization_id' => (int) $w->organization_id])->values(),
            'priorities' => RequestService::PRIORITIES,
        ]]);
    }

    /** GET /requests/{id}/history : statuts et décisions, dans l'ordre. */
    public function history(Request $request, int $id): JsonResponse
    {
        $this->access->findVisible($this->userId($request), $id);

        $events = [];
        $rows = DB::table('request_status_history as h')
            ->join('users as u', 'u.id', '=', 'h.changed_by')
            ->where('h.request_id', $id)->orderBy('h.changed_at')->orderBy('h.id')
            ->get(['h.changed_at', 'h.from_status', 'h.to_status', 'h.changed_by', 'h.reason', 'u.full_name']);
        foreach ($rows as $h) {
            $events[] = $this->event('STATUT', $h->changed_at, (int) $h->changed_by, $h->full_name, $h->reason, [
                'from_status' => $h->from_status, 'to_status' => $h->to_status,
            ]);
        }
        foreach ($this->workflow->approvals(RequestService::DOCUMENT_TYPE, $id) as $a) {
            $events[] = $this->event('DECISION', $a->decided_at, (int) $a->decided_by, $a->decided_by_name, $a->comment, [
                'decision' => $a->decision,
                'step' => ['order' => (int) $a->step_order, 'role' => ['code' => $a->role_code, 'name' => $a->role_name]],
            ]);
        }
        // Ordre chronologique ; à la même seconde, la décision précède le changement de statut qu'elle provoque.
        usort($events, fn (array $x, array $y) => [$x['at'], $x['kind'] === 'DECISION' ? 0 : 1] <=> [$y['at'], $y['kind'] === 'DECISION' ? 0 : 1]);

        return response()->json(['data' => $events]);
    }

    /** GET /requests/{id}/availability : proposition d'allocation FEFO par entrepôt. */
    public function availability(Request $request, int $id): JsonResponse
    {
        $row = $this->access->findVisible($this->userId($request), $id);

        return response()->json(['data' => $this->service->availability($row)]);
    }

    /** POST /requests */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $userId = $this->userId($request);
        $id = $this->service->create($userId, $data);

        return $this->respond($userId, $id, 201);
    }

    /** PATCH /requests/{id} (brouillon uniquement) */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $userId = $this->userId($request);
        $this->service->update($userId, $id, $data, self::version($request));

        return $this->respond($userId, $id);
    }

    /** Fiche complète, avec ETag = version (concurrence optimiste). */
    public function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $detail = $this->detail($userId, $id);

        return response()->json(['data' => $detail], $status)->header('ETag', '"'.$detail['version'].'"');
    }

    /** Version attendue : en-tête If-Match ou champ « version ». */
    public static function version(Request $request): ?int
    {
        $header = trim((string) $request->header('If-Match'));
        if ($header !== '' && $header !== '*') {
            $value = trim(preg_replace('/^W\//', '', $header) ?? '', '"');

            return ctype_digit($value) ? (int) $value : -1;
        }
        $body = $request->input('version');

        return is_numeric($body) ? (int) $body : null;
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'department_id' => [$req, 'integer'],
            'destination_site_id' => ['nullable', 'integer'],
            'preferred_warehouse_id' => ['nullable', 'integer'],
            'emergency_operation_id' => ['nullable', 'integer'],
            'priority' => ['sometimes', Rule::in(RequestService::PRIORITIES)],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'justification' => ['nullable', 'string', 'max:2000'],
            'allow_partial' => ['sometimes', 'boolean'],
            'submit' => ['sometimes', 'boolean'],
            'items' => [$req, 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty_requested' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
            'items.*.comment' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    private function detail(int $userId, int $id): array
    {
        $row = $this->baseQuery()->where('lr.id', $id)->first();
        $locale = app()->getLocale();

        $items = DB::table('request_items as ri')
            ->join('products as p', 'p.id', '=', 'ri.product_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'ri.source_warehouse_id')
            ->where('ri.request_id', $id)->orderBy('ri.id')
            ->select('ri.*', 'p.code as product_code', 'p.unit_code', 'w.code as warehouse_code', 'w.name as warehouse_name')
            ->selectRaw('sigls.label(p.name, ?) AS product_name', [$locale])
            ->get();
        $reservations = DB::table('stock_reservations as r')
            ->join('stock_balances as b', 'b.id', '=', 'r.balance_id')
            ->join('stock_lots as l', 'l.id', '=', 'b.lot_id')
            ->whereIn('r.request_item_id', $items->pluck('id')->all() ?: [0])
            ->orderBy('l.expiry_date')->orderBy('r.id')
            ->get(['r.request_item_id', 'r.quantity', 'r.status', 'r.expires_at', 'l.lot_number', 'l.expiry_date'])
            ->groupBy('request_item_id');
        $shipments = DB::table('shipments')->where('request_id', $id)->orderBy('id')->get();

        $step = $row->current_step_id === null ? null : $this->workflow->step((int) $row->current_step_id);
        $isRequester = (int) $row->requester_id === $userId;
        $status = $row->status;

        return $this->summary($row) + [
            'justification' => $row->justification,
            'allow_partial' => (bool) $row->allow_partial,
            'preferred_warehouse' => $row->preferred_warehouse_id === null ? null
                : ['id' => (int) $row->preferred_warehouse_id, 'code' => $row->pw_code, 'name' => $row->pw_name],
            'current_step' => $step === null ? null : [
                'id' => (int) $step->id, 'order' => (int) $step->step_order, 'count' => $this->workflow->stepCount((int) $step->id),
                'is_last' => $this->workflow->isLastStep((int) $step->id),
                'role' => ['code' => $step->role_code, 'name' => $step->role_name],
            ],
            'approved_at' => $this->iso($row->approved_at),
            'closed_at' => $this->iso($row->closed_at),
            'updated_at' => $this->iso($row->updated_at),
            'items' => $items->map(fn ($i) => [
                'id' => (int) $i->id,
                'product' => ['id' => (int) $i->product_id, 'code' => $i->product_code, 'name' => $i->product_name, 'unit_code' => $i->unit_code],
                'qty_requested' => (float) $i->qty_requested,
                'qty_approved' => $i->qty_approved === null ? null : (float) $i->qty_approved,
                'qty_reserved' => (float) $i->qty_reserved,
                'qty_shipped' => (float) $i->qty_shipped,
                'qty_received' => (float) $i->qty_received,
                'source_warehouse' => $i->source_warehouse_id === null ? null
                    : ['id' => (int) $i->source_warehouse_id, 'code' => $i->warehouse_code, 'name' => $i->warehouse_name],
                'comment' => $i->comment,
                'reservations' => ($reservations[$i->id] ?? collect())->map(fn ($r) => [
                    'lot_number' => $r->lot_number, 'expiry_date' => $r->expiry_date, 'quantity' => (float) $r->quantity,
                    'status' => $r->status, 'expires_at' => $this->iso($r->expires_at),
                ])->values(),
            ])->values(),
            'shipments' => $shipments->map(fn ($s) => [
                'id' => (int) $s->id, 'number' => $s->number, 'status' => $s->status, 'carrier' => $s->carrier,
                'waybill_number' => $s->waybill_number, 'dispatched_at' => $this->iso($s->dispatched_at),
                'delivered_at' => $this->iso($s->delivered_at), 'received_by_name' => $s->received_by_name,
            ])->values(),
            'can' => [
                'edit' => $isRequester && $status === 'BROUILLON',
                'submit' => $isRequester && $status === 'BROUILLON',
                'decide' => $status === 'EN_VALIDATION' && $this->access->canDecide($userId, $id),
                'prepare' => $status === 'APPROUVEE' && $this->access->canExecute($userId, $id),
                'ship' => $status === 'EN_PREPARATION' && $this->access->canExecute($userId, $id),
                'receive' => $status === 'EXPEDIEE' && $this->access->canReceive($userId, $row),
                'cancel' => in_array($status, RequestService::CANCELLABLE, true) && ($isRequester || $this->access->canManage($userId, $id)),
                'close' => $status === 'PARTIELLEMENT_SERVIE' && ($isRequester || $this->access->canManage($userId, $id)),
            ],
        ];
    }

    private function baseQuery(): Builder
    {
        return DB::table('logistics_requests as lr')
            ->join('organizations as o', 'o.id', '=', 'lr.organization_id')
            ->join('users as u', 'u.id', '=', 'lr.requester_id')
            ->join('departments as d', 'd.id', '=', 'lr.department_id')
            ->join('sites as s', 's.id', '=', 'lr.destination_site_id')
            ->leftJoin('warehouses as pw', 'pw.id', '=', 'lr.preferred_warehouse_id')
            ->select('lr.*', 'o.code as org_code', 'u.full_name as requester_name', 'd.code as dept_code', 'd.name as dept_name',
                's.code as site_code', 's.name as site_name', 'pw.code as pw_code', 'pw.name as pw_name')
            ->selectRaw('(SELECT count(*) FROM request_items ri WHERE ri.request_id = lr.id) AS items_count');
    }

    /** @return array<string, mixed> */
    private function summary(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'number' => $r->number,
            'status' => $r->status,
            'priority' => $r->priority,
            'emergency_operation_id' => $r->emergency_operation_id === null ? null : (int) $r->emergency_operation_id,
            'needed_by' => $r->needed_by,
            'estimated_amount' => (float) $r->estimated_amount,
            'version' => (int) $r->version,
            'organization' => ['id' => (int) $r->organization_id, 'code' => $r->org_code],
            'requester' => ['id' => (int) $r->requester_id, 'full_name' => $r->requester_name],
            'department' => ['id' => (int) $r->department_id, 'code' => $r->dept_code, 'name' => $r->dept_name],
            'destination_site' => ['id' => (int) $r->destination_site_id, 'code' => $r->site_code, 'name' => $r->site_name],
            'items_count' => (int) $r->items_count,
            'created_at' => $this->iso($r->created_at),
            'submitted_at' => $this->iso($r->submitted_at),
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array{kind:string, at:string, by:array{id:int, full_name:string}, comment:string|null}&array<string, mixed>
     */
    private function event(string $kind, mixed $at, int $by, mixed $name, mixed $comment, array $fields): array
    {
        return [
            'kind' => $kind,
            'at' => (string) $this->iso((string) $at),
            'by' => ['id' => $by, 'full_name' => (string) $name],
            'comment' => $comment === null ? null : (string) $comment,
        ] + $fields;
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
