<?php

namespace App\Modules\ItAssets\Services;

use App\Modules\Core\Support\Access;
use App\Modules\Core\Support\Notifier;
use Illuminate\Support\Facades\DB;

/**
 * Alertes de renouvellement du Parc informatique : licences et contrats
 * actifs qui arrivent à échéance (ou sont échus), garanties du matériel
 * qui se terminent, dans le délai sigls.it.expiry_alert_days. Les
 * détenteurs de it.manage de l'organisation sont prévenus une seule fois
 * par échéance (dedup_key).
 */
class ItExpiryAlerts
{
    public function __construct(
        private readonly Notifier $notifier,
        private readonly Access $access,
    ) {}

    /** @return int notifications créées */
    public function run(): int
    {
        $days = max(1, (int) config('sigls.it.expiry_alert_days', 60));
        $today = now()->toDateString();
        $horizon = now()->addDays($days)->toDateString();
        $roles = $this->access->rolesFor('it.manage');
        $count = 0;

        $orgs = DB::table('organization_modules')->where(['module_code' => 'INF', 'enabled' => true])->pluck('organization_id');
        foreach ($orgs as $orgId) {
            $orgId = (int) $orgId;
            $recipients = $this->notifier->usersWithRoles($orgId, $roles);
            if ($recipients === []) {
                continue;
            }
            $date = fn (string $d) => date('d/m/Y', (int) strtotime($d));
            $severity = fn (string $d) => $d < $today ? 'CRITIQUE' : 'ATTENTION';

            foreach (DB::table('software_licenses')->where(['organization_id' => $orgId, 'is_active' => true])
                ->whereNotNull('valid_to')->where('valid_to', '<=', $horizon)->get() as $l) {
                $count += $this->notifier->send($recipients, 'SYSTEME', 'it.license_expiring',
                    ['number' => $l->number, 'name' => $l->name, 'date' => $date($l->valid_to)],
                    "/it/licenses/{$l->id}", $severity($l->valid_to), "it.license.{$l->id}.{$l->valid_to}");
            }
            foreach (DB::table('it_contracts')->where(['organization_id' => $orgId, 'is_active' => true])
                ->where('end_date', '<=', $horizon)->get() as $c) {
                $count += $this->notifier->send($recipients, 'SYSTEME', 'it.contract_expiring',
                    ['number' => $c->number, 'name' => $c->title, 'date' => $date($c->end_date)],
                    "/it/contracts/{$c->id}", $severity($c->end_date), "it.contract.{$c->id}.{$c->end_date}");
            }
            foreach (DB::table('it_assets as i')->join('assets as a', 'a.id', '=', 'i.asset_id')
                ->where('i.organization_id', $orgId)->where('a.status', '<>', 'REFORME')
                ->whereBetween('a.warranty_end', [$today, $horizon])->get(['a.id', 'a.inventory_number', 'a.designation', 'a.warranty_end']) as $a) {
                $count += $this->notifier->send($recipients, 'MAINTENANCE', 'it.warranty_expiring',
                    ['number' => $a->inventory_number, 'name' => $a->designation, 'date' => $date($a->warranty_end)],
                    "/it/equipment/{$a->id}", 'INFO', "it.warranty.{$a->id}.{$a->warranty_end}");
            }
        }

        return $count;
    }
}
