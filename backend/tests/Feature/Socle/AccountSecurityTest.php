<?php

namespace Tests\Feature\Socle;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/**
 * Sécurité des comptes : suspension automatique après 90 jours
 * d'inactivité (RG-05) et mot de passe provisoire à changer à la première
 * connexion ou après une réinitialisation par un administrateur.
 */
class AccountSecurityTest extends SocleTestCase
{
    private const PASSWORD = 'secret-password-123';

    private User $admin;

    private User $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWith('admin@example.org', 'ADMIN', 'ORGANISATION', $this->insp);
        $this->platform = $this->userWith('root@example.org', 'ADMIN', 'PLATEFORME', null);
    }

    private function idleSince(User $user, int $days, bool $loggedIn = true): void
    {
        DB::statement('RESET ROLE');
        DB::table('users')->where('id', $user->id)->update([
            'created_at' => now()->subDays(400),
            'last_login_at' => $loggedIn ? now()->subDays($days) : null,
        ]);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    private function login(string $email, string $password = self::PASSWORD): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->postJson('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
    }

    private function bearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    public function test_an_account_without_sign_in_for_90_days_is_suspended(): void
    {
        $this->idleSince($this->keeper, 91);
        $this->idleSince($this->chief, 89);
        $this->idleSince($this->requester, 0, loggedIn: false); // jamais connecté, créé il y a 400 jours
        $token = $this->login('mag@example.org')->json('token');
        $this->idleSince($this->keeper, 91);

        $this->artisan('sigls:accounts-suspend-inactive')->assertSuccessful()
            ->expectsOutputToContain('2 compte(s) suspendu(s) après 90 jours');

        $keeper = DB::table('users')->where('id', $this->keeper->id)->first();
        $this->assertSame('SUSPENDU', $keeper->status);
        $this->assertSame('INACTIVITE', $keeper->status_reason);
        $this->assertSame('SUSPENDU', DB::table('users')->where('id', $this->requester->id)->value('status'));
        $this->assertSame('ACTIF', DB::table('users')->where('id', $this->chief->id)->value('status'));
        $this->assertSame('ACTIF', DB::table('users')->where('id', $this->admin->id)->value('status'));

        // Jetons révoqués, ligne d'audit dédiée, historique conservé.
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->keeper->id)->count());
        $this->bearer($token)->getJson('/api/v1/me')->assertUnauthorized();
        $audit = DB::table('audit_logs')->where(['action' => 'SUSPENSION_AUTO', 'entity_id' => $this->keeper->id])->first();
        $this->assertNotNull($audit);
        $this->assertSame(90, json_decode($audit->new_values, true)['inactivity_days']);
        $this->as($this->admin)->getJson('/api/v1/audit-logs?action=SUSPENSION_AUTO')->assertOk()->assertJsonCount(2, 'data');

        // Les administrateurs de l'organisation sont prévenus, dans leur langue.
        $this->assertSame(['Compte de Utilisateur mag@example.org suspendu'], DB::table('notifications')
            ->where('user_id', $this->admin->id)->where('template_key', 'account.suspended_inactive')
            ->where('params->email', 'mag@example.org')->pluck('title')->all());
        $this->assertTrue(DB::table('notifications')->where('user_id', $this->platform->id)->where('template_key', 'account.suspended_inactive')->exists());

        // La connexion est refusée avec un message explicite, en français et en anglais.
        $this->login('mag@example.org')->assertForbidden()->assertJsonPath('code', 'COMPTE_SUSPENDU_INACTIVITE')
            ->assertJsonPath('detail', 'Ce compte a été suspendu après 90 jours sans connexion. Demandez à votre administrateur de le réactiver.');
        $this->app['auth']->forgetGuards();
        $this->withHeader('Accept-Language', 'en')->postJson('/api/v1/auth/login', ['email' => 'mag@example.org', 'password' => self::PASSWORD])
            ->assertForbidden()->assertJsonPath('title', 'Account suspended for inactivity');

        // L'administrateur réactive : le compte repart pour 90 jours.
        $this->as($this->admin)->patchJson("/api/v1/admin/users/{$this->keeper->id}", ['status' => 'ACTIF'])->assertOk()
            ->assertJsonPath('data.status', 'ACTIF')->assertJsonPath('data.status_reason', null);
        $this->artisan('sigls:accounts-suspend-inactive')->assertSuccessful();
        $this->assertSame('ACTIF', DB::table('users')->where('id', $this->keeper->id)->value('status'));
        $this->login('mag@example.org')->assertOk();

        // Une suspension manuelle porte le motif ADMINISTRATEUR et le message générique.
        $this->as($this->admin)->patchJson("/api/v1/admin/users/{$this->chief->id}", ['status' => 'SUSPENDU'])->assertOk()
            ->assertJsonPath('data.status_reason', 'ADMINISTRATEUR');
        $this->login('chef@example.org')->assertForbidden()->assertJsonPath('code', 'COMPTE_INACTIF');
    }

    public function test_the_last_platform_administrator_is_never_suspended(): void
    {
        $this->idleSince($this->platform, 200);
        $this->idleSince($this->admin, 100);

        $this->artisan('sigls:accounts-suspend-inactive')->assertSuccessful();

        $this->assertSame('ACTIF', DB::table('users')->where('id', $this->platform->id)->value('status'));
        $this->assertSame('SUSPENDU', DB::table('users')->where('id', $this->admin->id)->value('status'));

        // Avec un autre administrateur PLATEFORME actif, l'inactif est suspendu.
        $this->userWith('root2@example.org', 'ADMIN', 'PLATEFORME', null);
        $this->artisan('sigls:accounts-suspend-inactive')->assertSuccessful();
        $this->assertSame('SUSPENDU', DB::table('users')->where('id', $this->platform->id)->value('status'));
    }

    public function test_a_new_account_must_change_its_password_before_anything_else(): void
    {
        $id = $this->as($this->admin)->postIdempotent('/api/v1/admin/users', [
            'organization_id' => $this->insp, 'full_name' => 'Aline Magasinière', 'email' => 'aline@example.org',
            'password' => 'provisoire-2026',
            'roles' => [['role' => 'GEST_STOCK', 'scope_type' => 'ENTREPOT', 'scope_id' => $this->whInsp]],
        ])->assertCreated()->assertJsonPath('data.must_change_password', true)->json('data.id');

        $login = $this->login('aline@example.org', 'provisoire-2026')->assertOk()->assertJsonPath('user.must_change_password', true);
        $token = $login->json('token');
        $other = $this->login('aline@example.org', 'provisoire-2026')->json('token');

        // Tant que le mot de passe n'est pas changé : profil, changement et déconnexion seulement.
        $this->bearer($token)->getJson('/api/v1/notifications')->assertForbidden()->assertJsonPath('code', 'MOT_DE_PASSE_A_CHANGER');
        $this->bearer($token)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.must_change_password', true);

        $change = fn (array $body) => $this->bearer($token)->postJson('/api/v1/auth/password', $body + ['password_confirmation' => $body['password'] ?? '']);
        $change(['current_password' => 'mauvais', 'password' => 'nouveau-mot-2026'])->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'MOT_DE_PASSE_ACTUEL_INCORRECT');
        $change(['current_password' => 'provisoire-2026', 'password' => 'provisoire-2026'])->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'MOT_DE_PASSE_IDENTIQUE');
        $change(['current_password' => 'provisoire-2026', 'password' => 'court'])->assertStatus(400);
        $this->bearer($token)->postJson('/api/v1/auth/password', [
            'current_password' => 'provisoire-2026', 'password' => 'nouveau-mot-2026', 'password_confirmation' => 'autre-chose-2026',
        ])->assertStatus(400);

        $change(['current_password' => 'provisoire-2026', 'password' => 'nouveau-mot-2026'])->assertOk()
            ->assertJsonPath('data.must_change_password', false);

        // Le jeton courant reste valable, les autres sont révoqués.
        $this->bearer($token)->getJson('/api/v1/notifications')->assertOk();
        $this->bearer($other)->getJson('/api/v1/me')->assertUnauthorized();
        $this->login('aline@example.org', 'provisoire-2026')->assertUnauthorized();
        $this->login('aline@example.org', 'nouveau-mot-2026')->assertOk()->assertJsonPath('user.must_change_password', false);

        // Mot de passe réinitialisé par l'administrateur : de nouveau provisoire.
        $this->as($this->admin)->patchJson("/api/v1/admin/users/{$id}", ['password' => 'reinitialise-2026'])->assertOk()
            ->assertJsonPath('data.must_change_password', true);
        $this->login('aline@example.org', 'reinitialise-2026')->assertOk()->assertJsonPath('user.must_change_password', true);

        // L'administrateur qui change son propre mot de passe n'a pas à le rechanger.
        $this->as($this->admin)->patchJson("/api/v1/admin/users/{$this->admin->id}", ['password' => 'le-mien-2026'])->assertOk()
            ->assertJsonPath('data.must_change_password', false);
    }
}
