<?php

namespace Database\Seeders;

use App\Modules\Requests\Services\RequestService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Urgences de démonstration (développement uniquement) : module URG au
 * COUSP, stock de départ à l'entrepôt du COUSP, une opération choléra
 * active à Kinshasa avec ses besoins, deux agents déployés, une demande
 * d'urgence à approuver par le coordonnateur, une demande d'urgence
 * approuvée et expédiée par fret (en transit), et une demande ordinaire
 * approuvée dont la réservation peut être préemptée (RG-50).
 * Ne crée rien en double.
 *
 * Comptes (même mot de passe que admin@sigls.local) :
 * - coordonnateur@sigls.local     Coordonnateur COUSP
 * - logistique.cousp@sigls.local  Responsable logistique, COUSP
 * - terrain@sigls.local           Demandeur, cellule des opérations (COUSP)
 */
class EmergencyDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        $cousp = $organizations['COUSP'];
        DB::table('organization_modules')->insertOrIgnore(['organization_id' => $cousp, 'module_code' => 'URG']);
        $role = fn (string $code) => (int) DB::table('roles')->where('code', $code)->value('id');
        $warehouse = (int) DB::table('warehouses')->where(['organization_id' => $cousp, 'code' => 'WH-KIN'])->value('id');
        $site = (int) DB::table('sites')->where(['organization_id' => $cousp, 'code' => 'KIN-SIEGE'])->value('id');
        $ops = (int) DB::table('departments')->where(['organization_id' => $cousp, 'code' => 'OPS'])->value('id');
        if ($warehouse === 0 || $ops === 0) {
            return;
        }

        $users = [
            'coordonnateur@sigls.local' => ['Dr Aimée Coordonnatrice', 'COORD_COUSP', 'ORGANISATION', $cousp],
            'logistique.cousp@sigls.local' => ['Serge Logisticien COUSP', 'RESP_LOG', 'ORGANISATION', $cousp],
            'terrain@sigls.local' => ['Joël Agent de terrain', 'DEMANDEUR', 'DIRECTION', $ops],
        ];
        $ids = [];
        foreach ($users as $email => [$name, $roleCode, $scopeType, $scopeId]) {
            $ids[$email] = (int) (DB::table('users')->where('email', $email)->value('id')
                ?? DB::table('users')->insertGetId([
                    'organization_id' => $cousp, 'full_name' => $name, 'email' => $email, 'preferred_locale' => 'fr',
                    'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
                ]));
            DB::table('user_role_scopes')->insertOrIgnore(['user_id' => $ids[$email], 'role_id' => $role($roleCode), 'scope_type' => $scopeType, 'scope_id' => $scopeId]);
        }
        [$coord, $log, $field] = [$ids['coordonnateur@sigls.local'], $ids['logistique.cousp@sigls.local'], $ids['terrain@sigls.local']];

        if (DB::table('emergency_operations')->where('organization_id', $cousp)->exists()) {
            return;
        }
        $product = fn (string $code) => DB::table('products')->where('code', $code)->first();
        // Stock de départ du COUSP.
        foreach (['MED-SRO' => [['SRO-2310', 800]], 'CONS-SOL-HA' => [['SHA-2405', 200]], 'EPI-GANT-NIT-M' => [['SANS-LOT', 150]]] as $code => $lots) {
            $p = $product($code);
            foreach ($lots as [$lot, $qty]) {
                DB::table('stock_movements')->insert([
                    'organization_id' => $cousp, 'warehouse_id' => $warehouse, 'product_id' => $p->id,
                    'lot_id' => DB::table('stock_lots')->where(['product_id' => $p->id, 'lot_number' => $lot])->value('id'),
                    'movement_type' => 'STOCK_INITIAL', 'direction' => 1, 'quantity' => $qty, 'unit_cost' => $p->reference_price,
                    'reason' => 'Démonstration / Demo', 'performed_by' => $log,
                ]);
            }
        }

        $province = DB::table('provinces')->where('code', 'KN')->first();
        $op = (int) DB::table('emergency_operations')->insertGetId([
            'organization_id' => $cousp, 'code' => sprintf('URG-%d-CHOLERA-KN', (int) now()->format('Y')),
            'name' => 'Riposte choléra Kinshasa / Kinshasa cholera response', 'hazard' => 'CHOLERA', 'province_id' => $province->id,
            'zone_description' => 'Zones de santé de Limete, Masina et Kingabwa / Limete, Masina and Kingabwa health zones',
            'status' => 'ACTIVE', 'coordinator_id' => $coord, 'started_at' => now()->subDays(12), 'created_at' => now()->subDays(12),
        ]);
        foreach (['MED-SRO' => 1200, 'CONS-SOL-HA' => 300, 'EPI-GANT-NIT-M' => 120] as $code => $qty) {
            DB::table('emergency_needs')->insert(['operation_id' => $op, 'product_id' => $product($code)->id, 'qty_needed' => $qty, 'assessed_by' => $log, 'assessed_at' => now()->subDays(11)]);
        }
        DB::table('emergency_teams')->insert([
            ['operation_id' => $op, 'user_id' => $field, 'team_role' => 'EPIDEMIOLOGIE', 'deployed_from' => now()->subDays(10)->toDateString(), 'deployed_to' => null],
            ['operation_id' => $op, 'user_id' => $log, 'team_role' => 'LOGISTIQUE', 'deployed_from' => now()->subDays(12)->toDateString(), 'deployed_to' => now()->subDays(2)->toDateString()],
        ]);

        $step = fn (bool $emergency) => DB::table('workflow_steps as st')->join('workflow_definitions as wf', 'wf.id', '=', 'st.workflow_id')
            ->where(['wf.organization_id' => $cousp, 'wf.document_type' => 'DEMANDE_LOGISTIQUE', 'wf.is_emergency' => $emergency])
            ->orderByDesc('st.step_order')->value('st.id');
        $request = function (array $items, string $status, ?int $operation, int $priority, int $daysAgo) use ($cousp, $ops, $site, $warehouse, $field, $log, $coord, $product, $step) {
            $id = (int) DB::table('logistics_requests')->insertGetId([
                'organization_id' => $cousp, 'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$cousp, 'DEM'])->n,
                'requester_id' => $operation === null ? $field : $log, 'department_id' => $ops, 'destination_site_id' => $site,
                'preferred_warehouse_id' => $warehouse, 'emergency_operation_id' => $operation, 'priority' => $operation === null ? 'NORMALE' : 'URGENTE',
                'status' => $status, 'submitted_at' => now()->subDays($daysAgo), 'created_at' => now()->subDays($daysAgo),
                'current_step_id' => $status === 'EN_VALIDATION' ? $step($operation !== null) : null,
                'approved_at' => $status === 'APPROUVEE' ? now()->subDays($daysAgo) : null,
                'justification' => $operation === null ? 'Réassort de la cellule / Unit restock' : 'Riposte choléra : CTC de Limete / Cholera response: Limete CTC',
            ]);
            foreach ($items as $code => $qty) {
                $item = (int) DB::table('request_items')->insertGetId([
                    'request_id' => $id, 'product_id' => $product($code)->id, 'qty_requested' => $qty,
                    'qty_approved' => $status === 'APPROUVEE' ? $qty : null, 'source_warehouse_id' => $status === 'APPROUVEE' ? $warehouse : null,
                ]);
                if ($status === 'APPROUVEE') {
                    DB::select("SELECT sigls.reserve_fefo(?, ?, ?, ?, '7 days'::interval, ?::smallint)", [$item, $warehouse, $qty, $log, $priority]);
                }
            }
            if ($status === 'APPROUVEE') {
                DB::table('approvals')->insert([
                    'organization_id' => $cousp, 'document_type' => 'DEMANDE_LOGISTIQUE', 'document_id' => $id,
                    'workflow_step_id' => $step($operation !== null), 'decision' => 'APPROUVE', 'decided_by' => $operation === null ? $log : $coord,
                    'decided_at' => now()->subDays($daysAgo),
                ]);
            }

            return $id;
        };

        // Demande ordinaire approuvée : réservation préemptable (RG-50).
        $request(['EPI-GANT-NIT-M' => 90], 'APPROUVEE', null, 5, 3);
        // Demande d'urgence approuvée et partie par fret.
        $shipped = $request(['MED-SRO' => 400, 'CONS-SOL-HA' => 80], 'APPROUVEE', $op, 1, 6);
        // Demande d'urgence à approuver par le coordonnateur.
        $request(['MED-SRO' => 300, 'EPI-GANT-NIT-M' => 100], 'EN_VALIDATION', $op, 1, 0);

        // Préparation puis expédition par le circuit normal (RG-23) : sorties de stock et quantités expédiées.
        $requests = app(RequestService::class);
        $requests->prepare($log, $shipped, null);
        $shipment = $requests->ship($log, $shipped, ['carrier' => 'Fret routier Bandal / Bandal road freight', 'waybill_number' => 'LV-2026-0412'], null);
        DB::table('shipments')->where('id', $shipment)->update(['dispatched_at' => now()->subDays(1), 'created_by' => $log, 'created_at' => now()->subDays(2)]);
        DB::table('shipment_events')->where('shipment_id', $shipment)->delete();
        foreach ([
            ['PREPAREE', 'Entrepôt central COUSP, Gombe', null, null, 2],
            ['EN_TRANSIT', 'Échangeur de Limete', -4.3739, 15.3436, 1],
        ] as [$status, $location, $lat, $lon, $days]) {
            DB::table('shipment_events')->insert([
                'shipment_id' => $shipment, 'status' => $status, 'location' => $location, 'latitude' => $lat, 'longitude' => $lon,
                'recorded_by' => $log, 'occurred_at' => now()->subDays($days),
            ]);
        }
    }
}
