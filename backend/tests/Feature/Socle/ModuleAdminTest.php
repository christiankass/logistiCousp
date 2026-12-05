<?php

namespace Tests\Feature\Socle;

use App\Modules\Core\Support\Access;

class ModuleAdminTest extends SocleTestCase
{
    public function test_the_platform_administrator_enables_a_module_for_an_organisation(): void
    {
        $platform = $this->userWith('root@example.org', 'ADMIN', 'PLATEFORME', null);

        $this->assertContains('platform.admin', $this->as($platform)->getJson('/api/v1/me')->json('data.capabilities'));
        $matrix = $this->as($platform)->getJson('/api/v1/admin/modules')->assertOk()->json('data');
        $cousp = collect($matrix)->firstWhere('code', 'COUSP');
        $this->assertFalse(collect($cousp['modules'])->firstWhere('code', 'URG')['enabled']);
        $this->assertTrue(collect($cousp['modules'])->firstWhere('code', 'SOC')['locked']);

        $this->as($platform)->patchJson("/api/v1/admin/organizations/{$this->cousp}/modules/URG", ['enabled' => true])->assertOk()
            ->assertJsonPath('data.code', 'COUSP');
        $this->assertContains('URG', array_column($this->as($this->outsider)->getJson('/api/v1/me')->json('data.modules'), 'code'));

        // Désactiver les Stocks à l'INSP retire l'accès aux entrepôts.
        $this->as($platform)->patchJson("/api/v1/admin/organizations/{$this->insp}/modules/STK", ['enabled' => false])->assertOk();
        $this->assertSame([], app(Access::class)->warehouseIds($this->keeper->id, 'stock.read'));

        $this->as($platform)->patchJson("/api/v1/admin/organizations/{$this->insp}/modules/SOC", ['enabled' => false])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'MODULE_SOCLE');
        $this->as($platform)->getJson("/api/v1/audit-logs?entity=organization_modules&user_id={$platform->id}")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_an_organisation_administrator_cannot_switch_modules(): void
    {
        $admin = $this->userWith('admin@example.org', 'ADMIN', 'ORGANISATION', $this->insp);
        $this->as($admin)->getJson('/api/v1/admin/modules')->assertForbidden();
        // /me ne lui annonce donc pas l'écran des modules, mais bien celui des comptes.
        $capabilities = $this->as($admin)->getJson('/api/v1/me')->json('data.capabilities');
        $this->assertNotContains('platform.admin', $capabilities);
        $this->assertContains('user.manage', $capabilities);
        $this->as($admin)->patchJson("/api/v1/admin/organizations/{$this->insp}/modules/URG", ['enabled' => true])->assertForbidden();
    }
}
