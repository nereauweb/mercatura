<?php

declare(strict_types=1);

namespace App\Actions\Privacy;

use App\Contracts\NewsletterProvider;
use App\Models\Consent;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItemCustomization;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\User;
use App\Support\CaughtExceptionLogger;
use App\Support\Privacy\DataSubject;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Erases a customer (docs/07_PERSONAL_DATA.md): account, addresses, messages,
 * quotations and files go; the orders stay for the tax obligations, with the
 * data an invoice needs (who, tax codes, billing address, delivery place) and
 * no link to an account. A customer with no orders disappears altogether.
 *
 * Refused for an administrator's account and while an order is still open: it
 * could not be delivered without the customer's contacts.
 */
final class EraseCustomerData
{
    /** What an invoice needs of the customer; every other column is emptied. */
    private const INVOICE_FIELDS = ['customer_type', 'name', 'surname', 'company', 'tax_code', 'vat_code', 'sdi_code', 'ipa_code', 'cig_code', 'pec'];

    public function __construct(private readonly NewsletterProvider $newsletter) {}

    /** Why it cannot be done now, or null. */
    public function obstacle(Customer $customer): ?string
    {
        if ($customer->erased_at !== null) {
            return __('admin.privacy.erase.already');
        }
        $subject = DataSubject::of($customer);
        if ($subject->user?->hasRole('admin')) {
            return __('admin.privacy.erase.is_admin');
        }
        $open = $subject->openOrders()->pluck('id')->all();

        return $open !== [] ? __('admin.privacy.erase.open_orders', ['orders' => implode(', ', $open)]) : null;
    }

    /** @return array<string, int> what would go and what would stay, counted */
    public function preview(Customer $customer): array
    {
        $subject = DataSubject::of($customer);
        $orders = $subject->orders()->pluck('id')->all();
        $messages = $subject->messages()->pluck('id')->all();

        return [
            'account' => $subject->user !== null ? 1 : 0,
            'addresses' => $subject->addresses()->count(),
            'messages' => count($messages),
            'quotations' => $subject->quotations()->count(),
            'files' => $this->artwork($orders)->count()
                + $this->mediaCount(new Order, $orders) + $this->mediaCount(new Message, $messages),
            'orders' => count($orders),
        ];
    }

    /**
     * @return list<string> what is left to do by hand, to show; empty when everything is gone
     *
     * @throws AuthorizationException
     * @throws DomainException with the reason to show
     */
    public function handle(Customer $customer, User $admin): array
    {
        if (! Gate::forUser($admin)->allows('eraseData', $customer)) {
            throw new AuthorizationException;
        }
        if (($obstacle = $this->obstacle($customer)) !== null) {
            throw new DomainException($obstacle);
        }
        $subject = DataSubject::of($customer);
        $counts = $this->preview($customer);
        $stripeId = $subject->user?->getAttribute('stripe_id');

        // Rows first, files after the commit: a rollback cannot bring a file back.
        $files = DB::transaction(function () use ($subject, $customer): array {
            // An order placed since the check above.
            Customer::query()->whereIn('id', $subject->customerIds)->lockForUpdate()->get();
            if (($obstacle = $this->obstacle($customer)) !== null) {
                throw new DomainException($obstacle);
            }
            $orderIds = $subject->orders()->pluck('id')->all();
            $messageIds = $subject->messages()->pluck('id')->all();
            $this->consents($subject);
            $files = [...$this->media(new Order, $orderIds), ...$this->media(new Message, $messageIds)];
            foreach ($this->artwork($orderIds)->pluck('file') as $file) {
                $files[] = [OrderItemCustomization::FILE_DISK, (string) $file];
            }
            Message::query()->whereIn('id', $messageIds)->delete();
            $quotationIds = $subject->quotations()->pluck('id')->all();
            QuotationItem::query()->whereIn('quotation_id', $quotationIds)->delete();
            Quotation::withTrashed()->whereIn('id', $quotationIds)->forceDelete();
            $this->customers($subject, $orderIds !== []);
            $this->artwork($orderIds)->update(['file' => null]);
            Order::query()->whereIn('id', $orderIds)->update(['user_id' => null, 'notes' => null]);
            if ($subject->user !== null) {
                $this->account($subject->user, $subject->emails);
            }

            return $files;
        });
        $left = $this->deleteFiles($files);

        // No personal data here: the trace says that it was done, by whom, and how much went.
        Log::info('Customer data erased', ['customer_id' => $customer->id, 'admin_id' => $admin->id] + $counts);

        return array_values(array_filter([
            $left !== [] ? __('admin.privacy.erase.files_failed', ['count' => count($left)]) : null,
            $this->unsubscribe($subject->emails) ? null : __('admin.privacy.erase.newsletter_failed'),
            filled($stripeId) ? __('admin.privacy.erase.payment_account', ['id' => $stripeId]) : null,
        ]));
    }

