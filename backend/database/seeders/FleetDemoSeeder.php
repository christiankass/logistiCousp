<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Parc automobile de démonstration (développement uniquement) : module
 * FLT, trois véhicules de l'INSP (dont un pick-up à l'assurance expirée,
 * donc indisponible, RG-44), deux chauffeurs, un historique de pleins, une
 * mission demandée à planifier et une mission planifiée pour chauffeur@.
 * Ne crée rien en double.
 *
 * Comptes (même mot de passe que admin@sigls.local) :
 * - chauffeur@sigls.local  Chauffeur, siège de Kinshasa (INSP)
 * Les missions sont demandées par demandeur@ et planifiées par logistique@ ou acheteur@.
 */
class FleetDemoSeeder extends Seeder
{
    /** @param  array<string, int>  $organizations  code => id */
    public function run(array $organizations): void
    {
        foreach ($organizations as $orgId) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => 'FLT']);
        }
        $insp = $organizations['INSP'];
        $site = DB::table('sites')->where(['organization_id' => $insp, 'code' => 'KIN-SIEGE'])->value('id');
        $role = fn (string $code) => (int) DB::table('roles')->where('code', $code)->value('id');
        $email = 'chauffeur@sigls.local';
        $driverUser = (int) (DB::table('users')->where('email', $email)->value('id')
            ?? DB::table('users')->insertGetId([
                'organization_id' => $insp, 'full_name' => 'Jean-Pierre Chauffeur', 'email' => $email, 'preferred_locale' => 'fr',
                'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
            ]));
        DB::table('user_role_scopes')->insertOrIgnore(['user_id' => $driverUser, 'role_id' => $role('CHAUFFEUR'), 'scope_type' => 'SITE', 'scope_id' => $site]);

        if ($site === null || DB::table('vehicles')->where('organization_id', $insp)->exists()) {
            return;
        }
        $drivers = [];
        foreach ([['Jean-Pierre Chauffeur', 'KIN-PC-20451', 'B,C', $driverUser], ['Patrice Mbuyi', 'KIN-PC-18830', 'B,C,D', null]] as [$name, $license, $cats, $user]) {
            $drivers[] = (int) DB::table('drivers')->insertGetId([
                'organization_id' => $insp, 'user_id' => $user, 'full_name' => $name, 'license_number' => $license,
                'license_categories' => $cats, 'license_valid_to' => now()->addYears(2)->toDateString(),
            ]);
        }
        /** @var array<string, int> $vehicles */
        $vehicles = [];
        foreach ([
            ['1234AB01', 'Toyota', 'Land Cruiser 78', '4X4', 87450, true],
            ['5678CD01', 'Toyota', 'Hilux', 'PICKUP', 132900, false],
            ['9012EF01', 'Toyota', 'Hiace ambulance', 'AMBULANCE', 45210, true],
        ] as [$plate, $brand, $model, $type, $km, $insured]) {
            $id = (int) DB::table('vehicles')->insertGetId([
                'organization_id' => $insp, 'plate_number' => $plate, 'brand' => $brand, 'model' => $model, 'vehicle_type' => $type,
                'fuel_type' => 'DIESEL', 'tank_capacity_l' => 90, 'current_odometer_km' => $km, 'home_site_id' => $site,
            ]);
            DB::table('vehicle_documents')->insert([
                ['vehicle_id' => $id, 'doc_type' => 'CONTROLE_TECHNIQUE', 'reference' => 'CT-'.$plate, 'valid_from' => now()->subMonths(3)->toDateString(), 'valid_to' => now()->addMonths(9)->toDateString()],
                ['vehicle_id' => $id, 'doc_type' => 'ASSURANCE', 'reference' => 'SONAS-'.$plate, 'valid_from' => now()->subYear()->toDateString(),
                    'valid_to' => $insured ? now()->addMonths(6)->toDateString() : now()->subDays(12)->toDateString()],
            ]);
            $vehicles[$plate] = $id;
        }

        // Historique de pleins du Land Cruiser : environ 14 L/100 km, puis un plein anormal (RG-43).
        $agent = DB::table('users')->where('email', 'acheteur@sigls.local')->value('id') ?? $driverUser;
        $km = 85850;
        foreach ([[70, 0], [56, 400], [59, 420], [54, 380], [88, 400]] as $i => [$liters, $delta]) {
            $km += $delta;
            DB::table('fuel_records')->insert([
                'organization_id' => $insp, 'vehicle_id' => $vehicles['1234AB01'], 'record_type' => 'PLEIN', 'liters' => $liters,
                'unit_price' => 2950, 'currency' => 'CDF', 'odometer_km' => $km, 'station' => 'Engen Gombe', 'recorded_by' => $agent,
                'occurred_at' => now()->subDays(40 - $i * 8),
            ]);
        }

        $requester = DB::table('users')->where('email', 'demandeur@sigls.local')->value('id') ?? $agent;
        $mission = fn (string $purpose, string $destination, int $startDays, int $endDays, array $extra) => DB::table('missions')->insert([
            'organization_id' => $insp,
            'number' => DB::selectOne('SELECT sigls.next_document_number(?, ?) AS n', [$insp, 'MIS'])->n,
            'purpose' => $purpose, 'destination' => $destination, 'requested_by' => $requester, 'origin_site_id' => $site,
            'planned_period' => '['.now()->addDays($startDays)->setTime(7, 0)->toIso8601String().','.now()->addDays($endDays)->setTime(18, 0)->toIso8601String().')',
        ] + $extra);
        $mission('Acheminement d\'échantillons au laboratoire / Sample transport to the laboratory', 'Kikwit', 3, 5, ['status' => 'DEMANDEE']);
        $mission('Supervision de la campagne de vaccination / Vaccination campaign supervision', 'Matadi', 1, 2, [
            'status' => 'PLANIFIEE', 'vehicle_id' => $vehicles['1234AB01'], 'driver_id' => $drivers[0],
        ]);
    }
}
