<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Historique de démonstration pour les tableaux de bord (développement
 * uniquement) : deux demandes de l'INSP livrées puis clôturées le mois
 * dernier, l'une servie entièrement, l'autre à 80 %, pour que la
 * satisfaction et le délai de traitement aient des valeurs. Pas de
 * mouvement de stock : ce sont des demandes antérieures au stock de départ.
 * Ne crée rien en double.
 */
class ReportingDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        $insp = $organizations['INSP'];
        $requester = DB::table('users')->where('email', 'demandeur@sigls.local')->value('id');
        $logistician = DB::table('users')->where('email', 'logistique@sigls.local')->value('id');
        $department = DB::table('departments')->where(['organization_id' => $insp, 'code' => 'LNR'])->value('id');
        $site = DB::table('sites')->where(['organization_id' => $insp, 'code' => 'KIN-SIEGE'])->value('id');
        $warehouse = DB::table('warehouses')->where(['organization_id' => $insp, 'code' => 'WH-KIN'])->value('id');
        if ($requester === null || $logistician === null || $department === null || $warehouse === null
            || DB::table('logistics_requests')->where(['organization_id' => $insp, 'status' => 'CLOTUREE'])->exists()) {
            return;
        }

        foreach ([
            // [jours depuis la soumission, durée de traitement en jours, part reçue, articles]
            [40, 3, 1.0, ['CONS-SOL-HA' => 40, 'EPI-GANT-NIT-M' => 10]],
            [25, 6, 0.8, ['EPI-MASQ-FFP2' => 20, 'CONS-SOL-HA' => 30]],
        ] as [$ago, $days, $share, $items]) {
            $submitted = now()->subDays($ago);
            $delivered = $submitted->copy()->addDays($days);
            $closed = $delivered->copy()->addDay();
            $id = (int) DB::table('logistics_requests')->insertGetId([
                'organization_id' => $insp, 'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'DEM'])->n,
                'requester_id' => $requester, 'department_id' => $department, 'destination_site_id' => $site, 'preferred_warehouse_id' => $warehouse,
                'status' => 'CLOTUREE', 'justification' => 'Réassort mensuel du laboratoire / Monthly laboratory restock',
                'created_at' => $submitted, 'submitted_at' => $submitted, 'approved_at' => $submitted->copy()->addDay(), 'closed_at' => $closed,
            ]);
            foreach ($items as $code => $qty) {
                $product = DB::table('products')->where('code', $code)->value('id');
                if ($product === null) {
                    continue;
                }
                DB::table('request_items')->insert([
                    'request_id' => $id, 'product_id' => $product, 'qty_requested' => $qty, 'qty_approved' => $qty,
                    'qty_shipped' => $qty, 'qty_received' => round($qty * $share), 'source_warehouse_id' => $warehouse,
                ]);
            }
            foreach ([
                [null, 'SOUMISE', $submitted, $requester], ['SOUMISE', 'EN_VALIDATION', $submitted, $requester],
                ['EN_VALIDATION', 'APPROUVEE', $submitted->copy()->addDay(), $logistician],
                ['APPROUVEE', 'EN_PREPARATION', $submitted->copy()->addDay(), $logistician],
                ['EN_PREPARATION', 'EXPEDIEE', $delivered->copy()->subDay(), $logistician],
                ['EXPEDIEE', 'LIVREE', $delivered, $requester], ['LIVREE', 'CLOTUREE', $closed, $requester],
            ] as [$from, $to, $at, $by]) {
                DB::table('request_status_history')->insert(['request_id' => $id, 'from_status' => $from, 'to_status' => $to, 'changed_by' => $by, 'changed_at' => $at]);
            }
        }
    }
}
