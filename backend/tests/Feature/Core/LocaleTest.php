<?php

namespace Tests\Feature\Core;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_answers_in_french_by_default(): void
    {
        $this->getJson('/api/v1/meta')
            ->assertOk()
            ->assertHeader('Content-Language', 'fr')
            ->assertJson([
                'locale' => 'fr',
                'description' => 'Système intégré de gestion logistique sanitaire',
                'locales' => [['code' => 'fr', 'label' => 'Français'], ['code' => 'en', 'label' => 'Anglais']],
            ]);
    }

    public function test_api_follows_accept_language(): void
    {
        $this->getJson('/api/v1/meta', ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertHeader('Content-Language', 'en')
            ->assertJson(['locale' => 'en', 'description' => 'Integrated health logistics management system']);
    }

    public function test_unsupported_language_falls_back_to_french(): void
    {
        $this->getJson('/api/v1/meta', ['Accept-Language' => 'de-DE,ln;q=0.8'])
            ->assertJson(['locale' => 'fr']);
    }

    public function test_user_preferred_locale_applies_without_header(): void
    {
        $org = $this->createOrganization('INSP');
        Sanctum::actingAs($this->createUser($org, 'en@example.org', 'en'));

        $this->getJson('/api/v1/meta')->assertJson(['locale' => 'en']);
        $this->getJson('/api/v1/meta', ['Accept-Language' => 'fr'])->assertJson(['locale' => 'fr']);
    }
}
