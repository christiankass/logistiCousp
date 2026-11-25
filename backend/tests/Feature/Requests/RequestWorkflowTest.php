<?php

namespace Tests\Feature\Requests;

use Illuminate\Support\Facades\DB;

/** Cycle complet d'une demande logistique (RG-02, RG-04, RG-20 à RG-24). */
class RequestWorkflowTest extends RequestTestCase
{
    public function test_full_lifecycle_from_draft_to_closure(): void
    {
        $this->as($this->requester);
        $created = $this->createRequest()->assertCreated()
            ->assertJsonPath('data.status', 'BROUILLON')
            ->assertJsonPath('data.items_count', 2)
            ->assertJsonPath('data.estimated_amount', 180)   // 20 × 5 + 40 × 2
            ->assertJsonPath('data.can.submit', true);
        $id = (int) $created->json('data.id');
        $this->assertMatchesRegularExpression('/^DEM-INSP-\d{4}-000001$/', (string) $created->json('data.number'));

        $this->postJson("/api/v1/requests/{$id}/submit")->assertOk()
            ->assertJsonPath('data.status', 'EN_VALIDATION')
            ->assertJsonPath('data.current_step.order', 1)
            ->assertJsonPath('data.current_step.count', 2)
            ->assertJsonPath('data.current_step.role.code', 'CHEF_SERVICE')
            ->assertJsonPath('data.can.decide', false);

        // Niveau 1 : le chef de service de la direction.
        $this->as($this->chief)->getJson('/api/v1/requests?view=to_approve')->assertJsonCount(1, 'data');
        $this->decide($id, ['decision' => 'APPROUVE', 'comment' => 'OK'])->assertOk()
            ->assertJsonPath('data.status', 'EN_VALIDATION')
            ->assertJsonPath('data.current_step.role.code', 'RESP_LOG')
            ->assertJsonPath('data.current_step.is_last', true);
        $this->assertSame(0.0, $this->reservedQty($this->whInsp, $this->paracetamol));

        // Niveau 2 : proposition FEFO, puis approbation finale avec réservation.
        $this->as($this->logistician);
        $this->getJson("/api/v1/requests/{$id}/availability")->assertOk()
            ->assertJsonPath('data.1.proposal.warehouse_id', $this->whInsp)
            ->assertJsonPath('data.1.proposal.quantity', 40)
            ->assertJsonPath('data.1.warehouses.0.qty_available', 80);
        $approved = $this->decide($id, ['decision' => 'APPROUVE'])->assertOk()
            ->assertJsonPath('data.status', 'APPROUVEE')
            ->assertJsonPath('data.items.1.qty_approved', 40)
            ->assertJsonPath('data.items.1.qty_reserved', 40)
            ->assertJsonPath('data.items.1.source_warehouse.id', $this->whInsp);
        // FEFO : le lot qui expire le premier (SOON, 30) est réservé avant LATE.
        $approved->assertJsonPath('data.items.1.reservations.0.lot_number', 'SOON')
            ->assertJsonPath('data.items.1.reservations.0.quantity', 30)
            ->assertJsonPath('data.items.1.reservations.1.lot_number', 'LATE')
            ->assertJsonPath('data.items.1.reservations.1.quantity', 10);
        $this->assertSame(40.0, $this->reservedQty($this->whInsp, $this->paracetamol));
        $this->assertSame(20.0, $this->reservedQty($this->whInsp, $this->gloves));

        // Préparation et expédition par le magasinier de l'entrepôt source.
        $this->as($this->keeper);
        $this->getJson('/api/v1/requests?view=to_execute')->assertJsonCount(1, 'data');
        $this->action($id, 'prepare')->assertOk()->assertJsonPath('data.status', 'EN_PREPARATION');
        $this->action($id, 'ship', ['carrier' => 'Camion INSP'])->assertOk()
            ->assertJsonPath('data.status', 'EXPEDIEE')
            ->assertJsonPath('data.items.1.qty_shipped', 40)
            ->assertJsonPath('data.items.1.qty_reserved', 0)
            ->assertJsonPath('data.shipments.0.status', 'EN_TRANSIT');
        $this->assertSame(40.0, $this->physicalQty($this->whInsp, $this->paracetamol));
        $this->assertSame(0.0, $this->reservedQty($this->whInsp, $this->paracetamol));
        $this->getJson('/api/v1/stock/movements?type=SORTIE_DEMANDE')->assertJsonCount(3, 'data');

        // Réception complète par le demandeur : clôture.
        $this->as($this->requester);
        $this->action($id, 'receipt')->assertOk()
            ->assertJsonPath('data.status', 'CLOTUREE')
            ->assertJsonPath('data.items.0.qty_received', 20)
            ->assertJsonPath('data.shipments.0.status', 'LIVREE');

        $history = $this->getJson("/api/v1/requests/{$id}/history")->assertOk()->json('data');
        $statuses = array_values(array_map(fn ($e) => $e['to_status'], array_filter($history, fn ($e) => $e['kind'] === 'STATUT')));
        $this->assertSame(['SOUMISE', 'EN_VALIDATION', 'APPROUVEE', 'EN_PREPARATION', 'EXPEDIEE', 'LIVREE', 'CLOTUREE'], $statuses);
        $this->assertCount(2, array_filter($history, fn ($e) => $e['kind'] === 'DECISION'));
    }

