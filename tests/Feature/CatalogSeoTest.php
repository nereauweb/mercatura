<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Livewire\FrontendProductList;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** Listing pagination links, breadcrumb structured data and generated meta (CLAUDE.md "SEO rules"). */
final class CatalogSeoTest extends TestCase
{
    use DatabaseTransactions;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->category = Category::query()->create(['name' => 'Seo test', 'slug' => 'seo-test', 'active' => 1]);
    }

    private function fillCategory(int $count): void
    {
        $color = ProductColor::query()->create(['label' => 'Nero seo', 'code' => '#000000']);
        for ($i = 1; $i <= $count; $i++) {
            $sku = 'SEO-'.$i;
            $product = Product::query()->create(['sku' => $sku, 'source' => 'own', 'source_sku' => $sku, 'name' => 'Prodotto '.$sku, 'slug' => 'prodotto-seo-'.$i, 'brand' => 'Seo', 'active' => 1, 'forced_status' => 'none']);
            $product->categories()->attach($this->category->id);
            $variant = ProductVariant::query()->create([
                'product_id' => $product->id, 'sku' => $sku.'-V', 'active' => 1, 'isSale' => 0, 'color_id' => $color->id,
                'size_id' => (int) config('mercatura.catalog.one_size_id', 52), 'stock' => 10, 'next_stock_quantity' => 0, 'source' => 'OWN', 'source_sku' => $sku.'-V',
            ]);
            $product->forceFill(['main_variant_id' => $variant->id])->save();
        }
    }

    /** @return list<string> */
    private function pageLinks(string $html): array
    {
        preg_match_all('/<a href="([^"]*[?&]page=\d+[^"]*)"/', $html, $matches);

        return array_values(array_unique($matches[1]));
    }

    public function test_listing_page_links_are_root_relative_on_every_page(): void
    {
        $this->fillCategory(FrontendProductList::DEFAULT_LIMIT + 1);

        foreach (['/categorie/seo-test', '/categorie/seo-test?page=2'] as $url) {
            $links = $this->pageLinks($this->get($url)->assertOk()->getContent());
            $this->assertNotEmpty($links, $url.' has page links');
            foreach ($links as $link) {
                // A relative "categorie/seo-test?page=2" resolves to /categorie/categorie/seo-test from the listing: a 404.
                $this->assertStringStartsWith('/categorie/seo-test?', html_entity_decode($link), $url.' links to '.$link);
            }
        }
    }

    public function test_breadcrumb_structured_data_is_a_schema_org_breadcrumb_list(): void
    {
        $html = $this->get('/categorie/seo-test')->assertOk()->getContent();

        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);
        $breadcrumb = collect($blocks[1])->map(fn (string $json) => json_decode($json, true))->firstWhere('@type', 'BreadcrumbList');

        $this->assertIsArray($breadcrumb);
        $this->assertSame(['@context', '@type', 'itemListElement'], array_keys($breadcrumb), 'Blade must not compile "@context" as a directive');
        $this->assertSame('https://schema.org', $breadcrumb['@context']);
        $this->assertSame('Seo test', end($breadcrumb['itemListElement'])['name']);
    }

    public function test_generated_titles_and_descriptions_are_never_cut_with_an_ellipsis(): void
    {
        $longName = 'Felpa con mezza zip unisex in cotone e poliestere rigenerati da 280 g/m2 colore nero';
        $longText = '<p>Felpa con mezza zip unisex in tessuto rigenerato da 280 g/m2 (60% cotone riciclato, 39% poliestere riciclato).</p><ul><li>Collo alto</li><li>Polsini e fondo in costina, vestibilità regolare, ideale per la personalizzazione con ricamo o stampa</li></ul>';
        $product = new Product(['name' => $longName, 'description' => $longText]);
        $category = new Category(['name' => $longName, 'description' => $longText]);

        foreach ([$product, $category] as $model) {
            $this->assertSame($longName, $model->get_seo_title());
            $description = $model->get_seo_description();
            $this->assertLessThanOrEqual(160, mb_strlen($description));
            $this->assertStringStartsWith('Felpa con mezza zip unisex in tessuto rigenerato', $description);
            $this->assertStringNotContainsString('...', $description);
            $this->assertStringNotContainsString('…', $description);
            $this->assertStringContainsString('riciclato). Collo alto Polsini', $description, 'tags become word breaks');
            $this->assertMatchesRegularExpression('/[\p{L}\p{N})]$/u', $description, 'cut at a whole word');
        }
    }

    public function test_stored_seo_fields_win_and_empty_descriptions_fall_back_to_copy(): void
    {
        $stored = new Category(['name' => 'Polo', 'seo_title' => 'Polo personalizzate', 'seo_description' => str_repeat('Descrizione scritta a mano. ', 8)]);
        $this->assertSame('Polo personalizzate', $stored->get_seo_title());
        $this->assertSame(trim(str_repeat('Descrizione scritta a mano. ', 8)), $stored->get_seo_description(), 'a stored description is emitted as written');

        $empty = new Category(['name' => 'T-shirt', 'description' => '']);
        $this->assertSame(__('frontend.catalog.category_description', ['category' => 'T-shirt', 'site' => config('brand.name')]), $empty->get_seo_description());

        $bare = new Product(['name' => 'Borraccia', 'description' => null]);
        $this->assertSame(__('frontend.product.seo_description_fallback', ['product' => 'Borraccia', 'site' => config('brand.name')]), $bare->get_seo_description());
    }
}
