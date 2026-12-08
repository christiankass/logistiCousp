<?php

namespace App\Modules\ItAssets\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use App\Modules\ItAssets\Services\ItService;
use App\Modules\ItAssets\Support\ItAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Licences logicielles : registre (à renouveler, expirées, postes
 * dépassés), fiche, attribution d'un poste à un équipement ou à une
 * personne, libération. La clé n'est montrée qu'avec it.manage.
 */
class LicenseController
{
    use ItResponses;

    public const VIEWS = ['all', 'expiring', 'expired'];

    public function __construct(
        private readonly ItAccess $access,
        private readonly ItService $service,
    ) {}

    /** GET /it/licenses?view=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'q' => ['nullable', 'string', 'max:100'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $userId = $this->userId($request);
        $orgs = $this->access->orgIds($userId, 'it.read');
        if ($orgs === []) {
            throw ApiProblem::forbidden();
        }
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);
        $today = now()->toDateString();

        $query = $this->licenseQuery()->whereIn('l.organization_id', $orgs);
        switch ($data['view'] ?? 'all') {
            case 'expiring':
                $query->where('l.is_active', true)->whereBetween('l.valid_to', [$today, now()->addDays($this->alertDays())->toDateString()]);
                break;
            case 'expired':
                $query->where('l.is_active', true)->where('l.valid_to', '<', $today);
                break;
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(l.name) LIKE ?', [$like])
                ->orWhereRaw('lower(l.publisher) LIKE ?', [$like])
                ->orWhereRaw('lower(l.number) LIKE ?', [$like]));
        }
        if ($before > 0) {
            $query->where('l.id', '<', $before);
        }
        $rows = $query->orderByDesc('l.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
            'can' => ['create' => $this->access->orgIds($userId, 'it.manage') !== []],
        ]);
    }

    /** GET /it/licenses/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockLicense($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /it/licenses */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->createLicense($userId, $data), 201);
    }

    /** PATCH /it/licenses/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $this->service->updateLicense($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /it/licenses/{id}/assignments { asset_id? | user_id? } */
    public function assign(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'asset_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
        ]);
        /** @var array{asset_id?:int|null, user_id?:int|null} $data */
        $this->service->assignLicense($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** POST /it/licenses/{id}/assignments/{assignment}/release */
    public function release(Request $request, int $id, int $assignment): JsonResponse
    {
        $this->service->releaseLicense($this->userId($request), $id, $assignment);

        return $this->respond($this->userId($request), $id);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'organization_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'name' => [$req, 'string', 'min:2', 'max:200'],
            'publisher' => ['nullable', 'string', 'max:100'],
            'version' => ['nullable', 'string', 'max:50'],
            'license_type' => [$req, Rule::in(config('sigls.it.license_types'))],
            'license_key' => ['nullable', 'string', 'max:2000'],
            'seats' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_to' => ['nullable', 'date_format:Y-m-d'],
            'supplier_id' => ['nullable', 'integer'],
            'purchase_order_id' => ['nullable', 'integer'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'currency' => ['sometimes', Rule::in(config('sigls.procurement.currencies', ['USD', 'CDF', 'EUR']))],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function licenseQuery(): Builder
    {
        return DB::table('software_licenses as l')
            ->join('organizations as o', 'o.id', '=', 'l.organization_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'l.supplier_id')
            ->select('l.*', 'o.code as org_code', 's.name as supplier_name')
            ->selectSub(fn ($q) => $q->from('license_assignments as la')->selectRaw('count(*)')
                ->whereColumn('la.license_id', 'l.id')->whereNull('la.released_at'), 'seats_used');
    }

    /** @return array<string, mixed> */
    private function summary(object $r): array
    {
        $seats = $r->seats === null ? null : (int) $r->seats;

        return [
            'id' => (int) $r->id,
            'number' => $r->number,
            'name' => $r->name,
            'publisher' => $r->publisher,
            'version' => $r->version,
            'license_type' => $r->license_type,
            'seats' => $seats,
            'seats_used' => (int) $r->seats_used,
            'valid_from' => $r->valid_from,
            'valid_to' => $r->valid_to,
            'expiry' => $this->expiry($r->valid_to),
            'is_active' => (bool) $r->is_active,
            'organization' => ['id' => (int) $r->organization_id, 'code' => $r->org_code],
            'supplier' => $r->supplier_id === null ? null : ['id' => (int) $r->supplier_id, 'name' => $r->supplier_name],
            'cost' => $r->cost === null ? null : (float) $r->cost,
            'currency' => $r->currency,
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $row = $this->licenseQuery()->where('l.id', $id)->first();
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $manage = $this->access->canOnOrg($userId, (int) $row->organization_id, 'it.manage');
        $assignments = DB::table('license_assignments as la')
            ->leftJoin('assets as a', 'a.id', '=', 'la.asset_id')
            ->leftJoin('it_assets as i', 'i.asset_id', '=', 'la.asset_id')
            ->leftJoin('users as u', 'u.id', '=', 'la.user_id')
            ->join('users as by', 'by.id', '=', 'la.assigned_by')
            ->where('la.license_id', $id)->orderByRaw('la.released_at IS NOT NULL, la.assigned_at DESC')->limit(200)
            ->get(['la.*', 'a.inventory_number', 'a.designation', 'i.hostname', 'u.full_name', 'by.full_name as by_name'])
            ->map(fn ($a) => [
                'id' => (int) $a->id,
                'asset' => $a->asset_id === null ? null : ['id' => (int) $a->asset_id, 'inventory_number' => $a->inventory_number, 'designation' => $a->designation, 'hostname' => $a->hostname],
                'user' => $a->user_id === null ? null : ['id' => (int) $a->user_id, 'full_name' => $a->full_name],
                'assigned_at' => $this->iso($a->assigned_at), 'assigned_by' => $a->by_name, 'released_at' => $this->iso($a->released_at),
            ])->values();
        $po = $row->purchase_order_id === null ? null : DB::table('purchase_orders')->where('id', $row->purchase_order_id)->first(['id', 'number', 'status']);
        $full = $row->seats !== null && (int) $row->seats_used >= (int) $row->seats;
        $expired = $row->valid_to !== null && $row->valid_to < now()->toDateString();

        return response()->json(['data' => $this->summary($row) + [
            'license_key' => $manage ? $row->license_key : null,
            'has_key' => $row->license_key !== null,
            'notes' => $row->notes,
            'purchase_order' => $po === null ? null : ['id' => (int) $po->id, 'number' => $po->number, 'status' => $po->status],
            'created_at' => $this->iso($row->created_at),
            'assignments' => $assignments,
            'can' => [
                'edit' => $manage,
                'assign' => $manage && (bool) $row->is_active && ! $full && ! $expired,
                'release' => $manage,
            ],
        ]], $status);
    }
}
