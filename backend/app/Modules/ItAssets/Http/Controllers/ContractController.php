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
 * Contrats de garantie, de support, de maintenance, d'hébergement ou de
 * connectivité, avec le matériel couvert et l'échéance à surveiller.
 */
class ContractController
{
    use ItResponses;

    public const VIEWS = ['all', 'expiring', 'expired'];

    public function __construct(
        private readonly ItAccess $access,
        private readonly ItService $service,
    ) {}

    /** GET /it/contracts?view=&contract_type=&q=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'contract_type' => ['nullable', Rule::in(config('sigls.it.contract_types'))],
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

        $query = $this->contractQuery()->whereIn('c.organization_id', $orgs);
        switch ($data['view'] ?? 'all') {
            case 'expiring':
                $query->where('c.is_active', true)->whereBetween('c.end_date', [$today, now()->addDays($this->alertDays())->toDateString()]);
                break;
            case 'expired':
                $query->where('c.is_active', true)->where('c.end_date', '<', $today);
                break;
        }
        if (isset($data['contract_type'])) {
            $query->where('c.contract_type', $data['contract_type']);
        }
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(c.title) LIKE ?', [$like])
                ->orWhereRaw('lower(c.number) LIKE ?', [$like])
                ->orWhereRaw('lower(s.name) LIKE ?', [$like]));
        }
        if ($before > 0) {
            $query->where('c.id', '<', $before);
        }
        $rows = $query->orderByDesc('c.id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => $this->summary($r))->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
            'can' => ['create' => $this->access->orgIds($userId, 'it.manage') !== []],
        ]);
    }

    /** GET /it/contracts/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $userId = $this->userId($request);
        DB::transaction(fn () => $this->service->lockContract($userId, $id));

        return $this->respond($userId, $id);
    }

    /** POST /it/contracts */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules(true));
        $userId = $this->userId($request);

        return $this->respond($userId, $this->service->createContract($userId, $data), 201);
    }

    /** PATCH /it/contracts/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $this->service->updateContract($this->userId($request), $id, $data);

        return $this->respond($this->userId($request), $id);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'organization_id' => $creating ? ['required', 'integer'] : ['prohibited'],
            'title' => [$req, 'string', 'min:2', 'max:200'],
            'contract_type' => [$req, Rule::in(config('sigls.it.contract_types'))],
            'supplier_id' => ['nullable', 'integer'],
            'supplier_reference' => ['nullable', 'string', 'max:80'],
            'start_date' => [$req, 'date_format:Y-m-d'],
            'end_date' => [$req, 'date_format:Y-m-d'],
            'service_level' => ['nullable', 'string', 'max:200'],
            'support_contact' => ['nullable', 'string', 'max:200'],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'currency' => ['sometimes', Rule::in(config('sigls.procurement.currencies', ['USD', 'CDF', 'EUR']))],
            'purchase_order_id' => ['nullable', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'asset_ids' => ['sometimes', 'array', 'max:500'],
            'asset_ids.*' => ['integer'],
        ];
    }

    private function contractQuery(): Builder
    {
        return DB::table('it_contracts as c')
            ->join('organizations as o', 'o.id', '=', 'c.organization_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'c.supplier_id')
            ->select('c.*', 'o.code as org_code', 's.name as supplier_name')
            ->selectSub(fn ($q) => $q->from('it_contract_assets as ca')->selectRaw('count(*)')->whereColumn('ca.contract_id', 'c.id'), 'assets_count');
    }

    /** @return array<string, mixed> */
    private function summary(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'number' => $r->number,
            'title' => $r->title,
            'contract_type' => $r->contract_type,
            'supplier' => $r->supplier_id === null ? null : ['id' => (int) $r->supplier_id, 'name' => $r->supplier_name],
            'supplier_reference' => $r->supplier_reference,
            'start_date' => $r->start_date,
            'end_date' => $r->end_date,
            'expiry' => $this->expiry($r->end_date),
            'service_level' => $r->service_level,
            'is_active' => (bool) $r->is_active,
            'assets_count' => (int) $r->assets_count,
            'organization' => ['id' => (int) $r->organization_id, 'code' => $r->org_code],
            'cost' => $r->cost === null ? null : (float) $r->cost,
            'currency' => $r->currency,
        ];
    }

    private function respond(int $userId, int $id, int $status = 200): JsonResponse
    {
        $row = $this->contractQuery()->where('c.id', $id)->first();
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $assets = DB::table('it_contract_assets as ca')->join('assets as a', 'a.id', '=', 'ca.asset_id')
            ->join('it_assets as i', 'i.asset_id', '=', 'a.id')
            ->where('ca.contract_id', $id)->orderBy('a.inventory_number')
            ->get(['a.id', 'a.inventory_number', 'a.designation', 'a.status', 'i.hostname', 'i.it_type'])
            ->map(fn ($a) => ['id' => (int) $a->id, 'inventory_number' => $a->inventory_number, 'designation' => $a->designation,
                'status' => $a->status, 'hostname' => $a->hostname, 'it_type' => $a->it_type])->values();
        $po = $row->purchase_order_id === null ? null : DB::table('purchase_orders')->where('id', $row->purchase_order_id)->first(['id', 'number', 'status']);

        return response()->json(['data' => $this->summary($row) + [
            'support_contact' => $row->support_contact,
            'notes' => $row->notes,
            'purchase_order' => $po === null ? null : ['id' => (int) $po->id, 'number' => $po->number, 'status' => $po->status],
            'created_at' => $this->iso($row->created_at),
            'assets' => $assets,
            'can' => ['edit' => $this->access->canOnOrg($userId, (int) $row->organization_id, 'it.manage')],
        ]], $status);
    }
}
