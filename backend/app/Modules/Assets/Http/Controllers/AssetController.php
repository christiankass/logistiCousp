<?php

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Assets\Services\AssetService;
use App\Modules\Assets\Support\AssetAccess;
use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Équipements du patrimoine : registre, fiche, affectations, transferts,
 * réforme, et recherche par QR code ou numéro d'inventaire.
 */
class AssetController
{
    public const VIEWS = ['all', 'assigned', 'down', 'disposals'];

    public function __construct(
        private readonly AssetAccess $access,
        private readonly AssetService $service,
    ) {}

    /** GET /assets?view=&status=&site_id=&category_id=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'status' => ['nullable', Rule::in(AssetService::STATUSES)],
            'site_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $sites = $this->access->siteIds($userId, 'asset.read');
        if ($sites === []) {
            throw ApiProblem::forbidden();
        }
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);

        $query = $this->baseQuery()->whereIn('a.site_id', $sites);
        switch ($data['view'] ?? 'all') {
            case 'assigned':
                $query->where('a.status', 'AFFECTE');
                break;
            case 'down':
                $query->whereIn('a.status', ['EN_PANNE', 'EN_REPARATION']);
                break;
            case 'disposals':
                $query->whereExists(fn ($e) => $e->selectRaw('1')->from('asset_disposals as d')
                    ->whereColumn('d.asset_id', 'a.id')->whereNull('d.approved_by'));
                break;
        }
        foreach (['status' => 'a.status', 'site_id' => 'a.site_id', 'category_id' => 'a.category_id'] as $key => $column) {
            if (isset($data[$key])) {
                $query->where($column, $data[$key]);
            }
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(a.inventory_number) LIKE ?', [$like])
                ->orWhereRaw('lower(a.designation) LIKE ?', [$like])
                ->orWhereRaw('lower(a.serial_number) LIKE ?', [$like]));
        }
        if ($before > 0) {
            $query->where('a.id', '<', $before);
        }
        $rows = $query->orderByDesc('a.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
            'can' => ['create' => $this->access->siteIds($userId, 'asset.manage') !== []],
        ]);
    }

    /** GET /assets/options : sites, directions, catégories et bénéficiaires possibles. */
    public function options(Request $request): JsonResponse
    {
        $userId = $this->userId($request);
        $locale = app()->getLocale();
        $readSites = $this->access->siteIds($userId, 'asset.read');
        if ($readSites === []) {
            throw ApiProblem::forbidden();
        }
        $manageSites = $this->access->siteIds($userId, 'asset.manage');
        $orgIds = DB::table('sites')->whereIn('id', $readSites)->distinct()->pluck('organization_id')->map(fn ($v) => (int) $v)->all();

        return response()->json(['data' => [
            'sites' => DB::table('sites')->whereIn('id', $readSites)->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'organization_id'])
                ->map(fn ($s) => ['id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name, 'organization_id' => (int) $s->organization_id, 'manage' => in_array((int) $s->id, $manageSites, true)]),
            'departments' => DB::table('departments')->whereIn('organization_id', $orgIds)->where('is_active', true)->orderBy('code')
                ->get(['id', 'code', 'name', 'organization_id'])
                ->map(fn ($d) => ['id' => (int) $d->id, 'code' => $d->code, 'name' => $d->name, 'organization_id' => (int) $d->organization_id]),
            'categories' => DB::table('categories')->whereIn('kind', ['EQUIPEMENT', 'VEHICULE', 'AUTRE', 'FOURNITURE'])->orderBy('code')
                ->select('id', 'code', 'kind')->selectRaw('sigls.label(name, ?) AS name', [$locale])->get()
                ->map(fn ($c) => ['id' => (int) $c->id, 'code' => $c->code, 'name' => $c->name, 'kind' => $c->kind]),
            'users' => DB::table('users')->whereIn('organization_id', $orgIds)->where('status', 'ACTIF')->orderBy('full_name')
                ->limit(500)->get(['id', 'full_name', 'organization_id'])
                ->map(fn ($u) => ['id' => (int) $u->id, 'full_name' => $u->full_name, 'organization_id' => (int) $u->organization_id]),
            'conditions' => AssetService::CONDITIONS,
            'disposal_modes' => AssetService::DISPOSAL_MODES,
            'currencies' => config('sigls.procurement.currencies', ['USD', 'CDF', 'EUR']),
        ]]);
    }

