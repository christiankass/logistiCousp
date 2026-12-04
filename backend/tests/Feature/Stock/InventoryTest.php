<?php

namespace Tests\Feature\Stock;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

class InventoryTest extends StockTestCase
{
    private User $keeper;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keeper = $this->createUser($this->insp, 'mag@example.org');
        $this->grantRole($this->keeper, 'GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->manager = $this->createUser($this->insp, 'resp@example.org');
        $this->grantRole($this->manager, 'RESP_ENTREPOT', 'ENTREPOT', $this->whInsp);
        $this->stockIn($this->whInsp, $this->gloves, 'SANS-LOT', null, 100, 2);
        $this->stockIn($this->whInsp, $this->paracetamol, 'P-1', now()->addYear()->toDateString(), 50, 1);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    public function test_a_full_count_freezes_issues_then_adjusts_stock_once_validated_by_someone_else(): void
    {
        $inventory = $this->as($this->keeper)->postIdempotent('/api/v1/stock/inventories', ['warehouse_id' => $this->whInsp, 'inventory_type' => 'COMPLET'])
            ->assertCreated()->assertJsonPath('data.status', 'OUVERT')->assertJsonPath('data.warehouse_frozen', true)->assertJsonCount(2, 'data.lines');
        $id = (int) $inventory->json('data.id');
        [$gloves, $para] = collect($inventory->json('data.lines'))->sortBy('product.code')->values()->all();

        // RG-17 : sorties refusées pendant l'inventaire complet.
        $this->postIdempotent('/api/v1/stock/issues', ['warehouse_id' => $this->whInsp, 'reason' => 'Test', 'lines' => [['product_id' => $this->gloves, 'quantity' => 1]]])
            ->assertStatus(409)->assertJsonPath('code', 'ENTREPOT_GELE');
        $this->postIdempotent('/api/v1/stock/inventories', ['warehouse_id' => $this->whInsp, 'inventory_type' => 'COMPLET'])->assertStatus(409);

        $this->patchJson("/api/v1/stock/inventories/{$id}/counts", ['lines' => [['line_id' => $gloves['id'], 'qty_counted' => 96]]])->assertOk()
            ->assertJsonPath('data.status', 'COMPTAGE');
        $this->postJson("/api/v1/stock/inventories/{$id}/submit")->assertStatus(422)->assertJsonPath('errors.0.code', 'COMPTAGE_INCOMPLET');
        $this->patchJson("/api/v1/stock/inventories/{$id}/counts", ['lines' => [['line_id' => $para['id'], 'qty_counted' => 50]]])->assertOk();
        $this->postJson("/api/v1/stock/inventories/{$id}/submit")->assertStatus(422)->assertJsonPath('errors.0.code', 'MOTIF_ECART');
        $this->patchJson("/api/v1/stock/inventories/{$id}/counts", ['lines' => [['line_id' => $gloves['id'], 'qty_counted' => 96, 'variance_reason' => 'Boîtes abîmées jetées']]]);
        $this->postJson("/api/v1/stock/inventories/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'A_VALIDER')
            ->assertJsonPath('data.totals.value', -8)->assertJsonPath('data.lines.0.variance', -4);

        // RG-02 : le créateur ne valide pas.
        $this->postJson("/api/v1/stock/inventories/{$id}/validate", ['decision' => 'APPROUVE'])->assertForbidden();
        $this->as($this->manager)->postJson("/api/v1/stock/inventories/{$id}/validate", ['decision' => 'APPROUVE'])->assertOk()
            ->assertJsonPath('data.status', 'VALIDE')->assertJsonPath('data.warehouse_frozen', false);

        $this->assertSame(96.0, $this->available($this->whInsp, $this->gloves));
        $movement = $this->owner(fn () => DB::table('stock_movements')->where('source_type', 'INVENTORY_LINE')->first());
        $this->assertSame('AJUSTEMENT_NEGATIF', $movement->movement_type);
        $this->assertStringContainsString('Boîtes abîmées jetées', $movement->reason);
    }

    public function test_large_differences_need_the_finance_manager(): void
    {
        $id = (int) $this->as($this->keeper)->postIdempotent('/api/v1/stock/inventories', [
            'warehouse_id' => $this->whInsp, 'inventory_type' => 'CIBLE', 'product_ids' => [$this->gloves],
        ])->assertCreated()->assertJsonPath('data.warehouse_frozen', false)->json('data.id');
        $line = (int) $this->getJson("/api/v1/stock/inventories/{$id}")->json('data.lines.0.id');
        $this->patchJson("/api/v1/stock/inventories/{$id}/counts", ['lines' => [['line_id' => $line, 'qty_counted' => 700, 'variance_reason' => 'Palette non enregistrée']]]);
        $this->postJson("/api/v1/stock/inventories/{$id}/submit")->assertOk();

        // 600 boîtes × 2 $ = 1 200 $ > seuil de 1 000 $.
        $this->as($this->manager)->postJson("/api/v1/stock/inventories/{$id}/validate", ['decision' => 'APPROUVE'])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'VISA_FINANCIER');
        $this->as($this->manager)->postJson("/api/v1/stock/inventories/{$id}/validate", ['decision' => 'RENVOYE', 'comment' => 'Recompter la palette'])
            ->assertOk()->assertJsonPath('data.status', 'COMPTAGE')->assertJsonPath('data.status_reason', 'Recompter la palette');
        $this->as($this->keeper)->postJson("/api/v1/stock/inventories/{$id}/submit")->assertOk();

        DB::statement('RESET ROLE');
        $finance = $this->createUser($this->insp, 'fin@example.org');
        $this->grantRole($finance, 'RESP_FIN', 'ORGANISATION', $this->insp);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        $this->as($finance)->postJson("/api/v1/stock/inventories/{$id}/validate", ['decision' => 'APPROUVE'])->assertOk()
            ->assertJsonPath('data.status', 'VALIDE');
        $this->assertSame(700.0, $this->available($this->whInsp, $this->gloves));
    }

    private function as(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    private function owner(\Closure $read): mixed
    {
        DB::statement('RESET ROLE');
        $value = $read();
        DB::statement('SET ROLE '.config('sigls.database.app_role'));

        return $value;
    }

    private function stockIn(int $warehouse, int $product, string $lot, ?string $expiry, float $qty, float $cost): void
    {
        DB::table('stock_lots')->insertOrIgnore(['product_id' => $product, 'lot_number' => $lot, 'expiry_date' => $expiry]);
        DB::table('stock_movements')->insert([
            'organization_id' => DB::table('warehouses')->where('id', $warehouse)->value('organization_id'), 'warehouse_id' => $warehouse,
            'product_id' => $product, 'lot_id' => DB::table('stock_lots')->where(['product_id' => $product, 'lot_number' => $lot])->value('id'),
            'movement_type' => 'STOCK_INITIAL', 'direction' => 1, 'quantity' => $qty, 'unit_cost' => $cost, 'performed_by' => $this->keeper->id,
        ]);
    }
}
