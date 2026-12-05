<?php

namespace Tests\Feature\Socle;

use App\Modules\Core\Models\User;
use App\Modules\Core\Support\Access;
use Illuminate\Support\Facades\DB;

class UserAdminTest extends SocleTestCase
{
    private User $admin;

    private User $platform;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWith('admin@example.org', 'ADMIN', 'ORGANISATION', $this->insp);
        $this->platform = $this->userWith('root@example.org', 'ADMIN', 'PLATEFORME', null);
    }

    public function test_the_administrator_creates_an_account_with_a_role_on_a_warehouse(): void
    {
        $created = $this->as($this->admin)->postIdempotent('/api/v1/admin/users', [
            'organization_id' => $this->insp, 'full_name' => 'Aline Magasinière', 'email' => 'Aline@Example.org',
            'password' => 'motdepasse-2026', 'preferred_locale' => 'en', 'department_id' => $this->lab,
            'roles' => [['role' => 'GEST_STOCK', 'scope_type' => 'ENTREPOT', 'scope_id' => $this->whInsp]],
        ])->assertCreated()
            ->assertJsonPath('data.email', 'aline@example.org')
            ->assertJsonPath('data.status', 'ACTIF')
            ->assertJsonPath('data.department.code', 'LAB')
            ->assertJsonPath('data.roles.0.role.code', 'GEST_STOCK')
            ->assertJsonPath('data.roles.0.scope_label', 'Entrepôt INSP')
            ->assertJsonPath('data.roles.0.editable', true);
        $id = $created->json('data.id');

        // Le nouveau compte se connecte et reçoit les droits de son rôle.
        $this->postJson('/api/v1/auth/login', ['email' => 'aline@example.org', 'password' => 'motdepasse-2026'])->assertOk()
            ->assertJsonPath('user.preferred_locale', 'en');
        $this->assertContains('stock.receive', app(Access::class)->capabilitiesOf($id));

        // Création et attribution du rôle sont au journal d'audit.
        $this->as($this->admin)->getJson("/api/v1/audit-logs?entity=user_role_scopes&user_id={$this->admin->id}")->assertOk()->assertJsonCount(1, 'data');

        // Adresse déjà prise (casse ignorée), mot de passe trop faible.
        $this->as($this->admin)->postIdempotent('/api/v1/admin/users', [
            'organization_id' => $this->insp, 'full_name' => 'Doublon', 'email' => 'ALINE@example.org', 'password' => 'motdepasse-2026',
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'EMAIL_UTILISE');
        $this->as($this->admin)->postIdempotent('/api/v1/admin/users', [
            'organization_id' => $this->insp, 'full_name' => 'Faible', 'email' => 'faible@example.org', 'password' => 'court',
        ])->assertStatus(400);
    }

    public function test_an_organisation_administrator_stays_within_its_organisations(): void
    {
        // Il ne voit pas les comptes du COUSP et ne crée pas de compte au COUSP.
        $emails = array_column($this->as($this->admin)->getJson('/api/v1/admin/users')->assertOk()->json('data'), 'email');
        $this->assertContains('demandeur@example.org', $emails);
        $this->assertNotContains('cousp@example.org', $emails);
        $this->as($this->admin)->getJson("/api/v1/admin/users/{$this->outsider->id}")->assertNotFound();
        $this->as($this->admin)->postIdempotent('/api/v1/admin/users', [
            'organization_id' => $this->cousp, 'full_name' => 'Hors périmètre', 'email' => 'hors@example.org', 'password' => 'motdepasse-2026',
        ])->assertForbidden();

        // Il n'attribue ni un périmètre du COUSP ni la plateforme entière.
        $this->as($this->admin)->postJson("/api/v1/admin/users/{$this->keeper->id}/role-scopes", [
            'role' => 'GEST_STOCK', 'scope_type' => 'ORGANISATION', 'scope_id' => $this->cousp,
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'PERIMETRE_HORS_ORGANISATION');
        $this->as($this->admin)->postJson("/api/v1/admin/users/{$this->keeper->id}/role-scopes", [
            'role' => 'ADMIN', 'scope_type' => 'PLATEFORME',
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'PLATEFORME_RESERVEE');
        $this->as($this->admin)->getJson('/api/v1/admin/users/options')->assertOk()
            ->assertJsonPath('data.platform_admin', false)
            ->assertJsonMissing(['code' => 'COUSP']);
        $this->assertNotContains('PLATEFORME', $this->as($this->admin)->getJson('/api/v1/admin/users/options')->json('data.scope_types'));
        $this->assertSame(['WH-INSP'], array_column($this->as($this->admin)->getJson('/api/v1/admin/users/options')->json('data.warehouses'), 'code'));

        // L'administrateur de la plateforme voit les deux organisations.
        $emails = array_column($this->as($this->platform)->getJson('/api/v1/admin/users')->assertOk()->json('data'), 'email');
        $this->assertContains('cousp@example.org', $emails);
    }

    public function test_granting_and_revoking_a_role_changes_the_rights(): void
    {
        $site = $this->siteInsp;
        $granted = $this->as($this->admin)->postJson("/api/v1/admin/users/{$this->keeper->id}/role-scopes", [
            'role' => 'RESP_ENTREPOT', 'scope_type' => 'SITE', 'scope_id' => $site, 'valid_to' => now()->addYear()->toDateString(),
        ])->assertCreated();
        $role = collect($granted->json('data.roles'))->firstWhere('role.code', 'RESP_ENTREPOT');
        $this->assertSame('Siège INSP', $role['scope_label']);
        $this->assertTrue($role['current']);
        $this->assertContains('transfer.validate', app(Access::class)->capabilitiesOf($this->keeper->id));

        $this->as($this->admin)->postJson("/api/v1/admin/users/{$this->keeper->id}/role-scopes", [
            'role' => 'RESP_ENTREPOT', 'scope_type' => 'SITE', 'scope_id' => $site,
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'ROLE_DEJA_ATTRIBUE');

        $this->as($this->admin)->deleteJson("/api/v1/admin/users/{$this->keeper->id}/role-scopes/{$role['id']}")->assertNoContent();
        $this->assertNotContains('transfer.validate', app(Access::class)->capabilitiesOf($this->keeper->id));
    }

    public function test_deactivating_an_account_revokes_its_sessions_and_blocks_sign_in(): void
    {
        $this->keeper->createToken('pwa');
        $this->assertSame(1, DB::table('personal_access_tokens')->where('tokenable_id', $this->keeper->id)->count());

        $this->as($this->admin)->patchJson("/api/v1/admin/users/{$this->keeper->id}", ['status' => 'DESACTIVE', 'full_name' => 'Magasinier parti'])
            ->assertOk()->assertJsonPath('data.status', 'DESACTIVE')->assertJsonPath('data.full_name', 'Magasinier parti');
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->keeper->id)->count());
        $this->postJson('/api/v1/auth/login', ['email' => 'mag@example.org', 'password' => 'secret-password-123'])
            ->assertForbidden()->assertJsonPath('code', 'COMPTE_INACTIF');

        // Réactivation avec un nouveau mot de passe : l'historique du compte est intact.
        $this->as($this->admin)->patchJson("/api/v1/admin/users/{$this->keeper->id}", ['status' => 'ACTIF', 'password' => 'nouveau-mdp-2026'])->assertOk();
        $this->postJson('/api/v1/auth/login', ['email' => 'mag@example.org', 'password' => 'nouveau-mdp-2026'])->assertOk();
    }

    public function test_the_administrator_cannot_lock_itself_out(): void
    {
        $this->as($this->admin)->patchJson("/api/v1/admin/users/{$this->admin->id}", ['status' => 'SUSPENDU'])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'ACTION_SUR_SOI');
        $own = $this->as($this->admin)->getJson("/api/v1/admin/users/{$this->admin->id}")->json('data.roles.0.id');
        $this->as($this->admin)->deleteJson("/api/v1/admin/users/{$this->admin->id}/role-scopes/{$own}")
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'ACTION_SUR_SOI');
    }

    public function test_only_administrators_manage_accounts(): void
    {
        $this->as($this->logistician)->getJson('/api/v1/admin/users')->assertForbidden();
        $this->as($this->logistician)->patchJson("/api/v1/admin/users/{$this->keeper->id}", ['status' => 'DESACTIVE'])->assertForbidden();
    }
}
