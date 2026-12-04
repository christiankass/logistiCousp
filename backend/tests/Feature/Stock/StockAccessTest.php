<?php

namespace Tests\Feature\Stock;

use Illuminate\Support\Facades\DB;

/** Périmètres (RG-01, US-104) et module activable (US-201) appliqués au stock. */
class StockAccessTest extends StockTestCase
{
    public function test_warehouse_keeper_only_sees_and_writes_their_warehouse(): void
    {
        DB::statement('RESET ROLE');
        $siteId = (int) DB::table('warehouses')->where('id', $this->whInsp)->value('site_id');
        $other = (int) DB::table('warehouses')->insertGetId([
            'organization_id' => $this->insp, 'site_id' => $siteId, 'code' => 'WH-INSP-B', 'name' => 'Entrepôt B', 'warehouse_type' => 'SITE',
        ]);
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $this->getJson('/api/v1/warehouses')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'WH-INSP')
            ->assertJsonPath('data.0.can.receive', true)
            ->assertJsonPath('data.0.can.reverse', false);

        $this->receive($other, [['product_id' => $this->gloves, 'quantity' => 1]])
            ->assertStatus(404)->assertJsonPath('code', 'INTROUVABLE');
        $this->getJson('/api/v1/stock/balances?warehouse_id='.$other)->assertStatus(404);
    }

    public function test_organization_scope_covers_all_its_warehouses_but_not_the_other_organization(): void
    {
        $this->actingWithRole('RESP_LOG', 'ORGANISATION', $this->insp);

        $this->getJson('/api/v1/warehouses')->assertJsonCount(1, 'data')->assertJsonPath('data.0.organization.code', 'INSP');
        $this->receive($this->whCousp, [['product_id' => $this->gloves, 'quantity' => 1]])->assertStatus(404);
    }

    public function test_platform_admin_sees_every_warehouse(): void
    {
        $this->actingWithRole('ADMIN', 'PLATEFORME', null);

        $this->getJson('/api/v1/warehouses')->assertJsonCount(2, 'data');
        $this->receive($this->whCousp, [['product_id' => $this->gloves, 'quantity' => 3]])->assertCreated();
        $this->getJson('/api/v1/stock/balances', ['X-Organization-Id' => (string) $this->insp])->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/stock/balances', ['X-Organization-Id' => (string) $this->cousp])->assertJsonCount(1, 'data');
    }

    public function test_read_only_role_cannot_receive(): void
    {
        $this->actingWithRole('AUDITEUR', 'ORGANISATION', $this->insp);

        $this->getJson('/api/v1/stock/balances')->assertOk();
        $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 1]])
            ->assertStatus(403)->assertJsonPath('code', 'PERMISSION');
    }

    public function test_disabled_stock_module_hides_the_warehouse_and_refuses_operations(): void
    {
        DB::table('organization_modules')->where(['organization_id' => $this->insp, 'module_code' => 'STK'])->update(['enabled' => false]);
        $this->actingWithRole('GEST_STOCK', 'ORGANISATION', $this->insp);

        $this->getJson('/api/v1/warehouses')->assertJsonCount(0, 'data');
        $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 1]])
            ->assertStatus(403)->assertJsonPath('code', 'MODULE_INACTIF');
    }

    public function test_profile_lists_capabilities(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $caps = $this->getJson('/api/v1/me')->assertOk()->json('data.capabilities');
        foreach (['stock.read', 'stock.receive', 'stock.issue', 'request.read', 'request.execute', 'purchase.read', 'purchase.receive'] as $cap) {
            $this->assertContains($cap, $caps);
        }
        // Les capacités des autres rôles n'apparaissent pas.
        foreach (['stock.reverse', 'catalog.manage', 'request.approve', 'purchase.create', 'asset.manage', 'fleet.manage'] as $cap) {
            $this->assertNotContains($cap, $caps);
        }
    }
}
