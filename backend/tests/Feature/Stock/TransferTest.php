<?php

namespace Tests\Feature\Stock;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

class TransferTest extends StockTestCase
{
    private User $logistician;

    private User $manager;

    private User $receiver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logistician = $this->createUser($this->insp, 'log@example.org');
        $this->grantRole($this->logistician, 'AGENT_LOG', 'ENTREPOT', $this->whInsp);
        $this->grantRole($this->logistician, 'GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->manager = $this->createUser($this->insp, 'resp@example.org');
        $this->grantRole($this->manager, 'RESP_ENTREPOT', 'ENTREPOT', $this->whInsp);
        $this->receiver = $this->createUser($this->cousp, 'mag.cousp@example.org');
        $this->grantRole($this->receiver, 'GEST_STOCK', 'ENTREPOT', $this->whCousp);
        foreach (['P-SOON' => [now()->addMonths(3), 30], 'P-LATE' => [now()->addYears(2), 50]] as $lot => [$expiry, $qty]) {
            DB::table('stock_lots')->insert(['product_id' => $this->paracetamol, 'lot_number' => $lot, 'expiry_date' => $expiry->toDateString()]);
            DB::table('stock_movements')->insert([
                'organization_id' => $this->insp, 'warehouse_id' => $this->whInsp, 'product_id' => $this->paracetamol,
                'lot_id' => DB::table('stock_lots')->where('lot_number', $lot)->value('id'), 'movement_type' => 'STOCK_INITIAL', 'direction' => 1,
                'quantity' => $qty, 'unit_cost' => 0.5, 'performed_by' => $this->logistician->id,
            ]);
        }
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    public function test_an_insp_to_cousp_transfer_goes_through_validation_shipping_and_receipt_with_a_transit_loss(): void
    {
        Sanctum::actingAs($this->logistician);
        $this->getJson('/api/v1/stock/transfers/options')->assertOk()->assertJsonFragment(['code' => 'WH-COUSP', 'organization_code' => 'COUSP']);
        $created = $this->postIdempotent('/api/v1/stock/transfers', [
            'source_warehouse_id' => $this->whInsp, 'dest_warehouse_id' => $this->whCousp, 'submit' => true,
            'lines' => [['product_id' => $this->paracetamol, 'quantity' => 40]],
        ])->assertCreated()->assertJsonPath('data.status', 'A_VALIDER')->assertJsonPath('data.validation_blocked', false);
        $id = (int) $created->json('data.id');
        // FEFO : le lot qui expire le premier part d'abord.
        $this->assertEquals([['P-SOON', 30], ['P-LATE', 10]], array_map(fn ($l) => [$l['lot_number'], $l['qty_shipped']], $created->json('data.lines')));
        $this->assertSame(1, $this->owner(fn () => DB::table('notifications')->where(['user_id' => $this->manager->id, 'template_key' => 'transfer.to_validate'])->count()));

        $this->postJson("/api/v1/stock/transfers/{$id}/validate", ['decision' => 'APPROUVE'])->assertForbidden();
        Sanctum::actingAs($this->manager);
        $this->postJson("/api/v1/stock/transfers/{$id}/validate", ['decision' => 'APPROUVE'])->assertOk()->assertJsonPath('data.status', 'VALIDE');

        Sanctum::actingAs($this->logistician);
        $this->postIdempotent("/api/v1/stock/transfers/{$id}/ship", [])->assertOk()->assertJsonPath('data.status', 'EXPEDIE');
        $this->assertSame(40.0, 80.0 - $this->available($this->whInsp, $this->paracetamol));

        // Le gestionnaire du COUSP voit le transfert de l'INSP et le réceptionne.
        Sanctum::actingAs($this->receiver);
        $lines = $this->getJson('/api/v1/stock/transfers?view=incoming')->assertOk()->assertJsonCount(1, 'data')->json('data');
        $this->assertSame($id, $lines[0]['id']);
        $detail = $this->getJson("/api/v1/stock/transfers/{$id}")->assertOk()->assertJsonPath('data.can.receive', true)->json('data.lines');
        $body = ['lines' => [
            ['line_id' => $detail[0]['id'], 'qty_received' => 30],
            ['line_id' => $detail[1]['id'], 'qty_received' => 8],
        ]];
        $this->postIdempotent("/api/v1/stock/transfers/{$id}/receive", $body)->assertStatus(422)->assertJsonPath('errors.0.code', 'MOTIF_ECART');
        $body['lines'][1]['discrepancy_reason'] = 'Deux boîtes écrasées pendant le transport';
        $this->postIdempotent("/api/v1/stock/transfers/{$id}/receive", $body)->assertOk()->assertJsonPath('data.status', 'RECU_AVEC_ECART');

        $this->assertSame(38.0, $this->available($this->whCousp, $this->paracetamol));
        $entry = $this->owner(fn () => DB::table('stock_movements')->where(['movement_type' => 'TRANSFERT_ENTREE', 'warehouse_id' => $this->whCousp])->orderBy('id')->first());
        $this->assertSame($this->cousp, (int) $entry->organization_id);
        $this->assertSame(0.5, (float) $entry->unit_cost);
        $this->assertSame(1, $this->owner(fn () => DB::table('notifications')->where(['user_id' => $this->logistician->id, 'template_key' => 'transfer.discrepancy'])->count()));
    }

    public function test_a_transfer_cannot_take_more_than_is_available_and_stays_invisible_to_unrelated_warehouses(): void
    {
        Sanctum::actingAs($this->logistician);
        $this->postIdempotent('/api/v1/stock/transfers', [
            'source_warehouse_id' => $this->whInsp, 'dest_warehouse_id' => $this->whCousp,
            'lines' => [['product_id' => $this->paracetamol, 'quantity' => 81]],
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'STOCK_INSUFFISANT');
        $id = (int) $this->postIdempotent('/api/v1/stock/transfers', [
            'source_warehouse_id' => $this->whInsp, 'dest_warehouse_id' => $this->whCousp,
            'lines' => [['product_id' => $this->paracetamol, 'quantity' => 5]],
        ])->assertCreated()->assertJsonPath('data.status', 'BROUILLON')->json('data.id');

        // Le destinataire voit le transfert qui le concerne, sans pouvoir le réceptionner avant l'expédition ;
        // un entrepôt sans rapport ne le voit pas.
        Sanctum::actingAs($this->receiver);
        $this->getJson("/api/v1/stock/transfers/{$id}")->assertOk()->assertJsonPath('data.can.receive', false);

        DB::statement('RESET ROLE');
        $other = $this->createOrganization('PROV');
        DB::table('organization_modules')->insert(['organization_id' => $other, 'module_code' => 'STK']);
        $stranger = $this->createUser($other, 'prov@example.org');
        $this->grantRole($stranger, 'RESP_LOG', 'ORGANISATION', $other);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($stranger);
        $this->getJson("/api/v1/stock/transfers/{$id}")->assertNotFound();

        Sanctum::actingAs($this->logistician);
        $this->postJson("/api/v1/stock/transfers/{$id}/cancel", ['reason' => 'Erreur de destination'])->assertOk()->assertJsonPath('data.status', 'ANNULE');
    }

    private function owner(\Closure $read): mixed
    {
        DB::statement('RESET ROLE');
        $value = $read();
        DB::statement('SET ROLE '.config('sigls.database.app_role'));

        return $value;
    }
}
