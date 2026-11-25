<?php

namespace App\Modules\Procurement\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Procurement\Support\ProcurementAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Fournisseurs : référentiel commun aux organisations. Lecture pour tout
 * utilisateur du module ACH, création et modification par supplier.manage.
 */
class SupplierController
{
    public function __construct(private readonly ProcurementAccess $access) {}

    /** GET /suppliers?q=&active=1 */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'active' => ['nullable', 'boolean'],
        ]);
        $userId = $this->userId($request);
        if ($this->access->readableOrgIds($userId) === [] && ! $this->access->canManageSuppliers($userId)) {
            throw ApiProblem::forbidden();
        }
        $query = DB::table('suppliers');
        if (($q = trim((string) ($data['q'] ?? ''))) !== '') {
            $like = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';
            $query->where(fn ($w) => $w->whereRaw('lower(code) LIKE ?', [$like])->orWhereRaw('lower(name) LIKE ?', [$like]));
        }
        if (isset($data['active'])) {
            $query->where('is_active', (bool) $data['active']);
        }

        return response()->json([
            'data' => $query->orderBy('name')->limit(500)->get()->map(fn ($s) => $this->present($s))->values(),
            'can' => ['manage' => $this->access->canManageSuppliers($userId)],
        ]);
    }

    /** POST /suppliers */
    public function store(Request $request): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate($this->rules(true));
        $code = mb_strtoupper(trim((string) $data['code']));
        if (DB::table('suppliers')->where('code', $code)->exists()) {
            throw $this->duplicate();
        }
        $id = DB::table('suppliers')->insertGetId(['code' => $code] + $this->fields($data));

        return response()->json(['data' => $this->present(DB::table('suppliers')->where('id', $id)->first())], 201);
    }

    /** PATCH /suppliers/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $this->authorize($request);
        $data = $request->validate($this->rules(false));
        if (DB::table('suppliers')->where('id', $id)->doesntExist()) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $fields = $this->fields($data);
        if (isset($data['code'])) {
            $code = mb_strtoupper(trim((string) $data['code']));
            if (DB::table('suppliers')->where('code', $code)->where('id', '<>', $id)->exists()) {
                throw $this->duplicate();
            }
            $fields['code'] = $code;
        }
        if ($fields !== []) {
            DB::table('suppliers')->where('id', $id)->update($fields);
        }

        return response()->json(['data' => $this->present(DB::table('suppliers')->where('id', $id)->first())]);
    }

    /** @return array<string, mixed> */
    private function rules(bool $creating): array
    {
        $req = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$req, 'string', 'min:2', 'max:30', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'name' => [$req, 'string', 'min:2', 'max:200'],
            'rccm' => ['nullable', 'string', 'max:50'],
            'id_nat' => ['nullable', 'string', 'max:50'],
            'tax_number' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fields(array $data): array
    {
        $out = [];
        foreach (['name', 'rccm', 'id_nat', 'tax_number', 'email', 'phone', 'address'] as $key) {
            if (array_key_exists($key, $data)) {
                $value = trim((string) ($data[$key] ?? ''));
                $out[$key] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('is_active', $data)) {
            $out['is_active'] = (bool) $data['is_active'];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function present(object $s): array
    {
        return [
            'id' => (int) $s->id, 'code' => $s->code, 'name' => $s->name,
            'rccm' => $s->rccm, 'id_nat' => $s->id_nat, 'tax_number' => $s->tax_number,
            'email' => $s->email, 'phone' => $s->phone, 'address' => $s->address,
            'is_active' => (bool) $s->is_active,
        ];
    }

    private function duplicate(): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => 'code', 'code' => 'CODE_EN_DOUBLE', 'message' => __('procurement.rules.CODE_FOURNISSEUR_EN_DOUBLE'),
        ]]);
    }

    private function authorize(Request $request): void
    {
        if (! $this->access->canManageSuppliers($this->userId($request))) {
            throw ApiProblem::forbidden();
        }
    }

    private function userId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
