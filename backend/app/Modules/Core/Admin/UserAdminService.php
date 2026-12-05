<?php

namespace App\Modules\Core\Admin;

use App\Modules\Core\Exceptions\ApiProblem;
use App\Modules\Core\Models\User;
use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\ScopeAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Administration des comptes (US-103) et des rôles × périmètres (US-104).
 *
 * - Un administrateur gère les comptes rattachés à ses organisations et
 *   n'attribue que des périmètres situés dans ces organisations. Seul un
 *   administrateur PLATEFORME attribue un rôle PLATEFORME.
 * - Un compte n'est jamais supprimé : il est suspendu ou désactivé, son
 *   historique reste (RG-05). Suspendre, désactiver ou changer le mot de
 *   passe révoque les jetons en cours.
 * - Un mot de passe fixé par l'administrateur (création ou réinitialisation)
 *   est provisoire : l'utilisateur doit le changer à sa connexion suivante.
 * - Tout changement de statut note sa date et son motif : une réactivation
 *   redonne au compte 90 jours avant la suspension pour inactivité (RG-05).
 * - Un administrateur ne peut ni se désactiver lui-même ni retirer ses
 *   propres rôles d'administrateur (on ne se coupe pas l'accès).
 * - Les modifications entrent au journal d'audit par les triggers des
 *   tables users et user_role_scopes (RG-03).
 */
class UserAdminService
{
    public const STATUSES = ['ACTIF', 'SUSPENDU', 'DESACTIVE'];

    public const SCOPE_TYPES = ['PLATEFORME', 'ORGANISATION', 'PROVINCE', 'SITE', 'ENTREPOT', 'DIRECTION'];

    /** @var array<int, list<int>> organisations gérées, par administrateur (le temps de la requête) */
    private array $orgCache = [];

    /** @var array<int, bool> */
    private array $platformCache = [];

    public function __construct(
        private readonly ScopeAccess $scope,
        private readonly Access $access,
    ) {}

    /**
     * Organisations dont l'administrateur gère les comptes (403 sinon).
     *
     * @return list<int>
     */
    public function orgs(int $adminId): array
    {
        $orgs = $this->orgCache[$adminId] ??= $this->scope->orgIds($adminId, 'user.manage', 'SOC');
        if ($orgs === []) {
            throw ApiProblem::forbidden();
        }

        return $orgs;
    }

    public function isPlatformAdmin(int $adminId): bool
    {
        return $this->platformCache[$adminId] ??= $this->scope->onPlatform($adminId, 'user.manage');
    }

    /** Compte géré par l'administrateur, sinon 404 (on ne révèle pas son existence). */
    public function managed(int $adminId, int $userId): object
    {
        $user = DB::table('users')->where('id', $userId)->first();
        if ($user === null || ! in_array((int) $user->organization_id, $this->orgs($adminId), true)) {
            throw new ApiProblem('INTROUVABLE', 404);
        }

        return $user;
    }

    /**
     * @param  array{organization_id:int, full_name:string, email:string, password:string, matricule?:?string, phone?:?string, department_id?:?int, preferred_locale?:string, roles?:list<array<string, mixed>>}  $input
     */
    public function create(int $adminId, array $input): int
    {
        $orgId = (int) $input['organization_id'];
        if (! in_array($orgId, $this->orgs($adminId), true)) {
            throw ApiProblem::forbidden();
        }

        return DB::transaction(function () use ($adminId, $input, $orgId) {
            $this->checkEmail($input['email'], null);
            $this->checkDepartment($input['department_id'] ?? null, $orgId);
            $id = (int) DB::table('users')->insertGetId([
                'organization_id' => $orgId,
                'department_id' => $input['department_id'] ?? null,
                'matricule' => $this->clean($input['matricule'] ?? null),
                'full_name' => trim($input['full_name']),
                'email' => mb_strtolower(trim($input['email'])),
                'phone' => $this->clean($input['phone'] ?? null),
                'preferred_locale' => $input['preferred_locale'] ?? config('sigls.default_locale'),
                'password_hash' => Hash::make($input['password']),
                'password_changed_at' => now(),
                'must_change_password' => true,
                'status' => 'ACTIF',
            ]);
            foreach ($input['roles'] ?? [] as $i => $role) {
                $this->grant($adminId, $id, $role, "roles.{$i}");
            }

            return $id;
        });
    }

