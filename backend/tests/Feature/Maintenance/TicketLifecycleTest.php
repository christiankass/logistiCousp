<?php

namespace Tests\Feature\Maintenance;

use Illuminate\Support\Facades\DB;

class TicketLifecycleTest extends MaintenanceTestCase
{
    public function test_breakdown_repair_and_validation_restore_the_asset_rg45(): void
    {
        $created = $this->as($this->requester)->report()->assertCreated()
            ->assertJsonPath('data.status', 'OUVERT')->assertJsonPath('data.target.kind', 'ASSET')
            ->assertJsonPath('data.previous_status', 'DISPONIBLE');
        $this->assertMatchesRegularExpression('/^MNT-INSP-\d{4}-\d{6}$/', $created->json('data.number'));
        $id = (int) $created->json('data.id');
        $this->assertSame('EN_PANNE', $this->assetStatus());

        $detail = $this->as($this->fleetManager)->getJson("/api/v1/maintenance/tickets/{$id}")->assertOk()->assertJsonPath('data.can.assign', true);
        $this->assertContains($this->technician->id, array_column($detail->json('data.technicians'), 'id'));
        $this->assertNotContains($this->requester->id, array_column($detail->json('data.technicians'), 'id'));
        $this->act($id, 'assign', ['technician_id' => $this->technician->id])->assertOk()->assertJsonPath('data.status', 'AFFECTE');
        $this->as($this->technician)->act($id, 'start')->assertOk()->assertJsonPath('data.status', 'EN_COURS');
        $this->assertSame('EN_REPARATION', $this->assetStatus());

        // Pièce achetée à l'extérieur, puis attente et reprise.
        $this->postIdempotent("/api/v1/maintenance/tickets/{$id}/parts", ['description' => 'Dalle LCD 14"', 'quantity' => 1, 'unit_cost' => 85])
            ->assertCreated()->assertJsonPath('data.parts.0.source', 'EXTERNE')->assertJsonPath('data.parts_cost', 85);
        $this->act($id, 'hold')->assertOk()->assertJsonPath('data.status', 'EN_ATTENTE_PIECES');
        $this->act($id, 'resolve', ['resolution_notes' => 'x'])->assertStatus(400);
        $this->act($id, 'resume')->assertOk()->assertJsonPath('data.status', 'EN_COURS');
        $this->act($id, 'resolve', ['resolution_notes' => 'Dalle remplacée, tests OK', 'labor_cost' => 20])
            ->assertOk()->assertJsonPath('data.status', 'RESOLU')->assertJsonPath('data.total_cost', 105)
            ->assertJsonPath('data.can.validate', false);

        $this->as($this->fleetManager)->getJson('/api/v1/maintenance/tickets?view=to_validate')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->act($id, 'validate', ['decision' => 'APPROUVE'])->assertOk()->assertJsonPath('data.status', 'VALIDE')
            ->assertJsonPath('data.validated_by.id', $this->fleetManager->id);
        $this->assertSame('DISPONIBLE', $this->assetStatus());
    }

    public function test_parts_from_stock_are_issued_fefo_with_their_cost(): void
    {
        $id = $this->ticketInProgress();
        // Le technicien n'a pas le droit de sortir du stock.
        $this->as($this->technician)->postIdempotent("/api/v1/maintenance/tickets/{$id}/parts", [
            'warehouse_id' => $this->whInsp, 'product_id' => $this->gloves, 'quantity' => 2,
        ])->assertForbidden();
        $this->assertSame(100.0, $this->physicalQty($this->whInsp, $this->gloves));

        $this->as($this->logistician)->postIdempotent("/api/v1/maintenance/tickets/{$id}/parts", [
            'warehouse_id' => $this->whInsp, 'product_id' => $this->gloves, 'quantity' => 2,
        ])->assertCreated()->assertJsonPath('data.parts.0.source', 'STOCK')->assertJsonPath('data.parts.0.quantity', 2)
            ->assertJsonPath('data.parts.0.unit_cost', 1);
        $this->assertSame(98.0, $this->physicalQty($this->whInsp, $this->gloves));
        $reason = $this->owner(fn () => DB::table('stock_movements')->orderByDesc('id')->value('reason'));
        $this->assertStringContainsString('MNT-INSP-', (string) $reason);
    }

