<?php

declare(strict_types=1);

namespace App\Support\Privacy;

use App\Enums\ConsentSource;
use App\Models\Consent;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Message;
use App\Models\Order;
use App\Models\Quotation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Everything the site keeps about one person, starting from their customer
 * record (docs/07_PERSONAL_DATA.md): the one place that says which rows are
 * theirs, shared by the export and the erasure. Quotations and messages sent
 * without logging in are found by email address: the current ones and those
 * the account had when it gave a consent. An address is not proof of identity
 * (the site does not verify it), so an address that is another account's login
 * is never used, a row tied to another account is never touched, and the panel
 * shows the addresses used before anything is done.
 *
 * Every table of config/content_tables.php `structure_only` is either read
 * here (TABLES) or declared as not about customers (NOT_CUSTOMERS); a test
 * holds the two lists together.
 */
final class DataSubject
{
    public const TABLES = [
        'users', 'customers', 'customer_addresses', 'orders', 'order_items', 'order_item_articles', 'order_item_customizations', 'order_item_extras',
        'quotations', 'quotations_items', 'messages', 'consents', 'subscriptions', 'subscription_items', 'personal_access_tokens', 'password_reset_tokens', 'sessions', 'model_has_roles',
    ];

    /** Permissions given to single accounts (administrators), and technical queues emptied by the workers. */
    public const NOT_CUSTOMERS = ['model_has_permissions', 'jobs', 'failed_jobs', 'job_batches', 'cache', 'cache_locks', '*_outbox'];

    /**
     * @param  list<int>  $customerIds
     * @param  list<string>  $emails
     */
    private function __construct(public readonly Customer $customer, public readonly ?User $user, public readonly array $customerIds, public readonly array $emails) {}

    public static function of(Customer $customer): self
    {
        $user = $customer->user_id ? User::query()->find($customer->user_id) : null;
        $customers = $user !== null ? Customer::query()->where('user_id', $user->id)->get() : collect([$customer]);
        $emails = $customers->pluck('email')->push($user?->email)
            // Forms that copy the account's own address; a quotation may be sent with anybody's.
            ->merge($user === null ? [] : Consent::query()->where('user_id', $user->id)
                ->whereIn('source', [ConsentSource::Registration, ConsentSource::CheckoutRegistration, ConsentSource::Order])->distinct()->pluck('email'))
            ->map(fn (?string $email): string => Str::lower(trim((string) $email)))->filter()->unique()
            ->reject(fn (string $email): bool => User::query()->where('email', $email)->when($user !== null, fn ($q) => $q->whereKeyNot($user?->id))->exists())
            ->values()->all();

        return new self($customer, $user, array_values($customers->pluck('id')->map(fn ($id): int => (int) $id)->push((int) $customer->id)->unique()->all()), $emails);
    }

    /** @return Builder<Customer> */
    public function customers(): Builder
    {
        return Customer::query()->whereIn('id', $this->customerIds);
    }

    /** @return Builder<CustomerAddress> */
    public function addresses(): Builder
    {
        $ids = $this->customers()->get(['billing_address_id', 'shipping_address_id'])->flatMap(fn (Customer $c): array => [$c->getRawOriginal('billing_address_id'), $c->getRawOriginal('shipping_address_id')]);

        return CustomerAddress::query()->whereIn('id', $ids->filter()->unique()->all());
    }

    /** @return Builder<Order> */
    public function orders(): Builder
    {
        return Order::query()->where(fn (Builder $q) => $q->whereIn('customer_id', $this->customerIds)
            ->when($this->user !== null, fn (Builder $q) => $q->orWhere('user_id', $this->user?->id)));
    }

    /** Orders still to be delivered or cancelled: the shop needs the customer's contacts to close them. @return Builder<Order> */
    public function openOrders(): Builder
    {
        return $this->orders()->whereNotIn('status', ['draft', 'complete', 'cancelled']);
    }

    /** Deleted ones included: they are still in the database. @return Builder<Quotation> */
    public function quotations(): Builder
    {
        return $this->sentFrom(Quotation::withTrashed(), 'customer_email');
    }

    /** @return Builder<Message> */
    public function messages(): Builder
    {
        return $this->ownedOrSentFrom(Message::query());
    }

    /** @return Builder<Consent> */
    public function consents(): Builder
    {
        return $this->ownedOrSentFrom(Consent::query());
    }

    /**
     * The account's rows, and those with one of its addresses and no account.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function ownedOrSentFrom(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q
            ->where(fn (Builder $guest) => $this->sentFrom($guest->whereNull('user_id'), 'email'))
            ->when($this->user !== null, fn (Builder $q) => $q->orWhere('user_id', $this->user?->id)));
    }

    /**
     * Same address whatever the case, but not whatever the accents: the
     * columns' collation takes jose@ for josé@.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function sentFrom(Builder $query, string $column): Builder
    {
        return $query->whereIn(DB::raw('LOWER(TRIM('.$column.')) COLLATE utf8mb4_bin'), $this->emails);
    }
}