    /**
     * @param  array{full_name?:string, email?:string, matricule?:?string, phone?:?string, department_id?:?int, preferred_locale?:string, status?:string, password?:string}  $input
     */
    public function update(int $adminId, int $userId, array $input): void
    {
        $user = $this->managed($adminId, $userId);

        DB::transaction(function () use ($adminId, $user, $input) {
            $row = [];
            foreach (['full_name', 'preferred_locale'] as $field) {
                if (array_key_exists($field, $input)) {
                    $row[$field] = trim((string) $input[$field]);
                }
            }
            foreach (['matricule', 'phone'] as $field) {
                if (array_key_exists($field, $input)) {
                    $row[$field] = $this->clean($input[$field]);
                }
            }
            if (array_key_exists('email', $input)) {
                $this->checkEmail((string) $input['email'], (int) $user->id);
                $row['email'] = mb_strtolower(trim((string) $input['email']));
            }
            if (array_key_exists('department_id', $input)) {
                $this->checkDepartment($input['department_id'], (int) $user->organization_id);
                $row['department_id'] = $input['department_id'];
            }
            $revoke = false;
            if (array_key_exists('status', $input) && $input['status'] !== $user->status) {
                if ((int) $user->id === $adminId) {
                    throw $this->rule('status', 'ACTION_SUR_SOI');
                }
                $row['status'] = $input['status'];
                $row['status_changed_at'] = now();
                $row['status_reason'] = $input['status'] === 'ACTIF' ? null : 'ADMINISTRATEUR';
                $revoke = $input['status'] !== 'ACTIF';
            }
            if (isset($input['password'])) {
                $row['password_hash'] = Hash::make($input['password']);
                $row['password_changed_at'] = now();
                // Mot de passe provisoire, sauf si l'administrateur change le sien.
                $row['must_change_password'] = (int) $user->id !== $adminId;
                $revoke = $revoke || (int) $user->id !== $adminId;
            }
            if ($row !== []) {
                DB::table('users')->where('id', $user->id)->update($row);
            }
            if ($revoke) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->delete();
            }
        });
    }

    /**
     * Attribue un rôle sur un périmètre (RG-01, US-104).
     *
     * @param  array<string, mixed>  $input  role, scope_type, scope_id, valid_from, valid_to
     */
    public function grant(int $adminId, int $userId, array $input, string $field = ''): int
    {
        $user = DB::table('users')->where('id', $userId)->first(['id', 'organization_id']);
        if ($user === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        $prefix = $field === '' ? '' : "{$field}.";
        $roleId = DB::table('roles')->where('code', (string) ($input['role'] ?? ''))->value('id');
        if ($roleId === null) {
            throw $this->rule("{$prefix}role", 'ROLE_INCONNU');
        }
        $type = (string) $input['scope_type'];
        $scopeId = $type === 'PLATEFORME' ? null : (isset($input['scope_id']) ? (int) $input['scope_id'] : null);
        if ($type !== 'PLATEFORME' && $scopeId === null) {
            throw $this->rule("{$prefix}scope_id", 'PERIMETRE_REQUIS');
        }
        $this->checkGrantable($adminId, $type, $scopeId, (int) $user->organization_id, "{$prefix}scope_id");

        $from = $input['valid_from'] ?? null;
        $to = $input['valid_to'] ?? null;
        if ($from !== null && $to !== null && $to < $from) {
            throw $this->rule("{$prefix}valid_to", 'DATES_INVALIDES');
        }
        $exists = DB::table('user_role_scopes')->where(['user_id' => $userId, 'role_id' => $roleId, 'scope_type' => $type])
            ->where(fn ($q) => $scopeId === null ? $q->whereNull('scope_id') : $q->where('scope_id', $scopeId))->exists();
        if ($exists) {
            throw $this->rule("{$prefix}role", 'ROLE_DEJA_ATTRIBUE');
        }

        $row = [
            'user_id' => $userId, 'role_id' => (int) $roleId, 'scope_type' => $type, 'scope_id' => $scopeId,
            'valid_to' => $to, 'granted_by' => $adminId,
        ];
        if ($from !== null) {
            $row['valid_from'] = $from; // sinon CURRENT_DATE (valeur par défaut)
        }

        return (int) DB::table('user_role_scopes')->insertGetId($row);
    }

    /** Retire un rôle × périmètre ; la trace reste au journal d'audit. */
    public function revoke(int $adminId, int $userId, int $roleScopeId): void
    {
        $this->managed($adminId, $userId);
        $row = DB::table('user_role_scopes as urs')->join('roles as r', 'r.id', '=', 'urs.role_id')
            ->join('users as u', 'u.id', '=', 'urs.user_id')
            ->where('urs.id', $roleScopeId)->where('urs.user_id', $userId)
            ->first(['urs.id', 'urs.scope_type', 'urs.scope_id', 'r.code', 'u.organization_id']);
        if ($row === null) {
            throw new ApiProblem('INTROUVABLE', 404);
        }
        if (! $this->editable($adminId, $row->scope_type, $row->scope_id === null ? null : (int) $row->scope_id, (int) $row->organization_id)) {
            throw ApiProblem::forbidden();
        }
        if ($userId === $adminId && in_array($row->code, $this->access->rolesFor('user.manage'), true)) {
            throw $this->rule('role', 'ACTION_SUR_SOI');
        }
        DB::table('user_role_scopes')->where('id', $roleScopeId)->delete();
    }

    /** L'administrateur peut-il attribuer ou retirer ce périmètre ? */
    public function editable(int $adminId, string $type, ?int $scopeId, int $userOrgId): bool
    {
        if ($type === 'PLATEFORME') {
            return $this->isPlatformAdmin($adminId);
        }
        $org = $this->scopeOrganization($type, $scopeId, $userOrgId);

        return $org !== null && in_array($org, $this->orgs($adminId), true);
    }

    /** Organisation d'un périmètre (un périmètre PROVINCE vaut dans l'organisation du compte). */
    public function scopeOrganization(string $type, ?int $scopeId, int $userOrgId): ?int
    {
        $org = match ($type) {
            'ORGANISATION' => DB::table('organizations')->where('id', $scopeId)->value('id'),
            'PROVINCE' => DB::table('provinces')->where('id', $scopeId)->exists() ? $userOrgId : null,
            'SITE' => DB::table('sites')->where('id', $scopeId)->value('organization_id'),
            'ENTREPOT' => DB::table('warehouses')->where('id', $scopeId)->value('organization_id'),
            'DIRECTION' => DB::table('departments')->where('id', $scopeId)->value('organization_id'),
            default => null,
        };

        return $org === null ? null : (int) $org;
    }

    private function checkGrantable(int $adminId, string $type, ?int $scopeId, int $userOrgId, string $field): void
    {
        if ($type === 'PLATEFORME') {
            if (! $this->isPlatformAdmin($adminId)) {
                throw $this->rule($field, 'PLATEFORME_RESERVEE');
            }

            return;
        }
        $org = $this->scopeOrganization($type, $scopeId, $userOrgId);
        if ($org === null) {
            throw $this->rule($field, 'PERIMETRE_INCONNU');
        }
        if (! in_array($org, $this->orgs($adminId), true)) {
            throw $this->rule($field, 'PERIMETRE_HORS_ORGANISATION');
        }
    }

    private function checkEmail(string $email, ?int $exceptId): void
    {
        $taken = DB::table('users')->where('email', mb_strtolower(trim($email)))
            ->when($exceptId !== null, fn ($q) => $q->where('id', '<>', $exceptId))->exists();
        if ($taken) {
            throw $this->rule('email', 'EMAIL_UTILISE');
        }
    }

    private function checkDepartment(mixed $departmentId, int $orgId): void
    {
        if ($departmentId === null) {
            return;
        }
        $org = DB::table('departments')->where('id', (int) $departmentId)->value('organization_id');
        if ($org === null || (int) $org !== $orgId) {
            throw $this->rule('department_id', 'DIRECTION_INCONNUE');
        }
    }

    private function clean(mixed $value): ?string
    {
        $value = $value === null ? '' : trim((string) $value);

        return $value === '' ? null : $value;
    }

    /** @param  array<string, string>  $params */
    private function rule(string $field, string $code, array $params = []): ApiProblem
    {
        return new ApiProblem('REGLE_METIER', 422, [], [[
            'field' => $field, 'code' => $code, 'message' => __("app.users.{$code}", $params),
        ]]);
    }
}