    public function test_requester_cannot_approve_own_request(): void
    {
        // Le demandeur est aussi chef de service de sa direction (RG-02).
        $this->owner(fn () => $this->grantRole($this->requester, 'CHEF_SERVICE', 'DIRECTION', $this->lab));
        $id = (int) $this->as($this->requester)->createRequest([], true)->json('data.id');

        $this->decide($id, ['decision' => 'APPROUVE'])->assertForbidden()->assertJsonPath('code', 'SEPARATION_TACHES');
    }

    public function test_only_the_current_step_approver_can_decide(): void
    {
        $id = (int) $this->as($this->requester)->createRequest([], true)->json('data.id');

        // Le responsable logistique voit la demande mais n'est pas valideur du niveau 1.
        $this->as($this->logistician)->getJson("/api/v1/requests/{$id}")->assertOk()->assertJsonPath('data.can.decide', false);
        $this->decide($id, ['decision' => 'APPROUVE'])->assertForbidden()->assertJsonPath('code', 'PERMISSION');

        // Un chef de service d'une autre direction non plus.
        $other = $this->owner(function () {
            $dept = DB::table('departments')->insertGetId(['organization_id' => $this->insp, 'code' => 'AUTRE', 'name' => 'Autre']);

            return $this->userWith('chef2@example.org', 'CHEF_SERVICE', 'DIRECTION', (int) $dept);
        });
        $this->as($other)->decide($id, ['decision' => 'APPROUVE'])->assertNotFound();
    }

    public function test_reject_and_return_require_a_reason(): void
    {
        $id = (int) $this->as($this->requester)->createRequest([], true)->json('data.id');
        $this->as($this->chief);

        $this->decide($id, ['decision' => 'REJETE'])->assertStatus(422)->assertJsonPath('errors.0.code', 'MOTIF_REQUIS');
        $this->decide($id, ['decision' => 'RENVOYE', 'comment' => 'Préciser les quantités'])->assertOk()
            ->assertJsonPath('data.status', 'BROUILLON');

        // De retour en brouillon : le demandeur corrige et soumet à nouveau.
        $this->as($this->requester);
        $this->patchJson("/api/v1/requests/{$id}", ['items' => [['product_id' => $this->gloves, 'qty_requested' => 10]]])
            ->assertOk()->assertJsonPath('data.items_count', 1);
        $this->postJson("/api/v1/requests/{$id}/submit")->assertOk()->assertJsonPath('data.status', 'EN_VALIDATION');

        $this->as($this->chief)->decide($id, ['decision' => 'REJETE', 'comment' => 'Hors budget'])->assertOk()
            ->assertJsonPath('data.status', 'REJETEE');
        $this->as($this->requester)->getJson("/api/v1/requests/{$id}/history")->assertOk()
            ->assertJsonFragment(['to_status' => 'REJETEE', 'comment' => 'Hors budget']);
    }

