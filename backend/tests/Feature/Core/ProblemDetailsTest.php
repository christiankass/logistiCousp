<?php

namespace Tests\Feature\Core;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class ProblemDetailsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware('api')->prefix('api/v1')->group(function () {
            Route::post('/_test/validate', fn () => request()->validate(['quantity' => 'required|numeric|gt:0']));
            Route::get('/_test/private', fn () => 'ok')->middleware('auth:sanctum');
        });
    }

    public function test_not_found_is_a_french_problem_by_default(): void
    {
        $this->getJson('/api/v1/nothing-here')
            ->assertStatus(404)
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertHeader('Content-Language', 'fr')
            ->assertJson([
                'status' => 404,
                'code' => 'INTROUVABLE',
                'title' => 'Ressource introuvable',
                'type' => 'https://sigls.example/errors/introuvable',
            ])
            ->assertJsonStructure(['request_id']);
    }

    public function test_problem_is_translated_with_accept_language(): void
    {
        $this->getJson('/api/v1/nothing-here', ['Accept-Language' => 'en-US,en;q=0.9'])
            ->assertStatus(404)
            ->assertJson(['code' => 'INTROUVABLE', 'title' => 'Resource not found'])
            ->assertHeader('Content-Language', 'en');
    }

    public function test_request_id_is_echoed(): void
    {
        $id = '3f0e9a52-6c55-4a39-9f7a-0e2b8a1c7d11';
        $this->getJson('/api/v1/nothing-here', ['X-Request-Id' => $id])
            ->assertHeader('X-Request-Id', $id)
            ->assertJson(['request_id' => $id]);
    }

    public function test_validation_errors_use_400_with_field_codes_in_both_languages(): void
    {
        $this->postJson('/api/v1/_test/validate', ['quantity' => -1])
            ->assertStatus(400)
            ->assertJson([
                'code' => 'VALIDATION',
                'title' => 'Données invalides',
                'errors' => [['field' => 'quantity', 'code' => 'GT', 'message' => 'Le champ quantité doit être supérieur à 0.']],
            ]);

        $this->postJson('/api/v1/_test/validate', [], ['Accept-Language' => 'en'])
            ->assertStatus(400)
            ->assertJson([
                'title' => 'Invalid data',
                'errors' => [['field' => 'quantity', 'code' => 'REQUIRED', 'message' => 'The quantity field is required.']],
            ]);
    }

    public function test_unauthenticated_is_401_non_authentifie(): void
    {
        $this->getJson('/api/v1/_test/private')
            ->assertStatus(401)
            ->assertJson(['code' => 'NON_AUTHENTIFIE', 'title' => 'Authentification requise']);
    }
}
