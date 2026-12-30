<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\User;
use App\Support\Checkout\CartData;
use App\Support\Tracking\EcommerceEvent;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CustomizationFixture;
use Tests\TestCase;

/** Cookie consent with two purposes, Google Tag Manager in basic mode, dataLayer events. The banner's own logic is in tests/js. */
final class TrackingTest extends TestCase
{
    use DatabaseTransactions;

    private const CUSTOMER = ['name' => 'Giulia', 'surname' => 'Verdi', 'email' => 'giulia.verdi@example.com', 'phone' => '3331234567', 'company' => 'Verdi Srl', 'customer_type' => 'Azienda', 'activity' => ''];

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['gtm.container_id' => 'GTM-TEST', 'gtm.consent_mode' => 'basic', 'gtm.environment' => null]);
    }

    private function consent(bool $analytics, bool $marketing): self
    {
        return $this->withUnencryptedCookies(['laravel_cookie_consent' => '2', 'cookies_analytics' => $analytics ? '1' : '0', 'cookies_marketing' => $marketing ? '1' : '0']);
    }

    /** @return list<array<string, mixed>> */
    private function events(TestResponse $response, ?string $name = null): array
    {
        preg_match_all('/mercaturaTracking\.track\((\{.*\}),(?:null|"[^"]*")\);<\/script>/', (string) $response->getContent(), $m);
        $events = array_map(fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR), $m[1]);

        return array_values(array_filter($events, fn (array $e): bool => $name === null || $e['event'] === $name));
    }

    private function catalogue(): CustomizationFixture
    {
        $this->seed(CoreSeeder::class);
        $f = CustomizationFixture::create();
        $parent = Category::query()->create(['name' => 'Scrittura', 'slug' => 'scrittura-trk', 'active' => 1]);
        $child = Category::query()->create(['name' => 'Penne', 'slug' => 'penne-trk', 'active' => 1, 'parent_id' => $parent->id]);
        $f->product->categories()->attach([$parent->id, $child->id]);

        return $f;
    }

    private function order(CustomizationFixture $f): Order
    {
        $user = User::query()->create(['name' => 'Giulia', 'email' => self::CUSTOMER['email'], 'password' => 'x']);
        $customer = \App\Models\Customer::query()->create(['user_id' => $user->id] + self::CUSTOMER);
        $order = Order::query()->create(['user_id' => $user->id, 'customer_id' => $customer->id, 'items_price' => 200, 'delivery_cost' => 16, 'total_price' => 216, 'total_tax' => 47.52, 'total_taxed_price' => 263.52, 'address' => 'Via Segreta 1', 'status' => 'requested', 'payment_method' => 'bank_transfer', 'payment_status' => 'unpaid']);
        $item = $order->items()->create(['product_id' => $f->product->id, 'product_sku' => $f->product->sku, 'product_name' => $f->product->name, 'quantity' => 10, 'price' => 200, 'unit_price' => 20]);
        foreach ([[$f->a, 'Blu', 4], [$f->b, 'Rosso', 6]] as [$variant, $color, $quantity]) {
            $item->articles()->create(['article_id' => $variant->id, 'article_sku' => $variant->sku, 'article_size_label' => 'Unica', 'article_color_label' => $color, 'article_image_url' => '', 'quantity' => $quantity, 'unit_price' => 15, 'price' => 15 * $quantity]);
        }
        $this->actingAs($user);

        return $order->refresh();
    }

    public function test_before_the_choice_no_page_calls_google(): void
    {
        $f = $this->catalogue();
        foreach (['/', '/prodotti/'.$f->product->slug, '/carrello/riepilogo', '/contattaci', '/cookie-policy'] as $path) {
            $html = (string) $this->get($path)->assertOk()->getContent();
            $this->assertStringNotContainsString('googletagmanager.com', $html, $path);
            $this->assertDoesNotMatchRegularExpression('#<(?:script|iframe|img|link)[^>]+(?:src|href)="https?://[^"]*(?:google|gstatic|doubleclick)#', $html, $path);
            $this->assertStringContainsString("gtag('consent','default',{\"analytics_storage\":\"denied\",\"ad_storage\":\"denied\",\"ad_user_data\":\"denied\",\"ad_personalization\":\"denied\"})", $html, $path);
        }
    }

    /** @return array<string, array{bool, bool}> */
    public static function acceptances(): array
    {
        return ['statistics' => [true, false], 'marketing' => [false, true], 'both' => [true, true]];
    }

    #[DataProvider('acceptances')]
    public function test_one_accepted_purpose_loads_the_container_with_its_signals(bool $analytics, bool $marketing): void
    {
        $html = (string) $this->consent($analytics, $marketing)->get('/')->assertOk()->getContent();

        $signals = json_encode(['analytics_storage' => $analytics ? 'granted' : 'denied'] + array_fill_keys(['ad_storage', 'ad_user_data', 'ad_personalization'], $marketing ? 'granted' : 'denied'));
        $default = strpos($html, "gtag('consent','default'");
        $update = strpos($html, "gtag('consent','update',".$signals.')');
        $loader = strpos($html, 'googletagmanager.com/gtm.js');
        $this->assertNotFalse($update);
        $this->assertTrue($default < $update && $update < $loader, 'default, choice, container');
        $this->assertStringContainsString('"GTM-TEST"', $html);
        $this->assertStringNotContainsString('ns.html', $html);
    }

    public function test_a_refusal_a_revocation_and_the_old_single_consent_load_nothing(): void
    {
        $this->consent(false, false)->get('/')->assertDontSee('googletagmanager.com', false);
        // The old banner wrote 1/1: another version of the purposes, the visitor chooses again.
        $this->withUnencryptedCookies(['laravel_cookie_consent' => '1', 'cookies_analytics' => '1', 'cookies_marketing' => '1'])->get('/')
            ->assertDontSee('googletagmanager.com', false)
            ->assertDontSee('x-show="visible"  x-cloak', false);
    }

    public function test_advanced_mode_is_an_explicit_setting(): void
    {
        config(['gtm.consent_mode' => 'advanced']);
        $html = (string) $this->get('/')->getContent();
        $this->assertStringContainsString('googletagmanager.com/gtm.js', $html);
        $this->assertStringNotContainsString("gtag('consent','update'", $html, 'denied until the choice');
        $this->assertStringContainsString('ns.html?id=GTM-TEST', $html);
    }

    public function test_no_container_id_loads_nothing_even_with_consent(): void
    {
        config(['gtm.container_id' => null]);
        $this->consent(true, true)->get('/')->assertDontSee('googletagmanager.com', false);
    }

    public function test_the_banner_offers_three_equal_buttons_and_the_footer_reopens_it(): void
    {
        $html = (string) $this->get('/')->getContent();
        foreach (['accept', 'reject', 'customize'] as $label) {
            $this->assertMatchesRegularExpression('#class="rounded-card border border-primary px-4 py-2 font-semibold text-primary hover:bg-surface-muted">'.preg_quote(__('frontend.cookies.'.$label), '#').'<#', $html);
        }
        $this->assertStringContainsString("\$dispatch('cookie-preferences-open')", $html);
        $this->assertStringContainsString("\$dispatch('cookie-preferences-open')", (string) $this->consent(true, true)->get('/')->getContent());
        $this->get('/cookie-policy')->assertOk()->assertSee('Google Analytics 4')->assertSee('cookies_marketing')->assertSee('noindex,follow', false);
    }

    public function test_view_item_describes_the_article_shown(): void
    {
        $f = $this->catalogue();
        $brand = Brand::query()->create(['name' => 'Marca Trk', 'slug' => 'marca-trk', 'active' => true]);
        $price = round((float) $f->a->ordered_prices()->first()->price, 2);
        $url = '/prodotti/'.$f->product->slug.'/'.$f->a->sku;

        $events = $this->events($this->get($url)->assertOk());
        $this->assertCount(1, $events);
        $this->assertEquals([
            'event' => 'view_item', 'environment' => 'staging',
            'ecommerce' => ['currency' => 'EUR', 'value' => $price, 'items' => [
                ['item_id' => 'FIX-001-01', 'item_name' => 'Fixture product', 'item_category' => 'Penne', 'item_variant' => 'Blu', 'price' => $price, 'quantity' => 1],
            ]],
        ], $events[0], 'no brand record, no item_brand');

        $f->product->update(['brand_id' => $brand->id]);
        $this->assertSame('Marca Trk', $this->events($this->get($url))[0]['ecommerce']['items'][0]['item_brand']);
    }

    public function test_the_environment_follows_the_staging_switch_and_can_be_forced(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
        config(['mercatura.staging.enabled' => false]);
        $this->assertSame('production', EcommerceEvent::environment());
        config(['mercatura.staging.enabled' => true]);
        $this->assertSame('staging', EcommerceEvent::environment(), 'a staging instance may run with APP_ENV=production');
        config(['gtm.environment' => 'production']);
        $this->assertSame('production', EcommerceEvent::environment());
    }

    public function test_add_to_cart_is_pushed_once_on_the_page_that_follows(): void
    {
        $f = $this->catalogue();
        $line = ['articles' => [[$f->a->id, 20], [$f->b->id, 30]], 'printings' => [$f->screenOneColorA->id], 'has_packaging' => 0];
        $this->post('/carrello/aggiungi', ['add_to_cart' => json_encode($line)])->assertRedirect('/carrello/riepilogo');
        $price = CartData::build(session('cart'))['items_price'];

        $event = $this->events($this->get('/carrello/riepilogo'), 'add_to_cart')[0]['ecommerce'];
        $this->assertEqualsWithDelta($price, $event['value'], 0.005, 'printing included, no VAT, no shipping');
        $this->assertSame([['FIX-001-01', 20], ['FIX-001-02', 30]], array_map(fn (array $i): array => [$i['item_id'], $i['quantity']], $event['items']));
        $this->assertEqualsWithDelta($event['value'], array_sum(array_map(fn (array $i): float => $i['price'] * $i['quantity'], $event['items'])), 0.01);
        $this->assertSame([], $this->events($this->get('/carrello/riepilogo'), 'add_to_cart'), 'a reload does not repeat it');

        $this->post('/carrello/aggiungi', ['add_to_cart' => json_encode(['articles' => []])]);
        $this->assertSame([], $this->events($this->get('/carrello/riepilogo'), 'add_to_cart'), 'a refused line is not an event');
    }

    public function test_generate_lead_follows_both_quotation_forms_without_personal_data(): void
    {
        $f = $this->catalogue();
        $row = ['sku' => $f->product->sku, 'name' => 'scritto da Giulia Verdi', 'color' => 'Rosso', 'size' => 'x', 'quantity' => 50, 'printing' => 'No', 'image' => '', 'notes' => 'chiamare 3331234567'];
        $value = round((float) $f->b->price_per_quantity(50) * 50, 2);
        $payload = ['customer' => self::CUSTOMER, 'consent_gdpr' => '1'];

        $page = $this->withSession(['quotation' => ['products' => ['r1' => $row]]])->post('/preventivo/invia', $payload)->assertOk();
        $modal = $this->withSession(['quotation' => ['products' => ['r1' => $row]]])->postJson('/preventivo/api/invia', $payload)->assertOk()->json('tracking');

        $event = $this->events($page, 'generate_lead')[0];
        $this->assertEquals($modal, $event);
        $this->assertSame($value, (float) $event['ecommerce']['value']);
        $this->assertSame(['FIX-001-02', 50], [$event['ecommerce']['items'][0]['item_id'], $event['ecommerce']['items'][0]['quantity']]);
        $this->assertNoPersonalData($event);
    }

    public function test_purchase_carries_the_order_once_and_no_personal_data(): void
    {
        $order = $this->order($this->catalogue());
        $page = $this->consent(true, true)->get('/checkout/completato')->assertOk();

        $events = $this->events($page, 'purchase');
        $this->assertCount(1, $events);
        $this->assertEquals([
            'transaction_id' => (string) $order->id, 'tax' => 47.52, 'shipping' => 16, 'currency' => 'EUR', 'value' => 200,
            'items' => [
                ['item_id' => 'FIX-001-01', 'item_name' => 'Fixture product', 'item_category' => 'Penne', 'item_variant' => 'Blu', 'price' => 20, 'quantity' => 4],
                ['item_id' => 'FIX-001-02', 'item_name' => 'Fixture product', 'item_category' => 'Penne', 'item_variant' => 'Rosso', 'price' => 20, 'quantity' => 6],
            ],
        ], $events[0]['ecommerce']);
        $this->assertNoPersonalData($events[0]);
        $page->assertDontSee("'conversion'", false);

        $this->assertSame([], $this->events($this->get('/checkout/completato'), 'purchase'), 'reload');
        $this->flushSession();
        $this->actingAs(User::query()->findOrFail($order->user_id));
        $this->assertSame([], $this->events($this->get('/checkout/completato'), 'purchase'), 'another session');
    }

    public function test_purchase_survives_a_consent_given_on_a_later_page(): void
    {
        $order = $this->order($this->catalogue());
        $this->assertCount(1, $this->events($this->get('/checkout/completato'), 'purchase'), 'queued before the choice');
        $this->assertNull($order->refresh()->purchase_tracked_at);
        $this->assertCount(1, $this->events($this->get('/contattaci'), 'purchase'), 'still queued on the next page');

        $this->assertCount(1, $this->events($this->consent(false, true)->get('/'), 'purchase'), 'the page that loads the container');
        $this->assertNotNull($order->refresh()->purchase_tracked_at);
        $this->assertSame([], $this->events($this->get('/'), 'purchase'));
    }

    public function test_a_refusal_drops_the_waiting_purchase_and_an_old_order_is_not_a_conversion(): void
    {
        $order = $this->order($this->catalogue());
        $this->get('/checkout/completato');
        $this->consent(false, false)->get('/');
        $this->assertSame([], $this->events($this->get('/contattaci'), 'purchase'));

        Order::query()->whereKey($order->id)->update(['created_at' => now()->subDays(2)]);
        $this->assertSame([], $this->events($this->consent(true, true)->get('/checkout/completato'), 'purchase'));
    }

    /** @param  array<string, mixed>  $event */
    private function assertNoPersonalData(array $event): void
    {
        $json = (string) json_encode($event);
        foreach (['Giulia', 'Verdi', 'example.com', '3331234567', 'Via Segreta', 'customer', 'user', 'email'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $json);
        }
    }
}
