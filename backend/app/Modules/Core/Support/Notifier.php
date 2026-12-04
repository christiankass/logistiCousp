<?php

namespace App\Modules\Core\Support;

use Illuminate\Support\Facades\DB;

/**
 * Notifications in-app (table notifications). Le titre et le corps sont
 * rendus à l'envoi dans la langue préférée de chaque destinataire, à partir
 * de lang/{fr,en}/notifications.php ; template_key et params restent
 * stockés pour un nouveau rendu. dedup_key évite de répéter la même alerte
 * au même utilisateur.
 */
class Notifier
{
    public const CATEGORIES = ['VALIDATION', 'ALERTE_STOCK', 'PEREMPTION', 'MAINTENANCE', 'MISSION', 'URGENCE', 'SYSTEME'];

    /**
     * @param  iterable<int>  $userIds
     * @param  array<string, string|int|float>  $params
     * @return int notifications créées
     */
    public function send(iterable $userIds, string $category, string $templateKey, array $params = [], ?string $link = null, string $severity = 'INFO', ?string $dedupKey = null): int
    {
        $count = 0;
        foreach (array_unique(array_map('intval', is_array($userIds) ? $userIds : iterator_to_array($userIds))) as $userId) {
            $locale = DB::table('users')->where('id', $userId)->value('preferred_locale') ?? config('app.locale');
            $count += DB::table('notifications')->insertOrIgnore([
                'user_id' => $userId,
                'category' => $category,
                'severity' => $severity,
                'template_key' => $templateKey,
                'params' => json_encode($params),
                'title' => mb_substr(__("notifications.{$templateKey}.title", $params, $locale), 0, 200),
                'body' => __("notifications.{$templateKey}.body", $params, $locale),
                'link' => $link,
                'dedup_key' => $dedupKey,
            ]);
        }

        return $count;
    }

    /**
     * Utilisateurs actifs qui détiennent un des rôles sur l'organisation
     * (rôle ORGANISATION ou PLATEFORME, ou tout périmètre de l'organisation).
     *
     * @param  list<string>  $roles
     * @return list<int>
     */
    public function usersWithRoles(int $orgId, array $roles): array
    {
        return DB::table('users as u')->join('user_role_scopes as urs', 'urs.user_id', '=', 'u.id')->join('roles as r', 'r.id', '=', 'urs.role_id')
            ->where('u.status', 'ACTIF')->whereIn('r.code', $roles)
            ->where(fn ($w) => $w->where('urs.scope_type', 'PLATEFORME')
                ->orWhere(fn ($o) => $o->where('urs.scope_type', 'ORGANISATION')->where('urs.scope_id', $orgId))
                ->orWhere(fn ($o) => $o->whereNotIn('urs.scope_type', ['PLATEFORME', 'ORGANISATION'])->where('u.organization_id', $orgId)))
            ->distinct()->orderBy('u.id')->pluck('u.id')->map(fn ($id) => (int) $id)->all();
    }
}
