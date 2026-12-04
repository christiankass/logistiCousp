<?php

namespace Tests\Feature\Socle;

use Illuminate\Support\Facades\DB;
use Tests\Feature\Requests\RequestTestCase;

/** Base des tests du socle : module SOC actif dans les deux organisations. */
abstract class SocleTestCase extends RequestTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('RESET ROLE');
        foreach ([$this->insp, $this->cousp] as $org) {
            DB::table('organization_modules')->insertOrIgnore(['organization_id' => $org, 'module_code' => 'SOC']);
        }
        DB::statement('SET ROLE '.config('sigls.database.app_role'));
    }
}
