<?php

namespace App\Modules\ItAssets\Http\Controllers;

use App\Modules\Assets\Services\AssetService;
use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use App\Modules\ItAssets\Services\ItService;
use App\Modules\ItAssets\Support\ItAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Matériel informatique : registre filtré (postes de travail,
 * infrastructure, attribués, en panne, garanties à échéance), fiche
 * technique, attribution aux agents et retour. Le numéro d'inventaire, le
 * QR code et l'historique viennent du Patrimoine ; les pannes de la
 * Maintenance ; l'achat d'un bon de commande de l'Approvisionnement.
 */
class ItEquipmentController
{
    use ItResponses;

    public const VIEWS = ['all', 'workstations', 'infrastructure', 'assigned', 'down', 'warranty'];

    public function __construct(
        private readonly ItAccess $access,
        private readonly ItService $service,
    ) {}

    /** GET /it/equipment?view=&it_type=&status=&site_id=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'it_type' => ['nullable', Rule::in(config('sigls.it.types'))],
            'status' => ['nullable', Rule::in(AssetService::STATUSES)],
            'site_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $sites = $this->access->siteIds($userId, 'it.read');
        if ($sites === []) {
            throw ApiProblem::forbidden();
        }
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);

        $query = $this->equipmentQuery()->whereIn('a.site_id', $sites);
        switch ($data['view'] ?? 'all') {
            case 'workstations':
                $query->whereIn('i.it_type', config('sigls.it.workstation_types'));
                break;
            case 'infrastructure':
                $query->whereIn('i.it_type', config('sigls.it.infrastructure_types'));
                break;
            case 'assigned':
                $query->where('a.status', 'AFFECTE');
                break;
            case 'down':
                $query->whereIn('a.status', ['EN_PANNE', 'EN_REPARATION']);
                break;
            case 'warranty':
                $query->where('a.status', '<>', 'REFORME')->whereNotNull('a.warranty_end')
                    ->whereBetween('a.warranty_end', [now()->toDateString(), now()->addDays($this->alertDays())->toDateString()]);
                break;
        }
        foreach (['it_type' => 'i.it_type', 'status' => 'a.status', 'site_id' => 'a.site_id'] as $key => $column) {
            if (isset($data[$key])) {
                $query->where($column, $data[$key]);
            }
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(a.inventory_number) LIKE ?', [$like])
                ->orWhereRaw('lower(a.designation) LIKE ?', [$like])
                ->orWhereRaw('lower(a.serial_number) LIKE ?', [$like])
                ->orWhereRaw('lower(i.hostname) LIKE ?', [$like])
                ->orWhereRaw('host(i.ip_address) LIKE ?', [$like])
                ->orWhereRaw('lower(au.full_name) LIKE ?', [$like]));
        }
        if ($before > 0) {
            $query->where('a.id', '<', $before);
        }
        $rows = $query->orderByDesc('a.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->equipmentSummary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
            'can' => ['create' => $this->access->siteIds($userId, 'it.manage') !== []],
        ]);
    }

    /** GET /it/options : listes de choix des formulaires du module. */
    public function options(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $locale = app()->getLocale();
        $readSites = $this->access->siteIds($userId, 'it.read');
        if ($readSites === []) {
            throw ApiProblem::forbidden();
        }
        $manageSites = $this->access->siteIds($userId, 'it.manage');
        $orgIds = $this->access->orgIds($userId, 'it.read');
        $manageOrgs = $this->access->orgIds($userId, 'it.manage');

        return response()->json(['data' => [
            'organizations' => DB::table('organizations')->whereIn('id', $orgIds)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($o) => ['id' => (int) $o->id, 'code' => $o->code, 'name' => $o->name, 'manage' => in_array((int) $o->id, $manageOrgs, true)]),
            'sites' => DB::table('sites')->whereIn('id', $readSites)->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'organization_id'])
                ->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name, 'organization_id' => (int) $s->organization_id, 'manage' => in_array((int) $s->id, $manageSites, true)]),
            'departments' => DB::table('departments')->whereIn('organization_id', $orgIds)->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'organization_id'])
                ->map(fn ($d) => ['id' => (int) $d->id, 'code' => $d->code, 'name' => $d->name, 'organization_id' => (int) $d->organization_id]),
            'categories' => DB::table('categories')->where('kind', 'EQUIPEMENT')->orderBy('code')
                ->select('id', 'code')->selectRaw('sigls.label(name, ?) AS name', [$locale])->get()
                ->map(fn ($c) => ['id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name]),
            'users' => DB::table('users')->whereIn('organization_id', $orgIds)->where('status', 'ACTIF')->orderBy('full_name')
                ->limit(500)->get(['id', 'full_name', 'organization_id'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'full_name' => $u->full_name, 'organization_id' => (int) $u->organization_id]),
            'suppliers' => DB::table('suppliers')->where('is_active', true)->orderBy('name')->limit(500)->get(['id', 'code', 'name'])
                ->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name]),
            'purchase_orders' => DB::table('purchase_orders as po')->join('suppliers as s', 's.id', '=', 'po.supplier_id')
                ->whereIn('po.organization_id', $orgIds)->whereNotIn('po.status', ['BROUILLON', 'ANNULE'])
                ->orderByDesc('po.id')->limit(200)->get(['po.id', 'po.number', 'po.organization_id', 'po.status', 's.name as supplier'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'number' => $p->number, 'organization_id' => (int) $p->organization_id, 'status' => $p->status, 'supplier' => $p->supplier]),
            'equipment' => DB::table('it_assets as i')->join('assets as a', 'a.id', '=', 'i.asset_id')
                ->whereIn('a.site_id', $readSites)->where('a.status', '<>', 'REFORME')->orderBy('a.inventory_number')->limit(1000)
                ->get(['a.id', 'a.inventory_number', 'a.designation', 'i.hostname', 'i.it_type', 'a.organization_id'])
                ->map(fn ($e) => ['id' => (int) $e->id, 'inventory_number' => $e->inventory_number, 'designation' => $e->designation,
                    'hostname' => $e->hostname, 'it_type' => $e->it_type, 'organization_id' => (int) $e->organization_id]),
            'types' => config('sigls.it.types'),
            'criticalities' => config('sigls.it.criticalities'),
            'conditions' => AssetService::CONDITIONS,
            'license_types' => config('sigls.it.license_types'),
            'contract_types' => config('sigls.it.contract_types'),
            'currencies' => config('sigls.procurement.currencies', ['USD', 'CDF', 'EUR']),
            'expiry_alert_days' => $this->alertDays(),
        ]]);
    }

    /** GET /it/equipment/{id} (id de l'équipement du patrimoine) */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockEquipment($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /it/equipment */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->registerEquipment($userId, $data), 201);
    }

    /** PATCH /it/equipment/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $this->service->updateEquipment($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /it/equipment/{id}/assign { assignee_user_id?, department_id?, note? } */
    public function assign(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'assignee_user_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        /** @var array{assignee_user_id?:int|null, department_id?:int|null, note?:string|null} $data */
        $this->service->assignEquipment($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /it/equipment/{id}/return { condition, note? } */
    public function returnEquipment(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'condition' => ['required', Rule::in(AssetService::CONDITIONS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $this->service->returnEquipment($this->userId($request), $id, (string) $data['condition'], $data['note'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'site_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'category_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'it_type' => [$req, Rule::in(config('sigls.it.types'))],
            'designation' => [$req, 'string', 'min:2', 'max:200'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'acquisition_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'commissioning_date' => ['nullable', 'date_format:Y-m-d'],
            'warranty_end' => ['nullable', 'date_format:Y-m-d'],
            'acquisition_value' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'currency' => ['sometimes', Rule::in(config('sigls.procurement.currencies', ['USD', 'CDF', 'EUR']))],
            'funding_source' => ['nullable', 'string', 'max:100'],
            'condition' => ['sometimes', Rule::in(AssetService::CONDITIONS)],
            'department_id' => ['nullable', 'integer'],
            'location_detail' => ['nullable', 'string', 'max:200'],
            'useful_life_months' => ['nullable', 'integer', 'min:1', 'max:1200'],
            'hostname' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/'],
            'ip_address' => ['nullable', 'ip'],
            'mac_address' => ['nullable', 'string', 'regex:/^([0-9A-Fa-f]{2}[:\-]){5}[0-9A-Fa-f]{2}$/'],
            'operating_system' => ['nullable', 'string', 'max:100'],
            'processor' => ['nullable', 'string', 'max:100'],
            'ram_gb' => ['nullable', 'numeric', 'gt:0', 'max:9999999'],
            'storage_gb' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'rack_location' => ['nullable', 'string', 'max:100'],
            'criticality' => ['sometimes', Rule::in(config('sigls.it.criticalities'))],
            'purchase_order_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $row = $this->equipmentQuery()->where('a.id', $id)->first();
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $siteId = (int) $row->site_id;
        $manage = $this->access->canOnSite($userId, $siteId, 'it.manage');
        $reformed = $row->status === 'REFORME';
        $orgId = (int) $row->organization_id;

        $assignments = DB::table('asset_assignments as aa')
            ->leftJoin('users as u', 'u.id', '=', 'aa.assignee_user_id')
            ->leftJoin('departments as d', 'd.id', '=', 'aa.department_id')
            ->join('users as by', 'by.id', '=', 'aa.assigned_by')
            ->where('aa.asset_id', $id)->orderByDesc('aa.assigned_at')->limit(50)
            ->get(['aa.*', 'u.full_name as assignee_name', 'd.name as dept_name', 'by.full_name as by_name'])
            ->map(fn ($a) => [
                'id' => (int) $a->id, 'document_number' => $a->document_number,
                'assignee' => $a->assignee_user_id === null ? null : ['id' => (int) $a->assignee_user_id, 'full_name' => $a->assignee_name],
                'department' => $a->department_id === null ? null : ['id' => (int) $a->department_id, 'name' => $a->dept_name],
                'assigned_at' => $this->iso($a->assigned_at), 'returned_at' => $this->iso($a->returned_at),
                'return_condition' => $a->return_condition, 'assigned_by' => $a->by_name,
            ])->values();

        $licenses = DB::table('license_assignments as la')->join('software_licenses as l', 'l.id', '=', 'la.license_id')
            ->where('la.asset_id', $id)->whereNull('la.released_at')->orderBy('l.name')
            ->get(['l.id', 'l.number', 'l.name', 'l.version', 'l.valid_to', 'la.assigned_at'])
            ->map(fn ($l) => ['id' => (int) $l->id, 'number' => $l->number, 'name' => $l->name, 'version' => $l->version,
                'valid_to' => $l->valid_to, 'assigned_at' => $this->iso($l->assigned_at)])->values();

        $contracts = DB::table('it_contract_assets as ca')->join('it_contracts as c', 'c.id', '=', 'ca.contract_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'c.supplier_id')
            ->where('ca.asset_id', $id)->orderByDesc('c.end_date')
            ->get(['c.id', 'c.number', 'c.title', 'c.contract_type', 'c.end_date', 'c.service_level', 'c.is_active', 's.name as supplier'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'number' => $c->number, 'title' => $c->title, 'contract_type' => $c->contract_type,
                'end_date' => $c->end_date, 'service_level' => $c->service_level, 'supplier' => $c->supplier, 'is_active' => (bool) $c->is_active])->values();

        $tickets = DB::table('maintenance_tickets as t')->leftJoin('users as u', 'u.id', '=', 't.technician_id')
            ->where('t.asset_id', $id)->orderByDesc('t.created_at')->limit(20)
            ->get(['t.id', 't.number', 't.status', 't.priority', 't.description', 't.created_at', 'u.full_name as technician'])
            ->map(fn ($t) => ['id' => (int) $t->id, 'number' => $t->number, 'status' => $t->status, 'priority' => $t->priority,
                'description' => $t->description, 'technician' => $t->technician, 'created_at' => $this->iso($t->created_at)])->values();

        $po = $row->purchase_order_id === null ? null : DB::table('purchase_orders as po')->join('suppliers as s', 's.id', '=', 'po.supplier_id')
            ->where('po.id', $row->purchase_order_id)->first(['po.id', 'po.number', 'po.status', 's.name as supplier']);

        $current = $assignments->first(fn ($a) => $a['returned_at'] === null);
        $mntActive = $this->access->scopes->moduleEnabled($orgId, 'MNT');

        return response()->json(['data' => $this->equipmentSummary($row) + [
            'category' => ['id' => (int) $row->category_id, 'code' => $row->category_code, 'name' => $row->category_name],
            'department' => $row->department_id === null ? null : ['id' => (int) $row->department_id, 'code' => $row->dept_code, 'name' => $row->dept_name],
            'qr_payload' => $row->qr_payload,
            'mac_address' => $row->mac_address,
            'processor' => $row->processor,
            'ram_gb' => $row->ram_gb === null ? null : (float) $row->ram_gb,
            'storage_gb' => $row->storage_gb === null ? null : (float) $row->storage_gb,
            'rack_location' => $row->rack_location,
            'notes' => $row->notes,
            'acquisition_date' => $row->acquisition_date,
            'acquisition_value' => $row->acquisition_value === null ? null : (float) $row->acquisition_value,
            'currency' => $row->currency,
            'funding_source' => $row->funding_source,
            'commissioning_date' => $row->commissioning_date,
            'useful_life_months' => $row->useful_life_months === null ? null : (int) $row->useful_life_months,
            'purchase_order' => $po === null ? null : ['id' => (int) $po->id, 'number' => $po->number, 'status' => $po->status, 'supplier' => $po->supplier],
            'current_assignment' => $current,
            'assignments' => $assignments,
            'licenses' => $licenses,
            'contracts' => $contracts,
            'tickets' => $tickets,
            'can' => [
                'edit' => $manage && ! $reformed,
                'assign' => $manage && $row->status === 'DISPONIBLE',
                'return' => $manage && $row->status === 'AFFECTE',
                'report' => $mntActive && in_array($row->status, ['DISPONIBLE', 'AFFECTE'], true),
                'manage_licenses' => $this->access->canOnOrg($userId, $orgId, 'it.manage') && ! $reformed,
            ],
        ]], $status);
    }
}
