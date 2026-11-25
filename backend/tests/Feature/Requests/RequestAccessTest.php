<?php

namespace Tests\Feature\Requests;

use Illuminate\Support\Facades\DB;

/** Visibilité et droits sur les demandes (RG-01, module activable). */
class RequestAccessTest extends RequestTestCase
{
    public function test_a_draft_is_visible_only_to_its_author(): void
    {
        $id = (int) $this->as($this->requester)->createRequest()->assertCreated()->json('data.id');
        $this->getJson('/api/v1/requests?view=mine')->assertJsonCount(1, 'data');

        $this->as($this->chief)->getJson("/api/v1/requests/{$id}")->assertNotFound();
        $this->getJson('/api/v1/requests')->assertJsonCount(0, 'data');

        $this->as($this->requester)->postJson("/api/v1/requests/{$id}/submit")->assertOk();
        $this->as($this->chief)->getJson("/api/v1/requests/{$id}")->assertOk();
    }

    public function test_another_organization_never_sees_the_request(): void
    {
        $id = (int) $this->as($this->requester)->createRequest([], true)->json('data.id');

        $this->as($this->outsider)->getJson("/api/v1/requests/{$id}")->assertNotFound();
        $this->getJson('/api/v1/requests')->assertJsonCount(0, 'data');
        $this->decide($id, ['decision' => 'APPROUVE'])->assertNotFound();
    }

    public function test_only_people_with_a_requester_role_on_the_department_can_create(): void
    {
        $this->as($this->keeper)->createRequest()->assertForbidden()->assertJsonPath('code', 'PERMISSION');
        $this->getJson('/api/v1/requests/options')->assertOk()->assertJsonCount(0, 'data.departments');

        $this->as($this->requester)->getJson('/api/v1/requests/options')->assertOk()
            ->assertJsonPath('data.departments.0.code', 'LAB')
            ->assertJsonPath('data.departments.0.site_id', $this->siteInsp);
    }

    public function test_module_disabled_blocks_requests(): void
    {
        $this->owner(fn () => DB::table('organization_modules')
            ->where(['organization_id' => $this->insp, 'module_code' => 'DEM'])->update(['enabled' => false]));

        $this->as($this->requester)->createRequest()->assertForbidden()->assertJsonPath('code', 'MODULE_INACTIF');
    }

    public function test_only_the_source_warehouse_staff_can_prepare_and_ship(): void
    {
        $id = $this->requestAtFinalStep();
        $this->as($this->logistician)->decide($id, ['decision' => 'APPROUVE'])->assertOk();

        $this->as($this->requester)->getJson("/api/v1/requests/{$id}")->assertJsonPath('data.can.prepare', false);
        $this->action($id, 'prepare')->assertForbidden();

        $this->as($this->keeper)->getJson("/api/v1/requests/{$id}")->assertOk()->assertJsonPath('data.can.prepare', true);
        $this->action($id, 'prepare')->assertOk();
        $this->as($this->keeper)->action($id, 'receipt')->assertStatus(409)->assertJsonPath('code', 'ETAT_INVALIDE');
    }

    public function test_draft_validation_rules(): void
    {
        $this->as($this->requester);
        $this->createRequest(['items' => [
            ['product_id' => $this->gloves, 'qty_requested' => 1],
            ['product_id' => $this->gloves, 'qty_requested' => 2],
        ]])->assertStatus(422)->assertJsonPath('errors.0.code', 'PRODUIT_EN_DOUBLE');
        $this->createRequest(['items' => []])->assertStatus(400);
        $this->createRequest(['preferred_warehouse_id' => $this->whCousp])->assertStatus(422)->assertJsonPath('errors.0.code', 'ENTREPOT_INVALIDE');
        $this->postJson('/api/v1/requests', ['department_id' => $this->lab])->assertStatus(400)->assertJsonPath('errors.0.code', 'REQUIRED');
    }
}
