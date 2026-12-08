<?php

namespace App\Modules\Core\Console;

use App\Modules\ItAssets\Services\ItExpiryAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Parc informatique : prévient chaque matin les responsables des licences,
 * contrats et garanties à renouveler. Comme sigls:maintenance-due, le job
 * reçoit le périmètre de toutes les organisations le temps de l'opération (RLS).
 */
class SendItExpiryAlerts extends Command
{
    protected $signature = 'sigls:it-expiry-alerts';

    protected $description = 'Prévient des licences, contrats et garanties informatiques à renouveler / Warns about IT licences, contracts and warranties to renew';

    public function handle(ItExpiryAlerts $alerts): int
    {
        $count = DB::transaction(function () use ($alerts) {
            DB::select("SELECT set_config('app.org_ids', (SELECT coalesce(string_agg(id::text, ','), '') FROM sigls.organizations), true)");

            return $alerts->run();
        });
        $this->info(__('app.console.it_expiry_alerts', ['count' => $count]));

        return self::SUCCESS;
    }
}
