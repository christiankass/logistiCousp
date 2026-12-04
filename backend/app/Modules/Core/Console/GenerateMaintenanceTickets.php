<?php

namespace App\Modules\Core\Console;

use App\Modules\Maintenance\Services\MaintenanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Maintenance préventive (docs/05-algorithmes.md, jobs planifiés) : crée
 * chaque jour les tickets des plans dont la date ou le kilométrage est
 * atteint. Comme sigls:reservations-expire, le job reçoit le périmètre de
 * toutes les organisations pour la durée de l'opération (RLS).
 */
class GenerateMaintenanceTickets extends Command
{
    protected $signature = 'sigls:maintenance-due';

    protected $description = 'Crée les tickets de maintenance préventive échus / Creates due preventive maintenance tickets';

    public function handle(MaintenanceService $service): int
    {
        $count = DB::transaction(function () use ($service) {
            DB::select("SELECT set_config('app.org_ids', (SELECT coalesce(string_agg(id::text, ','), '') FROM sigls.organizations), true)");

            return count($service->generateDue(null));
        });
        $this->info(__('app.console.maintenance_generated', ['count' => $count]));

        return self::SUCCESS;
    }
}
