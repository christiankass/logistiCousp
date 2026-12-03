<?php

namespace App\Modules\Maintenance\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Cursor;
use App\Modules\Maintenance\Services\MaintenanceService;
use App\Modules\Maintenance\Support\MaintenanceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Tickets de maintenance : signalement, affectation, travaux, pièces, validation ; plans préventifs. */
class MaintenanceController
{
    public const VIEWS = ['all', 'open', 'mine', 'assigned', 'to_validate'];

    public function __construct(
        private readonly MaintenanceAccess $access,
        private readonly MaintenanceService $service,
        private readonly Access $core,
    ) {}

    /** GET /maintenance/tickets?view=&status=&type=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'status' => ['nullable', Rule::in(MaintenanceService::STATUSES)],
            'type' => ['nullable', Rule::in(MaintenanceService::TYPES)],
            'asset_id' => ['nullable', 'integer'],
            'vehicle_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);
        $sites = $this->access->siteIds($userId, 'maintenance.read');

        $query = $this->baseQuery()->where(fn ($w) => $w->whereIn(DB::raw('COALESCE(a.site_id, v.home_site_id)'), $sites ?: [0])
            ->orWhere('t.reported_by', $userId)->orWhere('t.technician_id', $userId));
        switch ($data['view'] ?? 'all') {
            case 'open':
                $query->whereIn('t.status', MaintenanceService::ACTIVE);
                break;
            case 'mine':
                $query->where('t.reported_by', $userId);
                break;
            case 'assigned':
                $query->where('t.technician_id', $userId)->whereIn('t.status', ['AFFECTE', 'EN_COURS', 'EN_ATTENTE_PIECES']);
                break;
            case 'to_validate':
                $query->where('t.status', 'RESOLU')
                    ->whereIn(DB::raw('COALESCE(a.site_id, v.home_site_id)'), $this->access->siteIds($userId, 'maintenance.manage') ?: [0])
                    ->where(fn ($w) => $w->whereNull('t.technician_id')->orWhere('t.technician_id', '<>', $userId))
                    ->where(fn ($w) => $w->whereNull('t.resolved_by')->orWhere('t.resolved_by', '<>', $userId));
                break;
        }
        foreach (['status' => 't.status', 'type' => 't.ticket_type', 'asset_id' => 't.asset_id', 'vehicle_id' => 't.vehicle_id'] as $key => $column) {
            if (isset($data[$key])) {
                $query->where($column, $data[$key]);
            }
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(t.number) LIKE ?', [$like])->orWhereRaw('lower(t.description) LIKE ?', [$like])
                ->orWhereRaw('lower(a.inventory_number) LIKE ?', [$like])->orWhereRaw('lower(a.designation) LIKE ?', [$like])
                ->orWhereRaw('lower(v.plate_number) LIKE ?', [$like]));
        }
        if ($before > 0) {
            $query->where('t.id', '<', $before);
        }
        $rows = $query->orderByRaw("CASE WHEN t.status IN ('VALIDE','ANNULE') THEN 1 ELSE 0 END")
            ->orderByRaw("CASE t.priority WHEN 'CRITIQUE' THEN 0 WHEN 'HAUTE' THEN 1 WHEN 'NORMALE' THEN 2 ELSE 3 END")
            ->orderByDesc('t.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
            'can' => [
                'report' => $this->access->siteIds($userId, 'maintenance.report') !== [],
                'manage' => $this->access->siteIds($userId, 'maintenance.manage') !== [],
            ],
        ]);
    }

    /** GET /maintenance/tickets/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockVisible($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /maintenance/tickets { asset_id | vehicle_id, ticket_type?, priority?, description } */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'asset_id' => ['nullable', 'integer', 'required_without:vehicle_id'],
            'vehicle_id' => ['nullable', 'integer', 'required_without:asset_id'],
            'ticket_type' => ['sometimes', Rule::in(MaintenanceService::TYPES)],
            'priority' => ['sometimes', Rule::in(config('sigls.maintenance.priorities'))],
            'description' => ['required', 'string', 'min:3', 'max:2000'],
        ]);
        /** @var array{asset_id?:int|null, vehicle_id?:int|null, ticket_type?:string, priority?:string, description:string} $data */
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->report($userId, $data), 201);
    }

    /** POST /maintenance/tickets/{id}/assign { technician_id?, external_provider?, scheduled_for? } */
    public function assign(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'technician_id' => ['nullable', 'integer'],
            'external_provider' => ['nullable', 'string', 'max:200'],
            'scheduled_for' => ['nullable', 'date'],
        ]);
        /** @var array{technician_id?:int|null, external_provider?:string|null, scheduled_for?:string|null} $data */
        $this->service->assign($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    public function start(Request $request, int $id): JsonResponse
    {
        $this->service->start($this->userId($request), $id);

        return $this->respond($this->userId($request), $id);
    }

    public function hold(Request $request, int $id): JsonResponse
    {
        $this->service->hold($this->userId($request), $id, true);

        return $this->respond($this->userId($request), $id);
    }

    public function resume(Request $request, int $id): JsonResponse
    {
        $this->service->hold($this->userId($request), $id, false);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /maintenance/tickets/{id}/parts { warehouse_id + product_id | description + unit_cost?, quantity } */
    public function addPart(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'integer'],
            'product_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'string', 'max:200'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);
        /** @var array{warehouse_id?:int|null, product_id?:int|null, quantity:float|int|string, description?:string|null, unit_cost?:float|int|string|null} $data */
        $this->service->addPart($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id, 201);
    }

    /** POST /maintenance/tickets/{id}/resolve { resolution_notes, labor_cost?, currency? } */
    public function resolve(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'resolution_notes' => ['required', 'string', 'min:3', 'max:4000'],
            'labor_cost' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'currency' => ['nullable', Rule::in(config('sigls.procurement.currencies'))],
        ]);
        $this->service->resolve($this->userId($request), $id, (string) $data['resolution_notes'], (float) ($data['labor_cost'] ?? 0), $data['currency'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /maintenance/tickets/{id}/validate { decision: APPROUVE|REJETE, comment? } */
    public function validateTicket(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['APPROUVE', 'REJETE'])],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->service->validate($this->userId($request), $id, $data['decision'] === 'APPROUVE', $data['comment'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->cancel($this->userId($request), $id, (string) $data['reason']);

        return $this->respond($this->userId($request), $id);
    }

    // ------------------------------------------------------------------
    // Plans préventifs
    // ------------------------------------------------------------------

    /** GET /maintenance/plans */
    public function plans(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $sites = $this->access->siteIds($userId, 'maintenance.read');
        $manage = $this->access->siteIds($userId, 'maintenance.manage');
        $soonDays = (int) config('sigls.maintenance.due_soon_days');
        $soonKm = (int) config('sigls.maintenance.due_soon_km');
        $today = CarbonImmutable::today();

        $rows = DB::table('maintenance_plans as p')
            ->leftJoin('assets as a', 'a.id', '=', 'p.asset_id')
            ->leftJoin('vehicles as v', 'v.id', '=', 'p.vehicle_id')
            ->whereIn(DB::raw('COALESCE(a.site_id, v.home_site_id)'), $sites ?: [0])
            ->select('p.*', 'a.inventory_number', 'a.designation', 'v.plate_number', 'v.brand', 'v.model', 'v.current_odometer_km',
                DB::raw('COALESCE(a.site_id, v.home_site_id) AS site_id'))
            ->selectSub(fn ($q) => $q->from('maintenance_tickets as t')->whereColumn('t.plan_id', 'p.id')
                ->whereIn('t.status', MaintenanceService::ACTIVE)->select('t.id')->limit(1), 'open_ticket_id')
            ->orderByDesc('p.is_active')->orderByRaw('p.next_due_at NULLS LAST')->orderBy('p.id')->get();

        return response()->json([
            'data' => $rows->map(function ($p) use ($manage, $soonDays, $soonKm, $today) {
                $km = $p->current_odometer_km === null ? null : (int) $p->current_odometer_km;
                $overdue = ($p->next_due_at !== null && $p->next_due_at <= $today->toDateString())
                    || ($p->next_due_km !== null && $km !== null && $km >= (int) $p->next_due_km);
                $soon = ! $overdue && (($p->next_due_at !== null && $p->next_due_at <= $today->addDays($soonDays)->toDateString())
                    || ($p->next_due_km !== null && $km !== null && $km + $soonKm >= (int) $p->next_due_km));

                return [
                    'id' => (int) $p->id, 'name' => $p->name, 'is_active' => (bool) $p->is_active,
                    'target' => $this->target($p),
                    'interval_days' => $p->interval_days === null ? null : (int) $p->interval_days,
                    'interval_km' => $p->interval_km === null ? null : (int) $p->interval_km,
                    'last_done_at' => $p->last_done_at, 'last_done_km' => $p->last_done_km === null ? null : (int) $p->last_done_km,
                    'next_due_at' => $p->next_due_at, 'next_due_km' => $p->next_due_km === null ? null : (int) $p->next_due_km,
                    'current_km' => $km,
                    'due' => ! $p->is_active ? null : ($overdue ? 'OVERDUE' : ($soon ? 'SOON' : 'OK')),
                    'open_ticket_id' => $p->open_ticket_id === null ? null : (int) $p->open_ticket_id,
                    'can_manage' => in_array((int) $p->site_id, $manage, true),
                ];
            })->values(),
            'can' => ['manage' => $manage !== []],
        ]);
    }

    /** POST /maintenance/plans { asset_id | vehicle_id, name, interval_days?, interval_km?, last_done_at?, last_done_km? } */
    public function storePlan(Request $request): JsonResponse
    {
        $data = $request->validate([
            'asset_id' => ['nullable', 'integer', 'required_without:vehicle_id'],
            'vehicle_id' => ['nullable', 'integer', 'required_without:asset_id'],
            'name' => ['required', 'string', 'min:3', 'max:200'],
            'interval_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'interval_km' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'last_done_at' => ['nullable', 'date', 'before_or_equal:today'],
            'last_done_km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
        ]);
        /** @var array{asset_id?:int|null, vehicle_id?:int|null, name:string, interval_days?:int|null, interval_km?:int|null, last_done_at?:string|null, last_done_km?:int|null} $data */
        $id = $this->service->createPlan($this->userId($request), $data);

        return response()->json(['data' => ['id' => $id]], 201);
    }

    /** PATCH /maintenance/plans/{id} { name?, interval_days?, interval_km?, is_active? } */
    public function updatePlan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:200'],
            'interval_days' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:3650'],
            'interval_km' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        /** @var array{name?:string, interval_days?:int|null, interval_km?:int|null, is_active?:bool} $data */
        $this->service->updatePlan($this->userId($request), $id, $data);

        return response()->json(['data' => ['id' => $id]]);
    }

    /** POST /maintenance/plans/run : tickets préventifs des plans échus du périmètre. */
    public function runPlans(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $sites = $this->access->siteIds($userId, 'maintenance.manage');
        if ($sites === []) {
            throw ApiProblem::forbidden();
        }
        $ids = $this->service->generateDue($userId, $sites);

        return response()->json(['data' => ['created' => count($ids), 'ids' => $ids]], 201);
    }

    private function baseQuery(): Builder
    {
        return DB::table('maintenance_tickets as t')
            ->leftJoin('assets as a', 'a.id', '=', 't.asset_id')
            ->leftJoin('vehicles as v', 'v.id', '=', 't.vehicle_id')
            ->join('sites as s', 's.id', '=', DB::raw('COALESCE(a.site_id, v.home_site_id)'))
            ->join('users as r', 'r.id', '=', 't.reported_by')
            ->leftJoin('users as tech', 'tech.id', '=', 't.technician_id')
            ->select('t.*', 'a.inventory_number', 'a.designation', 'a.status as asset_status', 'v.plate_number', 'v.brand', 'v.model',
                'v.status as vehicle_status', 's.id as site_id', 's.code as site_code', 's.name as site_name',
                'r.full_name as reporter', 'tech.full_name as technician_name');
    }

    /** @return array<string, mixed> */
    private function target(object $row): array
    {
        return $row->asset_id !== null
            ? ['kind' => 'ASSET', 'id' => (int) $row->asset_id, 'code' => $row->inventory_number, 'label' => $row->designation]
            : ['kind' => 'VEHICLE', 'id' => (int) $row->vehicle_id, 'code' => $row->plate_number, 'label' => trim($row->brand.' '.$row->model)];
    }

    /** @return array<string, mixed> */
    private function summary(object $t): array
    {
        return [
            'id' => (int) $t->id, 'number' => $t->number, 'status' => $t->status, 'ticket_type' => $t->ticket_type, 'priority' => $t->priority,
            'description' => $t->description, 'organization_id' => (int) $t->organization_id,
            'target' => $this->target($t) + ['status' => $t->asset_id !== null ? $t->asset_status : $t->vehicle_status],
            'site' => ['id' => (int) $t->site_id, 'code' => $t->site_code, 'name' => $t->site_name],
            'reported_by' => ['id' => (int) $t->reported_by, 'full_name' => $t->reporter],
            'technician' => $t->technician_id === null ? null : ['id' => (int) $t->technician_id, 'full_name' => $t->technician_name],
            'external_provider' => $t->external_provider,
            'created_at' => $this->iso($t->created_at),
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $t = $this->baseQuery()->where('t.id', $id)->first();
        if ($t === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $site = (int) $t->site_id;
        $manager = $this->access->canOnSite($userId, $site, 'maintenance.manage');
        $worker = $this->access->canWork($userId, $t);
        $separate = $userId !== (int) $t->technician_id && $userId !== (int) $t->resolved_by;

        $parts = DB::table('maintenance_parts as mp')->leftJoin('stock_movements as sm', 'sm.id', '=', 'mp.stock_movement_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'sm.warehouse_id')->leftJoin('stock_lots as l', 'l.id', '=', 'sm.lot_id')
            ->where('mp.ticket_id', $id)->orderBy('mp.id')
            ->select('mp.*', 'w.code as warehouse_code', 'l.lot_number')->get()
            ->map(fn ($p) => [
                'id' => (int) $p->id, 'description' => $p->description, 'quantity' => (float) $p->quantity,
                'unit_cost' => $p->unit_cost === null ? null : (float) $p->unit_cost,
                'total' => $p->unit_cost === null ? null : round((float) $p->quantity * (float) $p->unit_cost, 2),
                'source' => $p->stock_movement_id === null ? 'EXTERNE' : 'STOCK',
                'warehouse_code' => $p->warehouse_code, 'lot_number' => $p->lot_number,
            ])->values();
        $partsCost = round((float) $parts->sum(fn ($p) => $p['total'] ?? 0), 2);

        $open = ['AFFECTE', 'EN_COURS', 'EN_ATTENTE_PIECES'];
        $technicians = null;
        if ($manager && in_array($t->status, ['OUVERT', 'AFFECTE'], true)) {
            $technicians = $this->technicians($site);
        }
        $warehouses = null;
        if ($worker && in_array($t->status, $open, true)) {
            $ids = $this->core->warehouseIds($userId, 'stock.issue');
            $warehouses = DB::table('warehouses')->whereIn('id', $ids ?: [0])->where('organization_id', $t->organization_id)
                ->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($w) => ['id' => (int) $w->id, 'code' => $w->code, 'name' => $w->name])->values();
        }

        return response()->json(['data' => $this->summary($t) + [
            'previous_status' => $t->previous_asset_status,
            'status_reason' => $t->status_reason,
            'plan' => $t->plan_id === null ? null : ['id' => (int) $t->plan_id, 'name' => DB::table('maintenance_plans')->where('id', $t->plan_id)->value('name')],
            'scheduled_for' => $this->iso($t->scheduled_for),
            'resolved_at' => $this->iso($t->resolved_at),
            'resolved_by' => $t->resolved_by === null ? null : ['id' => (int) $t->resolved_by, 'full_name' => DB::table('users')->where('id', $t->resolved_by)->value('full_name')],
            'validated_by' => $t->validated_by === null ? null : ['id' => (int) $t->validated_by, 'full_name' => DB::table('users')->where('id', $t->validated_by)->value('full_name')],
            'resolution_notes' => $t->resolution_notes,
            'labor_cost' => (float) $t->labor_cost, 'currency' => $t->currency,
            'parts' => $parts, 'parts_cost' => $partsCost, 'total_cost' => round($partsCost + (float) $t->labor_cost, 2),
            'technicians' => $technicians,
            'warehouses' => $warehouses,
            'can' => [
                'assign' => $manager && in_array($t->status, ['OUVERT', 'AFFECTE'], true),
                'cancel' => $manager && in_array($t->status, ['OUVERT', 'AFFECTE'], true),
                'start' => $worker && $t->status === 'AFFECTE',
                'hold' => $worker && $t->status === 'EN_COURS',
                'resume' => $worker && $t->status === 'EN_ATTENTE_PIECES',
                'add_part' => $worker && in_array($t->status, $open, true),
                'resolve' => $worker && $t->status === 'EN_COURS',
                'validate' => $manager && $separate && $t->status === 'RESOLU',
            ],
            // Le gestionnaire voit pourquoi il ne peut pas valider (RG-02).
            'validation_blocked' => $manager && ! $separate && $t->status === 'RESOLU',
        ]], $status);
    }

    /** @return list<array{id:int, full_name:string, open_tickets:int}> */
    private function technicians(int $siteId): array
    {
        $users = DB::table('users as u')->where('u.status', 'ACTIF')
            ->whereExists(fn ($q) => $q->from('user_role_scopes as urs')->join('roles as r', 'r.id', '=', 'urs.role_id')
                ->whereColumn('urs.user_id', 'u.id')->whereIn('r.code', $this->core->rolesFor('maintenance.work')))
            ->orderBy('u.full_name')->get(['u.id', 'u.full_name']);
        $out = [];
        foreach ($users as $u) {
            if ($this->access->canOnSite((int) $u->id, $siteId, 'maintenance.work')) {
                $out[] = [
                    'id' => (int) $u->id, 'full_name' => (string) $u->full_name,
                    'open_tickets' => DB::table('maintenance_tickets')->where('technician_id', $u->id)->whereIn('status', ['AFFECTE', 'EN_COURS', 'EN_ATTENTE_PIECES'])->count(),
                ];
            }
        }

        return $out;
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
