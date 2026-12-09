<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\LegacyRedirect;
use App\Models\Page;
use App\Models\Product;
use App\Models\ProductColor;
use App\Models\ProductVariant;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CustomizationFixture;
use Tests\TestCase;

/** Staging SEO review of 07/12/2026: one URL per entity, crawl hints, brand pages, generated meta, page N canonical. */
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

    /** @param  array<string, mixed>  $brand */
    private function brandWithProduct(string $name, array $brand = []): Brand
    {
        $record = Brand::query()->create(array_merge(['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'active' => true], $brand));
        $product = Product::query()->create(['sku' => 'SEO-'.$record->slug, 'source' => 'own', 'source_sku' => 'SEO-'.$record->slug, 'name' => 'Prodotto '.$name, 'slug' => 'prodotto-'.$record->slug, 'brand' => $name, 'brand_id' => $record->id, 'active' => 1, 'forced_status' => 'none']);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id, 'sku' => 'SEO-'.$record->slug.'-V', 'active' => 1, 'isSale' => 0, 'color_id' => ProductColor::query()->create(['label' => 'Nero '.$name, 'code' => '#000000'])->id,
            'size_id' => (int) config('mercatura.catalog.one_size_id', 52), 'stock' => 10, 'next_stock_quantity' => 0, 'source' => 'OWN', 'source_sku' => 'SEO-'.$record->slug.'-V',
        ]);
        $product->forceFill(['main_variant_id' => $variant->id])->save();

        return $record;
    }

    public function test_a_lone_brand_filter_redirects_to_the_brand_page(): void
    {
        $this->brandWithProduct('Marca Uno');
        $this->brandWithProduct('Marca Nascosta', ['noindex' => true]);
        $this->brandWithProduct('Marca Spenta', ['active' => false]);
        Brand::query()->create(['name' => 'Marca Senza Prodotti', 'slug' => 'marca-senza-prodotti', 'active' => true]);

        $this->get('/prodotti?brand=Marca%20Uno')->assertStatus(301)->assertRedirect('/prodotti/marchi/Marca%20Uno');
        $this->get('/prodotti?brand=marca%20uno')->assertStatus(301)->assertRedirect('/prodotti/marchi/Marca%20Uno');
        foreach (['?brand=Marca%20Uno&new=1', '?brand=Marca%20Uno,Altra', '?brand=Marca%20Nascosta', '?brand=Marca%20Spenta', '?brand=Marca%20Senza%20Prodotti', '?brand=Ignota', '?brand[]=Marca%20Uno', ''] as $query) {
            $this->assertSame(200, $this->get('/prodotti'.$query)->getStatusCode(), $query);
        }

        // A legacy URL forwarding its query to /prodotti reaches the brand page in one hop.
        LegacyRedirect::record('/products', '/prodotti', 301, true);
        $this->get('/products?brand=Marca%20Uno')->assertStatus(301)->assertRedirect('/prodotti/marchi/Marca%20Uno');
        $this->get('/products?brand=Marca%20Uno&new=1')->assertStatus(301)->assertRedirect('/prodotti?brand=Marca+Uno&new=1');
    }

    public function test_page_n_of_a_listing_is_self_canonical_with_the_page_in_the_title(): void
    {
        $category = Category::query()->create(['name' => 'Borracce', 'slug' => 'borracce-seo', 'active' => 1]);
        $base = $category->fresh()->canonical_url();
        $title = fn (string $html): string => preg_match('/<title>(.*?)<\/title>/s', $html, $m) ? trim($m[1]) : '';
        $suffix = __('frontend.catalog.page_suffix', ['page' => 2]);

        $first = $this->get('/categorie/borracce-seo')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$base.'" />', $first);
        $this->assertStringNotContainsString($suffix, $title($first));

        $second = $this->get('/categorie/borracce-seo?page=2')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$base.'?page=2" />', $second);
        $this->assertStringContainsString($suffix, $title($second));
        $this->assertStringNotContainsString($suffix, (string) preg_replace('/<title>.*?<\/title>/s', '', (string) strstr($second, '<h1')), 'the h1 keeps the listing name');

        $filtered = $this->get('/categorie/borracce-seo?page=2&color=1')->assertOk()->getContent();
        $this->assertStringContainsString('<link rel="canonical" href="'.$base.'" />', $filtered);

        Category::query()->create(['name' => 'Tazze', 'slug' => 'tazze-seo', 'active' => 1, 'canonical_url' => 'https://example.test/tazze']);
        $this->assertStringContainsString('<link rel="canonical" href="https://example.test/tazze?page=3" />', $this->get('/categorie/tazze-seo?page=3')->assertOk()->getContent());
        $this->assertStringContainsString('<link rel="canonical" href="'.$base.'" />', $this->get('/categorie/borracce-seo?page=abc')->assertOk()->getContent());
    }

    /** @param  list<int>  $colourIds */
    private function productInColours(string $sku, string $name, array $colourIds, int $active = 1): Product
    {
        $product = Product::query()->create(['sku' => $sku, 'source' => 'own', 'source_sku' => $sku, 'name' => $name, 'slug' => strtolower($sku), 'active' => $active, 'forced_status' => 'none']);
        foreach ($colourIds as $i => $colourId) {
            ProductVariant::query()->create([
                'product_id' => $product->id, 'sku' => $sku.'-'.$i, 'active' => 1, 'isSale' => 0, 'color_id' => $colourId,
                'size_id' => (int) config('mercatura.catalog.one_size_id', 52), 'stock' => 10, 'next_stock_quantity' => 0, 'source' => 'OWN', 'source_sku' => $sku.'-'.$i,
            ]);
        }

        return $product;
    }

    public function test_a_shared_name_takes_the_colour_only_where_it_tells_the_products_apart(): void
    {
        $colour = fn (string $label): int => ProductColor::query()->create(['label' => $label, 'code' => '#000000'])->id;
        [$white, $natural, $black, $red] = [$colour('Bianco seo'), $colour('Naturale seo'), $colour('Nero seo'), $colour('Rosso seo')];
        $title = fn (string $name, string $colourLabel): string => __('frontend.product.seo_title_colour', ['name' => $name, 'colour' => $colourLabel]);

        $base = $this->productInColours('SHOP-1', 'Shopper seo', [$black, $red]);
        $whiteEdition = $this->productInColours('SHOP-101', 'Shopper seo', [$white]);
        $naturalEdition = $this->productInColours('SHOP-122', 'Shopper seo', [$natural]);
        $twinA = $this->productInColours('TWIN-1', 'Cuffie seo', [$black]);
        $twinB = $this->productInColours('TWIN-2', 'Cuffie seo', [$black]);
        $alone = $this->productInColours('ALONE', 'Unico seo', [$white]);
        $hiddenTwin = $this->productInColours('HID-1', 'Penna seo', [$white]);
        $this->productInColours('HID-2', 'Penna seo', [$white], active: 0);
        Cache::flush();

        $this->assertSame('Shopper seo', $base->get_seo_title(), 'several colours: content work');
        $this->assertSame($title('Shopper seo', 'Bianco seo'), $whiteEdition->get_seo_title());
        $this->assertSame($title('Shopper seo', 'Naturale seo'), $naturalEdition->get_seo_title());
        $this->assertSame('Cuffie seo', $twinA->get_seo_title(), 'the same colour does not tell them apart');
        $this->assertSame('Cuffie seo', $twinB->get_seo_title());
        $this->assertSame('Unico seo', $alone->get_seo_title(), 'a unique name stays as it is');
        $this->assertSame('Penna seo', $hiddenTwin->get_seo_title(), 'inactive products do not count');

        $whiteEdition->forceFill(['seo_title' => 'Shopper bianca personalizzata'])->save();
        $this->assertSame('Shopper bianca personalizzata', $whiteEdition->get_seo_title(), 'a stored title wins');
    }
}
