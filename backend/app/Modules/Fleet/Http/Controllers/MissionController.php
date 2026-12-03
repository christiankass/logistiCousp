<?php

namespace App\Modules\Fleet\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use App\Modules\Fleet\Services\MissionService;
use App\Modules\Fleet\Services\VehicleService;
use App\Modules\Fleet\Support\FleetAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Missions : demande, planification, départ, retour, clôture ; relevés de carburant. */
class MissionController
{
    public const VIEWS = ['all', 'to_plan', 'mine', 'driving', 'in_progress'];

    public function __construct(
        private readonly FleetAccess $access,
        private readonly MissionService $service,
        private readonly VehicleService $vehicles,
    ) {}

    /** GET /missions?view=&status=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'status' => ['nullable', Rule::in(MissionService::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);
        $driverId = $this->access->driverIdOf($userId) ?? 0;
        $sites = $this->access->siteIds($userId, 'fleet.read');

        $query = $this->baseQuery()->where(fn ($w) => $w->whereIn('m.origin_site_id', $sites ?: [0])
            ->orWhere('m.requested_by', $userId)->orWhere('m.driver_id', $driverId));
        switch ($data['view'] ?? 'all') {
            case 'to_plan':
                $query->where('m.status', 'DEMANDEE')->whereIn('m.origin_site_id', $this->access->siteIds($userId, 'mission.plan') ?: [0]);
                break;
            case 'mine':
                $query->where('m.requested_by', $userId);
                break;
            case 'driving':
                $query->where('m.driver_id', $driverId)->whereIn('m.status', ['PLANIFIEE', 'EN_COURS']);
                break;
            case 'in_progress':
                $query->whereIn('m.status', ['PLANIFIEE', 'EN_COURS']);
                break;
        }
        if (isset($data['status'])) {
            $query->where('m.status', $data['status']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(m.number) LIKE ?', [$like])->orWhereRaw('lower(m.destination) LIKE ?', [$like])
                ->orWhereRaw('lower(v.plate_number) LIKE ?', [$like]));
        }
        if ($before > 0) {
            $query->where('m.id', '<', $before);
        }
        $rows = $query->orderByDesc('m.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
            'can' => ['request' => $this->access->siteIds($userId, 'mission.request') !== []],
        ]);
    }

    /** GET /missions/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockVisible($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /missions { origin_site_id, purpose, destination, planned_start, planned_end, emergency_operation_id? } */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'origin_site_id' => ['required', 'integer'],
            'purpose' => ['required', 'string', 'min:3', 'max:1000'],
            'destination' => ['required', 'string', 'min:2', 'max:500'],
            'planned_start' => ['required', 'date'],
            'planned_end' => ['required', 'date'],
            'emergency_operation_id' => ['nullable', 'integer'],
        ]);
        /** @var array{origin_site_id:int, purpose:string, destination:string, planned_start:string, planned_end:string, emergency_operation_id?:int|null} $data */
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->request($userId, $data), 201);
    }

    /** POST /missions/{id}/plan { vehicle_id, driver_id, planned_start?, planned_end? } */
    public function plan(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['required', 'integer'],
            'driver_id' => ['required', 'integer'],
            'planned_start' => ['nullable', 'date', 'required_with:planned_end'],
            'planned_end' => ['nullable', 'date', 'required_with:planned_start'],
        ]);
        /** @var array{vehicle_id:int, driver_id:int, planned_start?:string|null, planned_end?:string|null} $data */
        $this->service->plan($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /missions/{id}/reject|cancel { reason } */
    public function reject(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->reject($this->userId($request), $id, (string) $data['reason']);

        return $this->respond($this->userId($request), $id);
    }

    public function cancel(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $this->service->cancel($this->userId($request), $id, (string) $data['reason']);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /missions/{id}/start { odometer_start, fuel_start_l?, odometer_note? } */
    public function start(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'odometer_start' => ['required', 'integer', 'min:0', 'max:9999999'],
            'fuel_start_l' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'odometer_note' => ['nullable', 'string', 'max:500'],
        ]);
        $this->service->start($this->userId($request), $id, (int) $data['odometer_start'],
            isset($data['fuel_start_l']) ? (float) $data['fuel_start_l'] : null, $data['odometer_note'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /missions/{id}/finish { odometer_end, fuel_end_l? } */
    public function finish(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'odometer_end' => ['required', 'integer', 'min:0', 'max:9999999'],
            'fuel_end_l' => ['nullable', 'numeric', 'min:0', 'max:9999'],
        ]);
        $this->service->finish($this->userId($request), $id, (int) $data['odometer_end'], isset($data['fuel_end_l']) ? (float) $data['fuel_end_l'] : null);

        return $this->respond($this->userId($request), $id);
    }

    public function close(Request $request, int $id): JsonResponse
    {
        $this->service->close($this->userId($request), $id);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /fuel-records { vehicle_id, liters, odometer_km, record_type?, unit_price?, currency?, station?, voucher_number?, is_full_tank?, mission_id? } */
    public function recordFuel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'vehicle_id' => ['required', 'integer'],
            'mission_id' => ['nullable', 'integer'],
            'record_type' => ['sometimes', Rule::in(VehicleService::FUEL_TYPES)],
            'liters' => ['required', 'numeric', 'gt:0', 'max:99999'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'currency' => ['sometimes', Rule::in(config('sigls.procurement.currencies'))],
            'odometer_km' => ['required', 'integer', 'min:0', 'max:9999999'],
            'station' => ['nullable', 'string', 'max:200'],
            'voucher_number' => ['nullable', 'string', 'max:40'],
            'is_full_tank' => ['sometimes', 'boolean'],
            'occurred_at' => ['nullable', 'date', 'before_or_equal:now'],
        ]);
        $result = $this->vehicles->recordFuel($this->userId($request), $data);

        return response()->json(['data' => $result], 201);
    }

    private function baseQuery(): Builder
    {
        return DB::table('missions as m')
            ->join('sites as s', 's.id', '=', 'm.origin_site_id')
            ->join('users as r', 'r.id', '=', 'm.requested_by')
            ->leftJoin('vehicles as v', 'v.id', '=', 'm.vehicle_id')
            ->leftJoin('drivers as d', 'd.id', '=', 'm.driver_id')
            ->select('m.*', 's.code as site_code', 's.name as site_name', 'r.full_name as requester', 'v.plate_number', 'v.brand', 'v.model', 'd.full_name as driver_name')
            ->selectRaw('lower(m.planned_period) AS planned_start, upper(m.planned_period) AS planned_end');
    }

    /** @return array<string, mixed> */
    private function summary(object $m): array
    {
        $iso = fn (?string $v) => $v === null ? null : CarbonImmutable::parse($v)->utc()->toIso8601ZuluString();

        return [
            'id' => (int) $m->id, 'number' => $m->number, 'status' => $m->status, 'purpose' => $m->purpose, 'destination' => $m->destination,
            'organization_id' => (int) $m->organization_id,
            'origin_site' => ['id' => (int) $m->origin_site_id, 'code' => $m->site_code, 'name' => $m->site_name],
            'requested_by' => ['id' => (int) $m->requested_by, 'full_name' => $m->requester],
            'vehicle' => $m->vehicle_id === null ? null : ['id' => (int) $m->vehicle_id, 'plate_number' => $m->plate_number, 'label' => trim($m->brand.' '.$m->model)],
            'driver' => $m->driver_id === null ? null : ['id' => (int) $m->driver_id, 'full_name' => $m->driver_name],
            'planned_start' => $iso($m->planned_start), 'planned_end' => $iso($m->planned_end),
            'emergency_operation_id' => $m->emergency_operation_id === null ? null : (int) $m->emergency_operation_id,
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $m = $this->baseQuery()->where('m.id', $id)->first();
        if ($m === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $iso = fn (?string $v) => $v === null ? null : CarbonImmutable::parse($v)->utc()->toIso8601ZuluString();
        $site = (int) $m->origin_site_id;
        $planner = $this->access->canOnSite($userId, $site, 'mission.plan');
        $drive = $this->access->canDrive($userId, $m);
        $fuel = DB::table('fuel_records')->where('mission_id', $id)->orderBy('occurred_at')->get()
            ->map(fn ($f) => ['id' => (int) $f->id, 'liters' => (float) $f->liters, 'odometer_km' => (int) $f->odometer_km, 'station' => $f->station, 'occurred_at' => $iso($f->occurred_at)])->values();

        // Pour planifier : véhicules et chauffeurs de l'organisation, avec leur disponibilité sur la période (RG-42, RG-44).
        $candidates = null;
        if ($planner && $m->status === 'DEMANDEE') {
            $busy = DB::table('missions')->where('id', '<>', $id)->whereIn('status', ['PLANIFIEE', 'EN_COURS'])
                ->whereRaw('planned_period && (SELECT planned_period FROM missions WHERE id = ?)', [$id]);
            $busyVehicles = (clone $busy)->whereNotNull('vehicle_id')->pluck('vehicle_id')->map(fn ($v) => (int) $v)->all();
            $busyDrivers = (clone $busy)->whereNotNull('driver_id')->pluck('driver_id')->map(fn ($v) => (int) $v)->all();
            $from = (string) $m->planned_start;
            $to = (string) $m->planned_end;
            $candidates = [
                'vehicles' => DB::table('vehicles')->where('organization_id', $m->organization_id)->where('status', '<>', 'REFORME')->orderBy('plate_number')->get()
                    ->map(function ($v) use ($busyVehicles, $from, $to) {
                        $missing = $this->vehicles->missingDocuments((int) $v->id, CarbonImmutable::parse($from)->toDateString(), CarbonImmutable::parse($to)->toDateString());
                        $reason = in_array($v->status, ['EN_MAINTENANCE', 'IMMOBILISE'], true) ? 'STATUS' : (in_array((int) $v->id, $busyVehicles, true) ? 'BUSY' : ($missing !== [] ? 'DOCUMENTS' : null));

                        return ['id' => (int) $v->id, 'plate_number' => $v->plate_number, 'label' => trim($v->brand.' '.$v->model), 'vehicle_type' => $v->vehicle_type,
                            'status' => $v->status, 'missing_documents' => $missing, 'unavailable' => $reason];
                    })->values(),
                'drivers' => DB::table('drivers')->where(['organization_id' => $m->organization_id, 'is_active' => true])->orderBy('full_name')->get()
                    ->map(fn ($d) => ['id' => (int) $d->id, 'full_name' => $d->full_name, 'license_valid_to' => $d->license_valid_to,
                        'unavailable' => in_array((int) $d->id, $busyDrivers, true) ? 'BUSY' : ($d->license_valid_to < CarbonImmutable::parse($to)->toDateString() ? 'LICENSE' : null)])->values(),
            ];
        }

        return response()->json(['data' => $this->summary($m) + [
            'status_reason' => $m->status_reason,
            'odometer_start' => $m->odometer_start === null ? null : (int) $m->odometer_start,
            'odometer_end' => $m->odometer_end === null ? null : (int) $m->odometer_end,
            'odometer_note' => $m->odometer_note,
            'distance_km' => $m->distance_km === null ? null : (int) $m->distance_km,
            'fuel_start_l' => $m->fuel_start_l === null ? null : (float) $m->fuel_start_l,
            'fuel_end_l' => $m->fuel_end_l === null ? null : (float) $m->fuel_end_l,
            'departed_at' => $iso($m->departed_at), 'returned_at' => $iso($m->returned_at), 'created_at' => $iso($m->created_at),
            'vehicle_odometer_km' => $m->vehicle_id === null ? null : (int) DB::table('vehicles')->where('id', $m->vehicle_id)->value('current_odometer_km'),
            'fuel_records' => $fuel,
            'candidates' => $candidates,
            'can' => [
                'plan' => $planner && $m->status === 'DEMANDEE',
                'reject' => $planner && $m->status === 'DEMANDEE',
                'cancel' => in_array($m->status, ['DEMANDEE', 'PLANIFIEE'], true) && ($planner || (int) $m->requested_by === $userId),
                'start' => $drive && $m->status === 'PLANIFIEE',
                'finish' => $drive && $m->status === 'EN_COURS',
                'close' => $planner && $m->status === 'TERMINEE',
                'record_fuel' => $drive && $m->status === 'EN_COURS',
            ],
        ]], $status);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
