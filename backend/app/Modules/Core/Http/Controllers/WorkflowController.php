<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\ScopeAccess;
use App\Modules\Core\Workflow\WorkflowAdminService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Administration des circuits de validation (RG-04), capacité workflow.manage. */
class WorkflowController
{
    public function __construct(
        private readonly ScopeAccess $access,
        private readonly WorkflowAdminService $service,
    ) {}

    /** GET /admin/workflows?organization_id=&document_type= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['nullable', 'integer'],
            'document_type' => ['nullable', Rule::in(WorkflowAdminService::DOCUMENT_TYPES)],
        ]);
        $orgs = $this->orgs($request);
        $definitions = DB::table('workflow_definitions as wf')->join('organizations as o', 'o.id', '=', 'wf.organization_id')
            ->whereIn('wf.organization_id', isset($data['organization_id']) ? array_intersect($orgs, [(int) $data['organization_id']]) : $orgs)
            ->when(isset($data['document_type']), fn ($q) => $q->where('wf.document_type', $data['document_type']))
            ->orderBy('o.code')->orderBy('wf.document_type')->orderByDesc('wf.is_active')->orderBy('wf.is_emergency')->orderBy('wf.min_amount')
            ->get(['wf.*', 'o.code as organization_code']);
        $steps = DB::table('workflow_steps as st')->join('roles as r', 'r.id', '=', 'st.approver_role_id')
            ->whereIn('st.workflow_id', $definitions->pluck('id'))->orderBy('st.step_order')
            ->get(['st.*', 'r.code as role_code'])->groupBy('workflow_id');

        return response()->json(['data' => $definitions->map(fn ($d) => $this->present($d, $steps->get($d->id, collect())))->values()]);
    }

    /** GET /admin/workflows/options */
    public function options(Request $request): JsonResponse
    {
        $orgs = $this->orgs($request);

        return response()->json(['data' => [
            'organizations' => DB::table('organizations')->whereIn('id', $orgs)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn ($o) => ['id' => (int) $o->id, 'code' => $o->code, 'name' => $o->name])->values(),
            'document_types' => WorkflowAdminService::DOCUMENT_TYPES,
            'scopes' => WorkflowAdminService::SCOPES,
            'roles' => DB::table('roles')->orderBy('code')->pluck('code')->values(),
        ]]);
    }

    /** POST /admin/workflows */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'organization_id' => ['required', 'integer'],
            'document_type' => ['required', Rule::in(WorkflowAdminService::DOCUMENT_TYPES)],
            'is_emergency' => ['sometimes', 'boolean'],
            ...$this->rules(true),
        ]);
        if (! in_array((int) $data['organization_id'], $this->orgs($request), true)) {
            throw ApiProblem::forbidden();
        }
        $id = $this->service->create($data);

        return $this->show($id, 201);
    }

    /** PATCH /admin/workflows/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->rules(false));
        $org = DB::table('workflow_definitions')->where('id', $id)->value('organization_id');
        if ($org === null || ! in_array((int) $org, $this->orgs($request), true)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $this->service->update($id, $data);

        return $this->show($id);
    }

    /** @return array<string, list<mixed>> */
    private function rules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:3', 'max:200'],
            'min_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'max_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:99999999999999'],
            'is_active' => ['sometimes', 'boolean'],
            'steps' => [$required, 'array', 'min:1', 'max:10'],
            'steps.*.id' => ['sometimes', 'nullable', 'integer'],
            'steps.*.name' => ['required', 'string', 'min:2', 'max:100'],
            'steps.*.approver_role' => ['required', 'string', 'max:30'],
            'steps.*.scope_resolution' => ['required', Rule::in(WorkflowAdminService::SCOPES)],
            'steps.*.sla_hours' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:720'],
        ];
    }

    private function show(int $id, int $status = 200): JsonResponse
    {
        $definition = DB::table('workflow_definitions as wf')->join('organizations as o', 'o.id', '=', 'wf.organization_id')
            ->where('wf.id', $id)->first(['wf.*', 'o.code as organization_code']);
        $steps = DB::table('workflow_steps as st')->join('roles as r', 'r.id', '=', 'st.approver_role_id')
            ->where('st.workflow_id', $id)->orderBy('st.step_order')->get(['st.*', 'r.code as role_code']);

        return response()->json(['data' => $this->present($definition, $steps)], $status);
    }

    /**
     * @param  iterable<object>  $steps
     * @return array<string, mixed>
     */
    private function present(object $d, iterable $steps): array
    {
        $out = [];
        foreach ($steps as $s) {
            $out[] = [
                'id' => (int) $s->id, 'step_order' => (int) $s->step_order, 'name' => $s->name, 'approver_role' => $s->role_code,
                'scope_resolution' => $s->scope_resolution, 'sla_hours' => $s->sla_hours === null ? null : (int) $s->sla_hours,
                'in_use' => $this->service->stepInUse((int) $s->id),
            ];
        }

        return [
            'id' => (int) $d->id, 'organization' => ['id' => (int) $d->organization_id, 'code' => $d->organization_code],
            'document_type' => $d->document_type, 'name' => $d->name, 'min_amount' => (float) $d->min_amount,
            'max_amount' => $d->max_amount === null ? null : (float) $d->max_amount,
            'is_emergency' => (bool) $d->is_emergency, 'is_active' => (bool) $d->is_active, 'steps' => $out,
        ];
    }

    /** @return list<int> */
    private function orgs(Request $request): array
    {
        $orgs = $this->access->orgIds((int) $request->user()?->getAuthIdentifier(), 'workflow.manage', 'SOC');
        if ($orgs === []) {
            throw ApiProblem::forbidden();
        }

        return $orgs;
    }
}
