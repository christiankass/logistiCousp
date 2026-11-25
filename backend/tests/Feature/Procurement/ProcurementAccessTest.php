<?php

namespace Tests\Feature\Procurement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Droits du module Approvisionnement (RG-01, RG-02) et référentiel fournisseurs. */
class ProcurementAccessTest extends ProcurementTestCase
{
    public function test_other_organization_and_requesters_cannot_see_or_create(): void
    {
        $id = (int) $this->as($this->buyer)->createPurchaseRequest()->assertCreated()->json('data.id');

        $this->as($this->outsider);
        $this->getJson("/api/v1/purchase-requests/{$id}")->assertNotFound();
        $this->getJson('/api/v1/purchase-requests')->assertOk()->assertJsonCount(0, 'data');
        $this->createPurchaseRequest()->assertStatus(403);

        // Le demandeur d'une direction n'a pas accès aux achats.
        $this->as($this->requester);
        $this->getJson("/api/v1/purchase-requests/{$id}")->assertNotFound();
        $this->createPurchaseRequest()->assertStatus(403);
    }

    public function test_module_must_be_enabled(): void
    {
        $this->owner(fn () => DB::table('organization_modules')
            ->where(['organization_id' => $this->insp, 'module_code' => 'ACH'])->update(['enabled' => false]));
        $this->as($this->buyer)->createPurchaseRequest()->assertStatus(403)->assertJsonPath('code', 'MODULE_INACTIF');
    }

    public function test_only_keepers_of_the_delivery_warehouse_receive(): void
    {
        $po = $this->sentOrder($this->approvedPurchaseRequest());
        $line = $this->orderLines($po)[$this->gloves];

        // Un magasinier d'un autre entrepôt de la même organisation : refusé.
        $other = $this->owner(function () {
            $site = DB::table('sites')->where('code', 'INSP-SIEGE')->value('id');
            $wh = DB::table('warehouses')->insertGetId([
                'organization_id' => $this->insp, 'site_id' => $site, 'code' => 'WH-INSP-2', 'name' => 'Annexe', 'warehouse_type' => 'SITE',
            ]);

            return $this->userWith('mag2@example.org', 'GEST_STOCK', 'ENTREPOT', (int) $wh);
        });
        $this->as($other)->deliver($po, [['purchase_order_item_id' => $line, 'quantity' => 1]])->assertStatus(403);
        // L'acheteur ne réceptionne pas non plus (pas de purchase.receive).
        $this->as($this->buyer)->deliver($po, [['purchase_order_item_id' => $line, 'quantity' => 1]])->assertStatus(403);

        $this->as($this->keeper)->getJson("/api/v1/purchase-orders/{$po}")->assertOk()->assertJsonPath('data.can.receive', true);
    }

    public function test_suppliers_are_managed_by_procurement_roles(): void
    {
        $this->as($this->keeper);
        $this->getJson('/api/v1/suppliers')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('can.manage', false);
        $this->postJson('/api/v1/suppliers', ['code' => 'NEW', 'name' => 'Nouveau'])->assertStatus(403);

        $this->as($this->buyer);
        $created = $this->postJson('/api/v1/suppliers', ['code' => 'lab-kin', 'name' => 'Labo Kinshasa', 'email' => 'contact@labo.cd'])
            ->assertCreated()->assertJsonPath('data.code', 'LAB-KIN');
        $this->postJson('/api/v1/suppliers', ['code' => 'LAB-KIN', 'name' => 'Doublon'])
            ->assertStatus(422)->assertJsonPath('errors.0.code', 'CODE_EN_DOUBLE');
        $this->patchJson('/api/v1/suppliers/'.$created->json('data.id'), ['is_active' => false])->assertOk()->assertJsonPath('data.is_active', false);

        // Un fournisseur inactif ne peut pas remettre d'offre.
        $prId = $this->approvedPurchaseRequest();
        $this->as($this->buyer)->postIdempotent("/api/v1/purchase-requests/{$prId}/quotations", [
            'supplier_id' => $created->json('data.id'), 'total_amount' => 100,
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'FOURNISSEUR_INVALIDE');
    }

    public function test_messages_are_translated(): void
    {
        $prId = $this->approvedPurchaseRequest();
        $po = $this->sentOrder($prId);
        $this->as($this->keeper);
        $line = $this->orderLines($po)[$this->gloves];

        $fr = $this->deliver($po, [['purchase_order_item_id' => $line, 'quantity' => 999]])->assertStatus(422);
        $this->assertStringContainsString('reste à recevoir', (string) $fr->json('errors.0.message'));
        $en = $this->postJson('/api/v1/deliveries', ['purchase_order_id' => $po, 'lines' => [['purchase_order_item_id' => $line, 'quantity' => 999]]],
            ['Idempotency-Key' => (string) Str::uuid(), 'Accept-Language' => 'en'])->assertStatus(422);
        $this->assertStringContainsString('still due (50)', (string) $en->json('errors.0.message'));
    }
}
