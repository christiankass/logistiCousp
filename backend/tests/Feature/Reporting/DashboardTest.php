<?php

namespace Tests\Feature\Reporting;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Requests\RequestTestCase;

class DashboardTest extends RequestTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $org, 'module_code' => 'BI']);
        }
        // Lot proche de la péremption, puis une sortie FEFO conforme (lot NEAR)
        // et une déviation (lot LATE sorti alors que NEAR était en stock).
        $this->stock($this->whInsp, $this->paracetamol, 'NEAR', now()->addDays(30)->toDateString(), 10);
        $lot = fn (string $n) => DB::table('stock_lots')->where(['product_id' => $this->paracetamol, 'lot_number' => $n])->value('id');
        foreach (['NEAR' => 2, 'LATE' => 5] as $number => $qty) {
            DB::table('stock_movements')->insert([
                'organization_id' => $this->insp, 'warehouse_id' => $this->whInsp, 'product_id' => $this->paracetamol, 'lot_id' => $lot($number),
                'movement_type' => 'SORTIE_DEMANDE', 'direction' => -1, 'quantity' => $qty, 'unit_cost' => 1, 'performed_by' => $this->logistician->id,
                'occurred_at' => now()->addMinute(),
            ]);
        }
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    public function test_the_summary_computes_the_stock_and_fefo_indicators_within_the_users_scope(): void
    {
        $data = $this->as($this->logistician)->getJson('/api/v1/dashboard/summary')->assertOk()->assertJsonPath('can.export', true)->json('data');
        $by = collect($data['indicators'])->keyBy('code');

        $this->assertSame(['stock_availability', 'stockout', 'expiring_value', 'request_satisfaction', 'processing_time', 'fefo_compliance',
            'fleet_availability', 'maintenance_rate'], $by->keys()->all());
        $this->assertSame(1, $by['stock_availability']['value']);
        $this->assertEquals(8.0, $by['expiring_value']['value']);   // 10 - 2 unités du lot NEAR à 1 USD
        $this->assertSame([1, 2], [$by['fefo_compliance']['numerator'], $by['fefo_compliance']['denominator']]);
        $this->assertSame(['WH-INSP'], array_column($data['warehouses'], 'code'));

        // Le responsable du COUSP ne voit que son organisation ; un demandeur n'a pas accès.
        $cousp = $this->as($this->outsider)->getJson('/api/v1/dashboard/summary')->assertOk()->json('data');
        $this->assertSame(['WH-COUSP'], array_column($cousp['warehouses'], 'code'));
        $this->as($this->outsider)->getJson('/api/v1/dashboard/summary?organization_id='.$this->insp)->assertOk()->assertJsonPath('data.warehouses', []);
        $this->as($this->requester)->getJson('/api/v1/dashboard/summary')->assertForbidden();
    }

    public function test_exports_are_bilingual_files_traced_in_the_audit_log(): void
    {
        $csv = $this->as($this->logistician)->get('/api/v1/reports/warehouses?format=csv', ['Accept-Language' => 'fr'])->assertOk();
        $this->assertStringStartsWith('text/csv', (string) $csv->headers->get('Content-Type'));
        $this->assertStringStartsWith("\u{FEFF}Organisation;Entrepôt;Nom;", $csv->getContent());
        $this->assertStringContainsString('INSP;WH-INSP;', $csv->getContent());

        $xlsx = $this->get('/api/v1/reports/indicators?format=xlsx', ['Accept-Language' => 'en'])->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->getContent());
        $this->assertStringContainsString('Indicators_', (string) $xlsx->headers->get('Content-Disposition'));

        // État du stock à hier : les mouvements d'aujourd'hui n'y figurent pas.
        $past = $this->get('/api/v1/reports/stock-at-date?format=csv&date='.now()->subDay()->toDateString(), ['Accept-Language' => 'en'])->assertOk();
        $this->assertSame(1, substr_count(trim($past->getContent()), "\n") + 1);

        $this->get('/api/v1/reports/nope?format=csv')->assertNotFound();
        $this->as($this->requester)->get('/api/v1/reports/warehouses?format=csv')->assertForbidden();

        $logs = $this->owner(fn () => DB::table('audit_logs')->where(['action' => 'EXPORT', 'user_id' => $this->logistician->id])->orderBy('id')->get());
        $this->assertSame(['warehouses', 'indicators', 'stock-at-date'], $logs->map(fn ($l) => json_decode($l->new_values, true)['report'])->all());
        $this->as($this->auditor())->getJson('/api/v1/audit-logs?action=EXPORT')->assertOk()->assertJsonCount(3, 'data');
    }

    private function auditor(): User
    {
        return $this->owner(function () {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $this->insp, 'module_code' => 'SOC']);

            return $this->userWith('audit@example.org', 'AUDITEUR', 'ORGANISATION', $this->insp);
        });
    }
}
