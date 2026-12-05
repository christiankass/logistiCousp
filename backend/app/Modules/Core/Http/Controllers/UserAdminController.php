<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Admin\UserAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Comptes utilisateurs et rôles × périmètres (US-103, US-104), capacité user.manage. */
class UserAdminController
{
    public function __construct(private readonly UserAdminService $service) {}

    /** GET /admin/users?organization_id=&status=&role=&q= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(UserAdminService::STATUSES)],
            'role' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $admin = $this->adminId($request);
        $orgs = $this->service->orgs($admin);
        if (isset($data['organization_id'])) {
            $orgs = array_values(array_intersect($orgs, [(int) $data['organization_id']]));
        }
        $users = DB::table('users as u')
            ->whereIn('u.organization_id', $orgs)
            ->when(isset($data['status']), fn ($q) => $q->where('u.status', $data['status']))
            ->when(isset($data['role']), fn ($q) => $q->whereExists(fn ($s) => $s->from('user_role_scopes as urs')
                ->join('roles as r', 'r.id', '=', 'urs.role_id')->whereColumn('urs.user_id', 'u.id')->where('r.code', $data['role'])))
            ->when(isset($data['q']) && trim($data['q']) !== '', function ($q) use ($data) {
                $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($data['q'])).'%';
                $q->where(fn ($w) => $w->where('u.full_name', 'ilike', $term)->orWhere('u.email', 'ilike', $term)->orWhere('u.matricule', 'ilike', $term));
            })
            ->orderBy('u.full_name')->limit(500)->pluck('u.id')->map(fn ($id) => (int) $id)->all();

        return response()->json(['data' => $this->present($admin, $users)]);
    }

    /** GET /admin/users/options : organisations, rôles, périmètres attribuables. */
    public function options(Request $request): JsonResponse
    {
        $admin = $this->adminId($request);
        $orgs = $this->service->orgs($admin);
        $platform = $this->service->isPlatformAdmin($admin);
        $locale = app()->getLocale();
        $list = fn (string $table) => DB::table($table)->whereIn('organization_id', $orgs)->where('is_active', true)
            ->orderBy('code')->get(['id', 'organization_id', 'code', 'name'])
            ->map(fn ($r) => ['id' => (int) $r->id, 'organization_id' => (int) $r->organization_id, 'code' => $r->code, 'name' => $r->name])->values();

        return response()->json(['data' => [
            'organizations' => DB::table('organizations')->whereIn('id', $orgs)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($o) => ['id' => (int) $o->id, 'code' => $o->code, 'name' => $o->name])->values(),
            'roles' => DB::table('roles')->orderBy('code')->select('code')->selectRaw('sigls.label(name, ?) AS name', [$locale])->get()
                ->map(fn ($r) => ['code' => $r->code, 'name' => $r->name])->values(),
            'scope_types' => array_values(array_filter(UserAdminService::SCOPE_TYPES, fn ($t) => $platform || $t !== 'PLATEFORME')),
            'statuses' => UserAdminService::STATUSES,
            'locales' => config('sigls.locales'),
            'provinces' => DB::table('provinces')->orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'code' => $p->code, 'name' => $p->name])->values(),
            'sites' => $list('sites'),
            'warehouses' => $list('warehouses'),
            'departments' => $list('departments'),
            'platform_admin' => $platform,
        ]]);
    }

    /** GET /admin/users/{id} */
    public function show(Request $request, int $id): JsonResponse
    {
        $admin = $this->adminId($request);
        $this->service->managed($admin, $id);

        return response()->json(['data' => $this->present($admin, [$id])[0]]);
    }

    /** POST /admin/users */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'integer'],
            ...$this->identityRules(true),
            'password' => ['required', 'string', 'max:200', Password::min(12)->letters()->numbers()],
            'roles' => ['sometimes', 'array', 'max:20'],
            ...$this->roleRules('roles.*.'),
        ]);
        $admin = $this->adminId($request);
        $id = $this->service->create($admin, $data);

        return response()->json(['data' => $this->present($admin, [$id])[0]], 201);
    }

    /** PATCH /admin/users/{id} : identité, langue, statut, nouveau mot de passe. */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            ...$this->identityRules(false),
            'status' => ['sometimes', Rule::in(UserAdminService::STATUSES)],
            'password' => ['sometimes', 'string', 'max:200', Password::min(12)->letters()->numbers()],
        ]);
        $admin = $this->adminId($request);
        $this->service->update($admin, $id, $data);

        return response()->json(['data' => $this->present($admin, [$id])[0]]);
    }

    /** POST /admin/users/{id}/role-scopes */
    public function grant(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->roleRules(''));
        $admin = $this->adminId($request);
        $this->service->managed($admin, $id);
        DB::transaction(fn () => $this->service->grant($admin, $id, $data));

        return response()->json(['data' => $this->present($admin, [$id])[0]], 201);
    }

    /** DELETE /admin/users/{id}/role-scopes/{rid} */
    public function revoke(Request $request, int $id, int $rid): Response
    {
        $this->service->revoke($this->adminId($request), $id, $rid);

        return response()->noContent();
    }

    /** @return array<string, list<mixed>> */
    private function identityRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'full_name' => [$required, 'string', 'min:3', 'max:200'],
            'email' => [$required, 'string', 'email', 'max:254'],
            'matricule' => ['sometimes', 'nullable', 'string', 'max:50'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'preferred_locale' => ['sometimes', Rule::in(config('sigls.locales'))],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function roleRules(string $prefix): array
    {
        return [
            "{$prefix}role" => ['required', 'string', 'max:50'],
            "{$prefix}scope_type" => ['required', Rule::in(UserAdminService::SCOPE_TYPES)],
            "{$prefix}scope_id" => ['nullable', 'integer'],
            "{$prefix}valid_from" => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            "{$prefix}valid_to" => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Comptes avec leurs rôles × périmètres, libellés dans la langue de la requête.
     *
     * @param  list<int>  $ids
     * @return list<array<string, mixed>>
     */
    private function present(int $admin, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $locale = app()->getLocale();
        $users = DB::table('users as u')->join('organizations as o', 'o.id', '=', 'u.organization_id')
            ->leftJoin('departments as d', 'd.id', '=', 'u.department_id')
            ->whereIn('u.id', $ids)
            ->get(['u.*', 'o.code as organization_code', 'd.code as department_code', 'd.name as department_name'])->keyBy('id');
        $roles = DB::table('user_role_scopes as urs')->join('roles as r', 'r.id', '=', 'urs.role_id')
            ->whereIn('urs.user_id', $ids)->orderBy('r.code')->orderBy('urs.scope_type')
            ->select('urs.*', 'r.code as role_code')
            ->selectRaw('sigls.label(r.name, ?) AS role_name', [$locale])
            ->selectRaw(<<<'SQL'
                CASE urs.scope_type
                  WHEN 'ORGANISATION' THEN (SELECT code FROM organizations WHERE id = urs.scope_id)
                  WHEN 'PROVINCE' THEN (SELECT name FROM provinces WHERE id = urs.scope_id)
                  WHEN 'SITE' THEN (SELECT name FROM sites WHERE id = urs.scope_id)
                  WHEN 'ENTREPOT' THEN (SELECT name FROM warehouses WHERE id = urs.scope_id)
                  WHEN 'DIRECTION' THEN (SELECT name FROM departments WHERE id = urs.scope_id)
                END AS scope_label
                SQL)
            ->selectRaw('(urs.valid_from <= CURRENT_DATE AND (urs.valid_to IS NULL OR urs.valid_to >= CURRENT_DATE)) AS current')
            ->get()->groupBy('user_id');

        $out = [];
        foreach ($ids as $id) {
            $u = $users->get($id);
            if ($u === null) {
                continue;
            }
            $out[] = [
                'id' => (int) $u->id,
                'organization' => ['id' => (int) $u->organization_id, 'code' => $u->organization_code],
                'department' => $u->department_id === null ? null : ['id' => (int) $u->department_id, 'code' => $u->department_code, 'name' => $u->department_name],
                'matricule' => $u->matricule, 'full_name' => $u->full_name, 'email' => $u->email, 'phone' => $u->phone,
                'preferred_locale' => $u->preferred_locale, 'status' => $u->status,
                'status_reason' => $u->status_reason, 'must_change_password' => (bool) $u->must_change_password,
                'last_login_at' => $u->last_login_at === null ? null : (string) $u->last_login_at,
                'created_at' => (string) $u->created_at,
                'roles' => $roles->get($id, collect())->map(fn ($r) => [
                    'id' => (int) $r->id, 'role' => ['code' => $r->role_code, 'name' => $r->role_name],
                    'scope_type' => $r->scope_type, 'scope_id' => $r->scope_id === null ? null : (int) $r->scope_id,
                    'scope_label' => $r->scope_label ?? ($r->scope_id === null ? null : '#'.$r->scope_id),
                    'valid_from' => $r->valid_from, 'valid_to' => $r->valid_to, 'current' => (bool) $r->current,
                    'editable' => $this->service->editable($admin, $r->scope_type, $r->scope_id === null ? null : (int) $r->scope_id, (int) $u->organization_id),
                ])->values()->all(),
            ];
        }

        return $out;
    }

    private function adminId(Request $request): int
    {
        return (int) $request->user()?->getAuthIdentifier();
    }
}
