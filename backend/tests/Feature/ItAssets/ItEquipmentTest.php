<?php

namespace Tests\Feature\ItAssets;

use Illuminate\Support\Facades\DB;

class ItEquipmentTest extends ItTestCase
{
    public function test_it_equipment_is_registered_in_the_asset_register_with_its_technical_sheet(): void
    {
        $year = now()->format('Y');
        $r = $this->as($this->itManager)->registerIt()->assertCreated()
            ->assertJsonPath('data.inventory_number', "INSP-INSP-SIEGE-INFO-{$year}-00001")
            ->assertJsonPath('data.qr_payload', "SIGLS:PAT:INSP-INSP-SIEGE-INFO-{$year}-00001")
            ->assertJsonPath('data.it_type', 'SERVEUR')
            ->assertJsonPath('data.hostname', 'insp-srv-01')
            ->assertJsonPath('data.ip_address', '10.10.1.10')
            ->assertJsonPath('data.mac_address', 'aa:bb:cc:00:11:22')
            ->assertJsonPath('data.criticality', 'CRITIQUE')
            ->assertJsonPath('data.can.assign', true);
        $id = (int) $r->json('data.id');

        // Le même équipement figure au Patrimoine, avec son historique.
        $this->as($this->manager)->getJson("/api/v1/assets/{$id}")->assertOk()->assertJsonPath('data.events.0.type', 'CREATION');

        // Nom d'hôte unique dans l'organisation (sans tenir compte de la casse).
        $this->as($this->itManager)->registerIt(['serial_number' => 'SRV-002', 'hostname' => 'INSP-SRV-01'])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'NOM_HOTE_EN_DOUBLE');
        $this->registerIt(['serial_number' => 'SRV-003', 'hostname' => 'srv-02', 'ip_address' => 'pas-une-ip'])->assertStatus(400);

        $this->patchJson("/api/v1/it/equipment/{$id}", ['ram_gb' => 128, 'operating_system' => 'Windows Server 2022', 'location_detail' => 'Baie A'])
            ->assertOk()->assertJsonPath('data.ram_gb', 128)->assertJsonPath('data.location_detail', 'Baie A');

        $this->getJson('/api/v1/it/equipment?view=infrastructure')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/it/equipment?view=workstations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/it/equipment?view=warranty')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/it/equipment?q=10.10.1')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_assignment_to_an_agent_appears_in_my_equipment(): void
    {
        $id = $this->itRegistered(['it_type' => 'PORTABLE', 'hostname' => 'INSP-LT-001']);
        $this->postIdempotent("/api/v1/it/equipment/{$id}/assign", ['assignee_user_id' => $this->requester->id])
            ->assertOk()->assertJsonPath('data.status', 'AFFECTE')
            ->assertJsonPath('data.current_assignment.assignee.id', $this->requester->id);

        // L'agent voit son matériel sans avoir accès au registre informatique.
        $this->as($this->requester)->getJson('/api/v1/it/mine')->assertOk()
            ->assertJsonCount(1, 'data.equipment')->assertJsonPath('data.equipment.0.hostname', 'INSP-LT-001');
        $this->getJson('/api/v1/it/equipment')->assertForbidden();
        $this->getJson("/api/v1/it/equipment/{$id}")->assertNotFound();

        $this->as($this->itManager)->postJson("/api/v1/it/equipment/{$id}/return", ['condition' => 'BON'])
            ->assertOk()->assertJsonPath('data.status', 'DISPONIBLE');
        $this->as($this->requester)->getJson('/api/v1/it/mine')->assertOk()->assertJsonCount(0, 'data.equipment');
    }

    public function test_readers_and_other_organisations(): void
    {
        $id = $this->itRegistered();
        // Le responsable financier consulte (it.read) sans gérer.
        $this->as($this->approver)->getJson("/api/v1/it/equipment/{$id}")->assertOk()->assertJsonPath('data.can.edit', false);
        $this->registerIt(['serial_number' => 'X', 'hostname' => 'x'])->assertForbidden();
        $this->as($this->outsider)->getJson("/api/v1/it/equipment/{$id}")->assertNotFound();
    }

    public function test_the_module_must_be_active(): void
    {
        $this->owner(fn () => DB::table('organization_modules')->where(['organization_id' => $this->insp, 'module_code' => 'INF'])->update(['enabled' => false]));
        $this->as($this->itManager)->registerIt()->assertForbidden()->assertJsonPath('code', 'MODULE_INACTIF');
        $this->as($this->requester)->getJson('/api/v1/it/mine')->assertForbidden()->assertJsonPath('code', 'MODULE_INACTIF');
    }

    public function test_it_faults_are_maintenance_tickets(): void
    {
        $id = $this->itRegistered();
        $this->owner(fn () => DB::table('organization_modules')->insert(['organization_id' => $this->insp, 'module_code' => 'MNT']));
        $this->as($this->requester)->postIdempotent('/api/v1/maintenance/tickets', ['asset_id' => $id, 'description' => 'Le serveur ne démarre plus'])
            ->assertCreated();
        $this->as($this->itManager)->getJson("/api/v1/it/equipment/{$id}")->assertOk()
            ->assertJsonPath('data.status', 'EN_PANNE')->assertJsonCount(1, 'data.tickets');
        $this->getJson('/api/v1/it/overview')->assertOk()->assertJsonPath('data.open_tickets', 1)
            ->assertJsonPath('data.equipment.infrastructure', 1);
        // Le responsable informatique affecte la réparation (maintenance.manage).
        $ticket = (int) $this->getJson("/api/v1/it/equipment/{$id}")->json('data.tickets.0.id');
        $this->getJson("/api/v1/maintenance/tickets/{$ticket}")->assertOk()->assertJsonPath('data.can.assign', true);
    }

    public function test_it_module_needs_the_asset_module(): void
    {
        $platform = $this->owner(fn () => $this->userWith('root@example.org', 'ADMIN', 'PLATEFORME', null));
        $this->as($platform)->patchJson("/api/v1/admin/organizations/{$this->insp}/modules/PAT", ['enabled' => false])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'MODULE_DEPENDANT');
        $this->patchJson("/api/v1/admin/organizations/{$this->insp}/modules/INF", ['enabled' => false])->assertOk();
        $this->patchJson("/api/v1/admin/organizations/{$this->insp}/modules/PAT", ['enabled' => false])->assertOk();
        $this->patchJson("/api/v1/admin/organizations/{$this->insp}/modules/INF", ['enabled' => true])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'MODULE_PREREQUIS');
    }
}
