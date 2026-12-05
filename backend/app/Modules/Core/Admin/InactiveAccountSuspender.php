<?php

namespace App\Modules\Core\Admin;

use App\Modules\Core\Models\User;
use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Notifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Suspension automatique des comptes inactifs (RG-05, US-103).
 *
 * Un compte ACTIF dont la dernière activité date de plus de
 * sigls.accounts.inactivity_days jours (90 par défaut) passe SUSPENDU avec
 * le motif INACTIVITE. La dernière activité est la plus récente de : la
 * création du compte, la dernière connexion, le dernier changement de
 * statut (une réactivation par un administrateur redonne donc 90 jours).
 *
 * Pour chaque compte suspendu : jetons révoqués, ligne SUSPENSION_AUTO au
 * journal d'audit (en plus de la ligne UPDATE du trigger), notification
 * des administrateurs de son organisation. L'historique n'est jamais
 * supprimé.
 *
 * Garde-fou : on ne suspend pas le dernier administrateur PLATEFORME
 * actif, sans quoi plus personne ne pourrait réactiver les comptes.
 */
class InactiveAccountSuspender
{
    public const REASON = 'INACTIVITE';

    public function __construct(
        private readonly Access $access,
        private readonly Notifier $notifier,
    ) {}

    /**
     * @return list<int> comptes suspendus
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $days = max(1, (int) config('sigls.accounts.inactivity_days', 90));
        $limit = $now->subDays($days);
        $activity = 'GREATEST(u.created_at, u.last_login_at, u.status_changed_at)';

        $candidates = DB::table('users as u')->where('u.status', 'ACTIF')
            ->whereRaw("{$activity} < ?", [$limit])
            ->orderByRaw("{$activity} DESC")
            ->selectRaw("u.id, u.organization_id, u.full_name, u.email, {$activity} AS last_activity_at")
            ->get();
        if ($candidates->isEmpty()) {
            return [];
        }

        $keep = $this->lastPlatformAdmin($candidates->pluck('id')->map(fn ($id) => (int) $id)->all());

        $suspended = [];
        foreach ($candidates as $user) {
            if ((int) $user->id === $keep) {
                Log::warning('RG-05 : dernier administrateur de la plateforme inactif, non suspendu.', ['user_id' => $keep]);

                continue;
            }
            DB::transaction(function () use ($user, $now, $days) {
                $updated = DB::table('users')->where('id', $user->id)->where('status', 'ACTIF')->update([
                    'status' => 'SUSPENDU', 'status_reason' => self::REASON, 'status_changed_at' => $now,
                ]);
                if ($updated === 0) {
                    return; // réactivé ou modifié entre-temps
                }
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', User::class)->where('tokenable_id', $user->id)->delete();
                DB::table('audit_logs')->insert([
                    'organization_id' => $user->organization_id, 'user_id' => null,
                    'action' => 'SUSPENSION_AUTO', 'entity' => 'users', 'entity_id' => $user->id,
                    'old_values' => json_encode(['status' => 'ACTIF']),
                    'new_values' => json_encode([
                        'status' => 'SUSPENDU', 'status_reason' => self::REASON,
                        'last_activity_at' => CarbonImmutable::parse((string) $user->last_activity_at)->toIso8601ZuluString(),
                        'inactivity_days' => $days,
                    ]),
                ]);
                $admins = $this->notifier->usersWithRoles((int) $user->organization_id, $this->access->rolesFor('user.manage'));
                $this->notifier->send($admins, 'SYSTEME', 'account.suspended_inactive',
                    ['name' => $user->full_name, 'email' => $user->email, 'days' => $days],
                    '/admin/users', 'ATTENTION',
                    "account-suspended-inactive:{$user->id}:{$now->toDateString()}");
            });
            $suspended[] = (int) $user->id;
        }

        return $suspended;
    }

    /**
     * Si tous les administrateurs PLATEFORME actifs sont à suspendre, renvoie
     * le plus récemment actif (à garder), sinon null.
     *
     * @param  list<int>  $candidateIds  triés du plus récemment actif au moins récent
     */
    private function lastPlatformAdmin(array $candidateIds): ?int
    {
        $roles = $this->access->rolesFor('user.manage');
        $platformAdmins = DB::table('user_role_scopes as urs')->join('roles as r', 'r.id', '=', 'urs.role_id')
            ->join('users as u', 'u.id', '=', 'urs.user_id')
            ->where('u.status', 'ACTIF')->where('urs.scope_type', 'PLATEFORME')->whereIn('r.code', $roles)
            ->where('urs.valid_from', '<=', DB::raw('CURRENT_DATE'))
            ->where(fn ($q) => $q->whereNull('urs.valid_to')->orWhere('urs.valid_to', '>=', DB::raw('CURRENT_DATE')))
            ->distinct()->pluck('u.id')->map(fn ($id) => (int) $id)->all();
        if ($platformAdmins === [] || array_diff($platformAdmins, $candidateIds) !== []) {
            return null;
        }
        foreach ($candidateIds as $id) {
            if (in_array($id, $platformAdmins, true)) {
                return $id;
            }
        }

        return null;
    }
}