    public function test_final_approval_is_all_or_nothing(): void
    {
        $id = $this->requestAtFinalStep(['items' => [
            ['product_id' => $this->gloves, 'qty_requested' => 20],
            ['product_id' => $this->paracetamol, 'qty_requested' => 120],   // 80 disponibles
        ]]);
        $this->as($this->logistician);

        // Sans service partiel, une allocation incomplète est refusée (RG-21).
        $this->decide($id, ['decision' => 'APPROUVE'])->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-21');

        // Allocation au-delà du disponible : rien n'est réservé, nouvelle proposition jointe.
        $items = $this->getJson("/api/v1/requests/{$id}")->json('data.items');
        $this->decide($id, ['decision' => 'APPROUVE', 'allocation' => [
            ['item_id' => $items[0]['id'], 'warehouse_id' => $this->whInsp, 'quantity' => 20],
            ['item_id' => $items[1]['id'], 'warehouse_id' => $this->whInsp, 'quantity' => 120],
        ]])->assertStatus(409)
            ->assertJsonPath('code', 'STOCK_CHANGED')
            ->assertJsonPath('proposal.1.proposal.quantity', 80);

        $this->assertSame(0.0, $this->reservedQty($this->whInsp, $this->gloves));
        $this->assertSame(0.0, $this->reservedQty($this->whInsp, $this->paracetamol));
        $this->getJson("/api/v1/requests/{$id}")->assertJsonPath('data.status', 'EN_VALIDATION');
        $this->assertSame(1, $this->owner(fn () => DB::table('approvals')->count()));
    }

    public function test_partial_service_creates_a_procurement_need_and_leaves_a_remainder(): void
    {
        $id = $this->requestAtFinalStep(['items' => [['product_id' => $this->paracetamol, 'qty_requested' => 100]]]);

        $this->as($this->logistician)->decide($id, ['decision' => 'APPROUVE', 'allow_partial' => true])->assertOk()
            ->assertJsonPath('data.status', 'APPROUVEE')
            ->assertJsonPath('data.allow_partial', true)
            ->assertJsonPath('data.items.0.qty_approved', 80);

        // RG-24 : le reliquat (20) devient une demande d'achat en brouillon.
        $need = $this->owner(fn () => DB::table('purchase_request_items as i')
            ->join('purchase_requests as p', 'p.id', '=', 'i.purchase_request_id')
            ->where('p.origin_request_id', $id)->first(['i.quantity', 'p.status', 'p.estimated_amount']));
        $this->assertNotNull($need);
        $this->assertEquals(20, (float) $need->quantity);
        $this->assertSame('BROUILLON', $need->status);
        $this->assertEquals(40, (float) $need->estimated_amount);

        $this->as($this->keeper);
        $this->action($id, 'prepare')->assertOk();
        $this->action($id, 'ship')->assertOk();
        $this->as($this->requester)->action($id, 'receipt')->assertOk()
            ->assertJsonPath('data.status', 'PARTIELLEMENT_SERVIE')
            ->assertJsonPath('data.can.close', true);
        $this->action($id, 'close', ['reason' => 'Reliquat abandonné'])->assertOk()->assertJsonPath('data.status', 'CLOTUREE');
    }

