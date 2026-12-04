<?php

namespace Tests\Feature\Fleet;

use Illuminate\Support\Facades\DB;

class MissionTest extends FleetTestCase
{
    public function test_full_mission_lifecycle_updates_the_vehicle(): void
    {
        $id = (int) $this->as($this->requester)->requestMission()->assertCreated()
            ->assertJsonPath('data.status', 'DEMANDEE')->assertJsonPath('data.can.plan', false)->json('data.id');
        $this->assertStringStartsWith('MIS-INSP-', (string) $this->getJson("/api/v1/missions/{$id}")->json('data.number'));
        $this->postJson("/api/v1/missions/{$id}/plan", ['vehicle_id' => $this->vehicle, 'driver_id' => $this->driver])->assertForbidden();

        $this->as($this->fleetManager)->getJson("/api/v1/missions/{$id}")->assertOk()
            ->assertJsonPath('data.can.plan', true)->assertJsonPath('data.candidates.vehicles.0.unavailable', null);
        $this->getJson('/api/v1/missions?view=to_plan')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/missions/{$id}/plan", ['vehicle_id' => $this->vehicle, 'driver_id' => $this->driver])
            ->assertOk()->assertJsonPath('data.vehicle.plate_number', '1234AB01')->assertJsonPath('data.driver.full_name', 'Jean Chauffeur');

        // Le chauffeur désigné voit sa mission et la conduit.
        $this->as($this->driverUser)->getJson('/api/v1/missions?view=driving')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/missions/{$id}/start", ['odometer_start' => 9990])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'ODOMETRE_DEPART');
        $this->postJson("/api/v1/missions/{$id}/start", ['odometer_start' => 10005, 'fuel_start_l' => 60])
            ->assertOk()->assertJsonPath('data.status', 'EN_COURS')->assertJsonPath('data.can.finish', true);
        $this->owner(fn () => $this->assertSame('EN_MISSION', DB::table('vehicles')->where('id', $this->vehicle)->value('status')));

        // RG-43 : compteur au retour ≥ départ.
        $this->postJson("/api/v1/missions/{$id}/finish", ['odometer_end' => 10000])->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-43');
        $this->postJson("/api/v1/missions/{$id}/finish", ['odometer_end' => 10355])
            ->assertOk()->assertJsonPath('data.status', 'TERMINEE')->assertJsonPath('data.distance_km', 350);
        $this->owner(function () {
            $v = DB::table('vehicles')->where('id', $this->vehicle)->first();
            $this->assertSame('DISPONIBLE', $v->status);
            $this->assertSame(10355, (int) $v->current_odometer_km);
        });

        $this->as($this->fleetManager)->postJson("/api/v1/missions/{$id}/close")->assertOk()->assertJsonPath('data.status', 'CLOTUREE');
    }

    public function test_rg44_expired_insurance_makes_the_vehicle_unavailable(): void
    {
        $old = $this->owner(fn () => $this->newVehicle('9999ZZ01', false));
        $this->owner(fn () => DB::table('vehicle_documents')->insert([
            'vehicle_id' => $old, 'doc_type' => 'CONTROLE_TECHNIQUE', 'valid_from' => now()->subYear()->toDateString(), 'valid_to' => now()->addYear()->toDateString(),
        ]));
        $id = (int) $this->as($this->requester)->requestMission()->json('data.id');
        $this->as($this->fleetManager)->getJson("/api/v1/missions/{$id}")
            ->assertJsonPath('data.candidates.vehicles.1.unavailable', 'DOCUMENTS');
        $this->postJson("/api/v1/missions/{$id}/plan", ['vehicle_id' => $old, 'driver_id' => $this->driver])
            ->assertStatus(409)->assertJsonPath('code', 'VEHICULE_INDISPONIBLE')->assertJsonPath('errors.0.code', 'RG-44')
            ->assertJsonPath('errors.0.message', 'Documents manquants ou expirés pendant la mission : assurance.');

        // Une assurance enregistrée rend le véhicule disponible.
        $this->postJson("/api/v1/vehicles/{$old}/documents", [
            'doc_type' => 'ASSURANCE', 'reference' => 'SONAS-2026', 'valid_from' => now()->toDateString(), 'valid_to' => now()->addYear()->toDateString(),
        ])->assertCreated()->assertJsonPath('data.missing_documents', []);
        $this->postJson("/api/v1/missions/{$id}/plan", ['vehicle_id' => $old, 'driver_id' => $this->driver])->assertOk();
    }

    public function test_rg42_no_overlapping_missions_for_a_vehicle_or_a_driver(): void
    {
        $this->plannedMission(1);
        $id = (int) $this->as($this->requester)->requestMission(2)->json('data.id');
        $this->as($this->fleetManager)->postJson("/api/v1/missions/{$id}/plan", ['vehicle_id' => $this->vehicle, 'driver_id' => $this->otherDriver])
            ->assertStatus(409)->assertJsonPath('code', 'VEHICULE_INDISPONIBLE')->assertJsonPath('errors.0.code', 'RG-42');
        $other = $this->owner(fn () => $this->newVehicle('5555CD01'));
        $this->postJson("/api/v1/missions/{$id}/plan", ['vehicle_id' => $other, 'driver_id' => $this->driver])
            ->assertStatus(409)->assertJsonPath('code', 'DEJA_AFFECTE');
        $this->postJson("/api/v1/missions/{$id}/plan", ['vehicle_id' => $other, 'driver_id' => $this->otherDriver])->assertOk();

        // Après la période, le même véhicule est libre.
        $this->plannedMission(10);
    }

    public function test_reject_and_cancel_need_a_reason(): void
    {
        $id = (int) $this->as($this->requester)->requestMission()->json('data.id');
        $this->as($this->fleetManager)->postJson("/api/v1/missions/{$id}/reject", ['reason' => ''])->assertStatus(400);
        $this->postJson("/api/v1/missions/{$id}/reject", ['reason' => 'Pas de véhicule'])
            ->assertOk()->assertJsonPath('data.status', 'REJETEE')->assertJsonPath('data.status_reason', 'Pas de véhicule');

        $id2 = (int) $this->as($this->requester)->requestMission()->json('data.id');
        $this->postJson("/api/v1/missions/{$id2}/cancel", ['reason' => 'Report'])->assertOk()->assertJsonPath('data.status', 'ANNULEE');
    }

    public function test_other_organisation_cannot_see_the_mission(): void
    {
        $id = (int) $this->as($this->requester)->requestMission()->json('data.id');
        $this->as($this->outsider)->getJson("/api/v1/missions/{$id}")->assertNotFound();
    }
}
