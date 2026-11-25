<?php

namespace Tests\Feature\Procurement;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Requests\RequestTestCase;

/**
 * Base des tests Approvisionnement : modules DEM et ACH actifs, circuit
 * des demandes d'achat en deux étapes (responsable logistique, puis
 * responsable financier), un acheteur (agent logistique), trois
 * fournisseurs, puis les requêtes sous le rôle applicatif (RLS).
 */
abstract class ProcurementTestCase extends RequestTestCase
{
    protected User $buyer;

    protected User $finance;

    /** @var array<string, int> */
    protected array $suppliers = [];

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insert(['organization_id' => $org, 'module_code' => 'ACH']);
        }
        $this->purchaseWorkflow($this->insp, [['RESP_LOG', 'ORGANISATION'], ['RESP_FIN', 'ORGANISATION']]);
        $this->buyer = $this->userWith('acheteur@example.org', 'AGENT_LOG', 'ORGANISATION', $this->insp);
        $this->finance = $this->userWith('fin@example.org', 'RESP_FIN', 'ORGANISATION', $this->insp);
        foreach (['PHARMA' => 'Pharma Congo', 'MEDIK' => 'Medik SARL', 'SANTE' => 'Santé Plus'] as $code => $name) {
            $this->suppliers[$code] = (int) DB::table('suppliers')->insertGetId(['code' => $code, 'name' => $name]);
        }
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    /** @param  list<array{0:string, 1:string}>  $steps */
    protected function purchaseWorkflow(int $org, array $steps): int
    {
        $id = (int) DB::table('workflow_definitions')->insertGetId([
            'organization_id' => $org, 'document_type' => 'DEMANDE_ACHAT', 'name' => 'Achats', 'min_amount' => 0,
        ]);
        foreach ($steps as $i => [$role, $resolution]) {
            DB::table('workflow_steps')->insert([
                'workflow_id' => $id, 'step_order' => $i + 1, 'name' => $role,
                'approver_role_id' => DB::table('roles')->where('code', $role)->value('id'), 'scope_resolution' => $resolution,
            ]);
        }

        return $id;
    }

    /** @param  array<string, mixed>  $overrides */
    protected function createPurchaseRequest(array $overrides = []): TestResponse
    {
        return $this->postIdempotent('/api/v1/purchase-requests', $overrides + [
            'organization_id' => $this->insp,
            'justification' => 'Réassort',
            'items' => [
                ['product_id' => $this->paracetamol, 'quantity' => 100, 'estimated_unit_price' => 2],
                ['product_id' => $this->gloves, 'quantity' => 50, 'estimated_unit_price' => 5],
            ],
        ]);
    }

    /** Demande d'achat créée par l'acheteur, soumise et approuvée aux deux étapes. */
    protected function approvedPurchaseRequest(array $overrides = []): int
    {
        $id = (int) $this->as($this->buyer)->createPurchaseRequest($overrides + ['submit' => true])->assertCreated()->json('data.id');
        $this->as($this->logistician)->decidePurchase($id, 'APPROUVE')->assertOk();
        $this->as($this->finance)->decidePurchase($id, 'APPROUVE')->assertOk()->assertJsonPath('data.status', 'APPROUVEE');

        return $id;
    }

    protected function decidePurchase(int $id, string $decision, ?string $comment = null): TestResponse
    {
        return $this->postIdempotent("/api/v1/purchase-requests/{$id}/decisions", ['decision' => $decision, 'comment' => $comment]);
    }

    /** Bon de commande validé puis envoyé, prêt à être réceptionné. */
    protected function sentOrder(int $prId, array $body = []): int
    {
        $po = (int) $this->as($this->buyer)->postIdempotent('/api/v1/purchase-orders', $body + [
            'purchase_request_id' => $prId, 'supplier_id' => $this->suppliers['PHARMA'], 'delivery_warehouse_id' => $this->whInsp,
        ])->assertCreated()->json('data.id');
        $this->as($this->finance)->postJson("/api/v1/purchase-orders/{$po}/approve", ['decision' => 'APPROUVE'])->assertOk();
        $this->as($this->buyer)->postJson("/api/v1/purchase-orders/{$po}/send")->assertOk()->assertJsonPath('data.status', 'ENVOYE');

        return $po;
    }

    /** @param  list<array<string, mixed>>  $lines */
    protected function deliver(int $po, array $lines, string $note = 'BL-123'): TestResponse
    {
        return $this->postIdempotent('/api/v1/deliveries', ['purchase_order_id' => $po, 'supplier_delivery_note' => $note, 'lines' => $lines]);
    }

    /** @return array<int, int> identifiant de ligne du bon par produit */
    protected function orderLines(int $po): array
    {
        $items = $this->getJson("/api/v1/purchase-orders/{$po}")->assertOk()->json('data.items');
        $out = [];
        foreach ($items as $item) {
            $out[(int) $item['product']['id']] = (int) $item['id'];
        }

        return $out;
    }
}