    /** GET /assets/lookup?code= : QR code scanné (SIGLS:PAT:…) ou numéro d'inventaire saisi. */
    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:200']]);
        $code = trim((string) $data['code']);
        $number = str_starts_with($code, AssetService::QR_PREFIX) ? substr($code, strlen(AssetService::QR_PREFIX)) : $code;
        $userId = $this->userId($request);
        $asset = DB::table('assets')->whereRaw('upper(inventory_number) = ?', [mb_strtoupper($number)])->first();
        if ($asset === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->access->authorizeRead($userId, $asset);

        return $this->respond($userId, (int) $asset->id);
    }

    /** GET /assets/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockVisible($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /assets */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->register($userId, $data), 201);
    }

    /** PATCH /assets/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $this->service->update($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /assets/{id}/assign { assignee_user_id?, department_id?, note? } */
    public function assign(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'assignee_user_id' => ['nullable', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        /** @var array{assignee_user_id?:int|null, department_id?:int|null, note?:string|null} $data */
        $this->service->assign($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /assets/{id}/return { condition, note? } */
    public function returnAsset(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'condition' => ['required', Rule::in(AssetService::CONDITIONS)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $this->service->returnAsset($this->userId($request), $id, (string) $data['condition'], $data['note'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /assets/{id}/transfer { site_id, department_id?, location_detail? } */
    public function transfer(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'site_id' => ['required', 'integer'],
            'department_id' => ['nullable', 'integer'],
            'location_detail' => ['nullable', 'string', 'max:200'],
        ]);
        $this->service->transfer(
            $this->userId($request), $id, (int) $data['site_id'],
            isset($data['department_id']) ? (int) $data['department_id'] : null, $data['location_detail'] ?? null,
        );

        return $this->respond($this->userId($request), $id);
    }

    /** POST /assets/{id}/disposal { reason, disposal_mode, residual_value? } */
    public function proposeDisposal(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'disposal_mode' => ['required', Rule::in(AssetService::DISPOSAL_MODES)],
            'residual_value' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],
        ]);
        /** @var array{reason:string, disposal_mode:string, residual_value?:float|int|string|null} $data */
        $this->service->proposeDisposal($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id, 201);
    }

    /** POST /assets/{id}/disposal/decision { decision: APPROUVE|REJETE, comment? } */
    public function decideDisposal(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', Rule::in(['APPROUVE', 'REJETE'])],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);
        $this->service->decideDisposal($this->userId($request), $id, (string) $data['decision'], $data['comment'] ?? null);

        return $this->respond($this->userId($request), $id);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'site_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'category_id' => [$creating ? 'required' : 'sometimes', 'integer'],
            'designation' => [$req, 'string', 'min:2', 'max:200'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'product_id' => ['nullable', 'integer'],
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
        ];
    }

    private function baseQuery(): Builder
    {
        $locale = app()->getLocale();

        return DB::table('assets as a')
            ->join('sites as s', 's.id', '=', 'a.site_id')
            ->join('categories as c', 'c.id', '=', 'a.category_id')
            ->join('organizations as o', 'o.id', '=', 'a.organization_id')
            ->leftJoin('departments as d', 'd.id', '=', 'a.department_id')
            ->leftJoin('asset_assignments as aa', fn ($j) => $j->on('aa.asset_id', '=', 'a.id')->whereNull('aa.returned_at'))
            ->leftJoin('users as au', 'au.id', '=', 'aa.assignee_user_id')
            ->leftJoin('departments as ad', 'ad.id', '=', 'aa.department_id')
            ->select('a.*')
            ->addSelect('s.code as site_code', 's.name as site_name', 'c.code as category_code', 'o.code as org_code',
                'd.code as dept_code', 'd.name as dept_name', 'au.full_name as assignee_name', 'ad.name as assignee_dept_name')
            ->selectRaw('sigls.label(c.name, ?) AS category_name', [$locale]);
    }

    /** @return array<string, mixed> */
    private function summary(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'inventory_number' => $r->inventory_number,
            'qr_payload' => $r->qr_payload,
            'designation' => $r->designation,
            'brand' => $r->brand,
            'model' => $r->model,
            'serial_number' => $r->serial_number,
            'status' => $r->status,
            'condition' => $r->condition,
            'organization' => ['id' => (int) $r->organization_id, 'code' => $r->org_code],
            'category' => ['id' => (int) $r->category_id, 'code' => $r->category_code, 'name' => $r->category_name],
            'site' => ['id' => (int) $r->site_id, 'code' => $r->site_code, 'name' => $r->site_name],
            'department' => $r->department_id === null ? null : ['id' => (int) $r->department_id, 'code' => $r->dept_code, 'name' => $r->dept_name],
            'location_detail' => $r->location_detail,
            'assigned_to' => $r->assignee_name ?? $r->assignee_dept_name,
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $row = $this->baseQuery()->where('a.id', $id)->first();
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $siteId = (int) $row->site_id;
        $manage = $this->access->canOnSite($userId, $siteId, 'asset.manage');
        $reformed = $row->status === 'REFORME';

        $assignments = DB::table('asset_assignments as aa')
            ->leftJoin('users as u', 'u.id', '=', 'aa.assignee_user_id')
            ->leftJoin('departments as d', 'd.id', '=', 'aa.department_id')
            ->join('users as by', 'by.id', '=', 'aa.assigned_by')
            ->where('aa.asset_id', $id)->orderByDesc('aa.assigned_at')
            ->get(['aa.*', 'u.full_name as assignee_name', 'd.name as dept_name', 'by.full_name as by_name'])
            ->map(fn ($a) => [
                'id' => (int) $a->id, 'document_number' => $a->document_number,
                'assignee' => $a->assignee_user_id === null ? null : ['id' => (int) $a->assignee_user_id, 'full_name' => $a->assignee_name],
                'department' => $a->department_id === null ? null : ['id' => (int) $a->department_id, 'name' => $a->dept_name],
                'assigned_at' => $this->iso($a->assigned_at), 'returned_at' => $this->iso($a->returned_at),
                'return_condition' => $a->return_condition, 'assigned_by' => $a->by_name,
            ])->values();

        $events = DB::table('asset_events as e')->join('users as u', 'u.id', '=', 'e.performed_by')
            ->where('e.asset_id', $id)->orderByDesc('e.occurred_at')->orderByDesc('e.id')->limit(100)
            ->get(['e.*', 'u.full_name'])
            ->map(fn ($e) => [
                'type' => $e->event_type, 'from_status' => $e->from_status, 'to_status' => $e->to_status,
                'details' => json_decode((string) $e->details, true), 'by' => $e->full_name, 'at' => $this->iso($e->occurred_at),
            ])->values();

        $disposal = DB::table('asset_disposals as d')
            ->join('users as p', 'p.id', '=', 'd.proposed_by')
            ->leftJoin('users as v', 'v.id', '=', 'd.approved_by')
            ->where('d.asset_id', $id)->first(['d.*', 'p.full_name as proposer', 'v.full_name as approver']);
        $canDecide = $disposal !== null && $disposal->approved_by === null && (int) $disposal->proposed_by !== $userId
            && in_array((int) $row->organization_id, $this->access->orgIds($userId, 'asset.dispose.approve'), true);

        $current = $assignments->first(fn ($a) => $a['returned_at'] === null);

        return response()->json(['data' => $this->summary($row) + [
            'product_id' => $row->product_id === null ? null : (int) $row->product_id,
            'acquisition_date' => $row->acquisition_date,
            'acquisition_value' => $row->acquisition_value === null ? null : (float) $row->acquisition_value,
            'currency' => $row->currency,
            'funding_source' => $row->funding_source,
            'commissioning_date' => $row->commissioning_date,
            'warranty_end' => $row->warranty_end,
            'useful_life_months' => $row->useful_life_months === null ? null : (int) $row->useful_life_months,
            'created_at' => $this->iso($row->created_at),
            'current_assignment' => $current,
            'assignments' => $assignments,
            'events' => $events,
            'disposal' => $disposal === null ? null : [
                'pv_number' => $disposal->pv_number, 'reason' => $disposal->reason, 'disposal_mode' => $disposal->disposal_mode,
                'residual_value' => $disposal->residual_value === null ? null : (float) $disposal->residual_value,
                'proposed_by' => $disposal->proposer, 'approved_by' => $disposal->approver, 'approved_at' => $this->iso($disposal->approved_at),
            ],
            'can' => [
                'edit' => $manage && ! $reformed,
                'assign' => $manage && $row->status === 'DISPONIBLE',
                'return' => $manage && $row->status === 'AFFECTE',
                'transfer' => $manage && in_array($row->status, ['DISPONIBLE', 'EN_PANNE', 'EN_REPARATION'], true),
                'dispose' => ! $reformed && $disposal === null && $this->access->canOnSite($userId, $siteId, 'asset.dispose'),
                'decide_disposal' => $canDecide,
            ],
        ]], $status);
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
