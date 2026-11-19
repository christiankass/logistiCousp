<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * US-004 : le middleware pose app.user_id et app.org_ids, et la RLS
 * PostgreSQL ne laisse lire que les lignes des organisations autorisées.
 * Les requêtes tournent sous le rôle applicatif sigls_app (non propriétaire).
 */
class RowLevelSecurityTest extends TestCase
{
    use RefreshDatabase;

    private int $insp;

    private int $cousp;

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'auth:sanctum'])->prefix('api/v1')->group(function () {
            Route::get('/_test/warehouses', fn () => [
                'codes' => DB::table('warehouses')->orderBy('code')->pluck('code'),
                'user_id' => DB::selectOne('SELECT current_app_user() AS id')->id,
            ]);
        });

        $this->insp = $this->createOrganization('INSP');
        $this->cousp = $this->createOrganization('COUSP', 'COUSP');
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    protected function tearDown(): void
    {
        DB::statement('RESET ROLE');
        parent::tearDown();
    }

    public function test_user_without_authorized_organization_reads_no_rows(): void
    {
        DB::statement('RESET ROLE');
        $user = $this->createUser($this->insp, 'sans-role@example.org');
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/_test/warehouses')
            ->assertOk()
            ->assertJson(['codes' => [], 'user_id' => $user->id]);
    }

    public function test_organization_scope_only_shows_that_organization(): void
    {
        DB::statement('RESET ROLE');
        $user = $this->createUser($this->insp, 'gest@example.org');
        $this->grantRole($user, 'GEST_STOCK', 'ORGANISATION', $this->insp);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/_test/warehouses')->assertJson(['codes' => ['WH-INSP']]);
    }

    public function test_platform_scope_sees_every_organization_and_header_narrows_it(): void
    {
        DB::statement('RESET ROLE');
        $user = $this->createUser($this->insp, 'admin@example.org');
        $this->grantRole($user, 'ADMIN', 'PLATEFORME', null);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/_test/warehouses')->assertJson(['codes' => ['WH-COUSP', 'WH-INSP']]);
        $this->getJson('/api/v1/_test/warehouses', ['X-Organization-Id' => (string) $this->cousp])
            ->assertJson(['codes' => ['WH-COUSP']]);
    }

    public function test_organization_header_outside_scopes_is_refused(): void
    {
        DB::statement('RESET ROLE');
        $user = $this->createUser($this->insp, 'gest2@example.org');
        $this->grantRole($user, 'GEST_STOCK', 'ORGANISATION', $this->insp);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/_test/warehouses', ['X-Organization-Id' => (string) $this->cousp])
            ->assertStatus(403)
            ->assertJson(['code' => 'PERIMETRE']);
    }

    public function test_expired_scope_grants_nothing(): void
    {
        DB::statement('RESET ROLE');
        $user = $this->createUser($this->insp, 'ancien@example.org');
        DB::table('user_role_scopes')->insert([
            'user_id' => $user->id,
            'role_id' => DB::table('roles')->where('code', 'GEST_STOCK')->value('id'),
            'scope_type' => 'ORGANISATION', 'scope_id' => $this->insp,
            'valid_from' => now()->subYear()->toDateString(), 'valid_to' => now()->subDay()->toDateString(),
        ]);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/_test/warehouses')->assertJson(['codes' => []]);
    }

    public function test_context_is_cleared_after_the_request(): void
    {
        DB::statement('RESET ROLE');
        $user = $this->createUser($this->insp, 'gest3@example.org');
        $this->grantRole($user, 'GEST_STOCK', 'ORGANISATION', $this->insp);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($user);

        $this->getJson('/api/v1/_test/warehouses')->assertOk();

        $this->assertSame(0, DB::table('warehouses')->count());
        $this->assertNull(DB::selectOne('SELECT current_app_user() AS id')->id);
    }
}
