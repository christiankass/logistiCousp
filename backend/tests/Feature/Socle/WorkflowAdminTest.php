<?php

namespace Tests\Feature\Socle;

use App\Modules\Core\Models\User;

class WorkflowAdminTest extends SocleTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->userWith('admin@example.org', 'ADMIN', 'ORGANISATION', $this->insp);
    }

    public function test_the_administrator_adds_a_high_amount_workflow_without_overlap(): void
    {
        $list = $this->as($this->admin)->getJson('/api/v1/admin/workflows')->assertOk()->assertJsonCount(1, 'data');
        $standard = $list->json('data.0');
        $this->assertSame(['CHEF_SERVICE', 'RESP_LOG'], array_column($standard['steps'], 'approver_role'));

        $body = [
            'organization_id' => $this->insp, 'document_type' => 'DEMANDE_LOGISTIQUE', 'name' => 'Montant élevé', 'min_amount' => 1000,
            'steps' => [
                ['name' => 'Chef de service', 'approver_role' => 'CHEF_SERVICE', 'scope_resolution' => 'DIRECTION_DEMANDEUR'],
                ['name' => 'Directeur général', 'approver_role' => 'DG', 'scope_resolution' => 'ORGANISATION', 'sla_hours' => 48],
            ],
        ];
        // Le circuit standard couvre déjà tous les montants (0 → ∞).
        $this->as($this->admin)->postIdempotent('/api/v1/admin/workflows', $body)->assertStatus(422)
            ->assertJsonPath('errors.0.code', 'CHEVAUCHEMENT');

        $this->as($this->admin)->patchJson("/api/v1/admin/workflows/{$standard['id']}", ['max_amount' => 1000])->assertOk()
            ->assertJsonPath('data.max_amount', 1000);
        $created = $this->as($this->admin)->postIdempotent('/api/v1/admin/workflows', $body)->assertCreated();
        $created->assertJsonPath('data.steps.1.approver_role', 'DG')->assertJsonPath('data.steps.1.sla_hours', 48);

        // Une demande de 1 000 $ ou plus suit désormais le nouveau circuit.
        $this->as($this->requester)->createRequest(['items' => [['product_id' => $this->gloves, 'qty_requested' => 100], ['product_id' => $this->paracetamol, 'qty_requested' => 300]]], true)
            ->assertCreated();
        $this->as($this->admin)->getJson("/api/v1/audit-logs?entity=workflow_definitions&user_id={$this->admin->id}")->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_a_step_already_used_cannot_be_removed_but_can_be_reordered(): void
    {
        $standard = $this->as($this->admin)->getJson('/api/v1/admin/workflows')->json('data.0');
        $this->requestAtFinalStep();
        [$chief, $logistics] = $standard['steps'];

        $this->as($this->admin)->patchJson("/api/v1/admin/workflows/{$standard['id']}", ['steps' => [
            ['id' => $logistics['id'], 'name' => 'Logistique', 'approver_role' => 'RESP_LOG', 'scope_resolution' => 'ORGANISATION'],
        ]])->assertStatus(422)->assertJsonPath('errors.0.code', 'ETAPE_UTILISEE');

        $this->as($this->admin)->patchJson("/api/v1/admin/workflows/{$standard['id']}", ['steps' => [
            ['id' => $chief['id'], 'name' => 'Chef', 'approver_role' => 'CHEF_SERVICE', 'scope_resolution' => 'DIRECTION_DEMANDEUR', 'sla_hours' => 24],
            ['name' => 'Finances', 'approver_role' => 'RESP_FIN', 'scope_resolution' => 'ORGANISATION'],
            ['id' => $logistics['id'], 'name' => 'Logistique', 'approver_role' => 'RESP_LOG', 'scope_resolution' => 'ORGANISATION'],
        ]])->assertOk()
            ->assertJsonPath('data.steps.1.approver_role', 'RESP_FIN')
            ->assertJsonPath('data.steps.2.id', $logistics['id'])
            ->assertJsonPath('data.steps.0.in_use', true);
    }

    public function test_only_administrators_manage_workflows(): void
    {
        $this->as($this->logistician)->getJson('/api/v1/admin/workflows')->assertForbidden();
    }
}
