<?php

namespace App\Modules\Core\Support;

use Illuminate\Support\Facades\DB;

/**
 * Variables de session PostgreSQL lues par current_app_user(),
 * current_org_ids() et le trigger d'audit (database/schema.sql).
 */
class DatabaseContext
{
    /** @return list<int> */
    public function organizationsOf(int $userId): array
    {
        $row = DB::selectOne('SELECT array_to_string(sigls.user_org_ids(?), \',\') AS ids', [$userId]);
        $ids = (string) $row->ids;

        return $ids === '' ? [] : array_map('intval', explode(',', $ids));
    }

    /** @param  list<int>  $organizationIds */
    public function apply(?int $userId, array $organizationIds, ?string $ip, ?string $requestId): void
    {
        // set_config(…, false) : valable pour la session, donc aussi hors
        // transaction. reset() remet tout à vide à la fin de la requête.
        DB::select(
            'SELECT set_config(\'app.user_id\', ?, false), set_config(\'app.org_ids\', ?, false),
                    set_config(\'app.ip\', ?, false), set_config(\'app.request_id\', ?, false)',
            [(string) ($userId ?? ''), implode(',', $organizationIds), (string) ($ip ?? ''), (string) ($requestId ?? '')],
        );
    }

    public function reset(): void
    {
        $this->apply(null, [], null, null);
    }
}
