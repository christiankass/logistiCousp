<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Jeu de données de développement : INSP et COUSP, leurs modules, Kinshasa,
 * un site et un entrepôt chacun, un administrateur plateforme, puis un petit
 * catalogue et un stock de départ (StockDemoSeeder), puis des circuits de
 * validation, des comptes de démonstration et une demande (RequestDemoSeeder),
 * puis des fournisseurs, des achats et un bon de commande à réceptionner
 * (ProcurementDemoSeeder), puis des équipements du patrimoine
 * (AssetDemoSeeder), puis des véhicules, chauffeurs et missions
 * (FleetDemoSeeder), puis des tickets et plans de maintenance
 * (MaintenanceDemoSeeder), puis le parc informatique avec ses licences et
 * contrats (ItDemoSeeder), puis une opération d'urgence du COUSP avec
 * ses besoins, équipes, demandes et une expédition (EmergencyDemoSeeder),
 * un inventaire et des transferts INSP → COUSP (StockOpsDemoSeeder),
 * enfin un auditeur et les notifications en attente (SocleDemoSeeder).
 *
 *   php artisan db:seed --database=pgsql_owner
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Jeu de données de développement interdit en production / Development seed refused in production.');
        }

        $provinceId = DB::table('provinces')->where('code', 'KN')->value('id')
            ?? DB::table('provinces')->insertGetId(['code' => 'KN', 'name' => 'Kinshasa']);

        $orgs = [];
        foreach (['INSP' => 'Institut National de Santé Publique', 'COUSP' => 'Centre des opérations d\'urgence de santé publique'] as $code => $name) {
            $orgId = DB::table('organizations')->where('code', $code)->value('id')
                ?? DB::table('organizations')->insertGetId(['code' => $code, 'name' => $name, 'org_type' => $code]);
            $orgs[$code] = $orgId;

            foreach (['SOC', 'REF', 'STK', 'BI'] as $module) {
                DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => $module]);
            }
            if ($code === 'COUSP') {
                DB::table('organization_modules')->insertOrIgnore(['organization_id' => $orgId, 'module_code' => 'URG']);
            }

            $siteId = DB::table('sites')->where('organization_id', $orgId)->where('code', 'KIN-SIEGE')->value('id')
                ?? DB::table('sites')->insertGetId([
                    'organization_id' => $orgId, 'province_id' => $provinceId,
                    'code' => 'KIN-SIEGE', 'name' => 'Siège Kinshasa', 'site_type' => 'SIEGE',
                ]);
            DB::table('warehouses')->insertOrIgnore([
                'organization_id' => $orgId, 'site_id' => $siteId,
                'code' => 'WH-KIN', 'name' => 'Entrepôt central Kinshasa', 'warehouse_type' => 'CENTRAL',
            ]);
        }

        $email = 'admin@sigls.local';
        $userId = DB::table('users')->where('email', $email)->value('id')
            ?? DB::table('users')->insertGetId([
                'organization_id' => $orgs['INSP'],
                'full_name' => 'Administrateur SIGLS',
                'email' => $email,
                'preferred_locale' => 'fr',
                'password_hash' => password_hash((string) config('sigls.dev_admin_password'), PASSWORD_ARGON2ID),
            ]);
        // La contrainte UNIQUE ne dédoublonne pas scope_id NULL : on vérifie d'abord.
        $adminRole = DB::table('roles')->where('code', 'ADMIN')->value('id');
        $hasScope = DB::table('user_role_scopes')
            ->where(['user_id' => $userId, 'role_id' => $adminRole, 'scope_type' => 'PLATEFORME'])
            ->exists();
        if (! $hasScope) {
            DB::table('user_role_scopes')->insert([
                'user_id' => $userId, 'role_id' => $adminRole, 'scope_type' => 'PLATEFORME', 'scope_id' => null,
            ]);
        }

        $this->call(StockDemoSeeder::class, false, ['userId' => (int) $userId, 'organizationId' => (int) $orgs['INSP']]);
        $this->call(RequestDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(ProcurementDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(AssetDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(FleetDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(MaintenanceDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(ItDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(EmergencyDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(StockOpsDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(ReportingDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
        $this->call(SocleDemoSeeder::class, false, ['organizations' => array_map('intval', $orgs)]);
    }
}
