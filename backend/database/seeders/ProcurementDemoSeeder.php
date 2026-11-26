<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Approvisionnement de démonstration (développement uniquement) : module
 * ACH, fournisseurs, circuits des demandes d'achat, comptes de démonstration,
 * une demande d'achat en attente de validation et un bon de commande envoyé,
 * prêt à être réceptionné à l'entrepôt WH-KIN. Ne crée rien en double.
 *
 * Comptes (même mot de passe que admin@sigls.local) :
 * - acheteur@sigls.local   Agent logistique (achats), INSP
 * - finances@sigls.local   Responsable financier, INSP
 * Les demandes d'achat sont validées par logistique@ puis finances@ ;
 * le bon est réceptionné par magasinier@.
 */
class ProcurementDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        foreach ($organizations as $orgId) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => 'ACH']);
        }

        $suppliers = [
            'PHARMAKIN' => ['Pharmakina Distribution', 'commandes@pharmakina.example', '+243 81 000 0001'],
            'MEDIKONGO' => ['Medi-Kongo SARL', 'ventes@medikongo.example', '+243 82 000 0002'],
            'SANTEPLUS' => ['Santé Plus Équipements', 'contact@santeplus.example', '+243 99 000 0003'],
        ];
        foreach ($suppliers as $code => [$name, $email, $phone]) {
            DB::table('suppliers')->insertOrIgnore(['code' => $code, 'name' => $name, 'email' => $email, 'phone' => $phone, 'address' => 'Kinshasa, RDC']);
        }

        // Circuits DEMANDE_ACHAT (RG-04) : responsable logistique puis
        // responsable financier ; au-delà de 5 000 USD, le DG en dernier.
        $role = fn (string $code) => (int) DB::table('roles')->where('code', $code)->value('id');
        $circuits = [
            ['Achats standard / Standard purchases', 0, 5000, [['RESP_LOG', 'ORGANISATION'], ['RESP_FIN', 'ORGANISATION']]],
            ['Achats élevés / High-value purchases', 5000, null, [['RESP_LOG', 'ORGANISATION'], ['RESP_FIN', 'ORGANISATION'], ['DG', 'ORGANISATION']]],
        ];
        foreach ($organizations as $orgId) {
            foreach ($circuits as [$name, $min, $max, $steps]) {
                $exists = DB::table('workflow_definitions')->where(['organization_id' => $orgId, 'document_type' => 'DEMANDE_ACHAT', 'name' => $name])->exists();
                if ($exists) {
                    continue;
                }
                $wfId = DB::table('workflow_definitions')->insertGetId([
                    'organization_id' => $orgId, 'document_type' => 'DEMANDE_ACHAT', 'name' => $name, 'min_amount' => $min, 'max_amount' => $max,
                ]);
                foreach ($steps as $i => [$roleCode, $resolution]) {
                    DB::table('workflow_steps')->insert([
                        'workflow_id' => $wfId, 'step_order' => $i + 1, 'name' => $roleCode,
                        'approver_role_id' => $role($roleCode), 'scope_resolution' => $resolution, 'sla_hours' => 72,
                    ]);
                }
            }
        }

        $insp = $organizations['INSP'];
        $ids = [];
        foreach ([
            'acheteur@sigls.local' => ['Didier Acheteur', 'AGENT_LOG'],
            'finances@sigls.local' => ['Esther Finances', 'RESP_FIN'],
        ] as $email => [$name, $roleCode]) {
            $ids[$email] = (int) (DB::table('users')->where('email', $email)->value('id')
                ?? DB::table('users')->insertGetId([
                    'organization_id' => $insp, 'full_name' => $name, 'email' => $email, 'preferred_locale' => 'fr',
                    'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
                ]));
            DB::table('user_role_scopes')->insertOrIgnore([
                'user_id' => $ids[$email], 'role_id' => $role($roleCode), 'scope_type' => 'ORGANISATION', 'scope_id' => $insp,
            ]);
        }

        if (DB::table('purchase_requests')->where('organization_id', $insp)->whereNull('origin_request_id')->exists()) {
            return;
        }
        $buyer = $ids['acheteur@sigls.local'];
        $product = fn (string $code) => DB::table('products')->where('code', $code)->first();
        $firstStep = (int) DB::table('workflow_steps as st')->join('workflow_definitions as wf', 'wf.id', '=', 'st.workflow_id')
            ->where(['wf.organization_id' => $insp, 'wf.document_type' => 'DEMANDE_ACHAT', 'wf.min_amount' => 0, 'st.step_order' => 1])
            ->value('st.id');

        // 1. Demande d'achat en attente du responsable logistique.
        $masks = $product('EPI-MASQ-FFP2');
        if ($masks !== null) {
            $this->purchaseRequest($insp, $buyer, 'Réassort des masques FFP2 / FFP2 mask restock',
                [[$masks, 200, 11.5]], ['status' => 'EN_VALIDATION', 'current_step_id' => $firstStep, 'submitted_at' => now()]);
        }

        // 2. Demande d'achat approuvée, commandée, bon envoyé : prêt à réceptionner.
        $para = $product('MED-PARA-500');
        $syringes = $product('CONS-SER-5ML');
        $warehouse = DB::table('warehouses')->where(['organization_id' => $insp, 'code' => 'WH-KIN'])->value('id');
        $supplier = DB::table('suppliers')->where('code', 'PHARMAKIN')->value('id');
        if ($para === null || $syringes === null || $warehouse === null) {
            return;
        }
        $lines = [[$para, 300, 3.1], [$syringes, 2000, 0.07]];
        $prId = $this->purchaseRequest($insp, $buyer, 'Campagne de vaccination / Vaccination campaign', $lines,
            ['status' => 'COMMANDEE', 'submitted_at' => now()->subDays(5), 'approved_at' => now()->subDays(3)]);
        $poId = DB::table('purchase_orders')->insertGetId([
            'organization_id' => $insp,
            'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'BC'])->n,
            'purchase_request_id' => $prId, 'supplier_id' => $supplier, 'delivery_warehouse_id' => $warehouse,
            'status' => 'ENVOYE', 'total_amount' => array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines)),
            'expected_date' => now()->addDays(7)->toDateString(),
            'created_by' => $buyer, 'validated_by' => $ids['finances@sigls.local'],
            'validated_at' => now()->subDays(2), 'sent_at' => now()->subDays(2),
        ]);
        foreach ($lines as [$p, $qty, $price]) {
            DB::table('purchase_order_items')->insert(['purchase_order_id' => $poId, 'product_id' => $p->id, 'qty_ordered' => $qty, 'unit_price' => $price]);
        }
    }

    /**
     * @param  list<array{0:object, 1:int, 2:float}>  $lines
     * @param  array<string, mixed>  $state
     */
    private function purchaseRequest(int $org, int $buyer, string $justification, array $lines, array $state): int
    {
        $id = (int) DB::table('purchase_requests')->insertGetId([
            'organization_id' => $org,
            'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$org, 'DA'])->n,
            'justification' => $justification,
            'estimated_amount' => array_sum(array_map(fn ($l) => $l[1] * $l[2], $lines)),
            'created_by' => $buyer,
        ]);
        foreach ($lines as [$p, $qty, $price]) {
            DB::table('purchase_request_items')->insert(['purchase_request_id' => $id, 'product_id' => $p->id, 'quantity' => $qty, 'estimated_unit_price' => $price]);
        }
        DB::table('purchase_requests')->where('id', $id)->update($state);

        return $id;
    }
}
