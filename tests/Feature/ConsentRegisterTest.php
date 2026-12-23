<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Livewire\FrontendCheckoutOnepage;
use App\Models\Consent;
use App\Models\User;
use Database\Seeders\CoreSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Support\CustomizationFixture;
use Tests\TestCase;

/** Every form that asks for a consent leaves its proof: who, what, which version, when, from where. */
final class ConsentRegisterTest extends TestCase
{
    use DatabaseTransactions;

    private CustomizationFixture $f;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreSeeder::class);
        $this->f = CustomizationFixture::create();
        config(['mercatura.privacy.versions' => ['privacy' => '2026-12-01', 'terms' => '2026-11-15'], 'mercatura.checkout.payment_methods' => ['bank_transfer']]);
        Consent::query()->delete();
    }

    public function test_registration_page(): void
    {
        $this->from('/registrati')->post(route('frontend.auth.register.submit'), $this->registration('pagina@example.com', newsletter: true))->assertSessionHasNoErrors();

        $user = User::query()->where('email', 'pagina@example.com')->firstOrFail();
        $this->assertSame([
            ['privacy', '2026-12-01', 'registration'], ['terms', '2026-11-15', 'registration'], ['newsletter', '2026-12-01', 'registration'],
        ], $this->consents('pagina@example.com', $user->id));
    }

    public function test_a_refused_registration_records_nothing(): void
    {
        $this->post(route('frontend.auth.register.submit'), ['consent_gdpr' => '0'] + $this->registration('rifiuto@example.com'))->assertSessionHasErrors('consent_gdpr');
        $this->assertSame(0, Consent::query()->count());
    }

    public function test_registration_in_the_checkout_and_order(): void
    {
        $this->withSession(['cart' => $this->cart()])->post(route('frontend.checkout.account.register'), $this->registration('cassa@example.com'))->assertSessionHasNoErrors();
        $user = User::query()->where('email', 'cassa@example.com')->firstOrFail();
        $this->assertSame([['privacy', '2026-12-01', 'checkout_registration'], ['terms', '2026-11-15', 'checkout_registration']], $this->consents('cassa@example.com', $user->id));

        Consent::query()->delete();
        $this->actingAs($user)->withSession(['cart' => $this->cart()])
            ->post(route('frontend.checkout.finalize'), ['payment_method' => 'bank_transfer', 'consent_gdpr' => '1', 'consent_terms' => '1'])->assertOk();
        $this->assertSame([['privacy', '2026-12-01', 'order'], ['terms', '2026-11-15', 'order']], $this->consents('cassa@example.com', $user->id));
    }

    public function test_onepage_checkout(): void
    {
        config(['mercatura.storefront.checkout' => 'onepage']);
        session(['cart' => $this->cart()]);
        $component = Livewire::test(FrontendCheckoutOnepage::class)->call('register', $this->registration('unica@example.com'))->assertHasNoErrors();
        $user = User::query()->where('email', 'unica@example.com')->firstOrFail();
        $component->set('paymentMethod', 'bank_transfer')->set('reached', 6)->set('step', 6)
            ->call('placeOrder', ['consent_gdpr' => '1', 'consent_terms' => '1'])->assertHasNoErrors();

        $this->assertSame(['checkout_registration', 'checkout_registration', 'order', 'order'], array_column($this->consents('unica@example.com', $user->id), 2));
    }

    public function test_quotation_page_without_an_account(): void
    {
        $this->withSession(['quotation' => ['products' => ['x' => ['id' => 'x', 'sku' => 'SKU', 'name' => 'Penna', 'quantity' => 100]]]])
            ->post(route('frontend.quotation.store'), ['customer' => ['email' => 'Ospite@Example.com'], 'consent_gdpr' => '1', 'subscribe_newsletter' => '1'])->assertOk();

        $this->assertSame([['privacy', '2026-12-01', 'quotation'], ['newsletter', '2026-12-01', 'quotation']], $this->consents('ospite@example.com', null));
    }

    public function test_quick_quote_of_a_logged_in_customer(): void
    {
        $user = User::query()->create(['name' => 'Cliente', 'email' => 'accesso@example.com', 'password' => Hash::make('password')]);
        $user->assignRole('customer');
        $this->actingAs($user)->postJson('/preventivo/api/aggiungi', ['article_id' => $this->f->a->id, 'quantity' => 150])->assertOk();
        $this->postJson(route('frontend.quotation.api.send'), ['customer' => ['email' => 'altra@example.com'], 'consent_gdpr' => '1'])->assertOk();

        $this->assertSame([['privacy', '2026-12-01', 'quick_quote']], $this->consents('altra@example.com', $user->id));
    }

    /** The texts are the client's: until a version is declared the consent is recorded all the same, without one. */
    public function test_no_version_configured(): void
    {
        config(['mercatura.privacy.versions' => ['privacy' => null, 'terms' => '']]);
        $this->withSession(['quotation' => ['products' => ['x' => ['id' => 'x', 'sku' => 'SKU', 'name' => 'Penna', 'quantity' => 100]]]])
            ->post(route('frontend.quotation.store'), ['customer' => ['email' => 'senza@example.com'], 'consent_gdpr' => '1'])->assertOk();
        $this->assertSame([['privacy', null, 'quotation']], $this->consents('senza@example.com', null));
    }

    /** @return list<array{0: string, 1: string|null, 2: string}> type, version, source; also checks user, IP and time */
    private function consents(string $email, ?int $userId): array
    {
        return array_values(Consent::query()->where('email', $email)->orderBy('id')->get()->map(function (Consent $c) use ($userId): array {
            $this->assertSame($userId, $c->user_id);
            $this->assertSame('127.0.0.1', $c->ip);
            $this->assertTrue($c->accepted_at->isToday());

            return [$c->type->value, $c->version, $c->source->value];
        })->all());
    }

    /** @return array<string, array<string, mixed>> */
    private function cart(): array
    {
        return ['line' => ['articles' => [[$this->f->a->id, 100]], 'customizations' => [], 'has_packaging' => 0, 'sample' => 0]];
    }

    /** @return array<string, string> */
    private function registration(string $email, bool $newsletter = false): array
    {
        return [
            'name' => 'Mario', 'surname' => 'Rossi', 'email' => $email, 'phone' => '0123456789', 'password' => 'password123', 'password_confirmation' => 'password123',
            'customer_type' => 'Azienda', 'company' => 'ACME srl', 'activity' => 'Commercio', 'vat_code' => '01234567890',
            'bill_address' => 'Via Roma 1', 'bill_city' => 'Milano', 'bill_province' => 'MI', 'bill_zip_code' => '20100', 'bill_country' => 'Italia',
            'consent_gdpr' => '1', 'consent_terms' => '1', 'subscribe_newsletter' => $newsletter ? '1' : '0',
        ];
    }
}
