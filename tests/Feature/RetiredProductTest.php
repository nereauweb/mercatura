<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Middleware\NormalizeTrailingSlash;
use App\Models\Category;
use App\Models\LegacyRedirect;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** A switched-off product answers with a 301 to its category, from its own URL and from the old ones. */
final class RetiredProductTest extends TestCase
{
    use DatabaseTransactions;

    private Category $parent;

    private Category $child;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->parent = Category::query()->create(['name' => 'Scrittura', 'slug' => 'scrittura-off', 'active' => 1]);
        $this->child = Category::query()->create(['name' => 'Penne', 'slug' => 'penne-off', 'active' => 1, 'parent_id' => $this->parent->id]);
        $this->product = Product::query()->create(['sku' => 'OFF1', 'name' => 'Penna', 'slug' => 'penna-OFF1', 'active' => 0]);
        ProductVariant::query()->create(['product_id' => $this->product->id, 'sku' => 'OFF1-01', 'source_sku' => 'OFF1-01', 'active' => 0]);
        $this->product->categories()->attach([$this->parent->id, $this->child->id]);
    }

    public function test_every_url_of_the_product_leads_to_its_category_in_one_hop(): void
    {
        foreach (['/prodotti/penna-OFF1', '/prodotti/PENNA-off1', '/prodotti/penna-OFF1/OFF1-01', '/prodotti/altro-slug/OFF1-01', '/prodotti/penna-OFF1/mai-esistita', '/prodotti/id/'.$this->product->id] as $url) {
            $this->get($url)->assertStatus(301)->assertRedirect('/categorie/penne-off');
        }
        $this->get('/prodotti/penna-OFF1?gclid=Ab1&utm_source=google&color=3')->assertStatus(301)->assertRedirect('/categorie/penne-off?gclid=Ab1&utm_source=google');
        $this->get('/categorie/penne-off')->assertOk();

        $slash = (new NormalizeTrailingSlash)->handle(Request::create('/prodotti/penna-OFF1/?gclid=x'), fn () => response('next'));
        $this->assertStringEndsWith('/categorie/penne-off?gclid=x', (string) $slash->headers->get('Location'), 'no hop through the slash-less URL');
    }

    public function test_an_off_category_gives_way_to_its_parent_then_to_the_home(): void
    {
        $this->child->update(['active' => 0]);
        $this->get('/prodotti/penna-OFF1')->assertStatus(301)->assertRedirect('/categorie/scrittura-off');
        $this->parent->update(['active' => 0]);
        $this->get('/prodotti/penna-OFF1')->assertStatus(301)->assertRedirect('/');

        $this->product->categories()->detach();
        $this->get('/prodotti/penna-OFF1')->assertStatus(301)->assertRedirect('/');
    }

    public function test_an_old_redirect_goes_straight_to_the_category_with_the_ad_parameters(): void
    {
        LegacyRedirect::record('/penne/vecchia.html', '/prodotti/penna-OFF1');
        LegacyRedirect::record('/penne/vecchia-blu.html', '/prodotti/penna-OFF1/OFF1-01');
        LegacyRedirect::record('/penne/sparita.html', '/prodotti/penna-che-non-esiste-piu');

        $this->get('/penne/vecchia.html?gclid=Ab1&color=3')->assertStatus(301)->assertRedirect('/categorie/penne-off?gclid=Ab1');
        $this->get('/penne/vecchia-blu.html')->assertStatus(301)->assertRedirect('/categorie/penne-off');
        $this->get('/penne/sparita.html?gclid=Ab1')->assertStatus(301)->assertRedirect('/?gclid=Ab1');
    }

    public function test_the_rule_follows_the_product_state_and_leaves_the_rest_alone(): void
    {
        LegacyRedirect::record('/penne/vecchia.html', '/prodotti/penna-OFF1');
        Product::query()->whereKey($this->product->id)->update(['active' => 1]);
        $this->get('/penne/vecchia.html')->assertRedirect('/prodotti/penna-OFF1');
        Product::query()->whereKey($this->product->id)->update(['active' => 0]);
        $this->get('/penne/vecchia.html')->assertRedirect('/categorie/penne-off');

        $this->get('/prodotti/mai-esistito')->assertNotFound();
        LegacyRedirect::record('/marca.html', '/prodotti/marchi/Parker');
        $this->get('/marca.html')->assertRedirect('/prodotti/marchi/Parker');
    }

    public function test_an_old_redirect_to_a_missing_variant_goes_to_the_product(): void
    {
        $on = Product::query()->create(['sku' => 'ON2', 'name' => 'Matita', 'slug' => 'matita-ON2', 'active' => 1]);
        foreach (['ON2-01' => 1, 'ON2-02' => 0] as $sku => $active) {
            ProductVariant::query()->create(['product_id' => $on->id, 'sku' => $sku, 'source_sku' => $sku, 'active' => $active]);
        }
        foreach (['accesa' => 'ON2-01', 'spenta' => 'ON2-02', 'sparita' => 'ON2-99', 'codice-con-barra' => 'ON2/99'] as $name => $sku) {
            LegacyRedirect::record("/matite/{$name}.html", '/prodotti/matita-ON2/'.$sku);
        }

        $this->get('/matite/accesa.html')->assertRedirect('/prodotti/matita-ON2/ON2-01');
        foreach (['spenta', 'sparita', 'codice-con-barra'] as $name) {
            $this->get("/matite/{$name}.html?gclid=Ab1&color=3")->assertStatus(301)->assertRedirect('/prodotti/matita-ON2?gclid=Ab1');
        }
    }

    public function test_a_redirect_stored_for_the_product_url_wins(): void
    {
        LegacyRedirect::record('/prodotti/penna-OFF1', '/contattaci');
        $this->get('/prodotti/penna-OFF1')->assertStatus(301)->assertRedirect('/contattaci');
    }

    public function test_the_sitemap_lists_active_products_only(): void
    {
        Product::query()->create(['sku' => 'ON1', 'name' => 'Penna accesa', 'slug' => 'penna-ON1', 'active' => 1]);
        $public = sys_get_temp_dir().'/mercatura-sitemap-'.uniqid();
        mkdir($public);
        $this->app->usePublicPath($public);
        try {
            $this->artisan('app:GenerateSitemap')->assertSuccessful();
            $sitemap = (string) file_get_contents($public.'/sitemap.xml');
        } finally {
            @unlink($public.'/sitemap.xml');
            @rmdir($public);
        }
        $this->assertStringContainsString('/prodotti/penna-ON1</loc>', $sitemap);
        $this->assertStringNotContainsString('penna-OFF1', $sitemap);
    }
}
