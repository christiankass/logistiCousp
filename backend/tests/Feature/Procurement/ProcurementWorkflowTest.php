<?php

namespace Tests\Feature\Procurement;

use Illuminate\Support\Facades\DB;

/** Cycle complet d'un achat : demande d'achat, bon de commande, réceptions (RG-02, RG-04, RG-24, RG-30, RG-31). */
class ProcurementWorkflowTest extends ProcurementTestCase
{
    public function test_shortage_from_requests_module_is_taken_over_ordered_and_received_into_stock(): void
    {
        // RG-24 : une demande logistique servie en partie crée une demande d'achat en brouillon.
        $requestId = $this->requestAtFinalStep(['items' => [['product_id' => $this->paracetamol, 'qty_requested' => 120]]]);
        $this->as($this->logistician)->decide($requestId, ['decision' => 'APPROUVE', 'allow_partial' => true])->assertOk();

        // L'acheteur la retrouve dans les brouillons, complète le prix et la soumet.
        $this->as($this->buyer);
        $drafts = $this->getJson('/api/v1/purchase-requests?view=drafts')->assertOk()->assertJsonCount(1, 'data');
        $drafts->assertJsonPath('data.0.origin_request.id', $requestId)->assertJsonPath('data.0.status', 'BROUILLON');
        $prId = (int) $drafts->json('data.0.id');
        $this->assertMatchesRegularExpression('/^DA-INSP-\d{4}-000001$/', (string) $drafts->json('data.0.number'));

        $this->patchJson("/api/v1/purchase-requests/{$prId}", [
            'justification' => 'Reliquat de la demande du laboratoire',
            'items' => [['product_id' => $this->paracetamol, 'quantity' => 40, 'estimated_unit_price' => 2.5]],
        ])->assertOk()
            ->assertJsonPath('data.estimated_amount', 100)
            ->assertJsonPath('data.items.0.origin_request_id', $requestId)   // lien conservé
            ->assertJsonPath('data.can.submit', true);
        $this->postJson("/api/v1/purchase-requests/{$prId}/submit")->assertOk()
            ->assertJsonPath('data.status', 'EN_VALIDATION')
            ->assertJsonPath('data.current_step.role.code', 'RESP_LOG');

        // Circuit DEMANDE_ACHAT : le responsable logistique a créé le brouillon (RG-02)…
        $this->as($this->logistician)->decidePurchase($prId, 'APPROUVE')->assertStatus(403)->assertJsonPath('code', 'SEPARATION_TACHES');
        // … on confie donc la première étape au responsable logistique d'un autre compte.
        $otherLog = $this->owner(fn () => $this->userWith('log2@example.org', 'RESP_LOG', 'ORGANISATION', $this->insp));
        $this->as($otherLog);
        $this->getJson('/api/v1/purchase-requests?view=to_approve')->assertJsonCount(1, 'data');
        $this->decidePurchase($prId, 'APPROUVE')->assertOk()->assertJsonPath('data.current_step.role.code', 'RESP_FIN');
        $this->as($this->finance)->decidePurchase($prId, 'APPROUVE', 'Budget disponible')->assertOk()
            ->assertJsonPath('data.status', 'APPROUVEE')
            ->assertJsonPath('data.can.decide', false)
            ->assertJsonCount(2, 'data.decisions');

        // Bon de commande (sous le seuil RG-30 : fournisseur choisi directement).
        $this->as($this->buyer);
        $po = $this->postIdempotent('/api/v1/purchase-orders', [
            'purchase_request_id' => $prId, 'supplier_id' => $this->suppliers['PHARMA'], 'delivery_warehouse_id' => $this->whInsp,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'A_VALIDER')
            ->assertJsonPath('data.total_amount', 100)
            ->assertJsonPath('data.items.0.qty_ordered', 40)
            ->assertJsonPath('data.can.validate', false);
        $poId = (int) $po->json('data.id');
        $this->assertMatchesRegularExpression('/^BC-INSP-\d{4}-000001$/', (string) $po->json('data.number'));
        $this->getJson("/api/v1/purchase-requests/{$prId}")->assertJsonPath('data.status', 'COMMANDEE');

        // RG-02 : l'auteur du bon ne le valide pas.
        $this->postJson("/api/v1/purchase-orders/{$poId}/approve", ['decision' => 'APPROUVE'])->assertStatus(403);
        $this->as($this->finance);
        $this->getJson('/api/v1/purchase-orders?view=to_validate')->assertJsonCount(1, 'data');
        $this->postJson("/api/v1/purchase-orders/{$poId}/approve", ['decision' => 'APPROUVE'])->assertOk()
            ->assertJsonPath('data.status', 'VALIDE')->assertJsonPath('data.validated_by.id', $this->finance->id);
        $this->as($this->buyer)->postJson("/api/v1/purchase-orders/{$poId}/send")->assertOk()->assertJsonPath('data.status', 'ENVOYE');

        // Réception par le magasinier de l'entrepôt de livraison, en deux livraisons.
        $this->as($this->keeper);
        $this->getJson('/api/v1/purchase-orders?view=to_receive')->assertJsonCount(1, 'data');
        $line = $this->orderLines($poId)[$this->paracetamol];
        $before = $this->physicalQty($this->whInsp, $this->paracetamol);
        $expiry = now()->addYear()->toDateString();
        $this->deliver($poId, [[
            'purchase_order_item_id' => $line, 'quantity' => 25, 'qty_rejected' => 5, 'rejection_reason' => 'Cartons abîmés',
            'lot_number' => 'PC-2027', 'expiry_date' => $expiry,
        ]])->assertCreated()
            ->assertJsonPath('data.status', 'PARTIELLEMENT_RECU')
            ->assertJsonPath('data.items.0.qty_received', 25)
            ->assertJsonPath('data.items.0.qty_remaining', 15)
            ->assertJsonPath('data.deliveries.0.lines.0.lot_number', 'PC-2027')
            ->assertJsonPath('data.deliveries.0.lines.0.qty_rejected', 5);
        $this->assertSame($before + 25, $this->physicalQty($this->whInsp, $this->paracetamol));

        // Le mouvement RECEPTION pointe la ligne de livraison ; le lot garde son fournisseur et son prix.
        $movement = $this->owner(fn () => DB::table('stock_movements')->where('source_type', 'DELIVERY_ITEM')->first());
        $this->assertSame('RECEPTION', $movement->movement_type);
        $this->assertEquals(2.5, (float) $movement->unit_cost);
        $this->assertStringContainsString('BC-INSP', (string) $movement->reason);
        $lot = $this->owner(fn () => DB::table('stock_lots')->where('lot_number', 'PC-2027')->first());
        $this->assertSame($this->suppliers['PHARMA'], (int) $lot->supplier_id);

        // RG-31 : pas plus que le reste à recevoir.
        $this->deliver($poId, [['purchase_order_item_id' => $line, 'quantity' => 16, 'lot_number' => 'PC-2027', 'expiry_date' => $expiry]])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-31')->assertJsonPath('errors.0.remaining', 15);
        $this->deliver($poId, [['purchase_order_item_id' => $line, 'quantity' => 15, 'lot_number' => 'PC-2027', 'expiry_date' => $expiry]])
            ->assertCreated()->assertJsonPath('data.status', 'RECU')->assertJsonCount(2, 'data.deliveries')
            ->assertJsonPath('data.can.receive', false);
        $this->assertSame($before + 40, $this->physicalQty($this->whInsp, $this->paracetamol));
    }

    public function test_competition_is_required_above_threshold(): void
    {
        config(['sigls.procurement.quotation_threshold' => 1000]);
        $prId = $this->approvedPurchaseRequest(['items' => [['product_id' => $this->paracetamol, 'quantity' => 100, 'estimated_unit_price' => 20]]]);

        $this->as($this->buyer);
        $this->getJson("/api/v1/purchase-requests/{$prId}")->assertJsonPath('data.requires_competition', true)->assertJsonPath('data.min_quotations', 3);
        // Sans offre retenue, pas de bon de commande (RG-30).
        $this->postIdempotent('/api/v1/purchase-orders', [
            'purchase_request_id' => $prId, 'supplier_id' => $this->suppliers['PHARMA'], 'delivery_warehouse_id' => $this->whInsp,
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-30');

        $quote = fn (string $s, float $amount) => $this->postIdempotent("/api/v1/purchase-requests/{$prId}/quotations", [
            'supplier_id' => $this->suppliers[$s], 'total_amount' => $amount, 'delivery_days' => 10,
        ]);
        $quote('PHARMA', 2100)->assertCreated()->assertJsonPath('data.status', 'EN_CONSULTATION');
        $quote('PHARMA', 1900)->assertStatus(422)->assertJsonPath('errors.0.code', 'OFFRE_EN_DOUBLE');
        $medik = (int) $quote('MEDIK', 1950)->assertCreated()->json('data.quotations.0.id'); // triées par montant

        $this->postJson("/api/v1/purchase-requests/{$prId}/quotations/{$medik}/select", ['reason' => 'Moins cher'])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-30');
        $quote('SANTE', 2300)->assertCreated()->assertJsonPath('data.quotations_count', 3);
        $this->postJson("/api/v1/purchase-requests/{$prId}/quotations/{$medik}/select", ['reason' => ''])->assertStatus(400);
        $this->postJson("/api/v1/purchase-requests/{$prId}/quotations/{$medik}/select", ['reason' => 'Offre la moins chère, délai identique'])
            ->assertOk()->assertJsonPath('data.quotations.0.is_selected', true)->assertJsonPath('data.quotations.1.is_selected', false);

        // Le bon reprend le fournisseur de l'offre retenue, quel que soit celui demandé.
        $this->postIdempotent('/api/v1/purchase-orders', [
            'purchase_request_id' => $prId, 'supplier_id' => $this->suppliers['SANTE'], 'delivery_warehouse_id' => $this->whInsp,
            'lines' => [['purchase_request_item_id' => (int) $this->getJson("/api/v1/purchase-requests/{$prId}")->json('data.items.0.id'), 'unit_price' => 19.5]],
        ])->assertCreated()
            ->assertJsonPath('data.supplier.code', 'MEDIK')
            ->assertJsonPath('data.total_amount', 1950);
    }

    public function test_rejection_return_and_cancellation(): void
    {
        $id = (int) $this->as($this->buyer)->createPurchaseRequest(['submit' => true])->assertCreated()->json('data.id');

        $this->as($this->logistician);
        $this->decidePurchase($id, 'RENVOYE')->assertStatus(422)->assertJsonPath('errors.0.code', 'MOTIF_REQUIS');
        $this->decidePurchase($id, 'RENVOYE', 'Précisez la ligne budgétaire')->assertOk()->assertJsonPath('data.status', 'BROUILLON');

        $this->as($this->buyer)->patchJson("/api/v1/purchase-requests/{$id}", ['budget_line' => 'BUD-2026-01'])->assertOk();
        $this->postJson("/api/v1/purchase-requests/{$id}/submit")->assertOk();
        $this->as($this->logistician)->decidePurchase($id, 'REJETE', 'Hors budget')->assertOk()->assertJsonPath('data.status', 'REJETEE');
        $this->as($this->buyer)->postJson("/api/v1/purchase-requests/{$id}/cancel", ['reason' => 'Plus utile'])->assertStatus(409);

        // Un bon annulé rend la demande d'achat à nouveau commandable.
        $prId = $this->approvedPurchaseRequest();
        $po = (int) $this->as($this->buyer)->postIdempotent('/api/v1/purchase-orders', [
            'purchase_request_id' => $prId, 'supplier_id' => $this->suppliers['PHARMA'], 'delivery_warehouse_id' => $this->whInsp,
        ])->assertCreated()->json('data.id');
        $this->as($this->finance)->postJson("/api/v1/purchase-orders/{$po}/approve", ['decision' => 'REJETE'])->assertStatus(422);
        $this->postJson("/api/v1/purchase-orders/{$po}/approve", ['decision' => 'REJETE', 'comment' => 'Prix trop élevés'])->assertOk()
            ->assertJsonPath('data.status', 'ANNULE')->assertJsonPath('data.status_reason', 'Prix trop élevés');
        $this->as($this->buyer)->getJson("/api/v1/purchase-requests/{$prId}")->assertJsonPath('data.status', 'APPROUVEE')
            ->assertJsonPath('data.can.order', true);
    }

    public function test_partially_received_order_can_be_closed_but_not_cancelled(): void
    {
        $po = $this->sentOrder($this->approvedPurchaseRequest());
        $this->as($this->keeper);
        $lines = $this->orderLines($po);
        $this->deliver($po, [['purchase_order_item_id' => $lines[$this->gloves], 'quantity' => 50]])->assertCreated()
            ->assertJsonPath('data.status', 'PARTIELLEMENT_RECU');

        $this->as($this->buyer);
        $this->postJson("/api/v1/purchase-orders/{$po}/cancel", ['reason' => 'Erreur'])->assertStatus(409);
        $this->postJson("/api/v1/purchase-orders/{$po}/close", ['reason' => 'Fournisseur en rupture'])->assertOk()
            ->assertJsonPath('data.status', 'CLOTURE');
        $this->as($this->keeper)->deliver($po, [['purchase_order_item_id' => $lines[$this->paracetamol], 'quantity' => 1, 'lot_number' => 'X', 'expiry_date' => now()->addYear()->toDateString()]])
            ->assertStatus(409);
    }

    public function test_receipt_follows_stock_rules_for_lots(): void
    {
        $po = $this->sentOrder($this->approvedPurchaseRequest());
        $this->as($this->keeper);
        $line = $this->orderLines($po)[$this->paracetamol];

        // Produit périssable : lot et péremption obligatoires (RG-12), rien n'est enregistré sinon.
        $this->deliver($po, [['purchase_order_item_id' => $line, 'quantity' => 10]])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'LOT_REQUIS');
        $this->deliver($po, [['purchase_order_item_id' => $line, 'quantity' => 10, 'lot_number' => 'L1']])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'PEREMPTION_REQUISE');
        $this->deliver($po, [['purchase_order_item_id' => $line, 'quantity' => 10, 'qty_rejected' => 2, 'lot_number' => 'L1', 'expiry_date' => now()->addYear()->toDateString()]])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'MOTIF_REFUS_REQUIS');
        $this->assertSame(0, $this->owner(fn () => DB::table('deliveries')->count()));
        $this->getJson("/api/v1/purchase-orders/{$po}")->assertJsonPath('data.status', 'ENVOYE');
    }
}
