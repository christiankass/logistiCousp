<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Patrimoine de démonstration (développement uniquement) : module PAT,
 * trois catégories d'équipement et trois équipements au siège de l'INSP,
 * dont un ordinateur affecté au Laboratoire national et un groupe
 * électrogène dont la réforme attend une décision. Ne crée rien en double.
 *
 * Gestion du patrimoine : acheteur@ (agent logistique) et logistique@ ;
 * approbation des réformes : finances@ (même mot de passe que admin@).
 */
class AssetDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        foreach ($organizations as $orgId) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => 'PAT']);
        }
        $categories = [
            'EQP-INFO' => ['Matériel informatique', 'IT equipment'],
            'EQP-FROID' => ['Chaîne du froid', 'Cold chain equipment'],
            'EQP-ENERGIE' => ['Énergie', 'Power equipment'],
        ];
        foreach ($categories as $code => [$fr, $en]) {
            DB::table('categories')->insertOrIgnore(['code' => $code, 'kind' => 'EQUIPEMENT', 'name' => json_encode(['fr' => $fr, 'en' => $en])]);
        }

        $insp = $organizations['INSP'];
        if (DB::table('assets')->where('organization_id', $insp)->exists()) {
            return;
        }
        $site = DB::table('sites')->where(['organization_id' => $insp, 'code' => 'KIN-SIEGE'])->first();
        $user = fn (string $email) => DB::table('users')->where('email', $email)->value('id');
        $manager = $user('acheteur@sigls.local') ?? $user('admin@sigls.local');
        if ($site === null || $manager === null) {
            return;
        }
        $lab = DB::table('departments')->where(['organization_id' => $insp, 'code' => 'LNR'])->value('id');

        $assets = [
            ['EQP-INFO', 'Ordinateur portable / Laptop', 'Dell', 'Latitude 5440', 'DL5440-0042', 1350, 'BON'],
            ['EQP-FROID', 'Réfrigérateur à vaccins / Vaccine refrigerator', 'Vestfrost', 'VLS 304A', 'VF-304-1187', 4200, 'NEUF'],
            ['EQP-ENERGIE', 'Groupe électrogène 20 kVA / 20 kVA generator', 'Perkins', 'P20', 'PK-20-7781', 9800, 'MAUVAIS'],
        ];
        $ids = [];
        foreach ($assets as [$cat, $designation, $brand, $model, $serial, $value, $condition]) {
            $year = (int) now()->format('Y');
            $seq = (int) DB::selectOne(<<<'SQL'
                INSERT INTO number_sequences (organization_id, doc_type, year, last_value) VALUES (?, 'PAT', ?, 1)
                ON CONFLICT (organization_id, doc_type, year) DO UPDATE SET last_value = number_sequences.last_value + 1
                RETURNING last_value
                SQL, [$insp, $year])->last_value;
            $number = sprintf('INSP-%s-%s-%d-%05d', $site->code, $cat, $year, $seq);
            $id = (int) DB::table('assets')->insertGetId([
                'organization_id' => $insp, 'inventory_number' => $number, 'qr_payload' => 'SIGLS:PAT:'.$number,
                'category_id' => DB::table('categories')->where('code', $cat)->value('id'), 'designation' => $designation,
                'brand' => $brand, 'model' => $model, 'serial_number' => $serial, 'acquisition_value' => $value, 'currency' => 'USD',
                'acquisition_date' => now()->subYears(2)->toDateString(), 'funding_source' => 'Budget État / State budget',
                'condition' => $condition, 'site_id' => $site->id, 'useful_life_months' => 60,
            ]);
            DB::table('asset_events')->insert(['asset_id' => $id, 'event_type' => 'CREATION', 'to_status' => 'DISPONIBLE', 'details' => json_encode(['inventory_number' => $number]), 'performed_by' => $manager]);
            $ids[$cat] = $id;
        }

        // Ordinateur affecté à un agent du Laboratoire national.
        $requester = $user('demandeur@sigls.local');
        if ($requester !== null) {
            $doc = DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'AFF'])->n;
            DB::table('asset_assignments')->insert([
                'asset_id' => $ids['EQP-INFO'], 'assignee_user_id' => $requester, 'department_id' => $lab,
                'site_id' => $site->id, 'document_number' => $doc, 'assigned_by' => $manager,
            ]);
            DB::table('assets')->where('id', $ids['EQP-INFO'])->update(['status' => 'AFFECTE', 'department_id' => $lab]);
            DB::table('asset_events')->insert(['asset_id' => $ids['EQP-INFO'], 'event_type' => 'AFFECTATION', 'from_status' => 'DISPONIBLE', 'to_status' => 'AFFECTE', 'details' => json_encode(['document_number' => $doc]), 'performed_by' => $manager]);
        }

        // Réforme proposée, en attente de l'approbation de finances@.
        DB::table('asset_disposals')->insert([
            'asset_id' => $ids['EQP-ENERGIE'],
            'pv_number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'PVR'])->n,
            'reason' => 'Moteur grippé, réparation plus chère que le remplacement / Seized engine, repair costs more than replacement',
            'disposal_mode' => 'VENTE', 'residual_value' => 600, 'proposed_by' => $manager,
        ]);
    }
}
