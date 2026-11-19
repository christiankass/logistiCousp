<?php

namespace Tests\Feature\Core;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_reports_database_and_redis(): void
    {
        $this->getJson('/health')
            ->assertOk()
            ->assertJson(['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok']])
            ->assertHeader('X-Request-Id');
    }
}
