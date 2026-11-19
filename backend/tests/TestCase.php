<?php

namespace Tests;

use App\Modules\Core\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Le client de test Symfony envoie « Accept-Language: en-us » par
        // défaut : on l'annule pour tester la langue par défaut (fr).
        $this->withHeader('Accept-Language', '');
    }

    /** Crée une organisation avec un site et un entrepôt ; renvoie son id. */
    protected function createOrganization(string $code, string $type = 'INSP'): int
    {
        $orgId = DB::table('organizations')->insertGetId(['code' => $code, 'name' => $code, 'org_type' => $type]);
        $provinceId = DB::table('provinces')->where('code', 'KN')->value('id')
            ?? DB::table('provinces')->insertGetId(['code' => 'KN', 'name' => 'Kinshasa']);
        $siteId = DB::table('sites')->insertGetId([
            'organization_id' => $orgId, 'province_id' => $provinceId,
            'code' => $code.'-SIEGE', 'name' => 'Siège '.$code, 'site_type' => 'SIEGE',
        ]);
        DB::table('warehouses')->insert([
            'organization_id' => $orgId, 'site_id' => $siteId,
            'code' => 'WH-'.$code, 'name' => 'Entrepôt '.$code, 'warehouse_type' => 'CENTRAL',
        ]);

        return $orgId;
    }

    protected function createUser(int $organizationId, string $email, string $locale = 'fr'): User
    {
        $id = DB::table('users')->insertGetId([
            'organization_id' => $organizationId,
            'full_name' => 'Utilisateur '.$email,
            'email' => $email,
            'preferred_locale' => $locale,
            'password_hash' => password_hash('secret-password-123', PASSWORD_ARGON2ID),
        ]);

        return User::query()->findOrFail($id);
    }

    protected function grantRole(User $user, string $roleCode, string $scopeType, ?int $scopeId): void
    {
        DB::table('user_role_scopes')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('code', $roleCode)->value('id'),
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
        ]);
    }
}
