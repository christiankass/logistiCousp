<?php

namespace Tests\Feature\Fleet;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Requests\RequestTestCase;

/**
 * Base des tests Parc automobile : module FLT actif, un gestionnaire du
 * parc (agent logistique), deux chauffeurs dont un avec un compte, et un
 * véhicule assuré et contrôlé, puis les requêtes sous sigls_app (RLS).
 */
abstract class FleetTestCase extends RequestTestCase
{
    protected User $fleetManager;

    protected User $driverUser;

    protected int $driver;

    protected int $otherDriver;

    protected int $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insert(['organization_id' => $org, 'module_code' => 'FLT']);
        }
        $this->fleetManager = $this->userWith('parc@example.org', 'AGENT_LOG', 'ORGANISATION', $this->insp);
        $this->driverUser = $this->userWith('chauffeur@example.org', 'CHAUFFEUR', 'SITE', $this->siteInsp);
        $this->driver = $this->newDriver('Jean Chauffeur', 'PC-001', $this->driverUser->id);
        $this->otherDriver = $this->newDriver('Paul Volant', 'PC-002', null);
        $this->vehicle = $this->newVehicle('1234AB01');
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    protected function newDriver(string $name, string $license, ?int $userId): int
    {
        return (int) DB::table('drivers')->insertGetId([
            'organization_id' => $this->insp, 'user_id' => $userId, 'full_name' => $name, 'license_number' => $license,
            'license_categories' => 'B', 'license_valid_to' => now()->addYears(3)->toDateString(),
        ]);
    }

    protected function newVehicle(string $plate, bool $documents = true): int
    {
        $id = (int) DB::table('vehicles')->insertGetId([
            'organization_id' => $this->insp, 'plate_number' => $plate, 'brand' => 'Toyota', 'model' => 'Land Cruiser',
            'vehicle_type' => '4X4', 'fuel_type' => 'DIESEL', 'current_odometer_km' => 10000, 'home_site_id' => $this->siteInsp,
        ]);
        if ($documents) {
            foreach (['ASSURANCE', 'CONTROLE_TECHNIQUE'] as $type) {
                DB::table('vehicle_documents')->insert([
                    'vehicle_id' => $id, 'doc_type' => $type, 'valid_from' => now()->subMonth()->toDateString(), 'valid_to' => now()->addYear()->toDateString(),
                ]);
            }
        }

        return $id;
    }

    protected function requestMission(int $dayOffset = 1, int $days = 2): TestResponse
    {
        return $this->postIdempotent('/api/v1/missions', [
            'origin_site_id' => $this->siteInsp, 'purpose' => 'Supervision de la campagne', 'destination' => 'Matadi',
            'planned_start' => now()->addDays($dayOffset)->startOfDay()->toIso8601String(),
            'planned_end' => now()->addDays($dayOffset + $days)->startOfDay()->toIso8601String(),
        ]);
    }

    protected function plannedMission(int $dayOffset = 1, ?int $vehicle = null, ?int $driver = null): int
    {
        $id = (int) $this->as($this->requester)->requestMission($dayOffset)->assertCreated()->json('data.id');
        $this->as($this->fleetManager)->postJson("/api/v1/missions/{$id}/plan", [
            'vehicle_id' => $vehicle ?? $this->vehicle, 'driver_id' => $driver ?? $this->driver,
        ])->assertOk()->assertJsonPath('data.status', 'PLANIFIEE');

        return $id;
    }
}
