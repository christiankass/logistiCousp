<?php

namespace App\Modules\Emergency\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Emergency\Services\EmergencyService;
use App\Modules\Emergency\Support\EmergencyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Opérations d'urgence : pilotage, besoins, équipes, mobilisation, préemption, bilan. */
class EmergencyController
{
    public function __construct(
        private readonly EmergencyAccess $access,
        private readonly EmergencyService $service,
    ) {}

    /** GET /emergencies?status=&q= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...EmergencyService::STATUSES, 'OPEN'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $userId = $this->userId($request);
        $orgs = $this->access->orgIds($userId, 'emergency.read');
        $query = DB::table('emergency_operations as e')->join('provinces as p', 'p.id', '=', 'e.province_id')
            ->join('users as c', 'c.id', '=', 'e.coordinator_id')->join('organizations as o', 'o.id', '=', 'e.organization_id')
            ->whereIn('e.organization_id', $orgs ?: [0])
            ->select('e.*', 'p.code as province_code', 'p.name as province_name', 'c.full_name as coordinator_name', 'o.code as org_code')
            ->selectRaw('(SELECT count(*) FROM logistics_requests lr WHERE lr.emergency_operation_id = e.id) AS requests_count')
            ->selectRaw('(SELECT count(*) FROM emergency_teams t WHERE t.operation_id = e.id AND (t.deployed_to IS NULL OR t.deployed_to >= CURRENT_DATE)) AS deployed_count');
        if (($data['status'] ?? null) === 'OPEN') {
            $query->whereIn('e.status', EmergencyService::OPEN);
        } elseif (isset($data['status'])) {
            $query->where('e.status', $data['status']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(e.code) LIKE ?', [$like])->orWhereRaw('lower(e.name) LIKE ?', [$like]));
        }
        $rows = $query->orderByRaw("CASE e.status WHEN 'ACTIVE' THEN 0 WHEN 'PREPARATION' THEN 1 WHEN 'DESESCALADE' THEN 2 ELSE 3 END")
            ->orderByDesc('e.started_at')->limit(200)->get();

        return response()->json([
            'data' => $rows->map(fn ($e) => $this->summary($e))->values(),
            'can' => ['open' => $this->access->orgIds($userId, 'emergency.manage') !== []],
        ]);
    }

    /** GET /emergencies/options : listes des formulaires. */
    public function options(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $read = $this->access->orgIds($userId, 'emergency.read');
        $manage = $this->access->orgIds($userId, 'emergency.manage');
        $locale = app()->getLocale();

        return response()->json(['data' => [
            'organizations' => DB::table('organizations')->whereIn('id', $manage ?: [0])->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($o) => ['id' => (int) $o->id, 'code' => $o->code, 'name' => $o->name])->values(),
            'provinces' => DB::table('provinces')->orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'code' => $p->code, 'name' => $p->name])->values(),
            'hazards' => config('sigls.emergency.hazards'),
            'team_roles' => config('sigls.emergency.team_roles'),
            'users' => DB::table('users')->whereIn('organization_id', $read ?: [0])->where('status', 'ACTIF')->orderBy('full_name')
                ->get(['id', 'full_name', 'organization_id'])->map(fn ($u) => ['id' => (int) $u->id, 'full_name' => $u->full_name, 'organization_id' => (int) $u->organization_id])->values(),
            'products' => DB::table('products')->where('is_active', true)->orderBy('code')->limit(1000)
                ->select('id', 'code', 'unit_code')->selectRaw('sigls.label(name, ?) AS name', [$locale])->get()
                ->map(fn ($p) => ['id' => (int) $p->id, 'code' => $p->code, 'name' => $p->name, 'unit_code' => $p->unit_code])->values(),
            'warehouses' => DB::table('warehouses')->whereIn('organization_id', $read ?: [0])->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'organization_id', 'site_id'])
                ->map(fn ($w) => ['id' => (int) $w->id, 'code' => $w->code, 'name' => $w->name, 'organization_id' => (int) $w->organization_id, 'site_id' => (int) $w->site_id])->values(),
            'departments' => DB::table('departments')->whereIn('organization_id', $read ?: [0])->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'organization_id', 'site_id'])
                ->map(fn ($d) => ['id' => (int) $d->id, 'code' => $d->code, 'name' => $d->name, 'organization_id' => (int) $d->organization_id, 'site_id' => $d->site_id === null ? null : (int) $d->site_id])->values(),
            'sites' => DB::table('sites')->whereIn('organization_id', $read ?: [0])->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'organization_id'])
                ->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name, 'organization_id' => (int) $s->organization_id])->values(),
        ]]);
    }

    /** GET /emergencies/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockVisible($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /emergencies { organization_id?, name, hazard, province_id, zone_description?, status?, coordinator_id? } */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['nullable', 'integer'],
            'name' => ['required', 'string', 'min:3', 'max:200'],
            'hazard' => ['required', Rule::in(config('sigls.emergency.hazards'))],
            'province_id' => ['required', 'integer'],
            'zone_description' => ['nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(['PREPARATION', 'ACTIVE'])],
            'coordinator_id' => ['nullable', 'integer'],
        ]);
        /** @var array{organization_id?:int|null, name:string, hazard:string, province_id:int, zone_description?:string|null, status?:string, coordinator_id?:int|null} $data */
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->open($userId, $data), 201);
    }

    /** PATCH /emergencies/{id} { name?, zone_description?, coordinator_id? } */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:3', 'max:200'],
            'zone_description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'coordinator_id' => ['sometimes', 'integer'],
        ]);
        /** @var array{name?:string, zone_description?:string|null, coordinator_id?:int} $data */
        $this->service->update($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /emergencies/{id}/status { status, closing_notes? } */
    public function transition(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(EmergencyService::STATUSES)],
            'closing_notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $this->service->transition($this->userId($request), $id, $data['status'], $data['closing_notes'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /emergencies/{id}/needs { product_id, qty_needed } */
    public function saveNeed(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer'],
            'qty_needed' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
        ]);
        $this->service->saveNeed($this->userId($request), $id, (int) $data['product_id'], $data['qty_needed']);

        return $this->respond($this->userId($request), $id);
    }

    public function deleteNeed(Request $request, int $id, int $need): JsonResponse
    {
        $this->service->deleteNeed($this->userId($request), $id, $need);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /emergencies/{id}/teams { user_id, team_role, deployed_from, deployed_to? } */
    public function deploy(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'team_role' => ['required', Rule::in(config('sigls.emergency.team_roles'))],
            'deployed_from' => ['required', 'date_format:Y-m-d'],
            'deployed_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $this->service->deploy($this->userId($request), $id, (int) $data['user_id'], $data['team_role'], $data['deployed_from'], $data['deployed_to'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /emergencies/{id}/teams/release { user_id, deployed_from, deployed_to } */
    public function release(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'integer'],
            'deployed_from' => ['required', 'date_format:Y-m-d'],
            'deployed_to' => ['required', 'date_format:Y-m-d'],
        ]);
        $this->service->release($this->userId($request), $id, (int) $data['user_id'], $data['deployed_from'], $data['deployed_to']);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /emergencies/{id}/mobilize : demande logistique d'urgence (mêmes champs qu'une demande). */
    public function mobilize(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'department_id' => ['required', 'integer'],
            'destination_site_id' => ['nullable', 'integer'],
            'preferred_warehouse_id' => ['nullable', 'integer'],
            'needed_by' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'justification' => ['nullable', 'string', 'max:2000'],
            'allow_partial' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.qty_requested' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
        ]);
        $requestId = $this->service->mobilize($this->userId($request), $id, $data);

        return response()->json(['data' => ['request_id' => $requestId,
            'number' => DB::table('logistics_requests')->where('id', $requestId)->value('number')]], 201);
    }

    /** POST /emergencies/{id}/preempt { warehouse_id, product_id, quantity } (RG-50) */
    public function preempt(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'product_id' => ['required', 'integer'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999999'],
        ]);
        $result = $this->service->preempt($this->userId($request), $id, (int) $data['warehouse_id'], (int) $data['product_id'], $data['quantity']);

        return response()->json(['data' => $result]);
    }

    /** GET /emergencies/{id}/report : bilan de fin d'intervention (RG-51). */
    public function report(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        $op = DB::transaction(fn () => $this->service->lockVisible($userId, $id));
        $requests = DB::table('logistics_requests')->where('emergency_operation_id', $id)->pluck('id')->map(fn ($v) => (int) $v)->all();
        $missions = DB::table('missions')->where('emergency_operation_id', $id)->get();
        $missionIds = $missions->pluck('id')->map(fn ($v) => (int) $v)->all();

        $stockValue = (float) DB::table('stock_movements as m')->join('request_items as ri', 'ri.id', '=', 'm.source_id')
            ->where('m.source_type', 'REQUEST_ITEM')->where('m.movement_type', 'SORTIE_DEMANDE')->whereIn('ri.request_id', $requests ?: [0])
            ->sum(DB::raw('m.quantity * COALESCE(m.unit_cost, 0)'));
        $fuel = DB::table('fuel_records')->whereIn('mission_id', $missionIds ?: [0])
            ->selectRaw('currency, SUM(liters) AS liters, SUM(liters * COALESCE(unit_price, 0)) AS cost')->groupBy('currency')->get();
        $team = DB::table('emergency_teams')->where('operation_id', $id)->get();
        $end = $op->ended_at === null ? CarbonImmutable::today() : CarbonImmutable::parse($op->ended_at)->startOfDay();
        $personDays = $team->sum(function ($t) use ($end) {
            $from = CarbonImmutable::parse($t->deployed_from);
            $to = $t->deployed_to === null ? $end : CarbonImmutable::parse($t->deployed_to);

            return $to < $from ? 0 : (int) $from->diffInDays($to) + 1;
        });
        $shipments = DB::table('shipments')->whereIn('request_id', $requests ?: [0])->selectRaw('status, count(*) AS n')->groupBy('status')->pluck('n', 'status');

        return response()->json(['data' => [
            'operation' => $this->summary(DB::table('emergency_operations as e')->join('provinces as p', 'p.id', '=', 'e.province_id')
                ->join('users as c', 'c.id', '=', 'e.coordinator_id')->join('organizations as o', 'o.id', '=', 'e.organization_id')
                ->where('e.id', $id)->select('e.*', 'p.code as province_code', 'p.name as province_name', 'c.full_name as coordinator_name', 'o.code as org_code')
                ->selectRaw('0 AS requests_count, 0 AS deployed_count')->first()) + ['closing_notes' => $op->closing_notes],
            'generated_at' => now()->utc()->toIso8601ZuluString(),
            'needs' => $this->needs($op),
            'requests' => ['count' => count($requests), 'by_status' => DB::table('logistics_requests')->whereIn('id', $requests ?: [0])
                ->selectRaw('status, count(*) AS n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)],
            'stock_value_shipped' => round($stockValue, 2),
            'missions' => ['count' => $missions->count(), 'distance_km' => (int) $missions->sum('distance_km'),
                'fuel' => $fuel->map(fn ($f) => ['currency' => $f->currency, 'liters' => round((float) $f->liters, 2), 'cost' => round((float) $f->cost, 2)])->values()],
            'team' => ['people' => $team->pluck('user_id')->unique()->count(), 'person_days' => $personDays],
            'shipments' => $shipments->map(fn ($n) => (int) $n),
        ]]);
    }

    /** @return array<string, mixed> */
    private function summary(object $e): array
    {
        return [
            'id' => (int) $e->id, 'code' => $e->code, 'name' => $e->name, 'hazard' => $e->hazard, 'status' => $e->status,
            'organization' => ['id' => (int) $e->organization_id, 'code' => $e->org_code],
            'province' => ['id' => (int) $e->province_id, 'code' => $e->province_code, 'name' => $e->province_name],
            'zone_description' => $e->zone_description,
            'coordinator' => ['id' => (int) $e->coordinator_id, 'full_name' => $e->coordinator_name],
            'started_at' => $this->iso($e->started_at), 'ended_at' => $this->iso($e->ended_at),
            'requests_count' => (int) $e->requests_count, 'deployed_count' => (int) $e->deployed_count,
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $e = DB::table('emergency_operations as e')->join('provinces as p', 'p.id', '=', 'e.province_id')
            ->join('users as c', 'c.id', '=', 'e.coordinator_id')->join('organizations as o', 'o.id', '=', 'e.organization_id')
            ->where('e.id', $id)->select('e.*', 'p.code as province_code', 'p.name as province_name', 'c.full_name as coordinator_name', 'o.code as org_code')
            ->selectRaw('(SELECT count(*) FROM logistics_requests lr WHERE lr.emergency_operation_id = e.id) AS requests_count')
            ->selectRaw('(SELECT count(*) FROM emergency_teams t WHERE t.operation_id = e.id AND (t.deployed_to IS NULL OR t.deployed_to >= CURRENT_DATE)) AS deployed_count')
            ->first();
        if ($e === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $org = (int) $e->organization_id;
        $open = $e->status !== 'CLOTUREE';
        $manage = $open && $this->access->can($userId, $org, 'emergency.manage');
        $contribute = $open && $this->access->can($userId, $org, 'emergency.contribute');
        $locale = app()->getLocale();

        $requests = DB::table('logistics_requests as lr')->join('users as u', 'u.id', '=', 'lr.requester_id')->join('sites as s', 's.id', '=', 'lr.destination_site_id')
            ->where('lr.emergency_operation_id', $id)->orderByDesc('lr.id')
            ->get(['lr.id', 'lr.number', 'lr.status', 'lr.priority', 'lr.submitted_at', 'u.full_name', 's.code as site_code'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'number' => $r->number, 'status' => $r->status, 'requester' => $r->full_name,
                'destination' => $r->site_code, 'submitted_at' => $this->iso($r->submitted_at)])->values();
        $missions = DB::table('missions as m')->leftJoin('vehicles as v', 'v.id', '=', 'm.vehicle_id')->where('m.emergency_operation_id', $id)->orderByDesc('m.id')
            ->get(['m.id', 'm.number', 'm.status', 'm.destination', 'm.distance_km', 'v.plate_number'])
            ->map(fn ($m) => ['id' => (int) $m->id, 'number' => $m->number, 'status' => $m->status, 'destination' => $m->destination,
                'plate_number' => $m->plate_number, 'distance_km' => $m->distance_km === null ? null : (int) $m->distance_km])->values();
        $shipments = DB::table('shipments as sh')->join('logistics_requests as lr', 'lr.id', '=', 'sh.request_id')->where('lr.emergency_operation_id', $id)
            ->orderByDesc('sh.id')->get(['sh.id', 'sh.number', 'sh.status', 'sh.carrier', 'lr.number as request_number'])
            ->map(fn ($s) => ['id' => (int) $s->id, 'number' => $s->number, 'status' => $s->status, 'carrier' => $s->carrier, 'request_number' => $s->request_number])->values();
        $team = DB::table('emergency_teams as t')->join('users as u', 'u.id', '=', 't.user_id')->where('t.operation_id', $id)
            ->orderBy('t.deployed_from')->get(['t.*', 'u.full_name'])
            ->map(fn ($t) => ['user_id' => (int) $t->user_id, 'full_name' => $t->full_name, 'team_role' => $t->team_role,
                'deployed_from' => $t->deployed_from, 'deployed_to' => $t->deployed_to,
                'active' => $t->deployed_to === null || $t->deployed_to >= today()->toDateString()])->values();
        $holds = DB::table('stock_reservations as r')->join('stock_balances as b', 'b.id', '=', 'r.balance_id')
            ->join('warehouses as w', 'w.id', '=', 'b.warehouse_id')->join('products as p', 'p.id', '=', 'b.product_id')
            ->where(['r.emergency_operation_id' => $id, 'r.status' => 'ACTIVE'])->whereNull('r.request_item_id')
            ->groupBy('w.code', 'p.code', 'p.name', 'p.unit_code')
            ->select('w.code as warehouse_code', 'p.code as product_code', 'p.unit_code')->selectRaw('sigls.label(p.name, ?) AS product_name', [$locale])
            ->selectRaw('SUM(r.quantity) AS quantity, MIN(r.expires_at) AS expires_at')->get()
            ->map(fn ($h) => ['warehouse_code' => $h->warehouse_code, 'product_code' => $h->product_code, 'product_name' => $h->product_name,
                'unit_code' => $h->unit_code, 'quantity' => (float) $h->quantity, 'expires_at' => $this->iso($h->expires_at)])->values();

        return response()->json(['data' => $this->summary($e) + [
            'closing_notes' => $e->closing_notes,
            'needs' => $this->needs($e, true),
            'requests' => $requests, 'missions' => $missions, 'shipments' => $shipments, 'team' => $team, 'holds' => $holds,
            'next_statuses' => $manage ? match ($e->status) {
                'PREPARATION' => ['ACTIVE', 'CLOTUREE'], 'ACTIVE' => ['DESESCALADE', 'CLOTUREE'], 'DESESCALADE' => ['ACTIVE', 'CLOTUREE'], default => [],
            } : [],
            'can' => [
                'manage' => $manage,
                'contribute' => $contribute,
                'mobilize' => $contribute && $e->status !== 'PREPARATION',
                'preempt' => $open && $e->status === 'ACTIVE' && $this->access->can($userId, $org, 'emergency.preempt'),
                'ship' => $this->access->can($userId, $org, 'shipment.manage'),
            ],
        ]], $status);
    }

    /**
     * Besoins et couverture par produit : demandé, approuvé, expédié par
     * les demandes de l'opération, stock retenu, disponible dans les
     * entrepôts de l'organisation et réservations ordinaires préemptables.
     *
     * @return list<array<string, mixed>>
     */
    private function needs(object $op, bool $withStock = false): array
    {
        $locale = app()->getLocale();
        $needs = DB::table('emergency_needs as n')->join('products as p', 'p.id', '=', 'n.product_id')->where('n.operation_id', $op->id)
            ->orderBy('p.code')->select('n.*', 'p.code', 'p.unit_code')->selectRaw('sigls.label(p.name, ?) AS name', [$locale])->get();
        $served = DB::table('request_items as ri')->join('logistics_requests as lr', 'lr.id', '=', 'ri.request_id')
            ->where('lr.emergency_operation_id', $op->id)->whereNotIn('lr.status', ['BROUILLON', 'REJETEE', 'ANNULEE'])
            ->groupBy('ri.product_id')->select('ri.product_id')
            ->selectRaw('SUM(ri.qty_requested) AS requested, SUM(COALESCE(ri.qty_approved, 0)) AS approved, SUM(ri.qty_shipped) AS shipped')
            ->get()->keyBy('product_id');
        $held = DB::table('stock_reservations as r')->join('stock_balances as b', 'b.id', '=', 'r.balance_id')
            ->where(['r.emergency_operation_id' => $op->id, 'r.status' => 'ACTIVE'])->whereNull('r.request_item_id')
            ->groupBy('b.product_id')->selectRaw('b.product_id, SUM(r.quantity) AS q')->pluck('q', 'b.product_id');
        $stock = $withStock ? $this->stockFor((int) $op->organization_id, $needs->pluck('product_id')->map(fn ($v) => (int) $v)->all()) : collect();

        return $needs->map(function ($n) use ($served, $held, $stock) {
            $s = $served->get($n->product_id);
            $needed = (float) $n->qty_needed;
            $shipped = $s === null ? 0.0 : (float) $s->shipped;

            return [
                'id' => (int) $n->id, 'product' => ['id' => (int) $n->product_id, 'code' => $n->code, 'name' => $n->name, 'unit_code' => $n->unit_code],
                'qty_needed' => $needed,
                'qty_requested' => $s === null ? 0.0 : (float) $s->requested,
                'qty_approved' => $s === null ? 0.0 : (float) $s->approved,
                'qty_shipped' => $shipped,
                'qty_held' => (float) ($held[$n->product_id] ?? 0),
                'coverage' => $needed > 0 ? round(min(1, $shipped / $needed), 3) : null,
                'stock' => $stock->get((int) $n->product_id, []),
            ];
        })->values()->all();
    }

    /**
     * Par produit : disponible et réservations ordinaires préemptables
     * (priorité > 1, demande encore APPROUVEE) dans chaque entrepôt.
     *
     * @param  list<int>  $productIds
     * @return Collection<int|string, array<int, array{warehouse_id:int, warehouse_code:mixed, available:float, preemptable:float}>>
     */
    private function stockFor(int $orgId, array $productIds): Collection
    {
        if ($productIds === []) {
            return collect();
        }
        $available = DB::table('v_stock_by_lot as v')->join('warehouses as w', 'w.id', '=', 'v.warehouse_id')
            ->where('w.organization_id', $orgId)->whereIn('v.product_id', $productIds)
            ->groupBy('v.product_id', 'w.id', 'w.code')->select('v.product_id', 'w.id', 'w.code')
            ->selectRaw('SUM(GREATEST(v.qty_available, 0)) AS available')->get();
        $preemptable = DB::table('stock_reservations as r')->join('stock_balances as b', 'b.id', '=', 'r.balance_id')
            ->join('request_items as ri', 'ri.id', '=', 'r.request_item_id')->join('logistics_requests as lr', 'lr.id', '=', 'ri.request_id')
            ->where('r.status', 'ACTIVE')->where('r.priority', '>', 1)->where('lr.status', 'APPROUVEE')
            ->where('r.organization_id', $orgId)->whereIn('b.product_id', $productIds)
            ->groupBy('b.product_id', 'b.warehouse_id')->selectRaw('b.product_id, b.warehouse_id, SUM(r.quantity) AS q')->get()
            ->mapWithKeys(fn ($r) => ["{$r->product_id}-{$r->warehouse_id}" => (float) $r->q]);

        return $available->groupBy('product_id')->map(fn ($rows) => $rows->map(fn ($r) => [
            'warehouse_id' => (int) $r->id, 'warehouse_code' => $r->code, 'available' => (float) $r->available,
            'preemptable' => $preemptable->get("{$r->product_id}-{$r->id}", 0.0),
        ])->values()->all());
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
