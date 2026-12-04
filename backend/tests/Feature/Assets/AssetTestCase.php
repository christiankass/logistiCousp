<?php

namespace Tests\Feature\Assets;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Requests\RequestTestCase;

/**
 * Base des tests Patrimoine : module PAT actif dans les deux organisations,
 * une catégorie d'équipement, un gestionnaire du patrimoine (agent
 * logistique) et un approbateur des réformes (responsable financier) à
 * l'INSP, puis les requêtes sous le rôle applicatif (RLS).
 */
abstract class AssetTestCase extends RequestTestCase
{
    protected int $equipment;

    protected int $siteAntenna;

    protected User $manager;

    protected User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insert(['organization_id' => $org, 'module_code' => 'PAT']);
        }
        $this->equipment = (int) DB::table('categories')->insertGetId([
            'code' => 'INFO', 'kind' => 'EQUIPEMENT', 'name' => json_encode(['fr' => 'Informatique', 'en' => 'IT equipment']),
        ]);
        $this->siteAntenna = (int) DB::table('sites')->insertGetId([
            'organization_id' => $this->insp, 'province_id' => DB::table('provinces')->where('code', 'KN')->value('id'),
            'code' => 'GOMA', 'name' => 'Antenne de Goma', 'site_type' => 'ANTENNE',
        ]);
        $this->manager = $this->userWith('patrimoine@example.org', 'AGENT_LOG', 'ORGANISATION', $this->insp);
        $this->approver = $this->userWith('daf@example.org', 'RESP_FIN', 'ORGANISATION', $this->insp);
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    /** @param  array<string, mixed>  $overrides */
    protected function register(array $overrides = []): TestResponse
    {
        return $this->postIdempotent('/api/v1/assets', $overrides + [
            'site_id' => $this->siteInsp,
            'category_id' => $this->equipment,
            'designation' => 'Ordinateur portable',
            'brand' => 'Dell',
            'model' => 'Latitude 5440',
            'serial_number' => 'SN-001',
            'acquisition_date' => now()->subMonth()->toDateString(),
            'acquisition_value' => 1200,
        ]);
    }

    protected function registered(array $overrides = []): int
    {
        return (int) $this->as($this->manager)->register($overrides)->assertCreated()->json('data.id');
    }
}
