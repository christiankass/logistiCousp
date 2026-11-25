<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Demandes logistiques de démonstration (développement uniquement) :
 * module DEM, directions, circuits de validation, comptes de démonstration
 * pour chaque rôle du circuit, et une demande déjà soumise.
 * Ne crée rien en double.
 *
 * Comptes (même mot de passe que admin@sigls.local) :
 * - demandeur@sigls.local     Demandeur, Laboratoire national (INSP)
 * - chef.service@sigls.local  Chef de service, Laboratoire national (INSP)
 * - logistique@sigls.local    Responsable logistique, INSP
 * - magasinier@sigls.local    Gestionnaire de stock, entrepôt WH-KIN (INSP)
 */
class RequestDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        foreach ($organizations as $orgId) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => 'DEM']);
        }

        $departments = [
            'INSP' => [
                'LNR' => 'Laboratoire national de référence',
                'DSE' => 'Direction de la surveillance épidémiologique',
            ],
            'COUSP' => [
                'OPS' => 'Cellule des opérations',
            ],
        ];
        $deptIds = [];
        foreach ($departments as $org => $list) {
            $orgId = $organizations[$org];
            $siteId = DB::table('sites')->where(['organization_id' => $orgId, 'code' => 'KIN-SIEGE'])->value('id');
            foreach ($list as $code => $name) {
                DB::table('departments')->insertOrIgnore(['organization_id' => $orgId, 'site_id' => $siteId, 'code' => $code, 'name' => $name]);
                $deptIds[$org.'-'.$code] = (int) DB::table('departments')->where(['organization_id' => $orgId, 'code' => $code])->value('id');
            }
        }

        // Circuits (RG-04) : chef de service puis responsable logistique ; au-delà
        // de 5 000 USD, le directeur général valide en dernier. Circuit court
        // d'urgence au COUSP : le coordonnateur seul (RG-50).
        $role = fn (string $code) => (int) DB::table('roles')->where('code', $code)->value('id');
        $circuits = [
            'INSP' => [
                ['Circuit standard / Standard workflow', 0, 5000, false, [['CHEF_SERVICE', 'DIRECTION_DEMANDEUR'], ['RESP_LOG', 'ORGANISATION']]],
                ['Montant élevé / High amount', 5000, null, false, [['CHEF_SERVICE', 'DIRECTION_DEMANDEUR'], ['RESP_LOG', 'ORGANISATION'], ['DG', 'ORGANISATION']]],
            ],
            'COUSP' => [
                ['Circuit standard / Standard workflow', 0, null, false, [['CHEF_SERVICE', 'DIRECTION_DEMANDEUR'], ['RESP_LOG', 'ORGANISATION']]],
                ['Urgence / Emergency', 0, null, true, [['COORD_COUSP', 'ORGANISATION']]],
            ],
        ];
        foreach ($circuits as $org => $list) {
            $orgId = $organizations[$org];
            foreach ($list as [$name, $min, $max, $emergency, $steps]) {
                $exists = DB::table('workflow_definitions')->where([
                    'organization_id' => $orgId, 'document_type' => 'DEMANDE_LOGISTIQUE', 'name' => $name,
                ])->exists();
                if ($exists) {
                    continue;
                }
                $wfId = DB::table('workflow_definitions')->insertGetId([
                    'organization_id' => $orgId, 'document_type' => 'DEMANDE_LOGISTIQUE', 'name' => $name,
                    'min_amount' => $min, 'max_amount' => $max, 'is_emergency' => $emergency,
                ]);
                foreach ($steps as $i => [$roleCode, $resolution]) {
                    DB::table('workflow_steps')->insert([
                        'workflow_id' => $wfId, 'step_order' => $i + 1, 'name' => $roleCode,
                        'approver_role_id' => $role($roleCode), 'scope_resolution' => $resolution, 'sla_hours' => 48,
                    ]);
                }
            }
        }

        $insp = $organizations['INSP'];
        $warehouse = (int) DB::table('warehouses')->where(['organization_id' => $insp, 'code' => 'WH-KIN'])->value('id');
        $users = [
            'demandeur@sigls.local' => ['Mireille Demandeur', 'DEMANDEUR', 'DIRECTION', $deptIds['INSP-LNR']],
            'chef.service@sigls.local' => ['Patrick Chef de service', 'CHEF_SERVICE', 'DIRECTION', $deptIds['INSP-LNR']],
            'logistique@sigls.local' => ['Grâce Logisticienne', 'RESP_LOG', 'ORGANISATION', $insp],
            'magasinier@sigls.local' => ['Jean Magasinier', 'GEST_STOCK', 'ENTREPOT', $warehouse],
        ];
        $ids = [];
        foreach ($users as $email => [$name, $roleCode, $scopeType, $scopeId]) {
            $ids[$email] = (int) (DB::table('users')->where('email', $email)->value('id')
                ?? DB::table('users')->insertGetId([
                    'organization_id' => $insp, 'full_name' => $name, 'email' => $email, 'preferred_locale' => 'fr',
                    'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
                ]));
            DB::table('user_role_scopes')->insertOrIgnore([
                'user_id' => $ids[$email], 'role_id' => $role($roleCode), 'scope_type' => $scopeType, 'scope_id' => $scopeId,
            ]);
        }

        // Une demande déjà soumise, en attente du chef de service.
        if (DB::table('logistics_requests')->where('organization_id', $insp)->exists()) {
            return;
        }
        $site = (int) DB::table('sites')->where(['organization_id' => $insp, 'code' => 'KIN-SIEGE'])->value('id');
        $requestId = (int) DB::table('logistics_requests')->insertGetId([
            'organization_id' => $insp,
            'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'DEM'])->n,
            'requester_id' => $ids['demandeur@sigls.local'],
            'department_id' => $deptIds['INSP-LNR'],
            'destination_site_id' => $site,
            'preferred_warehouse_id' => $warehouse,
            'priority' => 'HAUTE',
            'needed_by' => now()->addDays(10)->toDateString(),
            'justification' => 'Réassort du laboratoire pour la campagne de dépistage / Lab restock for the screening campaign',
        ]);
        $amount = 0.0;
        foreach (['EPI-GANT-NIT-M' => 20, 'MED-PARA-500' => 30, 'CONS-SOL-HA' => 12] as $code => $qty) {
            $product = DB::table('products')->where('code', $code)->first();
            if ($product === null) {
                continue;
            }
            DB::table('request_items')->insert(['request_id' => $requestId, 'product_id' => $product->id, 'qty_requested' => $qty]);
            $amount += $qty * (float) $product->reference_price;
        }
        $firstStep = DB::table('workflow_steps as st')
            ->join('workflow_definitions as wf', 'wf.id', '=', 'st.workflow_id')
            ->where(['wf.organization_id' => $insp, 'wf.document_type' => 'DEMANDE_LOGISTIQUE', 'wf.is_emergency' => false, 'st.step_order' => 1])
            ->where('wf.min_amount', '<=', $amount)
            ->orderByDesc('wf.min_amount')->value('st.id');
        DB::table('logistics_requests')->where('id', $requestId)->update(['estimated_amount' => $amount, 'status' => 'SOUMISE', 'submitted_at' => now()]);
        DB::table('logistics_requests')->where('id', $requestId)->update(['status' => 'EN_VALIDATION', 'current_step_id' => $firstStep]);
    }
}
