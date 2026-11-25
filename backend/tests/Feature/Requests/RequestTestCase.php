<?php

namespace Tests\Feature\Requests;

use App\Modules\Core\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Stock\StockTestCase;

/**
 * Base des tests Demandes : module DEM actif, une direction (LAB) à l'INSP,
 * un circuit en deux étapes (chef de service, puis responsable logistique),
 * un utilisateur par rôle, du stock en deux lots, puis les requêtes sous le
 * rôle applicatif sigls_app (RLS appliquée).
 */
abstract class RequestTestCase extends StockTestCase
{
    protected int $lab;

    protected int $siteInsp;

    protected User $requester;

    protected User $chief;

    protected User $logistician;

    protected User $keeper;

    protected User $outsider;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insert(['organization_id' => $org, 'module_code' => 'DEM']);
        }
        $this->siteInsp = (int) DB::table('sites')->where('code', 'INSP-SIEGE')->value('id');
        $this->lab = (int) DB::table('departments')->insertGetId([
            'organization_id' => $this->insp, 'site_id' => $this->siteInsp, 'code' => 'LAB', 'name' => 'Laboratoire',
        ]);
        $this->workflow($this->insp, [['CHEF_SERVICE', 'DIRECTION_DEMANDEUR'], ['RESP_LOG', 'ORGANISATION']]);

        $this->requester = $this->userWith('demandeur@example.org', 'DEMANDEUR', 'DIRECTION', $this->lab);
        $this->chief = $this->userWith('chef@example.org', 'CHEF_SERVICE', 'DIRECTION', $this->lab);
        $this->logistician = $this->userWith('log@example.org', 'RESP_LOG', 'ORGANISATION', $this->insp);
        $this->keeper = $this->userWith('mag@example.org', 'GEST_STOCK', 'ENTREPOT', $this->whInsp);
        $this->outsider = $this->userWith('cousp@example.org', 'RESP_LOG', 'ORGANISATION', $this->cousp, $this->cousp);

        DB::table('products')->where('id', $this->gloves)->update(['reference_price' => 5]);
        DB::table('products')->where('id', $this->paracetamol)->update(['reference_price' => 2]);
        $this->stock($this->whInsp, $this->gloves, 'SANS-LOT', null, 100);
        $this->stock($this->whInsp, $this->paracetamol, 'LATE', now()->addYears(2)->toDateString(), 50);
        $this->stock($this->whInsp, $this->paracetamol, 'SOON', now()->addMonths(4)->toDateString(), 30);

        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }

    /** @param  list<array{0:string, 1:string}>  $steps */
    protected function workflow(int $org, array $steps, bool $emergency = false, float $min = 0, ?float $max = null): int
    {
        $id = (int) DB::table('workflow_definitions')->insertGetId([
            'organization_id' => $org, 'document_type' => 'DEMANDE_LOGISTIQUE', 'name' => 'Test',
            'min_amount' => $min, 'max_amount' => $max, 'is_emergency' => $emergency,
        ]);
        foreach ($steps as $i => [$role, $resolution]) {
            DB::table('workflow_steps')->insert([
                'workflow_id' => $id, 'step_order' => $i + 1, 'name' => $role,
                'approver_role_id' => DB::table('roles')->where('code', $role)->value('id'), 'scope_resolution' => $resolution,
            ]);
        }

        return $id;
    }

    protected function userWith(string $email, string $role, string $scopeType, ?int $scopeId, ?int $org = null): User
    {
        $user = $this->createUser($org ?? $this->insp, $email);
        $this->grantRole($user, $role, $scopeType, $scopeId);

        return $user;
    }

    protected function stock(int $warehouse, int $product, string $lot, ?string $expiry, float $qty): void
    {
        DB::table('stock_lots')->insertOrIgnore(['product_id' => $product, 'lot_number' => $lot, 'expiry_date' => $expiry]);
        $lotId = DB::table('stock_lots')->where(['product_id' => $product, 'lot_number' => $lot])->value('id');
        $org = DB::table('warehouses')->where('id', $warehouse)->value('organization_id');
        $admin = DB::table('users')->value('id');
        DB::table('stock_movements')->insert([
            'organization_id' => $org, 'warehouse_id' => $warehouse, 'product_id' => $product, 'lot_id' => $lotId,
            'movement_type' => 'STOCK_INITIAL', 'direction' => 1, 'quantity' => $qty, 'unit_cost' => 1, 'performed_by' => $admin,
        ]);
    }

    protected function as(User $user): static
    {
        Sanctum::actingAs($user);

        return $this;
    }

    /** @param  array<string, mixed>  $overrides */
    protected function createRequest(array $overrides = [], bool $submit = false): TestResponse
    {
        return $this->postIdempotent('/api/v1/requests', $overrides + [
            'department_id' => $this->lab,
            'preferred_warehouse_id' => $this->whInsp,
            'justification' => 'Réassort du laboratoire',
            'items' => [
                ['product_id' => $this->gloves, 'qty_requested' => 20],
                ['product_id' => $this->paracetamol, 'qty_requested' => 40],
            ],
            'submit' => $submit,
        ]);
    }

    /** Demande soumise par le demandeur, approuvée au niveau 1 par le chef de service. */
    protected function requestAtFinalStep(array $overrides = []): int
    {
        $id = (int) $this->as($this->requester)->createRequest($overrides, true)->assertCreated()->json('data.id');
        $this->as($this->chief)->decide($id, ['decision' => 'APPROUVE'])->assertOk();

        return $id;
    }

    /** @param  array<string, mixed>  $body */
    protected function decide(int $id, array $body, string $locale = ''): TestResponse
    {
        return $this->postIdempotent("/api/v1/requests/{$id}/decisions", $body, null, $locale);
    }

    /** @param  array<string, mixed>  $body */
    protected function action(int $id, string $action, array $body = []): TestResponse
    {
        return in_array($action, ['ship', 'receipt'], true)
            ? $this->postIdempotent("/api/v1/requests/{$id}/{$action}", $body)
            : $this->postJson("/api/v1/requests/{$id}/{$action}", $body);
    }

    protected function owner(\Closure $read): mixed
    {
        DB::statement('RESET ROLE');
        $value = $read();
        DB::statement('SET ROLE '.config('sigls.database.app_role'));

        return $value;
    }

    protected function reservedQty(int $warehouse, int $product): float
    {
        return (float) $this->owner(fn () => DB::table('v_stock_by_product')->where(['warehouse_id' => $warehouse, 'product_id' => $product])->value('qty_reserved'));
    }

    protected function physicalQty(int $warehouse, int $product): float
    {
        return (float) $this->owner(fn () => DB::table('v_stock_by_product')->where(['warehouse_id' => $warehouse, 'product_id' => $product])->value('qty_physical'));
    }
}
