<?php

namespace Tests\Feature\Fleet;

class VehicleTest extends FleetTestCase
{
    public function test_vehicle_register_and_unique_plate(): void
    {
        $this->as($this->fleetManager)->postJson('/api/v1/vehicles', [
            'plate_number' => ' 4321 kn 01 ', 'home_site_id' => $this->siteInsp, 'vehicle_type' => 'PICKUP', 'fuel_type' => 'DIESEL',
        ])->assertCreated()->assertJsonPath('data.plate_number', '4321 KN 01')
            ->assertJsonPath('data.missing_documents', ['ASSURANCE', 'CONTROLE_TECHNIQUE'])
            ->assertJsonPath('data.available_for_missions', false);
        $this->postJson('/api/v1/vehicles', [
            'plate_number' => '4321 KN 01', 'home_site_id' => $this->siteInsp, 'vehicle_type' => 'PICKUP', 'fuel_type' => 'DIESEL',
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'IMMATRICULATION_EN_DOUBLE');

        $this->getJson('/api/v1/vehicles')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('can.manage', true);
        $this->as($this->requester)->postJson('/api/v1/vehicles', [
            'plate_number' => 'XYZ1', 'home_site_id' => $this->siteInsp, 'vehicle_type' => 'MOTO', 'fuel_type' => 'ESSENCE',
        ])->assertForbidden();
    }

    public function test_rg43_fuel_consumption_anomaly(): void
    {
        $this->as($this->fleetManager);
        $fuel = fn (float $liters, int $km) => $this->postIdempotent('/api/v1/fuel-records', [
            'vehicle_id' => $this->vehicle, 'liters' => $liters, 'odometer_km' => $km, 'unit_price' => 2900, 'station' => 'Total Gombe',
        ]);
        $fuel(50, 10000)->assertCreated()->assertJsonPath('data.anomaly', null);
        $fuel(40, 10400)->assertCreated()->assertJsonPath('data.anomaly', null);   // 10 L/100
        $fuel(44, 10800)->assertCreated()->assertJsonPath('data.anomaly', null);   // 11 L/100 (+10 %)
        $fuel(80, 11200)->assertCreated()                                         // 20 L/100 (+90 %)
            ->assertJsonPath('data.anomaly.consumption', 20)->assertJsonPath('data.anomaly.average', 10.5);
        $fuel(30, 11100)->assertStatus(422)->assertJsonPath('errors.0.code', 'ODOMETRE_RECUL');

        $this->getJson("/api/v1/vehicles/{$this->vehicle}")->assertOk()
            ->assertJsonPath('data.current_odometer_km', 11200)
            ->assertJsonPath('data.fuel_records.0.anomaly', true)
            ->assertJsonPath('data.fuel_records.1.anomaly', false)
            ->assertJsonPath('data.average_l_per_100km', 13.67);
    }

    public function test_driver_records_fuel_during_his_mission(): void
    {
        $id = $this->plannedMission();
        $this->as($this->driverUser)->postJson("/api/v1/missions/{$id}/start", ['odometer_start' => 10000])->assertOk();
        $this->postIdempotent('/api/v1/fuel-records', ['vehicle_id' => $this->vehicle, 'mission_id' => $id, 'liters' => 30, 'odometer_km' => 10120])
            ->assertCreated();
        $this->getJson("/api/v1/missions/{$id}")->assertJsonCount(1, 'data.fuel_records');
    }

    public function test_drivers_list_and_creation(): void
    {
        $this->as($this->fleetManager)->getJson('/api/v1/drivers')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson('/api/v1/drivers', [
            'organization_id' => $this->insp, 'full_name' => 'Marie Route', 'license_number' => 'PC-003',
            'license_categories' => 'B,C', 'license_valid_to' => now()->subDay()->toDateString(),
        ])->assertCreated();
        $this->getJson('/api/v1/drivers')->assertJsonPath('data.0.license_expired', false)->assertJsonPath('data.1.full_name', 'Marie Route')
            ->assertJsonPath('data.1.license_expired', true);
        $this->postJson('/api/v1/drivers', [
            'organization_id' => $this->insp, 'full_name' => 'Doublon', 'license_number' => 'PC-003', 'license_categories' => 'B', 'license_valid_to' => '2030-01-01',
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'PERMIS_EN_DOUBLE');
    }
}
