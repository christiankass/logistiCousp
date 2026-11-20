<?php

namespace Tests\Feature\Stock;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** E4 : réceptions (US-401), sorties FEFO (US-403, US-404), annulations (US-405). */
class StockOperationsTest extends StockTestCase
{
    public function test_receipt_creates_lots_and_updates_balances(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $res = $this->receive($this->whInsp, [
            ['product_id' => $this->gloves, 'quantity' => 100, 'unit_cost' => 5],
            ['product_id' => $this->paracetamol, 'quantity' => 40, 'lot_number' => 'P-1', 'expiry_date' => now()->addYear()->toDateString(), 'unit_cost' => 2],
        ])->assertCreated();

        $res->assertJsonCount(2, 'data.movements')
            ->assertJsonPath('data.movements.0.movement_type', 'RECEPTION')
            ->assertJsonPath('data.movements.0.lot.lot_number', 'SANS-LOT')
            ->assertJsonPath('data.movements.1.lot.lot_number', 'P-1');
        $this->assertSame(100.0, $this->available($this->whInsp, $this->gloves));
        $this->assertSame(40.0, $this->available($this->whInsp, $this->paracetamol));
    }

    public function test_weighted_average_cost_is_recomputed(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 10, 'unit_cost' => 4]])->assertCreated();
        $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 30, 'unit_cost' => 8]])->assertCreated();

        $this->getJson('/api/v1/stock/balances?by=lot&product_id='.$this->gloves)
            ->assertOk()
            ->assertJsonPath('data.0.qty_physical', 40)
            ->assertJsonPath('data.0.avg_unit_cost', 7)
            ->assertJsonPath('data.0.stock_value', 280);
    }

    public function test_lot_tracked_product_requires_lot_and_expiry(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $this->receive($this->whInsp, [['product_id' => $this->paracetamol, 'quantity' => 5]])
            ->assertStatus(422)->assertJsonPath('code', 'REGLE_METIER')->assertJsonPath('errors.0.code', 'LOT_REQUIS');
        $this->receive($this->whInsp, [['product_id' => $this->paracetamol, 'quantity' => 5, 'lot_number' => 'X']])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'PEREMPTION_REQUISE');
        $this->receive($this->whInsp, [['product_id' => $this->paracetamol, 'quantity' => 5, 'lot_number' => 'X', 'expiry_date' => now()->subDay()->toDateString()]])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'LOT_EXPIRE');
    }

    public function test_product_requiring_qc_enters_quarantine_and_is_not_available(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->receive($this->whInsp, [['product_id' => $this->vaccine, 'quantity' => 10, 'lot_number' => 'V-1', 'expiry_date' => now()->addYear()->toDateString()]])
            ->assertCreated();

        $this->getJson('/api/v1/stock/balances?by=lot&product_id='.$this->vaccine)
            ->assertJsonPath('data.0.lot.status', 'QUARANTAINE')
            ->assertJsonPath('data.0.qty_physical', 10)
            ->assertJsonPath('data.0.qty_available', 0);
        $this->postIdempotent('/api/v1/stock/issues', [
            'warehouse_id' => $this->whInsp, 'reason' => 'Test', 'lines' => [['product_id' => $this->vaccine, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('code', 'STOCK_INSUFFISANT');
    }

    public function test_issue_follows_fefo_across_lots(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->receive($this->whInsp, [
            ['product_id' => $this->paracetamol, 'quantity' => 30, 'lot_number' => 'LATE', 'expiry_date' => now()->addYears(2)->toDateString()],
            ['product_id' => $this->paracetamol, 'quantity' => 20, 'lot_number' => 'SOON', 'expiry_date' => now()->addMonths(3)->toDateString()],
        ])->assertCreated();

        $res = $this->postIdempotent('/api/v1/stock/issues', [
            'warehouse_id' => $this->whInsp, 'reason' => 'Consommation du laboratoire',
            'lines' => [['product_id' => $this->paracetamol, 'quantity' => 25]],
        ])->assertCreated();

        $res->assertJsonCount(2, 'data.movements')
            ->assertJsonPath('data.movements.0.lot.lot_number', 'SOON')
            ->assertJsonPath('data.movements.0.quantity', 20)
            ->assertJsonPath('data.movements.1.lot.lot_number', 'LATE')
            ->assertJsonPath('data.movements.1.quantity', 5)
            ->assertJsonPath('data.movements.0.direction', -1);
        $this->assertSame(25.0, $this->available($this->whInsp, $this->paracetamol));
    }

    public function test_choosing_another_lot_than_fefo_requires_a_reason(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->receive($this->whInsp, [
            ['product_id' => $this->paracetamol, 'quantity' => 10, 'lot_number' => 'SOON', 'expiry_date' => now()->addMonths(3)->toDateString()],
            ['product_id' => $this->paracetamol, 'quantity' => 10, 'lot_number' => 'LATE', 'expiry_date' => now()->addYears(2)->toDateString()],
        ]);
        DB::statement('RESET ROLE');
        $late = (int) DB::table('stock_lots')->where('lot_number', 'LATE')->value('id');
        DB::statement('SET ROLE '.config('sigls.database.app_role'));

        $body = ['warehouse_id' => $this->whInsp, 'reason' => 'Mission', 'lines' => [['product_id' => $this->paracetamol, 'quantity' => 2, 'lot_id' => $late]]];
        $this->postIdempotent('/api/v1/stock/issues', $body)
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-13');

        $body['lines'][0]['fefo_deviation_reason'] = 'Lot SOON réservé au programme élargi';
        $this->postIdempotent('/api/v1/stock/issues', $body)
            ->assertCreated()->assertJsonPath('data.movements.0.lot.lot_number', 'LATE');
    }

    public function test_issue_beyond_available_stock_is_refused_and_writes_nothing(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 80]]);

        $this->postIdempotent('/api/v1/stock/issues', [
            'warehouse_id' => $this->whInsp, 'reason' => 'Distribution',
            'lines' => [['product_id' => $this->gloves, 'quantity' => 50], ['product_id' => $this->gloves, 'quantity' => 50]],
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STOCK_INSUFFISANT')
            ->assertJsonPath('errors.0.field', 'lines.1.quantity')
            ->assertJsonPath('errors.0.available', 30)
            ->assertJsonPath('errors.0.message', 'Gants nitrile M : 30 disponible(s), 50 demandé(s) à l\'entrepôt WH-INSP.');

        $this->assertSame(80.0, $this->available($this->whInsp, $this->gloves));
    }

    public function test_issue_requires_a_reason(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->postIdempotent('/api/v1/stock/issues', [
            'warehouse_id' => $this->whInsp, 'lines' => [['product_id' => $this->gloves, 'quantity' => 1]],
        ])->assertStatus(400)->assertJsonPath('errors.0.field', 'reason');
    }

    public function test_frozen_warehouse_refuses_issues(): void
    {
        DB::table('warehouses')->where('id', $this->whInsp)->update(['is_frozen' => true]);
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $this->postIdempotent('/api/v1/stock/issues', [
            'warehouse_id' => $this->whInsp, 'reason' => 'Test', 'lines' => [['product_id' => $this->gloves, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('code', 'ENTREPOT_GELE');
    }

    public function test_reversal_restores_the_balance_once(): void
    {
        $this->actingWithRole('RESP_ENTREPOT', 'ENTREPOT', $this->whInsp);
        $id = $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 12]])->json('data.movements.0.id');

        $this->postIdempotent("/api/v1/stock/movements/{$id}/reverse", ['reason' => 'Saisie en double'])
            ->assertCreated()
            ->assertJsonPath('data.movements.0.movement_type', 'ANNULATION')
            ->assertJsonPath('data.movements.0.direction', -1)
            ->assertJsonPath('data.movements.0.reversal_of_id', $id);
        $this->assertSame(0.0, $this->available($this->whInsp, $this->gloves));

        $this->postIdempotent("/api/v1/stock/movements/{$id}/reverse", ['reason' => 'Encore'])
            ->assertStatus(409)->assertJsonPath('code', 'ETAT_INVALIDE');

        $this->getJson('/api/v1/stock/movements?product_id='.$this->gloves)
            ->assertJsonPath('data.1.id', $id)
            ->assertJsonPath('data.1.reversed_by_id', $this->getJson('/api/v1/stock/movements?type=ANNULATION')->json('data.0.id'));
    }

    public function test_reversing_a_receipt_already_consumed_is_refused(): void
    {
        $this->actingWithRole('RESP_ENTREPOT', 'ENTREPOT', $this->whInsp);
        $id = $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 10]])->json('data.movements.0.id');
        $this->postIdempotent('/api/v1/stock/issues', [
            'warehouse_id' => $this->whInsp, 'reason' => 'Distribution', 'lines' => [['product_id' => $this->gloves, 'quantity' => 6]],
        ])->assertCreated();

        $this->postIdempotent("/api/v1/stock/movements/{$id}/reverse", ['reason' => 'Erreur'])
            ->assertStatus(409)->assertJsonPath('code', 'STOCK_INSUFFISANT');
    }

    public function test_stock_keeper_cannot_reverse(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $id = $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 1]])->json('data.movements.0.id');

        $this->postIdempotent("/api/v1/stock/movements/{$id}/reverse", ['reason' => 'Erreur'])
            ->assertStatus(403)->assertJsonPath('code', 'PERMISSION');
    }

    public function test_same_idempotency_key_records_the_receipt_once(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $key = (string) Str::uuid();
        $body = ['warehouse_id' => $this->whInsp, 'lines' => [['product_id' => $this->gloves, 'quantity' => 7]]];

        $this->postIdempotent('/api/v1/stock/receipts', $body, $key)->assertCreated();
        $this->postIdempotent('/api/v1/stock/receipts', $body, $key)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame(7.0, $this->available($this->whInsp, $this->gloves));
    }

    public function test_errors_are_translated_in_english(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->postIdempotent('/api/v1/stock/issues', [
            'warehouse_id' => $this->whInsp, 'reason' => 'Test', 'lines' => [['product_id' => $this->gloves, 'quantity' => 1500.5]],
        ], null, 'en')
            ->assertStatus(409)
            ->assertJsonPath('title', 'Insufficient stock')
            ->assertJsonPath('errors.0.message', 'Nitrile gloves M: 0 available, 1,500.5 requested at warehouse WH-INSP.');
    }
}
