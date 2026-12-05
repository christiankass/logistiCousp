<?php

namespace App\Modules\Core\Console;

use App\Modules\Core\Admin\InactiveAccountSuspender;
use Illuminate\Console\Command;

/**
 * RG-05 : suspend chaque nuit les comptes sans activité depuis 90 jours
 * (sigls.accounts.inactivity_days). Voir InactiveAccountSuspender.
 */
class SuspendInactiveAccounts extends Command
{
    protected $signature = 'sigls:accounts-suspend-inactive';

    protected $description = 'Suspend les comptes inactifs depuis 90 jours (RG-05) / Suspends accounts inactive for 90 days (RG-05)';

    public function handle(InactiveAccountSuspender $suspender): int
    {
        $count = count($suspender->run());
        $this->info(__('app.console.accounts_suspended', ['count' => $count, 'days' => (int) config('sigls.accounts.inactivity_days', 90)]));

        return self::SUCCESS;
    }
}
