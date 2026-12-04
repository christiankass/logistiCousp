<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Maintenance de démonstration (développement uniquement) : module MNT,
 * un technicien, trois tickets de l'INSP (panne du réfrigérateur à
 * vaccins à affecter, ambulance en réparation, ordinateur réparé à
 * valider) et trois plans préventifs (vidange bientôt due, groupe
 * électrogène en retard, réfrigérateur à jour). Ne crée rien en double.
 *
 * Compte (même mot de passe que admin@sigls.local) :
 * - technicien@sigls.local  Technicien, siège de Kinshasa (INSP)
 * Les tickets sont affectés et validés par logistique@ ou acheteur@.
 */
class MaintenanceDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        foreach ($organizations as $orgId) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => 'MNT']);
        }
        $insp = $organizations['INSP'];
        $site = DB::table('sites')->where(['organization_id' => $insp, 'code' => 'KIN-SIEGE'])->value('id');
        $email = 'technicien@sigls.local';
        $tech = (int) (DB::table('users')->where('email', $email)->value('id')
            ?? DB::table('users')->insertGetId([
                'organization_id' => $insp, 'full_name' => 'Didier Technicien', 'email' => $email, 'preferred_locale' => 'fr',
                'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
            ]));
        DB::table('user_role_scopes')->insertOrIgnore([
            'user_id' => $tech, 'role_id' => DB::table('roles')->where('code', 'TECHNICIEN')->value('id'), 'scope_type' => 'SITE', 'scope_id' => $site,
        ]);

        if ($site === null || DB::table('maintenance_tickets')->where('organization_id', $insp)->exists()) {
            return;
        }
        $user = fn (string $e) => DB::table('users')->where('email', $e)->value('id');
        $reporter = $user('demandeur@sigls.local') ?? $tech;
        $driver = $user('chauffeur@sigls.local') ?? $reporter;
        $asset = fn (string $cat) => DB::table('assets')->where('organization_id', $insp)->where('inventory_number', 'like', "%-{$cat}-%")->first();
        $vehicle = fn (string $plate) => DB::table('vehicles')->where(['organization_id' => $insp, 'plate_number' => $plate])->first();
        $number = fn () => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'MNT'])->n;

        $fridge = $asset('EQP-FROID');
        $laptop = $asset('EQP-INFO');
        $generator = $asset('EQP-ENERGIE');
        $ambulance = $vehicle('9012EF01');
        $landCruiser = $vehicle('1234AB01');

        if ($fridge !== null) {
            $n = $number();
            $this->assetDown($fridge, 'EN_PANNE', $n, $reporter);
            DB::table('maintenance_tickets')->insert([
                'organization_id' => $insp, 'number' => $n, 'asset_id' => $fridge->id, 'ticket_type' => 'CORRECTIVE', 'priority' => 'CRITIQUE',
                'description' => 'La température monte à +12 °C, l\'alarme sonne / Temperature rises to +12 °C, alarm sounding',
                'previous_asset_status' => $fridge->status, 'reported_by' => $reporter, 'status' => 'OUVERT', 'created_at' => now()->subHours(3),
            ]);
        }
        if ($ambulance !== null) {
            $id = DB::table('maintenance_tickets')->insertGetId([
                'organization_id' => $insp, 'number' => $number(), 'vehicle_id' => $ambulance->id, 'ticket_type' => 'CORRECTIVE', 'priority' => 'HAUTE',
                'description' => 'Bruit métallique au freinage, plaquettes usées / Grinding noise when braking, worn pads',
                'previous_asset_status' => $ambulance->status, 'reported_by' => $driver, 'technician_id' => $tech, 'status' => 'EN_COURS',
                'scheduled_for' => now()->subDay(), 'created_at' => now()->subDays(2),
            ]);
            DB::table('vehicles')->where('id', $ambulance->id)->update(['status' => 'EN_MAINTENANCE']);
            DB::table('maintenance_parts')->insert(['ticket_id' => $id, 'description' => 'Jeu de plaquettes avant / Front brake pads', 'quantity' => 1, 'unit_cost' => 95]);
        }
        if ($laptop !== null) {
            $n = $number();
            $this->assetDown($laptop, 'EN_REPARATION', $n, $reporter);
            $id = DB::table('maintenance_tickets')->insertGetId([
                'organization_id' => $insp, 'number' => $n, 'asset_id' => $laptop->id, 'ticket_type' => 'CORRECTIVE', 'priority' => 'NORMALE',
                'description' => 'Le clavier ne répond plus / Keyboard not responding', 'previous_asset_status' => $laptop->status,
                'reported_by' => $reporter, 'technician_id' => $tech, 'status' => 'RESOLU', 'resolved_at' => now()->subHour(), 'resolved_by' => $tech,
                'resolution_notes' => 'Clavier remplacé, tests de frappe OK / Keyboard replaced, typing test OK', 'labor_cost' => 25, 'created_at' => now()->subDays(4),
            ]);
            DB::table('maintenance_parts')->insert(['ticket_id' => $id, 'description' => 'Clavier Dell Latitude AZERTY', 'quantity' => 1, 'unit_cost' => 48]);
        }

        if ($landCruiser !== null) {
            DB::table('maintenance_plans')->insert([
                'vehicle_id' => $landCruiser->id, 'name' => 'Vidange et filtres / Oil and filter change', 'interval_km' => 5000,
                'last_done_km' => (int) $landCruiser->current_odometer_km - 4400, 'next_due_km' => (int) $landCruiser->current_odometer_km + 600,
                'last_done_at' => now()->subMonths(3)->toDateString(),
            ]);
        }
        if ($generator !== null) {
            DB::table('maintenance_plans')->insert([
                'asset_id' => $generator->id, 'name' => 'Révision trimestrielle / Quarterly service', 'interval_days' => 90,
                'last_done_at' => now()->subDays(97)->toDateString(), 'next_due_at' => now()->subDays(7)->toDateString(),
            ]);
        }
        if ($fridge !== null) {
            DB::table('maintenance_plans')->insert([
                'asset_id' => $fridge->id, 'name' => 'Dégivrage et contrôle du thermostat / Defrost and thermostat check', 'interval_days' => 30,
                'last_done_at' => now()->subDays(10)->toDateString(), 'next_due_at' => now()->addDays(20)->toDateString(),
            ]);
        }
    }

    private function assetDown(object $asset, string $status, string $ticket, int $userId): void
    {
        DB::table('assets')->where('id', $asset->id)->update(['status' => $status]);
        DB::table('asset_events')->insert([
            'asset_id' => $asset->id, 'event_type' => 'PANNE', 'from_status' => $asset->status, 'to_status' => $status,
            'details' => json_encode(['ticket' => $ticket]), 'performed_by' => $userId,
        ]);
    }
}
