<?php

namespace Tests\Feature\Stock;

use Illuminate\Support\Facades\DB;

/** E3 : fiche produit bilingue (US-302) et recherche approximative (US-304). */
class ProductCatalogTest extends StockTestCase
{
    public function test_fuzzy_search_finds_products_in_both_languages(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $this->getJson('/api/v1/products?q=gan%20nitril')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'GANT-M')
            ->assertJsonPath('data.0.name', 'Gants nitrile M');
        $this->getJson('/api/v1/products?q=gloves', ['Accept-Language' => 'en'])
            ->assertJsonPath('data.0.name', 'Nitrile gloves M');
    }

    public function test_product_list_shows_stock_of_visible_warehouses_only(): void
    {
        $this->actingWithRole('ADMIN', 'PLATEFORME', null);
        $this->receive($this->whInsp, [['product_id' => $this->gloves, 'quantity' => 4]]);
        $this->receive($this->whCousp, [['product_id' => $this->gloves, 'quantity' => 6]]);

        $this->getJson('/api/v1/products?q=GANT-M')->assertJsonPath('data.0.stock.available', 10);
        $this->getJson('/api/v1/products?q=GANT-M', ['X-Organization-Id' => (string) $this->insp])
            ->assertJsonPath('data.0.stock.available', 4);
    }

    public function test_pagination_by_cursor(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $first = $this->getJson('/api/v1/products?limit=2')->assertJsonCount(2, 'data');
        $this->assertNotNull($first->json('next_cursor'));
        $this->getJson('/api/v1/products?limit=2&cursor='.$first->json('next_cursor'))
            ->assertJsonCount(1, 'data')->assertJsonPath('next_cursor', null);
    }

    public function test_logistics_manager_creates_and_updates_a_bilingual_product(): void
    {
        $this->actingWithRole('RESP_LOG', 'ORGANISATION', $this->insp);
        $category = (int) DB::table('categories')->value('id');

        $id = $this->postJson('/api/v1/products', [
            'code' => 'msq-chir', 'name_fr' => 'Masque chirurgical', 'name_en' => 'Surgical mask',
            'category_id' => $category, 'unit_code' => 'BTE', 'reference_price' => 4.5,
        ])->assertCreated()
            ->assertJsonPath('data.code', 'MSQ-CHIR')
            ->assertJsonPath('data.name_translations.en', 'Surgical mask')
            ->json('data.id');

        $this->patchJson("/api/v1/products/{$id}", ['name_en' => 'Surgical face mask', 'is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.name_translations.en', 'Surgical face mask')
            ->assertJsonPath('data.name_translations.fr', 'Masque chirurgical')
            ->assertJsonPath('data.is_active', false);
    }

    public function test_perishable_product_must_be_lot_tracked(): void
    {
        $this->actingWithRole('ADMIN', 'PLATEFORME', null);

        $this->postJson('/api/v1/products', [
            'code' => 'X1', 'name_fr' => 'Produit', 'name_en' => 'Product', 'category_id' => (int) DB::table('categories')->value('id'),
            'unit_code' => 'PCE', 'is_perishable' => true, 'is_lot_tracked' => false,
        ])->assertStatus(422)->assertJsonPath('errors.0.code', 'RG-12');
    }

    public function test_both_languages_are_required(): void
    {
        $this->actingWithRole('ADMIN', 'PLATEFORME', null);

        $this->postJson('/api/v1/products', [
            'code' => 'X2', 'name_fr' => 'Produit', 'category_id' => (int) DB::table('categories')->value('id'), 'unit_code' => 'PCE',
        ])->assertStatus(400)->assertJsonPath('errors.0.field', 'name_en');
    }

    public function test_stock_keeper_cannot_edit_the_catalog(): void
    {
        $this->actingWithRole('GEST_STOCK', 'ENTREPOT', $this->whInsp);

        $this->patchJson("/api/v1/products/{$this->gloves}", ['name_fr' => 'Autre'])->assertStatus(403);
    }
}
