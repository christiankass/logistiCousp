<?php

namespace App\Modules\Emergency\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Emergency\Services\ShipmentService;
use App\Modules\Emergency\Support\EmergencyAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Expéditions vers le terrain et leurs événements de suivi. */
class ShipmentController
{
    public function __construct(
        private readonly EmergencyAccess $access,
        private readonly ShipmentService $service,
    ) {}

    /** GET /shipments?status=&emergency_operation_id=&q= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in([...ShipmentService::STATUSES, 'OPEN'])],
            'emergency_operation_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $userId = $this->userId($request);
        $query = $this->baseQuery()->whereIn('sh.organization_id', $this->access->orgIds($userId, 'emergency.read') ?: [0]);
        if (($data['status'] ?? null) === 'OPEN') {
            $query->whereIn('sh.status', ['PREPAREE', 'EN_TRANSIT']);
        } elseif (isset($data['status'])) {
            $query->where('sh.status', $data['status']);
        }
        if (isset($data['emergency_operation_id'])) {
            $query->where('lr.emergency_operation_id', $data['emergency_operation_id']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(sh.number) LIKE ?', [$like])->orWhereRaw('lower(lr.number) LIKE ?', [$like])
                ->orWhereRaw('lower(sh.waybill_number) LIKE ?', [$like]));
        }

        return response()->json([
            'data' => $query->orderByRaw("CASE WHEN sh.status IN ('PREPAREE','EN_TRANSIT') THEN 0 ELSE 1 END")->orderByDesc('sh.id')->limit(200)->get()
                ->map(fn ($s) => $this->summary($s))->values(),
            'can' => ['create' => $this->access->orgIds($userId, 'shipment.manage') !== []],
        ]);
    }

    /** GET /shipments/candidates : demandes servies et missions en cours, pour créer une expédition. */
    public function candidates(Request $request): JsonResponse
    {
        $orgs = $this->access->orgIds($this->userId($request), 'shipment.manage');

        return response()->json(['data' => [
            'requests' => DB::table('logistics_requests as lr')->leftJoin('emergency_operations as e', 'e.id', '=', 'lr.emergency_operation_id')
                ->join('sites as s', 's.id', '=', 'lr.destination_site_id')
                ->whereIn('lr.organization_id', $orgs ?: [0])->whereIn('lr.status', ['APPROUVEE', 'EN_PREPARATION', 'EXPEDIEE'])
                ->orderByDesc('lr.id')->limit(200)->get(['lr.id', 'lr.number', 'lr.status', 'e.code as operation_code', 's.code as site_code'])
                ->map(fn ($r) => ['id' => (int) $r->id, 'number' => $r->number, 'status' => $r->status, 'operation_code' => $r->operation_code, 'destination' => $r->site_code])->values(),
            'missions' => DB::table('missions as m')->leftJoin('vehicles as v', 'v.id', '=', 'm.vehicle_id')
                ->whereIn('m.organization_id', $orgs ?: [0])->whereIn('m.status', ['PLANIFIEE', 'EN_COURS'])->orderByDesc('m.id')
                ->get(['m.id', 'm.number', 'm.destination', 'v.plate_number'])
                ->map(fn ($m) => ['id' => (int) $m->id, 'number' => $m->number, 'destination' => $m->destination, 'plate_number' => $m->plate_number])->values(),
        ]]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockVisible($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /shipments { request_id, mission_id?, carrier?, waybill_number? } */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'request_id' => ['required', 'integer'],
            'mission_id' => ['nullable', 'integer'],
            'carrier' => ['nullable', 'string', 'max:200'],
            'waybill_number' => ['nullable', 'string', 'max:80'],
        ]);
        /** @var array{request_id:int, mission_id?:int|null, carrier?:string|null, waybill_number?:string|null} $data */
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->create($userId, $data), 201);
    }

    /** POST /shipments/{id}/events { status, location?, latitude?, longitude?, note?, received_by_name? } */
    public function event(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(ShipmentService::STATUSES)],
            'location' => ['nullable', 'string', 'max:300'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'note' => ['nullable', 'string', 'max:1000'],
            'received_by_name' => ['nullable', 'string', 'max:200'],
        ]);
        /** @var array{status:string, location?:string|null, latitude?:float|null, longitude?:float|null, note?:string|null, received_by_name?:string|null} $data */
        $this->service->event($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id, 201);
    }

    private function baseQuery(): Builder
    {
        return DB::table('shipments as sh')->join('logistics_requests as lr', 'lr.id', '=', 'sh.request_id')
            ->join('sites as s', 's.id', '=', 'lr.destination_site_id')
            ->leftJoin('emergency_operations as e', 'e.id', '=', 'lr.emergency_operation_id')
            ->leftJoin('missions as m', 'm.id', '=', 'sh.mission_id')->leftJoin('vehicles as v', 'v.id', '=', 'm.vehicle_id')
            ->select('sh.*', 'lr.number as request_number', 's.code as site_code', 's.name as site_name', 'e.id as operation_id', 'e.code as operation_code',
                'm.number as mission_number', 'v.plate_number')
            ->selectRaw('(SELECT location FROM shipment_events se WHERE se.shipment_id = sh.id AND se.location IS NOT NULL ORDER BY se.occurred_at DESC, se.id DESC LIMIT 1) AS last_location');
    }

    /** @return array<string, mixed> */
    private function summary(object $s): array
    {
        return [
            'id' => (int) $s->id, 'number' => $s->number, 'status' => $s->status,
            'request' => ['id' => (int) $s->request_id, 'number' => $s->request_number],
            'destination' => ['code' => $s->site_code, 'name' => $s->site_name],
            'operation' => $s->operation_id === null ? null : ['id' => (int) $s->operation_id, 'code' => $s->operation_code],
            'mission' => $s->mission_id === null ? null : ['id' => (int) $s->mission_id, 'number' => $s->mission_number, 'plate_number' => $s->plate_number],
            'carrier' => $s->carrier, 'waybill_number' => $s->waybill_number, 'last_location' => $s->last_location,
            'dispatched_at' => $this->iso($s->dispatched_at), 'delivered_at' => $this->iso($s->delivered_at),
            'received_by_name' => $s->received_by_name, 'created_at' => $this->iso($s->created_at),
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $s = $this->baseQuery()->where('sh.id', $id)->first();
        if ($s === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $events = DB::table('shipment_events as se')->join('users as u', 'u.id', '=', 'se.recorded_by')->where('se.shipment_id', $id)
            ->orderBy('se.occurred_at')->orderBy('se.id')->get(['se.*', 'u.full_name'])
            ->map(fn ($e) => ['id' => (int) $e->id, 'status' => $e->status, 'location' => $e->location,
                'latitude' => $e->latitude === null ? null : (float) $e->latitude, 'longitude' => $e->longitude === null ? null : (float) $e->longitude,
                'note' => $e->note, 'recorded_by' => $e->full_name, 'occurred_at' => $this->iso($e->occurred_at)])->values();
        $items = DB::table('request_items as ri')->join('products as p', 'p.id', '=', 'ri.product_id')->where('ri.request_id', $s->request_id)
            ->orderBy('p.code')->select('p.code', 'p.unit_code', 'ri.qty_approved', 'ri.qty_shipped')
            ->selectRaw('sigls.label(p.name, ?) AS name', [app()->getLocale()])->get()
            ->map(fn ($i) => ['code' => $i->code, 'name' => $i->name, 'unit_code' => $i->unit_code,
                'qty_approved' => $i->qty_approved === null ? null : (float) $i->qty_approved, 'qty_shipped' => (float) $i->qty_shipped])->values();
        $track = in_array($s->status, ['PREPAREE', 'EN_TRANSIT'], true) && $this->access->can($userId, (int) $s->organization_id, 'shipment.track');

        return response()->json(['data' => $this->summary($s) + ['events' => $events, 'items' => $items, 'can' => ['track' => $track]]], $status);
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
