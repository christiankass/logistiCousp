<?php

namespace Tests\Feature\Stock;

use App\Modules\Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Base des tests Stocks : deux organisations (INSP, COUSP) avec le module
 * STK, un petit catalogue, puis les requêtes sous le rôle applicatif
 * sigls_app, comme en production (RLS appliquée).
 */
abstract class StockTestCase extends TestCase
{
    use RefreshDatabase;

    protected int $insp;

    protected int $cousp;

    protected int $whInsp;

    protected int $whCousp;

    protected int $gloves;

    protected int $paracetamol;

    protected int $vaccine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insp = $this->createOrganization('INSP');
        $this->cousp = $this->createOrganization('COUSP', 'COUSP');
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insert(['organization_id' => $org, 'module_code' => 'STK']);
        }
        $this->whInsp = (int) DB::table('warehouses')->where('code', 'WH-INSP')->value('id');
        $this->whCousp = (int) DB::table('warehouses')->where('code', 'WH-COUSP')->value('id');

        $cat = DB::table('categories')->insertGetId(['code' => 'EPI', 'kind' => 'EPI', 'name' => json_encode(['fr' => 'EPI', 'en' => 'PPE'])]);
        $this->gloves = $this->product('GANT-M', 'Gants nitrile M', 'Nitrile gloves M', $cat);
        $this->paracetamol = $this->product('PARA-500', 'Paracétamol 500 mg', 'Paracetamol 500 mg', $cat, perishable: true);
        $this->vaccine = $this->product('VAC-01', 'Vaccin test', 'Test vaccine', $cat, perishable: true, qc: true);
    }

    protected function tearDown(): void
    {
        DB::statement('RESET ROLE');
        parent::tearDown();
    }

    protected function product(string $code, string $fr, string $en, int $category, bool $perishable = false, bool $qc = false, int $minShelfLife = 0): int
    {
        return (int) DB::table('products')->insertGetId([
            'code' => $code, 'name' => json_encode(['fr' => $fr, 'en' => $en]), 'category_id' => $category,
            'unit_code' => 'BTE', 'is_perishable' => $perishable, 'is_lot_tracked' => $perishable,
            'requires_qc' => $qc, 'min_shelf_life_days' => $minShelfLife,
        ]);
    }

    /** Crée un utilisateur avec un rôle sur un périmètre, puis bascule sur sigls_app. */
    protected function actingWithRole(string $role, string $scopeType, ?int $scopeId, string $email = 'u@example.org'): User
    {
        DB::statement('RESET ROLE');
        $user = $this->createUser($this->insp, $email);
        $this->grantRole($user, $role, $scopeType, $scopeId);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        Sanctum::actingAs($user);

        return $user;
    }

    /** @param  array<string, mixed>  $body */
    protected function postIdempotent(string $uri, array $body, ?string $key = null, string $locale = ''): TestResponse
    {
        return $this->postJson($uri, $body, ['Idempotency-Key' => $key ?? (string) Str::uuid(), 'Accept-Language' => $locale]);
    }

    /** @param  list<array<string, mixed>>  $lines */
    protected function receive(int $warehouse, array $lines, string $type = 'RECEPTION'): TestResponse
    {
        return $this->postIdempotent('/api/v1/stock/receipts', ['warehouse_id' => $warehouse, 'movement_type' => $type, 'lines' => $lines]);
    }

    protected function available(int $warehouse, int $product): float
    {
        DB::statement('RESET ROLE');
        $qty = (float) DB::table('v_stock_by_product')->where(['warehouse_id' => $warehouse, 'product_id' => $product])->value('qty_available');
        DB::statement('SET ROLE '.config('sigls.database.app_role'));

        return $qty;
    }
}