    /**
     * The files of these models; their rows are deleted here, their files by deleteFiles().
     *
     * @param  list<int>  $ids
     * @return list<array{0: string, 1: string}> disk, path
     */
    private function media(Order|Message $model, array $ids): array
    {
        $files = [];
        $query = Media::query()->where('model_type', $model->getMorphClass())->whereIn('model_id', $ids);
        foreach ((clone $query)->get() as $media) {
            $files[] = [(string) $media->disk, $media->getPathRelativeToRoot()];
        }
        $query->toBase()->delete();

        return $files;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $files
     * @return list<string> those still there, also written to the log: no row points to them any more
     */
    private function deleteFiles(array $files): array
    {
        $left = [];
        foreach ($files as [$disk, $path]) {
            try {
                Storage::disk($disk)->delete($path);
                $gone = ! Storage::disk($disk)->exists($path);
            } catch (Throwable) {
                $gone = false;
            }
            if (! $gone) {
                $left[] = $disk.':'.$path;
            }
        }
        if ($left !== []) {
            Log::error('Customer data erasure: files not deleted', ['files' => $left]);
        }

        return $left;
    }

    private function consents(DataSubject $subject): void
    {
        if (config('mercatura.privacy.consents_after_erasure') === 'delete') {
            $subject->consents()->delete();

            return;
        }
        $subject->consents()->get()->each(fn (Consent $c) => $c->update([
            'user_id' => null, 'email' => null, 'ip' => null, 'erased_at' => now(),
            'email_hash' => filled($c->email) ? Consent::hashEmail((string) $c->email) : null,
        ]));
    }

    private function customers(DataSubject $subject, bool $hasOrders): void
    {
        $addresses = $subject->addresses()->pluck('id')->all();
        foreach ($subject->customers()->get() as $customer) {
            if (! $hasOrders || $subject->orders()->where('customer_id', $customer->id)->doesntExist()) {
                $customer->delete();

                continue;
            }
            $billing = $customer->getRawOriginal('billing_address_id');
            $addresses = array_diff($addresses, [$billing]);
            CustomerAddress::query()->whereKey($billing)->update(['notes' => null]);
            $empty = array_fill_keys(array_diff($customer->getFillable(), self::INVOICE_FIELDS), null);
            // `email` cannot be null; the order keeps its own delivery address.
            $customer->forceFill(['email' => '', 'billing_address_id' => $billing, 'erased_at' => now()] + $empty)->save();
        }
        CustomerAddress::query()->whereIn('id', $addresses)->delete();
    }

    /** @param  list<string>  $emails */
    private function account(User $user, array $emails): void
    {
        $user->tokens()->delete();
        $subscriptions = DB::table('subscriptions')->where('user_id', $user->id)->pluck('id')->all();
        DB::table('subscription_items')->whereIn('subscription_id', $subscriptions)->delete();
        DB::table('subscriptions')->whereIn('id', $subscriptions)->delete();
        DB::table('password_reset_tokens')->whereIn('email', $emails)->delete();
        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->where('user_id', $user->id)->delete();
        }
        $user->delete(); // its roles go with it
    }

    /**
     * @param  list<int>  $orderIds
     * @return \Illuminate\Database\Eloquent\Builder<OrderItemCustomization>
     */
    private function artwork(array $orderIds): \Illuminate\Database\Eloquent\Builder
    {
        return OrderItemCustomization::query()->whereNotNull('file')->where('file', '!=', '')
            ->whereHas('item', fn ($q) => $q->whereIn('order_id', $orderIds));
    }

    /** @param  list<int>  $ids */
    private function mediaCount(Order|Message $model, array $ids): int
    {
        return DB::table('media')->where('model_type', $model->getMorphClass())->whereIn('model_id', $ids)->count();
    }

    /** @param  list<string>  $emails */
    private function unsubscribe(array $emails): bool
    {
        $done = true;
        foreach ($emails as $email) {
            try {
                $this->newsletter->unsubscribe($email);
            } catch (Throwable $e) {
                CaughtExceptionLogger::error('EraseCustomerData newsletter unsubscribe failed', $e);
                $done = false;
            }
        }

        return $done;
    }
}
