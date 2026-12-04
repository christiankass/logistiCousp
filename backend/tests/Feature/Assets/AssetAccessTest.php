<?php

namespace Tests\Feature\Assets;

use Illuminate\Support\Facades\DB;

class AssetAccessTest extends AssetTestCase
{
    public function test_other_organisation_cannot_see_the_asset(): void
    {
        $id = $this->registered();
        $this->as($this->outsider)->getJson("/api/v1/assets/{$id}")->assertNotFound();
        $this->getJson('/api/v1/assets')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_reader_cannot_register_or_assign(): void
    {
        $id = $this->registered();
        $this->as($this->requester)->getJson("/api/v1/assets/{$id}")->assertOk()->assertJsonPath('data.can.assign', false);
        $this->register(['serial_number' => 'X'])->assertForbidden()->assertJsonPath('code', 'PERMISSION');
        $this->postIdempotent("/api/v1/assets/{$id}/assign", ['department_id' => $this->lab])->assertForbidden();
    }

    public function test_site_scope_limits_what_a_user_sees(): void
    {
        $here = $this->registered();
        $there = $this->registered(['site_id' => $this->siteAntenna, 'serial_number' => 'SN-GOMA']);
        $tech = $this->owner(fn () => $this->userWith('tech@example.org', 'TECHNICIEN', 'SITE', $this->siteAntenna));
        $this->as($tech)->getJson('/api/v1/assets')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $there);
        $this->getJson("/api/v1/assets/{$here}")->assertNotFound();
    }

    public function test_inactive_module_is_refused(): void
    {
        $this->owner(fn () => DB::table('organization_modules')->where(['organization_id' => $this->insp, 'module_code' => 'PAT'])->update(['enabled' => false]));
        $this->as($this->manager)->register()->assertForbidden()->assertJsonPath('code', 'MODULE_INACTIF');
    }
}
