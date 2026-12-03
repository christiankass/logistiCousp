<?php

namespace Tests\Feature\Maintenance;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class PreventivePlanTest extends MaintenanceTestCase
{
    public function test_km_plan_generates_one_ticket_and_advances_on_validation(): void
    {
        $this->as($this->fleetManager)->postJson('/api/v1/maintenance/plans', [
            'vehicle_id' => $this->vehicle, 'name' => 'Vidange et filtres', 'interval_km' => 5000, 'last_done_km' => 4000,
        ])->assertCreated();
        $plans = $this->getJson('/api/v1/maintenance/plans')->assertOk();
        $plans->assertJsonPath('data.0.next_due_km', 9000)->assertJsonPath('data.0.due', 'OVERDUE');

        $run = $this->postJson('/api/v1/maintenance/plans/run')->assertCreated()->assertJsonPath('data.created', 1);
        $this->postJson('/api/v1/maintenance/plans/run')->assertCreated()->assertJsonPath('data.created', 0);
        $id = (int) $run->json('data.ids.0');
        $this->getJson("/api/v1/maintenance/tickets/{$id}")->assertOk()->assertJsonPath('data.ticket_type', 'PREVENTIVE')
            ->assertJsonPath('data.plan.name', 'Vidange et filtres');
        // Un entretien préventif n'immobilise le véhicule qu'au début des travaux.
        $this->assertSame('DISPONIBLE', $this->vehicleStatus());

        $this->act($id, 'assign', ['technician_id' => $this->technician->id])->assertOk();
        $this->as($this->technician)->act($id, 'start')->assertOk();
        $this->assertSame('EN_MAINTENANCE', $this->vehicleStatus());
        $this->act($id, 'resolve', ['resolution_notes' => 'Vidange faite'])->assertOk();
        $this->as($this->fleetManager)->act($id, 'validate', ['decision' => 'APPROUVE'])->assertOk();
        $this->assertSame('DISPONIBLE', $this->vehicleStatus());
        $this->getJson('/api/v1/maintenance/plans')->assertJsonPath('data.0.last_done_km', 10000)
            ->assertJsonPath('data.0.next_due_km', 15000)->assertJsonPath('data.0.due', 'OK');
    }

    public function test_plan_rules(): void
    {
        $this->as($this->fleetManager)->postJson('/api/v1/maintenance/plans', ['asset_id' => $this->asset, 'name' => 'Révision', 'interval_km' => 100])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'KM_VEHICULE');
        $this->postJson('/api/v1/maintenance/plans', ['asset_id' => $this->asset, 'name' => 'Révision'])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'INTERVALLE_REQUIS');
        $this->as($this->requester)->postJson('/api/v1/maintenance/plans', ['asset_id' => $this->asset, 'name' => 'Révision', 'interval_days' => 90])
            ->assertForbidden();
    }

    public function test_daily_job_creates_due_date_tickets(): void
    {
        $this->as($this->fleetManager)->postJson('/api/v1/maintenance/plans', [
            'asset_id' => $this->asset, 'name' => 'Dépoussiérage', 'interval_days' => 30, 'last_done_at' => now()->subDays(40)->toDateString(),
        ])->assertCreated();
        DB::statement('RESET ROLE');
        Artisan::call('sigls:maintenance-due');
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
        $ticket = $this->owner(fn () => DB::table('maintenance_tickets')->first());
        $this->assertSame('PREVENTIVE', $ticket->ticket_type);
        $this->assertSame($this->logistician->id, (int) $ticket->reported_by);
        $this->assertSame('DISPONIBLE', $this->assetStatus());
    }
}
