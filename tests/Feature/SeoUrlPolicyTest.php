<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductVariant;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CustomizationFixture;
use Tests\TestCase;

/** Staging SEO review of 07/12/2026: one URL per entity, crawl hints, brand pages, generated meta. */
final class SeoUrlPolicyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /** @return array<string, mixed> */
    private function jsonLd(string $html, string $type): array
    {
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);

        return collect($blocks[1])->map(fn (string $json) => json_decode($json, true))->firstWhere('@type', $type) ?? [];
    }

    public function test_slugs_in_another_case_redirect_to_the_canonical_url(): void
    {
        Category::query()->create(['name' => 'Polo', 'slug' => 'Polo-Pubblicitarie', 'active' => 1]);
        $this->get('/categorie/Polo-Pubblicitarie')->assertOk();
        $this->get('/categorie/polo-pubblicitarie?page=2')->assertStatus(301)->assertRedirect('/categorie/Polo-Pubblicitarie?page=2');

        $this->seed(CoreSeeder::class);
        $f = CustomizationFixture::create();
        $slug = $f->product->slug;
        $this->get('/prodotti/'.strtoupper($slug))->assertStatus(301)->assertRedirect('/prodotti/'.$slug);
        $this->get('/prodotti/qualunque-slug/'.$f->a->sku)->assertStatus(301)->assertRedirect('/prodotti/'.$slug.'/'.$f->a->sku);
        $this->get('/prodotti/'.$slug.'/'.$f->a->sku)->assertOk();
    }

    /** @return array<string, array{string, string}> */
    public static function frontControllerUrls(): array
    {
        return [
            'root' => ['/index.php', 'http://localhost/'],
            'query kept' => ['/index.php?utm_source=x', 'http://localhost/?utm_source=x'],
            'path info' => ['/index.php/contattaci', 'http://localhost/contattaci'],
        ];
    }

    /**
     * One request per case: as Apache serves it, the script is the base URL and the
     * path info what follows it (a second request with these server variables in the
     * same test is not routed by the test kernel).
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('frontControllerUrls')]
    public function test_front_controller_urls_redirect_to_the_page(string $url, string $target): void
    {
        $this->withServerVariables(['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => public_path('index.php'), 'PHP_SELF' => '/index.php'])
            ->get($url)->assertStatus(301)->assertRedirect($target);
    }

    public function test_the_bare_cart_url_redirects_to_the_summary(): void
    {
        $this->get('/carrello')->assertStatus(301)->assertRedirect('/carrello/riepilogo');
    }

    public function test_robots_keeps_crawlers_out_of_the_quote_configurator(): void
    {
        config(['mercatura.staging.enabled' => false]);

        $this->get('/robots.txt')->assertOk()->assertSee('Disallow: /preventivo/', false);
    }

    public function test_product_structured_data_names_the_brand_record_only(): void
    {
        $this->seed(CoreSeeder::class);
        $f = CustomizationFixture::create();
        $url = '/prodotti/'.$f->product->slug;

        $f->product->forceFill(['brand' => 'Unbranded', 'brand_id' => null])->save();
        $this->assertArrayNotHasKey('brand', $this->jsonLd($this->get($url)->assertOk()->getContent(), 'Product'), 'a raw supplier label is not a brand');

        $brand = Brand::query()->create(['name' => 'Marca Seo', 'slug' => 'marca-seo', 'active' => true]);
        $f->product->forceFill(['brand' => 'Marca Seo', 'brand_id' => $brand->id])->save();
        $this->assertSame(['@type' => 'Brand', 'name' => 'Marca Seo'], $this->jsonLd($this->get($url)->assertOk()->getContent(), 'Product')['brand'] ?? null);
    }

    public function test_thin_product_descriptions_get_the_suffix(): void
    {
        $suffix = __('frontend.product.seo_description_suffix', ['site' => config('brand.name')]);

        $sameAsName = new Product(['name' => 'Portachiavi rotondo in soft PU con anello in metallo cromato e moschettone', 'description' => '<p>Portachiavi rotondo in soft PU con anello in metallo cromato e moschettone.</p>']);
        $this->assertSame('Portachiavi rotondo in soft PU con anello in metallo cromato e moschettone. '.$suffix, $sameAsName->get_seo_description());

        $short = new Product(['name' => 'Penna', 'description' => 'Penna a sfera in plastica']);
        $this->assertSame('Penna a sfera in plastica. '.$suffix, $short->get_seo_description());

        $rich = str_repeat('Borraccia in acciaio inox a doppia parete. ', 3);
        $this->assertStringNotContainsString($suffix, (new Product(['name' => 'Borraccia', 'description' => $rich]))->get_seo_description());
    }

    public function test_brand_pages_use_the_brand_record_and_are_in_the_sitemap(): void
    {
        $brand = Brand::query()->create(['name' => 'Marca Seo', 'slug' => 'marca-seo', 'active' => true, 'seo_title' => 'Marca Seo personalizzati', 'seo_description' => 'Tutti i prodotti Marca Seo con il tuo logo.']);
        Brand::query()->create(['name' => 'Marca Vuota', 'slug' => 'marca-vuota', 'active' => true]);
        $product = Product::query()->create(['sku' => 'SEO-B1', 'source' => 'own', 'source_sku' => 'SEO-B1', 'name' => 'Prodotto marca', 'slug' => 'prodotto-marca-seo', 'brand' => 'Marca Seo', 'brand_id' => $brand->id, 'active' => 1, 'forced_status' => 'none']);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id, 'sku' => 'SEO-B1-V', 'active' => 1, 'isSale' => 0, 'color_id' => ProductColor::query()->create(['label' => 'Nero marca', 'code' => '#000000'])->id,
            'size_id' => (int) config('mercatura.catalog.one_size_id', 52), 'stock' => 10, 'next_stock_quantity' => 0, 'source' => 'OWN', 'source_sku' => 'SEO-B1-V',
        ]);
        $product->forceFill(['main_variant_id' => $variant->id])->save();

        $html = $this->get('/prodotti/marchi/'.rawurlencode('Marca Seo'))->assertOk()->getContent();
        $this->assertStringContainsString('<title>Marca Seo personalizzati | '.config('brand.name').'</title>', $html);
        $this->assertStringContainsString('<meta name="description" content="Tutti i prodotti Marca Seo con il tuo logo.">', $html);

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
        $this->assertStringContainsString('/prodotti/marchi/Marca%20Seo</loc>', $sitemap);
        $this->assertStringNotContainsString('Marca%20Vuota', $sitemap, 'a brand without active products has no page in the sitemap');
    }

    public function test_home_heading_contact_and_pages_have_their_own_text(): void
    {
        $home = $this->get('/')->assertOk()->getContent();
        preg_match('/<title>(.*?)<\/title>/s', $home, $title);
        preg_match('/<h1[^>]*>(.*?)<\/h1>/s', $home, $heading);
        $this->assertNotSame(trim($title[1]), trim($heading[1]));
        $this->assertSame(e(__('frontend.home.heading', ['brand' => config('brand.name'), 'tagline' => config('brand.tagline')])), trim($heading[1]));

        $this->get('/contattaci')->assertOk()
            ->assertSee('<meta name="description" content="'.e(__('frontend.contact.meta_description', ['site' => config('brand.name')])).'">', false);

        Page::query()->create(['title' => 'Novità seo', 'slug' => 'novita-seo', 'active' => 1, 'products' => 0, 'text' => '']);
        $expected = __('frontend.meta.page_description', ['page' => 'Novità seo', 'default' => __('frontend.meta.default_description')]);
        $this->get('/contenuti/novita-seo')->assertOk()->assertSee('<meta name="description" content="'.e($expected).'">', false);
    }
}
