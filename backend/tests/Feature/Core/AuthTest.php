<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * US-101 : connexion par e-mail et mot de passe, verrouillage de 15 min
 * après 5 échecs, chaque tentative journalisée dans login_history.
 */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'secret-password-123';

    private int $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = $this->createOrganization('INSP');
        DB::table('organization_modules')->insert(['organization_id' => $this->org, 'module_code' => 'STK']);
        $user = $this->createUser($this->org, 'agent@sigls.test');
        $this->grantRole($user, 'GEST_STOCK', 'ORGANISATION', $this->org);
    }

    private function login(string $password = self::PASSWORD, string $email = 'agent@sigls.test'): TestResponse
    {
        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_login_returns_a_token_and_the_profile(): void
    {
        $response = $this->login(email: 'Agent@SIGLS.test')->assertOk()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.email', 'agent@sigls.test')
            ->assertJsonPath('user.organization.code', 'INSP')
            ->assertJsonPath('user.roles.0.code', 'GEST_STOCK')
            ->assertJsonPath('user.roles.0.name', 'Gestionnaire de stock')
            ->assertJsonPath('user.modules.0.code', 'STK');

        $this->assertNotEmpty($response->json('token'));
        $expires = Carbon::parse($response->json('expires_at'));
        $this->assertEqualsWithDelta(12 * 3600, now()->diffInSeconds($expires), 60);
        $this->assertDatabaseHas('login_history', ['email_tried' => 'agent@sigls.test', 'success' => true]);
        $this->assertNotNull(DB::table('users')->where('email', 'agent@sigls.test')->value('last_login_at'));
    }

    public function test_profile_labels_follow_the_request_language(): void
    {
        $this->withHeader('Accept-Language', 'en')->login()->assertOk()
            ->assertJsonPath('user.roles.0.name', 'Stock keeper')
            ->assertJsonPath('user.modules.0.name', 'Inventory');
    }

    public function test_token_gives_access_to_me_and_logout_revokes_it(): void
    {
        $token = $this->login()->json('token');

        $this->withToken($token)->getJson('/api/v1/me')->assertOk()
            ->assertJsonPath('data.email', 'agent@sigls.test');

        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->getJson('/api/v1/me')->assertStatus(401)
            ->assertJsonPath('code', 'NON_AUTHENTIFIE');
    }

    public function test_me_requires_authentication(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401)->assertJsonPath('code', 'NON_AUTHENTIFIE');
    }

    public function test_wrong_password_and_unknown_email_give_the_same_error(): void
    {
        $wrong = $this->login('mauvais-mot-de-passe')->assertStatus(401)
            ->assertJsonPath('code', 'IDENTIFIANTS_INVALIDES')
            ->assertJsonPath('title', 'Identifiants incorrects');
        $unknown = $this->login(email: 'inconnu@sigls.test')->assertStatus(401);

        $this->assertSame($wrong->json('detail'), $unknown->json('detail'));
        $this->assertSame(2, DB::table('login_history')->where('success', false)->count());
        $this->assertDatabaseHas('login_history', ['email_tried' => 'inconnu@sigls.test', 'user_id' => null]);
    }

    public function test_account_is_locked_for_15_minutes_after_5_failures(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->login('mauvais')->assertStatus(401);
        }

        // Même le bon mot de passe est refusé pendant le verrouillage.
        $this->login()->assertStatus(429)
            ->assertJsonPath('code', 'COMPTE_VERROUILLE')
            ->assertHeader('Retry-After');
        $this->withHeader('Accept-Language', 'en')->login()->assertStatus(429)
            ->assertJsonPath('title', 'Account temporarily locked');
        $this->assertDatabaseHas('login_history', ['failure_reason' => 'COMPTE_VERROUILLE']);

        $this->travel(16)->minutes();
        $this->login()->assertOk();
    }

    public function test_a_success_resets_the_failure_counter(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login('mauvais')->assertStatus(401);
        }
        $this->login()->assertOk();
        for ($i = 0; $i < 4; $i++) {
            $this->login('mauvais')->assertStatus(401);
        }
        $this->login()->assertOk();
    }

    public function test_suspended_account_cannot_log_in(): void
    {
        DB::table('users')->where('email', 'agent@sigls.test')->update(['status' => 'SUSPENDU']);

        $this->login()->assertStatus(403)->assertJsonPath('code', 'COMPTE_INACTIF');
        $this->assertDatabaseHas('login_history', ['failure_reason' => 'COMPTE_INACTIF']);
    }

    public function test_login_validates_its_input(): void
    {
        $this->postJson('/api/v1/auth/login', ['email' => 'pas-une-adresse'])->assertStatus(400)
            ->assertJsonPath('code', 'VALIDATION');
    }

    public function test_login_works_under_the_application_role(): void
    {
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        try {
            $token = $this->login()->assertOk()->json('token');
            $this->withToken($token)->getJson('/api/v1/me')->assertOk()
                ->assertJsonPath('data.organization.code', 'INSP');
        } finally {
            DB::statement('RESET ROLE');
        }
    }
}
