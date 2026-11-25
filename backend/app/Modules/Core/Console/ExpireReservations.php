<?php

namespace App\Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * RG-22 : une réservation non prélevée expire après son délai et libère le
 * stock (sigls.expire_reservations). Le job n'a pas d'utilisateur : il
 * reçoit le périmètre de toutes les organisations pour la durée de
 * l'opération (RLS), puis le contexte est remis à vide.
 */
class ExpireReservations extends Command
{
    protected $signature = 'sigls:reservations-expire';

    protected $description = 'Expire les réservations non prélevées et libère le stock / Expires unpicked reservations and releases stock';

    public function handle(): int
    {
        $count = DB::transaction(function () {
            DB::select("SELECT set_config('app.org_ids', (SELECT coalesce(string_agg(id::text, ','), '') FROM sigls.organizations), true)");

            return (int) DB::selectOne('SELECT sigls.expire_reservations() AS n')->n;
        });
        $this->info(__('app.console.reservations_expired', ['count' => $count]));

        return self::SUCCESS;
    }
}
