<?php

namespace App\Modules\Fleet\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Fleet\Services\VehicleService;
use App\Modules\Fleet\Support\FleetAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Véhicules, documents de bord, consommation et chauffeurs. */
class VehicleController
{
    public function __construct(
        private readonly FleetAccess $access,
        private readonly VehicleService $service,
    ) {}

    /** GET /vehicles?status=&q= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(VehicleService::STATUSES)],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $userId = $this->userId($request);
        $sites = $this->access->siteIds($userId, 'fleet.read');
        if ($sites === []) {
            throw ApiProblem::forbidden();
        }
        $query = DB::table('vehicles as v')->join('sites as s', 's.id', '=', 'v.home_site_id')
            ->whereIn('v.home_site_id', $sites)->select('v.*', 's.code as site_code', 's.name as site_name');
        if (isset($data['status'])) {
            $query->where('v.status', $data['status']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(v.plate_number) LIKE ?', [$like])
                ->orWhereRaw('lower(v.brand) LIKE ?', [$like])->orWhereRaw('lower(v.model) LIKE ?', [$like]));
        }
        $rows = $query->orderBy('v.plate_number')->limit(500)->get();
        $docs = $this->documentState($rows->pluck('id')->map(fn ($v) => (int) $v)->all());

        return response()->json([
            'data' => $rows->map(fn ($v) => $this->summary($v, $docs[(int) $v->id] ?? []))->values(),
            'can' => ['manage' => $this->access->siteIds($userId, 'fleet.manage') !== []],
        ]);
    }

    /** GET /vehicles/options : sites, chauffeurs, types et listes de valeurs. */
    public function options(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $read = $this->access->siteIds($userId, 'fleet.read');
        if ($read === []) {
            throw ApiProblem::forbidden();
        }
        $manage = $this->access->siteIds($userId, 'fleet.manage');
        $request_ = $this->access->siteIds($userId, 'mission.request');
        $orgs = $this->access->orgIds($userId, 'fleet.read');

        return response()->json(['data' => [
            'sites' => DB::table('sites')->whereIn('id', $read)->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'organization_id'])
                ->map(fn ($s) => [
                    'id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name, 'organization_id' => (int) $s->organization_id,
                    'manage' => in_array((int) $s->id, $manage, true), 'request' => in_array((int) $s->id, $request_, true),
                ]),
            'organizations' => DB::table('organizations')->whereIn('id', $this->access->orgIds($userId, 'fleet.manage'))->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($o) => ['id' => (int) $o->id, 'code' => $o->code, 'name' => $o->name]),
            'users' => DB::table('users')->whereIn('organization_id', $orgs)->where('status', 'ACTIF')->orderBy('full_name')->limit(500)
                ->get(['id', 'full_name', 'organization_id'])->map(fn ($u) => ['id' => (int) $u->id, 'full_name' => $u->full_name, 'organization_id' => (int) $u->organization_id]),
            'vehicle_types' => config('sigls.fleet.vehicle_types'),
            'fuel_types' => config('sigls.fleet.fuel_types'),
            'document_types' => config('sigls.fleet.document_types'),
            'required_documents' => config('sigls.fleet.required_documents'),
            'currencies' => config('sigls.procurement.currencies'),
        ]]);
    }

    /** GET /vehicles/{id} : fiche, documents, missions récentes, carburant et consommation. */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockVehicle($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /vehicles */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->createVehicle($userId, $data), 201);
    }

    /** PATCH /vehicles/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $this->service->updateVehicle($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /vehicles/{id}/documents { doc_type, reference?, valid_from, valid_to } */
    public function addDocument(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'doc_type' => ['required', Rule::in(config('sigls.fleet.document_types'))],
            'reference' => ['nullable', 'string', 'max:80'],
            'valid_from' => ['required', 'date_format:Y-m-d'],
            'valid_to' => ['required', 'date_format:Y-m-d', 'after_or_equal:valid_from'],
        ]);
        /** @var array{doc_type:string, reference?:string|null, valid_from:string, valid_to:string} $data */
        $this->service->addDocument($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id, 201);
    }

    /** GET /drivers */
    public function drivers(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $orgs = $this->access->orgIds($userId, 'fleet.read');
        if ($orgs === []) {
            throw ApiProblem::forbidden();
        }
        $today = CarbonImmutable::today()->toDateString();
        $rows = DB::table('drivers as d')->leftJoin('users as u', 'u.id', '=', 'd.user_id')->whereIn('d.organization_id', $orgs)
            ->orderBy('d.full_name')->get(['d.*', 'u.email']);

        return response()->json([
            'data' => $rows->map(fn ($d) => [
                'id' => (int) $d->id, 'organization_id' => (int) $d->organization_id, 'full_name' => $d->full_name,
                'license_number' => $d->license_number, 'license_categories' => $d->license_categories,
                'license_valid_to' => $d->license_valid_to, 'license_expired' => $d->license_valid_to < $today,
                'user_id' => $d->user_id === null ? null : (int) $d->user_id, 'email' => $d->email, 'is_active' => (bool) $d->is_active,
            ])->values(),
            'can' => ['manage' => $this->access->orgIds($userId, 'fleet.manage') !== []],
        ]);
    }

    /** POST /drivers ; PATCH /drivers/{id} */
    public function saveDriver(Request $request, ?int $id = null): JsonResponse
    {
        $req = $id === null ? 'required' : 'sometimes';
        $data = $request->validate([
            'organization_id' => [$id === null ? 'required' : 'prohibited', 'integer'],
            'full_name' => [$req, 'string', 'min:3', 'max:200'],
            'license_number' => [$req, 'string', 'min:3', 'max:50'],
            'license_categories' => [$req, 'string', 'max:20'],
            'license_valid_to' => [$req, 'date_format:Y-m-d'],
            'user_id' => ['nullable', 'integer'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $driverId = $this->service->saveDriver($this->userId($request), $id, $data);

        return response()->json(['data' => ['id' => $driverId]], $id === null ? 201 : 200);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'plate_number' => [$req, 'string', 'min:3', 'max:20'],
            'home_site_id' => [$req, 'integer'],
            'chassis_number' => ['nullable', 'string', 'max:50'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'vehicle_type' => [$req, Rule::in(config('sigls.fleet.vehicle_types'))],
            'fuel_type' => [$req, Rule::in(config('sigls.fleet.fuel_types'))],
            'tank_capacity_l' => ['nullable', 'numeric', 'gt:0', 'max:99999'],
            'current_odometer_km' => [$creating ? 'sometimes' : 'prohibited', 'integer', 'min:0'],
            'status' => [$creating ? 'prohibited' : 'sometimes', Rule::in(['DISPONIBLE', 'IMMOBILISE', 'REFORME'])],
        ];
    }

    /**
     * État des documents exigés aujourd'hui (RG-44) : date de fin du dernier
     * document de chaque type.
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, string>>
     */
    private function documentState(array $ids): array
    {
        $out = [];
        if ($ids === []) {
            return $out;
        }
        $rows = DB::table('vehicle_documents')->whereIn('vehicle_id', $ids)->groupBy('vehicle_id', 'doc_type')
            ->selectRaw('vehicle_id, doc_type, max(valid_to) AS valid_to')->get();
        foreach ($rows as $r) {
            $out[(int) $r->vehicle_id][(string) $r->doc_type] = (string) $r->valid_to;
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $docs
     * @return array<string, mixed>
     */
    private function summary(object $v, array $docs): array
    {
        $today = CarbonImmutable::today()->toDateString();
        $required = (array) config('sigls.fleet.required_documents');
        $expired = array_values(array_filter($required, fn ($t) => ($docs[$t] ?? '0000-00-00') < $today));

        return [
            'id' => (int) $v->id, 'organization_id' => (int) $v->organization_id, 'plate_number' => $v->plate_number,
            'brand' => $v->brand, 'model' => $v->model, 'vehicle_type' => $v->vehicle_type, 'fuel_type' => $v->fuel_type,
            'status' => $v->status, 'current_odometer_km' => (int) $v->current_odometer_km,
            'tank_capacity_l' => $v->tank_capacity_l === null ? null : (float) $v->tank_capacity_l,
            'chassis_number' => $v->chassis_number,
            'site' => ['id' => (int) $v->home_site_id, 'code' => $v->site_code, 'name' => $v->site_name],
            'documents_valid_to' => (object) $docs,
            'missing_documents' => $expired,
            'available_for_missions' => $v->status === 'DISPONIBLE' && $expired === [],
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $v = DB::table('vehicles as v')->join('sites as s', 's.id', '=', 'v.home_site_id')->where('v.id', $id)
            ->first(['v.*', 's.code as site_code', 's.name as site_name']);
        if ($v === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $docs = DB::table('vehicle_documents')->where('vehicle_id', $id)->orderByDesc('valid_to')->get()
            ->map(fn ($d) => ['id' => (int) $d->id, 'doc_type' => $d->doc_type, 'reference' => $d->reference, 'valid_from' => $d->valid_from, 'valid_to' => $d->valid_to])->values();
        $missions = DB::table('missions as m')->leftJoin('drivers as d', 'd.id', '=', 'm.driver_id')->where('m.vehicle_id', $id)
            ->orderByDesc('m.id')->limit(10)
            ->get(['m.id', 'm.number', 'm.status', 'm.destination', 'm.distance_km', 'd.full_name as driver'])
            ->map(fn ($m) => ['id' => (int) $m->id, 'number' => $m->number, 'status' => $m->status, 'destination' => $m->destination,
                'distance_km' => $m->distance_km === null ? null : (int) $m->distance_km, 'driver' => $m->driver])->values();
        $consumption = $this->service->consumption($id);
        $byRecord = collect($consumption['intervals'])->keyBy('fuel_record_id');
        $fuel = DB::table('fuel_records as f')->join('users as u', 'u.id', '=', 'f.recorded_by')->where('f.vehicle_id', $id)
            ->orderByDesc('f.odometer_km')->orderByDesc('f.id')->limit(20)->get(['f.*', 'u.full_name'])
            ->map(fn ($f) => [
                'id' => (int) $f->id, 'record_type' => $f->record_type, 'liters' => (float) $f->liters,
                'unit_price' => $f->unit_price === null ? null : (float) $f->unit_price, 'currency' => $f->currency,
                'odometer_km' => (int) $f->odometer_km, 'station' => $f->station, 'is_full_tank' => (bool) $f->is_full_tank,
                'occurred_at' => CarbonImmutable::parse($f->occurred_at)->utc()->toIso8601ZuluString(), 'recorded_by' => $f->full_name,
                'l_per_100km' => $byRecord[(int) $f->id]['l_per_100km'] ?? null, 'anomaly' => (bool) ($byRecord[(int) $f->id]['anomaly'] ?? false),
            ])->values();
        $manage = $this->access->canOnSite($userId, (int) $v->home_site_id, 'fleet.manage');

        return response()->json(['data' => $this->summary($v, $this->documentState([$id])[$id] ?? []) + [
            'documents' => $docs,
            'missions' => $missions,
            'fuel_records' => $fuel,
            'average_l_per_100km' => $consumption['average'],
            'can' => [
                'edit' => $manage && $v->status !== 'REFORME',
                'record_fuel' => $v->status !== 'REFORME' && $this->access->canOnSite($userId, (int) $v->home_site_id, 'fuel.record'),
            ],
        ]], $status);
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
