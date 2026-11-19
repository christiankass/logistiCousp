<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * US-005 : le même POST avec la même clé renvoie la même réponse et
 * n'écrit qu'une fois.
 */
class IdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::statement('CREATE TEMP TABLE test_writes (id SERIAL PRIMARY KEY, quantity NUMERIC NOT NULL)');

        Route::middleware(['api', 'idempotent'])->prefix('api/v1')->group(function () {
            Route::post('/_test/writes', function () {
                $id = DB::table('test_writes')->insertGetId(['quantity' => request('quantity')]);

                return response()->json(['id' => $id, 'token' => (string) Str::uuid()], 201);
            });
            Route::post('/_test/fails', fn () => abort(503));
        });
    }

    public function test_same_key_replays_the_response_and_writes_once(): void
    {
        $key = (string) Str::uuid();

        $first = $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => $key])
            ->assertCreated();
        $second = $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true');

        $this->assertSame($first->json(), $second->json());
        $this->assertSame(1, DB::table('test_writes')->count());
    }

    public function test_different_keys_write_twice(): void
    {
        $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => (string) Str::uuid()]);
        $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => (string) Str::uuid()]);

        $this->assertSame(2, DB::table('test_writes')->count());
    }

    public function test_key_reused_with_another_payload_is_refused(): void
    {
        $key = (string) Str::uuid();
        $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => $key])->assertCreated();

        $this->postJson('/api/v1/_test/writes', ['quantity' => 6], ['Idempotency-Key' => $key])
            ->assertStatus(422)
            ->assertJson(['code' => 'IDEMPOTENCE_CONFLIT']);
        $this->assertSame(1, DB::table('test_writes')->count());
    }

    public function test_key_is_required_and_must_be_a_uuid(): void
    {
        $this->postJson('/api/v1/_test/writes', ['quantity' => 5])
            ->assertStatus(400)
            ->assertJson(['code' => 'VALIDATION', 'errors' => [['field' => 'Idempotency-Key', 'code' => 'REQUIRED']]]);

        $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => 'abc', 'Accept-Language' => 'en'])
            ->assertStatus(400)
            ->assertJson(['errors' => [['code' => 'UUID', 'message' => 'The Idempotency-Key header must be a UUID.']]]);
    }

    public function test_keys_are_scoped_per_user(): void
    {
        $org = $this->createOrganization('INSP');
        $key = (string) Str::uuid();

        Sanctum::actingAs($this->createUser($org, 'a@example.org'));
        $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => $key])->assertCreated();

        Sanctum::actingAs($this->createUser($org, 'b@example.org'));
        $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => $key])
            ->assertCreated()
            ->assertHeaderMissing('Idempotency-Replayed');

        $this->assertSame(2, DB::table('test_writes')->count());
    }

    public function test_a_server_error_releases_the_key(): void
    {
        $key = (string) Str::uuid();
        $this->postJson('/api/v1/_test/fails', [], ['Idempotency-Key' => $key])->assertStatus(503);

        $this->assertSame(0, DB::table('idempotency_keys')->where('key', $key)->count());
    }

    public function test_a_request_still_in_progress_is_409(): void
    {
        $key = (string) Str::uuid();
        DB::table('idempotency_keys')->insert([
            'key' => $key, 'user_id' => null, 'method' => 'POST', 'path' => 'api/v1/_test/writes',
            'request_hash' => hash('sha256', "POST\napi/v1/_test/writes\n".json_encode(['quantity' => 5])),
            'status' => 'PROCESSING', 'created_at' => now(), 'expires_at' => now()->addDay(),
        ]);

        $this->postJson('/api/v1/_test/writes', ['quantity' => 5], ['Idempotency-Key' => $key])
            ->assertStatus(409)
            ->assertJson(['code' => 'IDEMPOTENCE_EN_COURS']);
    }

    public function test_expired_keys_are_pruned(): void
    {
        DB::table('idempotency_keys')->insert([
            'key' => (string) Str::uuid(), 'method' => 'POST', 'path' => 'x', 'request_hash' => str_repeat('0', 64),
            'status' => 'COMPLETED', 'created_at' => now()->subDays(8), 'expires_at' => now()->subDay(),
        ]);

        $this->artisan('sigls:idempotency-prune')->assertSuccessful();
        $this->assertSame(0, DB::table('idempotency_keys')->count());
    }
}
