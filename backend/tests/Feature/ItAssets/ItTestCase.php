<?php

namespace Tests\Feature\ItAssets;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Assets\AssetTestCase;

/**
 * Base des tests Parc informatique : modules PAT et INF actifs dans les
 * deux organisations, un responsable informatique à l'INSP, un fournisseur
 * et un bon de commande pour rattacher les achats.
 */
abstract class ItTestCase extends AssetTestCase
{
    protected User $itManager;

    protected int $supplier;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insert(['organization_id' => $org, 'module_code' => 'INF']);
        }
        $this->itManager = $this->userWith('informatique@example.org', 'RESP_INFO', 'ORGANISATION', $this->insp);
        $this->supplier = (int) DB::table('suppliers')->insertGetId(['code' => 'KIN-INFO', 'name' => 'Kin Informatique']);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    /** @param  array<string, mixed>  $overrides */
    protected function registerIt(array $overrides = []): TestResponse
    {
        return $this->postIdempotent('/api/v1/it/equipment', $overrides + [
            'site_id' => $this->siteInsp,
            'category_id' => $this->equipment,
            'it_type' => 'SERVEUR',
            'designation' => 'Serveur de fichiers',
            'brand' => 'Dell',
            'model' => 'PowerEdge R650',
            'serial_number' => 'SRV-001',
            'hostname' => 'insp-srv-01',
            'ip_address' => '10.10.1.10',
            'mac_address' => 'AA-BB-CC-00-11-22',
            'ram_gb' => 64,
            'storage_gb' => 4000,
            'criticality' => 'CRITIQUE',
            'warranty_end' => now()->addDays(30)->toDateString(),
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    protected function itRegistered(array $overrides = []): int
    {
        return (int) $this->as($this->itManager)->registerIt($overrides)->assertCreated()->json('data.id');
    }

    /** @param  array<string, mixed>  $overrides */
    protected function license(array $overrides = []): TestResponse
    {
        return $this->postIdempotent('/api/v1/it/licenses', $overrides + [
            'organization_id' => $this->insp,
            'name' => 'Microsoft 365',
            'publisher' => 'Microsoft',
            'license_type' => 'ABONNEMENT',
            'license_key' => 'SECRET-KEY-123',
            'seats' => 2,
            'valid_from' => now()->subMonth()->toDateString(),
            'valid_to' => now()->addYear()->toDateString(),
            'supplier_id' => $this->supplier,
        ]);
    }
}
