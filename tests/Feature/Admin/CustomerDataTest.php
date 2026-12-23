<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Actions\Orders\TransitionOrder;
use App\Actions\Privacy\EraseCustomerData;
use App\Actions\Privacy\ExportCustomerData;
use App\Contracts\NewsletterProvider;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Models\Consent;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemCustomization;
use App\Models\Quotation;
use App\Models\User;
use App\Support\Privacy\DataSubject;
use Database\Seeders\CoreSeeder;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;
use ZipArchive;

/** docs/07_PERSONAL_DATA.md: a customer's data can be exported whole, and erased keeping the orders. */
final class CustomerDataTest extends TestCase
{
    use DatabaseTransactions;

    private const EMAIL = 'giulia.verdi@example.com';

    private User $admin;

    private User $user;

    private Customer $customer;

    private Order $order;

    private OrderItemCustomization $printing;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CoreSeeder::class);
        foreach (['public', 'local', 'reports', Order::FILES_DISK] as $disk) {
            Storage::fake($disk);
        }
        $this->admin = User::query()->create(['name' => 'Admin', 'email' => 'privacy-admin@example.com', 'password' => Hash::make('password')]);
        $this->admin->assignRole('admin');

        $this->user = User::query()->create(['name' => 'Giulia Verdi', 'email' => self::EMAIL, 'password' => Hash::make('password')]);
        $this->user->assignRole('customer');
        $this->user->createToken('app');
        $billing = CustomerAddress::query()->create(['address' => 'Via Fattura 1', 'city' => 'Milano', 'province' => 'MI', 'zip_code' => '20100', 'country' => 'Italia', 'notes' => 'nota-fattura']);
        $shipping = CustomerAddress::query()->create(['address' => 'Via Consegna 2', 'city' => 'Genova', 'province' => 'GE', 'zip_code' => '16100', 'country' => 'Italia', 'notes' => 'nota-consegna']);
        $this->customer = Customer::query()->create([
            'user_id' => $this->user->id, 'customer_type' => 'Azienda', 'email' => self::EMAIL, 'phone' => '+39 333 1112223', 'name' => 'Giulia', 'surname' => 'Verdi',
            'company' => 'Verdi srl', 'activity' => 'Editoria', 'vat_code' => '01234567890', 'sdi_code' => 'ABCDEFG', 'pec' => 'verdi@pec.example.com', 'internal_notes' => 'nota-interna',
            'billing_address_id' => $billing->id, 'shipping_address_id' => $shipping->id,
        ]);
        $this->order = Order::query()->create([
            'user_id' => $this->user->id, 'customer_id' => $this->customer->id, 'status' => 'complete', 'payment_method' => 'bank_transfer', 'payment_status' => 'paid',
            'items_price' => 100, 'delivery_cost' => 8, 'total_price' => 108, 'total_tax' => 23.76, 'total_taxed_price' => 131.76,
            'address' => 'Via Consegna 2', 'city' => 'Genova', 'province' => 'GE', 'zip_code' => '16100', 'country' => 'Italia', 'notes' => 'nota-ordine',
        ]);
        $item = OrderItem::query()->create(['order_id' => $this->order->id, 'product_id' => 0, 'product_sku' => 'SKU-9', 'product_name' => 'Penna Verdi', 'quantity' => 100, 'price' => 100]);
        $this->printing = OrderItemCustomization::query()->create(['item_id' => $item->id, 'label' => 'Tampografia 1 colore', 'quantity' => 100, 'price' => 5, 'file' => 'orders/'.$this->order->id.'/printings/logo.pdf']);
        Storage::disk('local')->put($this->printing->file, 'logo-artwork');
        $this->order->addMediaFromString('contratto')->usingFileName('contratto.pdf')->toMediaCollection(Order::FILES);

        $own = Message::query()->create(['user_id' => $this->user->id, 'email' => self::EMAIL, 'name' => 'Giulia', 'subject' => 'Segnalazione', 'message' => 'messaggio-da-account']);
        $own->addMediaFromString('schermata')->usingFileName('schermata.txt')->toMediaCollection(Message::ATTACHMENTS);
        Message::query()->create(['email' => Str::upper(self::EMAIL), 'name' => 'Giulia', 'message' => 'messaggio-senza-account']);
        foreach (['preventivo-uno', 'preventivo-cestinato'] as $note) {
            $quotation = Quotation::query()->create(['customer_email' => self::EMAIL, 'customer_name' => 'Giulia', 'customer_phone' => '+39 333 1112223']);
            $quotation->items()->create(['sku' => 'SKU-Q', 'name' => 'Borraccia', 'quantity' => 50, 'notes' => $note]);
        }
        $quotation->delete();
        Consent::query()->create(['user_id' => $this->user->id, 'email' => self::EMAIL, 'type' => 'privacy', 'version' => '2026-12', 'source' => 'registration', 'ip' => '203.0.113.7', 'accepted_at' => '2026-12-01 10:00:00']);

        // Somebody else, never to be touched.
        Quotation::query()->create(['customer_email' => 'altro@example.com', 'customer_name' => 'Altro']);
        Message::query()->create(['email' => 'altro@example.com', 'message' => 'altro-messaggio']);
    }

    public function test_the_export_holds_everything_the_site_keeps_about_the_person(): void
    {
        $path = app(ExportCustomerData::class)->handle($this->customer);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $json = (string) $zip->getFromName('dati.json');
        $html = (string) $zip->getFromName('dati.html');
        $contents = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $contents .= $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        foreach ([
            'Giulia Verdi', self::EMAIL, '+39 333 1112223', 'Verdi srl', 'Editoria', '01234567890', 'ABCDEFG', 'verdi@pec.example.com', 'nota-interna',
            'Via Fattura 1', 'nota-fattura', 'Via Consegna 2', 'nota-consegna', 'nota-ordine', 'Penna Verdi', 'Tampografia 1 colore', '131.76',
            'preventivo-uno', 'preventivo-cestinato', 'messaggio-da-account', 'messaggio-senza-account', '203.0.113.7', '2026-12', 'Informativa privacy',
        ] as $expected) {
            $this->assertStringContainsString($expected, $json, $expected);
            $this->assertStringContainsString(e($expected), $html, $expected);
        }
        foreach (['logo-artwork', 'contratto', 'schermata'] as $file) {
            $this->assertStringContainsString($file, $contents, 'file '.$file);
        }
        $this->assertStringNotContainsString('admin.privacy.', $html, 'every field has its Italian label');
        foreach ([(string) $this->user->password, 'altro-messaggio', 'altro@example.com'] as $never) {
            $this->assertStringNotContainsString($never, $contents);
        }
        $this->assertIsArray(json_decode($json, true));
    }

    public function test_the_erasure_removes_the_person_and_keeps_the_orders_with_the_invoice_data(): void
    {
        $this->mock(NewsletterProvider::class)->shouldReceive('unsubscribe')->once()->with(self::EMAIL);
        $orderFile = $this->order->getFirstMedia(Order::FILES);
        $attachment = Message::query()->where('message', 'messaggio-da-account')->firstOrFail()->getFirstMedia(Message::ATTACHMENTS);
        $this->assertNotNull($orderFile);
        $this->assertNotNull($attachment);
        $erase = app(EraseCustomerData::class);
        $this->assertSame(['account' => 1, 'addresses' => 2, 'messages' => 2, 'quotations' => 2, 'files' => 3, 'orders' => 1], $erase->preview($this->customer));

        $this->assertSame([], $erase->handle($this->customer, $this->admin));

        // Gone.
        $this->assertNull(User::query()->find($this->user->id));
        $this->assertSame(0, DB::table('model_has_roles')->where('model_id', $this->user->id)->where('model_type', User::class)->count());
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->user->id)->count());
        $this->assertSame(0, Message::query()->where('email', self::EMAIL)->count());
        $this->assertSame(0, Quotation::withTrashed()->where('customer_email', self::EMAIL)->count());
        $this->assertSame(0, DB::table('quotations_items')->whereIn('notes', ['preventivo-uno', 'preventivo-cestinato'])->count());
        $this->assertSame(0, CustomerAddress::query()->where('address', 'Via Consegna 2')->count());
        Storage::disk('local')->assertMissing('orders/'.$this->order->id.'/printings/logo.pdf');
        Storage::disk(Order::FILES_DISK)->assertMissing($orderFile->getPathRelativeToRoot());
        Storage::disk('reports')->assertMissing($attachment->getPathRelativeToRoot());

        // The order stays, whole and invoiceable, with no account.
        $order = Order::query()->findOrFail($this->order->id);
        $this->assertNull($order->user_id);
        $this->assertNull($order->notes);
        $this->assertSame(['131.76', 'Via Consegna 2', 'Genova'], [(string) $order->total_taxed_price, $order->address, $order->city]);
        $this->assertSame(1, $order->items()->count());
        $this->assertNull($this->printing->fresh()?->file);
        $kept = Customer::query()->findOrFail($this->customer->id);
        $this->assertSame(['Giulia', 'Verdi', 'Verdi srl', '01234567890', 'ABCDEFG', 'verdi@pec.example.com'], [$kept->name, $kept->surname, $kept->company, $kept->vat_code, $kept->sdi_code, $kept->pec]);
        $this->assertSame(['', null, null, null, null, null], [$kept->email, $kept->phone, $kept->activity, $kept->internal_notes, $kept->user_id, $kept->getRawOriginal('shipping_address_id')]);
        $this->assertNotNull($kept->erased_at);
        $billing = CustomerAddress::query()->findOrFail($kept->getRawOriginal('billing_address_id'));
        $this->assertSame(['Via Fattura 1', null], [$billing->address, $billing->notes]);

        // The proof of the consent, readable only by who can name the address.
        $consent = Consent::query()->where('email_hash', Consent::hashEmail(' Giulia.Verdi@example.com '))->sole();
        $this->assertSame(['privacy', '2026-12', 'registration', '2026-12-01'], [$consent->type->value, $consent->version, $consent->source->value, $consent->accepted_at->toDateString()]);
        $this->assertNull($consent->email);
        $this->assertNull($consent->ip);
        $this->assertNull($consent->user_id);

        // Others are untouched, and nobody writes to an address that is no more.
        $this->assertSame(1, Quotation::query()->where('customer_email', 'altro@example.com')->count());
        $this->assertSame(1, Message::query()->where('email', 'altro@example.com')->count());
        $this->assertFalse($order->send_notification('updated', 'user'));
        $this->assertSame([], app(TransitionOrder::class)->handle($order, ['status' => 'cancelled']), 'no mail announced as sent');
        $this->actingAs($this->admin);
        Livewire::test(ViewOrder::class, ['record' => $order->id])->assertOk()->assertSee('Verdi srl');
        $record = Livewire::test(ViewCustomer::class, ['record' => $kept->id]);
        $record->assertOk();
        $record->assertSee(__('admin.privacy.erased_hint'))->assertActionHidden('eraseData')->assertActionHidden('edit');
    }

    public function test_a_customer_without_orders_leaves_nothing_behind(): void
    {
        config(['mercatura.privacy.consents_after_erasure' => 'delete']);
        $this->order->items()->each(fn (OrderItem $i) => $i->delete());
        $this->order->delete();

        app(EraseCustomerData::class)->handle($this->customer, $this->admin);

        $this->assertNull(Customer::query()->find($this->customer->id));
        $this->assertSame(0, CustomerAddress::query()->whereIn('address', ['Via Fattura 1', 'Via Consegna 2'])->count());
        $this->assertSame(0, Consent::query()->count());
    }

    public function test_open_orders_administrators_and_other_roles_are_refused(): void
    {
        $erase = app(EraseCustomerData::class);
        $this->order->update(['status' => 'processing']);
        try {
            $erase->handle($this->customer, $this->admin);
            $this->fail('an open order still needs the customer');
        } catch (DomainException $e) {
            $this->assertStringContainsString((string) $this->order->id, $e->getMessage());
        }
        $this->assertNotNull($this->user->fresh());

        $this->order->update(['status' => 'complete']);
        $this->user->assignRole('admin');
        $this->assertSame(__('admin.privacy.erase.is_admin'), $erase->obstacle($this->customer));

        $this->expectException(AuthorizationException::class);
        $erase->handle($this->customer, User::query()->create(['name' => 'X', 'email' => 'nobody@example.com', 'password' => 'x']));
    }

    /** The site verifies no address: a profile may carry somebody else's. */
    public function test_another_account_with_the_same_address_is_neither_exported_nor_erased(): void
    {
        $this->customer->update(['email' => 'condiviso@example.com']);
        $other = User::query()->create(['name' => 'Bruno Neri', 'email' => 'condiviso@example.com', 'password' => Hash::make('password')]);
        Customer::query()->create(['user_id' => $other->id, 'email' => 'condiviso@example.com', 'name' => 'Bruno', 'customer_type' => 'Privato']);
        Quotation::query()->create(['customer_email' => 'condiviso@example.com', 'customer_name' => 'Bruno']);
        Message::query()->create(['user_id' => $other->id, 'email' => 'condiviso@example.com', 'message' => 'messaggio-di-bruno']);
        // Bruno writes from his account leaving Giulia's address: still his message.
        Message::query()->create(['user_id' => $other->id, 'email' => self::EMAIL, 'message' => 'messaggio-di-bruno-2']);
        Consent::query()->create(['user_id' => $other->id, 'email' => 'condiviso@example.com', 'type' => 'privacy', 'source' => 'registration']);
        DB::table('password_reset_tokens')->insert(['email' => 'condiviso@example.com', 'token' => 'x', 'created_at' => now()]);

        $this->assertSame([self::EMAIL], DataSubject::of($this->customer)->emails);
        $path = app(ExportCustomerData::class)->handle($this->customer);
        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertStringNotContainsString('Bruno', (string) $zip->getFromName('dati.json'));
        $this->assertStringNotContainsString('bruno', (string) $zip->getFromName('dati.json'));
        $zip->close();
        unlink($path);

        app(EraseCustomerData::class)->handle($this->customer, $this->admin);
        $this->assertNotNull($other->fresh());
        $this->assertSame(1, Quotation::query()->where('customer_email', 'condiviso@example.com')->count());
        $this->assertSame(2, Message::query()->where('user_id', $other->id)->count());
        $this->assertNotNull(Consent::query()->where('user_id', $other->id)->sole()->email);
        $this->assertSame(1, DB::table('password_reset_tokens')->where('email', 'condiviso@example.com')->count());
    }

    public function test_an_address_the_account_had_before_is_found_and_one_that_only_looks_the_same_is_not(): void
    {
        Consent::query()->create(['user_id' => $this->user->id, 'email' => 'giulia.vecchia@example.com', 'type' => 'privacy', 'source' => 'order']);
        Quotation::query()->create(['customer_email' => 'Giulia.Vecchia@example.com']);
        // A quotation can be sent with anybody's address: it says nothing about whose it is.
        Consent::query()->create(['user_id' => $this->user->id, 'email' => 'collega@example.com', 'type' => 'privacy', 'source' => 'quotation']);
        Quotation::query()->create(['customer_email' => 'collega@example.com']);
        Quotation::query()->create(['customer_email' => 'giùlia.verdi@example.com']);

        $subject = DataSubject::of($this->customer);
        $this->assertSame([self::EMAIL, 'giulia.vecchia@example.com'], $subject->emails);
        $this->assertSame(3, $subject->quotations()->count(), 'two of the current address, one of the old one');
    }

    public function test_a_failure_half_way_undoes_everything_files_included(): void
    {
        User::deleting(function (User $user): void {
            if ($user->id === $this->user->id) {
                throw new \RuntimeException('half way');
            }
        });
        $attachment = Message::query()->where('message', 'messaggio-da-account')->firstOrFail()->getFirstMedia(Message::ATTACHMENTS);
        try {
            app(EraseCustomerData::class)->handle($this->customer, $this->admin);
            $this->fail('the failure must surface');
        } catch (\RuntimeException $e) {
            $this->assertSame('half way', $e->getMessage());
        }
        $this->assertSame(2, Message::query()->where('email', self::EMAIL)->count());
        $this->assertNotNull($this->order->refresh()->getFirstMedia(Order::FILES));
        Storage::disk('reports')->assertExists((string) $attachment?->getPathRelativeToRoot());
        Storage::disk('local')->assertExists((string) $this->printing->file);
    }

    public function test_what_is_left_to_do_by_hand_is_said(): void
    {
        // A directory in the place of the file: the disk refuses to delete it.
        Storage::disk('local')->put('orders/x/printings/folder/inside.txt', 'x');
        $this->printing->update(['file' => 'orders/x/printings/folder']);
        $this->user->forceFill(['stripe_id' => 'cus_123'])->save();

        $left = app(EraseCustomerData::class)->handle($this->customer, $this->admin);
        $this->assertSame([__('admin.privacy.erase.files_failed', ['count' => 1]), __('admin.privacy.erase.payment_account', ['id' => 'cus_123'])], $left);
    }

    public function test_an_address_created_on_the_fly_belongs_to_the_customer(): void
    {
        $user = User::query()->create(['name' => 'Senza indirizzi', 'email' => 'senza@example.com', 'password' => 'x']);
        $customer = Customer::query()->create(['user_id' => $user->id, 'email' => 'senza@example.com', 'customer_type' => 'Privato']);
        $customer->shipping_address->update(['address' => 'Via Orfana 3']);
        $this->assertSame('Via Orfana 3', $customer->fresh()?->shipping_address->address);
        app(EraseCustomerData::class)->handle($customer, $this->admin);
        $this->assertSame(0, CustomerAddress::query()->where('address', 'Via Orfana 3')->count());
    }

    public function test_a_failing_newsletter_provider_does_not_stop_the_erasure(): void
    {
        $this->mock(NewsletterProvider::class)->shouldReceive('unsubscribe')->andThrow(new \RuntimeException('down'));
        $this->assertSame([__('admin.privacy.erase.newsletter_failed')], app(EraseCustomerData::class)->handle($this->customer, $this->admin));
        $this->assertNull($this->user->fresh());
    }

    public function test_the_admin_actions_ask_first_and_say_what_goes(): void
    {
        $this->actingAs($this->admin);
        $page = Livewire::test(ViewCustomer::class, ['record' => $this->customer->id]);
        $page->assertOk();
        $page->assertSee('203.0.113.7')->assertActionVisible('exportData')->assertActionVisible('eraseData');
        $page->mountAction('eraseData')
            ->assertMountedActionModalSee(__('admin.privacy.erase.counts.quotations', ['count' => 2]))
            ->assertMountedActionModalSee(__('admin.privacy.erase.counts.files', ['count' => 3]))
            ->assertMountedActionModalSee(__('admin.privacy.erase.kept', ['count' => 1]))
            ->unmountAction();
        $page->callAction('eraseData', ['confirmation' => 'sì'])->assertHasActionErrors(['confirmation']);
        $this->assertNotNull($this->user->fresh(), 'nothing happens without the word');
        Livewire::test(ViewCustomer::class, ['record' => $this->customer->id])
            ->callAction('eraseData', ['confirmation' => __('admin.privacy.erase.word')])->assertHasNoActionErrors()->assertNotified(__('admin.privacy.erase.done'));
        $this->assertNull($this->user->fresh());
    }

    public function test_the_admin_action_explains_what_prevents_the_erasure(): void
    {
        $this->actingAs($this->admin);
        $this->order->update(['status' => 'requested']);
        Livewire::test(ViewCustomer::class, ['record' => $this->customer->id])->mountAction('eraseData')
            ->assertMountedActionModalSee(__('admin.privacy.erase.open_orders', ['orders' => $this->order->id]))
            ->assertMountedActionModalDontSee(__('admin.privacy.erase.submit'));
    }

    public function test_the_export_download_is_for_administrators_only(): void
    {
        $url = route('admin.customers.export', $this->customer);
        $this->get($url)->assertRedirect();
        $this->actingAs($this->user)->get($url)->assertForbidden();
        $response = $this->actingAs($this->admin)->get($url)->assertOk();
        $this->assertStringContainsString('dati-cliente-'.$this->customer->id, (string) $response->headers->get('Content-Disposition'));
    }

    /** A new table with personal data must be handled here too, not only left out of the copies. */
    public function test_every_table_of_people_is_handled_or_declared_as_not_about_customers(): void
    {
        $this->assertEqualsCanonicalizing((array) config('content_tables.structure_only'), [...DataSubject::TABLES, ...DataSubject::NOT_CUSTOMERS]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
