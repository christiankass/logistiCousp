<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Support\Cursor;
use App\Modules\Core\Support\ScopeAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Consultation du journal d'audit append-only (RG-03). Réservé à la
 * capacité audit.read, limité aux organisations couvertes : lignes de ces
 * organisations, et lignes sans organisation (étapes de circuit, comptes)
 * écrites par un de leurs utilisateurs.
 */
class AuditLogController
{
    public const ACTIONS = ['INSERT', 'UPDATE', 'DELETE', 'EXPORT', 'SUSPENSION_AUTO'];

    /** Colonnes techniques qui ne constituent pas un changement métier. */
    private const IGNORED = ['updated_at', 'version'];

    /** Colonnes sensibles jamais renvoyées. */
    private const HIDDEN = ['password_hash', 'totp_secret', 'remember_token'];

    public function __construct(private readonly ScopeAccess $access) {}

    /** GET /audit-logs?entity=&entity_id=&user_id=&action=&from=&to=&cursor=&limit= */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entity' => ['nullable', 'string', 'max:60'],
            'entity_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'action' => ['nullable', Rule::in(self::ACTIONS)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
            'cursor' => ['nullable', 'string', 'max:200'],
        ]);
        $orgs = $this->orgs($request);
        $limit = (int) ($data['limit'] ?? 50);
        $before = Cursor::decode($data['cursor'] ?? null);

        $query = $this->scoped($orgs)->leftJoin('users as u', 'u.id', '=', 'al.user_id')->leftJoin('organizations as o', 'o.id', '=', 'al.organization_id');
        foreach (['entity' => 'al.entity', 'entity_id' => 'al.entity_id', 'user_id' => 'al.user_id', 'action' => 'al.action'] as $key => $column) {
            if (isset($data[$key])) {
                $query->where($column, $data[$key]);
            }
        }
        if (isset($data['from'])) {
            $query->where('al.created_at', '>=', $data['from']);
        }
        if (isset($data['to'])) {
            $query->where('al.created_at', '<', CarbonImmutable::parse($data['to'])->addDay()->startOfDay());
        }
        if ($before > 0) {
            $query->where('al.id', '<', $before);
        }
        $rows = $query->orderByDesc('al.id')->limit($limit + 1)
            ->get(['al.id', 'al.action', 'al.entity', 'al.entity_id', 'al.old_values', 'al.new_values', 'al.ip_address', 'al.request_id', 'al.created_at',
                'al.user_id', 'u.full_name as user_name', 'o.code as organization_code']);
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);

        return response()->json([
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id, 'action' => $r->action, 'entity' => $r->entity, 'entity_id' => $r->entity_id === null ? null : (int) $r->entity_id,
                'organization_code' => $r->organization_code,
                'user' => $r->user_id === null ? null : ['id' => (int) $r->user_id, 'full_name' => $r->user_name],
                'ip_address' => $r->ip_address, 'request_id' => $r->request_id, 'created_at' => $r->created_at,
                'changes' => $this->changes($r->action, $this->decode($r->old_values), $this->decode($r->new_values)),
            ])->values(),
            'next_cursor' => $more ? Cursor::encode((int) $rows->last()->id) : null,
        ]);
    }

    /** GET /audit-logs/options : entités présentes et utilisateurs auteurs, pour les filtres. */
    public function options(Request $request): JsonResponse
    {
        $orgs = $this->orgs($request);
        $entities = $this->scoped($orgs)->distinct()->orderBy('al.entity')->pluck('al.entity');
        $users = DB::table('users')->whereIn('organization_id', $orgs)->orderBy('full_name')->get(['id', 'full_name']);

        return response()->json(['data' => [
            'entities' => $entities->values(),
            'actions' => self::ACTIONS,
            'users' => $users->map(fn ($u) => ['id' => (int) $u->id, 'full_name' => $u->full_name])->values(),
        ]]);
    }

    /**
     * Champs modifiés : pour une mise à jour, seulement ceux qui changent ;
     * pour une création ou une suppression, toutes les valeurs non nulles.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @return list<array{field:string, old:mixed, new:mixed}>
     */
    private function changes(string $action, ?array $old, ?array $new): array
    {
        $fields = array_unique([...array_keys($old ?? []), ...array_keys($new ?? [])]);
        $out = [];
        foreach ($fields as $field) {
            if (in_array($field, self::IGNORED, true) || $field === 'id') {
                continue;
            }
            $hidden = in_array($field, self::HIDDEN, true);
            $before = $old[$field] ?? null;
            $after = $new[$field] ?? null;
            if ($action === 'UPDATE' && $before === $after) {
                continue;
            }
            if ($action !== 'UPDATE' && ($before ?? $after) === null) {
                continue;
            }
            $out[] = ['field' => (string) $field, 'old' => $hidden && $before !== null ? '••••' : $before, 'new' => $hidden && $after !== null ? '••••' : $after];
        }

        return $out;
    }

    /** @return array<string, mixed>|null */
    private function decode(?string $json): ?array
    {
        if ($json === null) {
            return null;
        }
        $value = json_decode($json, true);

        return is_array($value) ? $value : null;
    }

    /** @param  list<int>  $orgs */
    private function scoped(array $orgs): Builder
    {
        return DB::table('audit_logs as al')->where(fn ($w) => $w->whereIn('al.organization_id', $orgs)
            ->orWhere(fn ($o) => $o->whereNull('al.organization_id')
                ->whereIn('al.user_id', DB::table('users')->whereIn('organization_id', $orgs)->select('id'))));
    }

    /** @return list<int> */
    private function orgs(Request $request): array
    {
        $orgs = $this->access->orgIds((int) $request->user()?->getAuthIdentifier(), 'audit.read', 'SOC');
        if ($orgs === []) {
            throw ApiProblem::forbidden();
        }

        return $orgs;
    }
}
