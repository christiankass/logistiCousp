<?php

namespace App\Modules\Core\Support;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Profil renvoyé par /auth/login et /me. Les libellés (rôles, modules)
 * sont rendus dans la langue de la requête.
 */
class UserProfile
{
    public function __construct(private readonly Access $access) {}

    /** @return array<string, mixed> */
    public function of(User $user): array
    {
        $locale = app()->getLocale();
        $organization = DB::table('organizations')->where('id', $user->organization_id)->first(['id', 'code', 'name']);

        $roles = DB::table('user_role_scopes as s')
            ->join('roles as r', 'r.id', '=', 's.role_id')
            ->where('s.user_id', $user->id)
            ->where('s.valid_from', '<=', DB::raw('CURRENT_DATE'))
            ->where(fn ($q) => $q->whereNull('s.valid_to')->orWhere('s.valid_to', '>=', DB::raw('CURRENT_DATE')))
            ->orderBy('r.code')
            ->select('r.code', 's.scope_type', 's.scope_id')
            ->selectRaw('sigls.label(r.name, ?) AS name', [$locale])
            ->get()
            ->map(fn ($r) => [
                'code' => $r->code, 'name' => $r->name,
                'scope_type' => $r->scope_type, 'scope_id' => $r->scope_id === null ? null : (int) $r->scope_id,
            ])->all();

        $modules = DB::table('organization_modules as om')
            ->join('modules as m', 'm.code', '=', 'om.module_code')
            ->where('om.organization_id', $user->organization_id)
            ->where('om.enabled', true)
            ->orderBy('m.code')
            ->select('m.code')
            ->selectRaw('sigls.label(m.name, ?) AS name', [$locale])
            ->get()
            ->map(fn ($m) => ['code' => $m->code, 'name' => $m->name])
            ->all();

        return [
            'id' => $user->id,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'preferred_locale' => $user->preferredLocale(),
            // Mot de passe à changer avant toute autre action (1re connexion, réinitialisation).
            'must_change_password' => (bool) $user->must_change_password,
            'organization' => $organization === null ? null : [
                'id' => (int) $organization->id, 'code' => $organization->code, 'name' => $organization->name,
            ],
            'roles' => $roles,
            'modules' => $modules,
            'capabilities' => $this->access->capabilitiesOf($user->id),
        ];
    }
}