    public function test_the_validator_is_neither_the_technician_nor_the_resolver_rg02(): void
    {
        $id = (int) $this->as($this->requester)->report()->json('data.id');
        $this->as($this->logistician)->act($id, 'assign', ['external_provider' => 'Info Services SARL'])->assertOk();
        $this->act($id, 'start')->assertOk();
        $this->act($id, 'resolve', ['resolution_notes' => 'Réparé par le prestataire'])->assertOk()
            ->assertJsonPath('data.validation_blocked', true);
        $this->act($id, 'validate', ['decision' => 'APPROUVE'])->assertForbidden()->assertJsonPath('code', 'SEPARATION_TACHES');

        // Rejet motivé : retour en cours.
        $this->as($this->fleetManager)->act($id, 'validate', ['decision' => 'REJETE'])->assertStatus(422);
        $this->act($id, 'validate', ['decision' => 'REJETE', 'comment' => 'L\'écran scintille encore'])->assertOk()
            ->assertJsonPath('data.status', 'EN_COURS')->assertJsonPath('data.status_reason', 'L\'écran scintille encore');
        $this->assertSame('EN_REPARATION', $this->assetStatus());
    }

    public function test_vehicle_breakdown_immobilizes_it_until_cancelled(): void
    {
        $id = (int) $this->as($this->driverUser)->report(['asset_id' => null, 'vehicle_id' => $this->vehicle, 'description' => 'Bruit au freinage'])
            ->assertCreated()->assertJsonPath('data.target.kind', 'VEHICLE')->json('data.id');
        $this->assertSame('EN_MAINTENANCE', $this->vehicleStatus());

        // Le véhicule ne peut pas partir en mission (RG-44/statut).
        $mission = (int) $this->as($this->requester)->requestMission()->json('data.id');
        $this->as($this->fleetManager)->postJson("/api/v1/missions/{$mission}/plan", ['vehicle_id' => $this->vehicle, 'driver_id' => $this->driver])
            ->assertStatus(409);

        $this->act($id, 'cancel', ['reason' => 'Doublon du signalement précédent'])->assertOk()->assertJsonPath('data.status', 'ANNULE');
        $this->assertSame('DISPONIBLE', $this->vehicleStatus());
        $this->act($id, 'start')->assertStatus(409);
    }

    public function test_a_second_breakdown_on_the_same_asset_is_refused(): void
    {
        $this->as($this->requester)->report()->assertCreated();
        $this->report()->assertStatus(409);
    }

    public function test_assignment_requires_a_technician_of_the_site(): void
    {
        $id = (int) $this->as($this->requester)->report()->json('data.id');
        $this->as($this->requester)->act($id, 'assign', ['technician_id' => $this->technician->id])->assertForbidden();
        $this->as($this->fleetManager)->act($id, 'assign', ['technician_id' => $this->requester->id])->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'TECHNICIEN_INVALIDE');
        $this->act($id, 'assign', [])->assertStatus(422)->assertJsonPath('errors.0.code', 'INTERVENANT_REQUIS');
    }

    public function test_tickets_are_scoped_by_site_and_organisation(): void
    {
        $id = (int) $this->as($this->requester)->report()->json('data.id');
        $this->as($this->outsider)->getJson("/api/v1/maintenance/tickets/{$id}")->assertNotFound();
        $this->getJson('/api/v1/maintenance/tickets')->assertOk()->assertJsonCount(0, 'data');
        $this->as($this->technician)->getJson('/api/v1/maintenance/tickets?view=all')->assertOk()->assertJsonPath('data.0.id', $id);
    }
}
