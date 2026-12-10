<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Http\Controllers\FrontendCartController;
use App\Http\Controllers\FrontendProductController;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Order;
use App\Models\ProductVariantPrice;
use App\Models\User;
use App\Support\Customizations\LinePricer;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Tests\Support\CustomizationFixture;
use Tests\TestCase;

/**
 * The first quantity of an article's price list is its minimum purchasable quantity, per
 * article (decision of 10/12/2026): below it nothing is priced at 0 and no line is ordered;
 * a one-piece sample stays available, priced on the first tier (docs/04 §4.6).
 */
final class MinimumQuantityTest extends TestCase
{
    use DatabaseTransactions;

    private CustomizationFixture $f;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreSeeder::class);
        $this->f = CustomizationFixture::create();
        // Article b is sold from 100 pieces (cost 8), like a made-to-order or WorldSource article.
        ProductVariantPrice::query()->where('variant_id', $this->f->b->id)->where('from_quantity', '<', 100)->delete();
        $this->f->b->refresh();
        $this->user = User::query()->create(['name' => 'Cliente', 'email' => 'minimum-customer@example.com', 'password' => Hash::make('password'), 'email_verified_at' => now()]);
        $this->user->assignRole('customer');
        $address = CustomerAddress::query()->create(['address' => 'Via Test 1', 'city' => 'Città', 'province' => 'XX', 'zip_code' => '00000', 'country' => 'Italia']);
        Customer::query()->create(['user_id' => $this->user->id, 'customer_type' => 'Azienda', 'email' => $this->user->email, 'name' => 'C', 'surname' => 'T', 'billing_address_id' => $address->id, 'shipping_address_id' => $address->id]);
        config(['mercatura.checkout.payment_methods' => ['bank_transfer'], 'mercatura.storefront.samples' => true]);
    }

    public function test_below_the_first_tier_the_article_is_priced_on_it_never_at_zero(): void
    {
        $this->assertSame(100, (int) $this->f->b->min_quantity());
        $line = app(LinePricer::class)->price([[$this->f->b->id, 50]], [], false);
        $this->assertEqualsWithDelta(8.0, $line->articles[0]->originalPrice, 0.001);
        $this->assertGreaterThan(0.0, $line->price);

        $sample = app(LinePricer::class)->price([[$this->f->b->id, 1]], [], false, sample: true);
        $this->assertEqualsWithDelta(16.0, $sample->price, 0.001, 'one piece at the first tier cost 8 + 100 %');
    }

    public function test_the_configurator_summary_refuses_an_article_below_its_minimum(): void
    {
        $url = action([FrontendProductController::class, 'configuratorSummary']);
        $this->postJson($url, ['articles' => [[$this->f->b->id, 50]]])->assertStatus(422)->assertJsonFragment(['message' => __('frontend.cart.below_minimum', ['sku' => $this->f->b->sku, 'min' => 100])]);
        $this->postJson($url, ['articles' => [[$this->f->b->id, 100]]])->assertOk();
        $this->postJson($url, ['articles' => [[$this->f->b->id, 1]], 'sample' => '1'])->assertOk()->assertJsonPath('price', 16);
    }

    public function test_the_minimum_applies_to_each_article_not_to_the_line_total(): void
    {
        $payload = ['articles' => [[$this->f->a->id, 60], [$this->f->b->id, 40]], 'printings' => [], 'has_packaging' => 0];
        $this->post(action([FrontendCartController::class, 'add_to_cart']), ['add_to_cart' => json_encode($payload)])
            ->assertRedirect()->assertSessionHas('error', __('frontend.cart.below_minimum', ['sku' => $this->f->b->sku, 'min' => 100]));
        $this->assertEmpty((array) session('cart'));
    }

    public function test_a_sample_is_one_piece_of_one_article(): void
    {
        $add = fn (array $articles) => $this->post(action([FrontendCartController::class, 'add_to_cart']), ['add_to_cart' => json_encode(['articles' => $articles, 'printings' => [], 'has_packaging' => 0, 'sample' => 1])]);
        $add([[$this->f->b->id, 5]])->assertSessionHas('error', __('frontend.cart.sample_one_piece'));
        $add([[$this->f->b->id, 1]])->assertRedirect(route('frontend.cart.index'));
        $this->assertCount(1, (array) session('cart'));
    }

    public function test_a_cart_line_below_the_minimum_never_becomes_an_order(): void
    {
        $cart = ['l' => ['articles' => [[$this->f->b->id, 50]], 'customizations' => [], 'has_packaging' => 0, 'sample' => 0]];
        $this->actingAs($this->user)->withSession(['cart' => $cart])
            ->post(action([FrontendCartController::class, 'checkout']))->assertRedirect(route('frontend.cart.index'))->assertSessionHasErrors('checkout');
        $this->actingAs($this->user)->withSession(['cart' => $cart])
            ->post(action([FrontendCartController::class, 'store_order']), ['payment_method' => 'bank_transfer', 'consent_gdpr' => '1', 'consent_terms' => '1'])
            ->assertRedirect(route('frontend.cart.index'))->assertSessionHasErrors('checkout');
        $this->assertSame(0, Order::query()->where('user_id', $this->user->id)->count());
    }
}