    public function test_receipt_gap_needs_a_reason(): void
    {
        $id = $this->requestAtFinalStep();
        $this->as($this->logistician)->decide($id, ['decision' => 'APPROUVE'])->assertOk();
        $this->as($this->keeper);
        $this->action($id, 'prepare')->assertOk();
        $items = $this->action($id, 'ship')->assertOk()->json('data.items');

        $this->as($this->requester);
        $this->action($id, 'receipt', ['lines' => [['item_id' => $items[0]['id'], 'qty_received' => 18]]])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'MOTIF_ECART_REQUIS');
        $this->action($id, 'receipt', ['lines' => [['item_id' => $items[0]['id'], 'qty_received' => 25]]])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'RECU_SUPERIEUR_EXPEDIE');
        $this->action($id, 'receipt', ['lines' => [['item_id' => $items[0]['id'], 'qty_received' => 18, 'reason' => '2 boîtes abîmées']]])
            ->assertOk()
            ->assertJsonPath('data.status', 'PARTIELLEMENT_SERVIE')
            ->assertJsonPath('data.items.0.qty_received', 18)
            ->assertJsonPath('data.shipments.0.status', 'LIVREE_AVEC_ECART');
    }

    public function test_cancelling_an_approved_request_releases_the_stock(): void
    {
        $id = $this->requestAtFinalStep();
        $this->as($this->logistician)->decide($id, ['decision' => 'APPROUVE'])->assertOk();
        $this->assertSame(40.0, $this->reservedQty($this->whInsp, $this->paracetamol));

        $this->as($this->requester);
        $this->action($id, 'cancel')->assertStatus(400);
        $this->action($id, 'cancel', ['reason' => 'Besoin couvert par un don'])->assertOk()->assertJsonPath('data.status', 'ANNULEE');
        $this->assertSame(0.0, $this->reservedQty($this->whInsp, $this->paracetamol));
        $this->assertSame(0.0, $this->reservedQty($this->whInsp, $this->gloves));
    }

    public function test_expired_reservations_are_released_and_renewed_at_preparation(): void
    {
        $id = $this->requestAtFinalStep();
        $this->as($this->logistician)->decide($id, ['decision' => 'APPROUVE'])->assertOk();

        // RG-22 : réservation échue, libérée par le job.
        $this->owner(fn () => DB::table('stock_reservations')->update(['expires_at' => now()->subHour()]));
        $this->artisan('sigls:reservations-expire')->assertSuccessful();
        $this->assertSame(0.0, $this->reservedQty($this->whInsp, $this->paracetamol));

        // La préparation réserve à nouveau ce qui a été approuvé.
        $this->as($this->keeper)->action($id, 'prepare')->assertOk()->assertJsonPath('data.items.1.qty_reserved', 40);
        $this->assertSame(40.0, $this->reservedQty($this->whInsp, $this->paracetamol));
    }

    public function test_stale_version_is_refused(): void
    {
        $created = $this->as($this->requester)->createRequest();
        $id = (int) $created->json('data.id');
        $etag = (string) $created->headers->get('ETag');

        $this->patchJson("/api/v1/requests/{$id}", ['justification' => 'v2'], ['If-Match' => $etag])->assertOk()
            ->assertJsonPath('data.justification', 'v2');
        $this->patchJson("/api/v1/requests/{$id}", ['justification' => 'v3'], ['If-Match' => $etag])
            ->assertStatus(409)->assertJsonPath('code', 'VERSION');
    }

    public function test_no_workflow_configured_blocks_submission(): void
    {
        $this->owner(fn () => DB::table('workflow_definitions')->update(['is_active' => false]));

        $this->as($this->requester)->createRequest([], true)->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-04');
        $this->assertSame(0, $this->owner(fn () => DB::table('logistics_requests')->count()));
    }

    public function test_amount_threshold_selects_a_longer_workflow(): void
    {
        $this->owner(function () {
            DB::table('workflow_definitions')->update(['max_amount' => 1000]);
            $this->workflow($this->insp, [['CHEF_SERVICE', 'DIRECTION_DEMANDEUR'], ['RESP_LOG', 'ORGANISATION'], ['DG', 'ORGANISATION']], false, 1000);
        });

        $this->as($this->requester)
            ->createRequest(['items' => [['product_id' => $this->gloves, 'qty_requested' => 300]]], true)   // 1 500 USD
            ->assertCreated()->assertJsonPath('data.current_step.count', 3);
    }

    public function test_errors_are_translated(): void
    {
        $id = $this->requestAtFinalStep(['items' => [['product_id' => $this->paracetamol, 'qty_requested' => 500]]]);
        $this->as($this->logistician);

        $this->decide($id, ['decision' => 'APPROUVE'], 'en')->assertStatus(422)
            ->assertJsonPath('errors.0.message', __('requests.rules.RG-21', [], 'en'));
        $this->decide($id, ['decision' => 'APPROUVE'], 'fr')->assertStatus(422)
            ->assertJsonPath('errors.0.message', __('requests.rules.RG-21', [], 'fr'));
    }
}
