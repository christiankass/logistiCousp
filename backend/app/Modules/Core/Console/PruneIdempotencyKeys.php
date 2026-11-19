<?php

namespace App\Modules\Core\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneIdempotencyKeys extends Command
{
    protected $signature = 'sigls:idempotency-prune';

    protected $description = 'Supprime les clés d\'idempotence expirées (plus de 7 jours) / Deletes expired idempotency keys';

    public function handle(): int
    {
        $count = DB::table('idempotency_keys')->where('expires_at', '<', now())->delete();
        $this->info(__('app.console.idempotency_pruned', ['count' => $count]));

        return self::SUCCESS;
    }
}
