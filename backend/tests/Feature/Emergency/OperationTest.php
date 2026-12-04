<?php

namespace Tests\Feature\Emergency;

use Illuminate\Support\Facades\DB;

class OperationTest extends EmergencyTestCase
{
    public function test_coordinator_opens_an_operation_and_logistics_is_notified(): void
    {
        $id = $this->openOperation();
        $this->getJson("/api/v1/emergencies/{$id}")->assertOk()
            ->assertJsonPath('data.code', 'URG-'.now()->format('Y').'-CHOLERA-KN')->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.can.manage', true)->assertJsonPath('data.can.preempt', true);
        $notes = $this->notificationsOf($this->outsider);
        $this->assertCount(1, $notes);
        $this->assertSame('URGENCE', $notes[0]->category);
        $this->assertStringContainsString('URG-', $notes[0]->title);

        // L'INSP n'a pas le module : l'opération n'existe pas pour lui.
        $this->as($this->logistician)->getJson("/api/v1/emergencies/{$id}")->assertNotFound();
        // Le demandeur du terrain la voit mais ne la pilote pas.
        $this->as($this->field)->getJson("/api/v1/emergencies/{$id}")->assertOk()->assertJsonPath('data.can.manage', false);
        $this->postJson("/api/v1/emergencies/{$id}/status", ['status' => 'DESESCALADE'])->assertForbidden();
    }

    public function test_mobilization_uses_the_short_emergency_workflow_rg50(): void
    {
        $op = $this->openOperation();
        $this->as($this->outsider)->postJson("/api/v1/emergencies/{$op}/needs", ['product_id' => $this->gloves, 'qty_needed' => 60])->assertOk();
        $requestId = (int) $this->mobilize($op, 40)->assertCreated()->json('data.request_id');
        $this->getJson("/api/v1/requests/{$requestId}")->assertOk()
            ->assertJsonPath('data.status', 'EN_VALIDATION')->assertJsonPath('data.priority', 'URGENTE')->assertJsonPath('data.emergency_operation_id', $op);

        // Une seule étape : le coordonnateur approuve et réserve en priorité 1.
        $this->as($this->coordinator)->decide($requestId, ['decision' => 'APPROUVE'])->assertOk()->assertJsonPath('data.status', 'APPROUVEE');
        $priority = $this->owner(fn () => DB::table('stock_reservations')->where('status', 'ACTIVE')->value('priority'));
        $this->assertSame(1, (int) $priority);

        $this->getJson("/api/v1/emergencies/{$op}")->assertJsonPath('data.needs.0.qty_needed', 60)
            ->assertJsonPath('data.needs.0.qty_approved', 40)->assertJsonPath('data.requests.0.id', $requestId);
    }

    public function test_preemption_takes_back_ordinary_reservations_and_feeds_emergency_requests_rg50(): void
    {
        $victim = $this->approvedOrdinaryRequest(80);
        $op = $this->openOperation();

        $this->as($this->outsider)->postIdempotent("/api/v1/emergencies/{$op}/preempt", ['warehouse_id' => $this->whCousp, 'product_id' => $this->gloves, 'quantity' => 50])
            ->assertForbidden();
        $this->as($this->coordinator)->postIdempotent("/api/v1/emergencies/{$op}/preempt", ['warehouse_id' => $this->whCousp, 'product_id' => $this->gloves, 'quantity' => 50])
            ->assertOk()->assertJsonPath('data.held', '50.000')->assertJsonCount(1, 'data.released_requests');

        // La demande ordinaire repasse en arbitrage, son auteur est prévenu.
        $this->as($this->field)->getJson("/api/v1/requests/{$victim}")->assertJsonPath('data.status', 'EN_VALIDATION');
        $this->assertSame(0.0, (float) $this->owner(fn () => DB::table('request_items')->where('request_id', $victim)->value('qty_reserved')));
        $this->assertSame(['request.approved', 'emergency.preempted'], array_column($this->notificationsOf($this->field), 'template_key'));
        $this->assertSame(50.0, $this->reservedQty($this->whCousp, $this->gloves));

        // La demande d'urgence puise dans le stock retenu ; le reliquat reste retenu.
        $requestId = (int) $this->as($this->outsider)->mobilize($op, 30)->json('data.request_id');
        $this->as($this->coordinator)->decide($requestId, ['decision' => 'APPROUVE'])->assertOk();
        $this->getJson("/api/v1/emergencies/{$op}")->assertJsonPath('data.holds.0.quantity', 20);
        $this->assertSame(50.0, $this->reservedQty($this->whCousp, $this->gloves));

        // Clôture : bilan obligatoire, le stock retenu est libéré.
        $this->postJson("/api/v1/emergencies/{$op}/status", ['status' => 'CLOTUREE', 'closing_notes' => 'court'])->assertStatus(422);
        $this->postJson("/api/v1/emergencies/{$op}/status", ['status' => 'CLOTUREE', 'closing_notes' => 'Épidémie maîtrisée, 3 semaines sans cas.'])
            ->assertOk()->assertJsonPath('data.status', 'CLOTUREE')->assertJsonCount(0, 'data.holds');
        $this->assertSame(30.0, $this->reservedQty($this->whCousp, $this->gloves));
        $this->mobilize($op, 5)->assertStatus(409);
    }

    public function test_requests_being_picked_are_never_preempted(): void
    {
        $victim = $this->approvedOrdinaryRequest(80);
        $this->owner(fn () => DB::table('logistics_requests')->where('id', $victim)->update(['status' => 'EN_PREPARATION']));
        $op = $this->openOperation();
        $this->as($this->coordinator)->postIdempotent("/api/v1/emergencies/{$op}/preempt", ['warehouse_id' => $this->whCousp, 'product_id' => $this->gloves, 'quantity' => 50])
            ->assertOk()->assertJsonPath('data.held', '20.000')->assertJsonCount(0, 'data.released_requests');
        $this->postIdempotent("/api/v1/emergencies/{$op}/preempt", ['warehouse_id' => $this->whCousp, 'product_id' => $this->gloves, 'quantity' => 5])
            ->assertStatus(409)->assertJsonPath('code', 'STOCK_INSUFFISANT');
    }

    public function test_team_deployment_and_report_rg51(): void
    {
        $op = $this->openOperation();
        $from = now()->subDays(9)->toDateString();
        $this->as($this->outsider)->postJson("/api/v1/emergencies/{$op}/teams", [
            'user_id' => $this->field->id, 'team_role' => 'EPIDEMIOLOGIE', 'deployed_from' => $from,
        ])->assertOk()->assertJsonPath('data.team.0.active', true);
        $this->postJson("/api/v1/emergencies/{$op}/teams", [
            'user_id' => $this->field->id, 'team_role' => 'LOGISTIQUE', 'deployed_from' => now()->toDateString(),
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'DEJA_DEPLOYE');
        $this->postJson("/api/v1/emergencies/{$op}/teams", [
            'user_id' => $this->logistician->id, 'team_role' => 'LOGISTIQUE', 'deployed_from' => $from,
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'AGENT_INVALIDE');
        $this->assertSame('emergency.deployed', $this->notificationsOf($this->field)[0]->template_key);
        $this->postJson("/api/v1/emergencies/{$op}/teams/release", [
            'user_id' => $this->field->id, 'deployed_from' => $from, 'deployed_to' => now()->subDays(5)->toDateString(),
        ])->assertOk()->assertJsonPath('data.team.0.active', false);

        $this->getJson("/api/v1/emergencies/{$op}/report")->assertOk()
            ->assertJsonPath('data.team.people', 1)->assertJsonPath('data.team.person_days', 5);
    }
}
