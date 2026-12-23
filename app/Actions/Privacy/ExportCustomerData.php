<?php

declare(strict_types=1);

namespace App\Actions\Privacy;

use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Message;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemCustomization;
use App\Support\Privacy\DataSubject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use ZipArchive;

/**
 * A person's data in one ZIP: `dati.html` to read, `dati.json` with the same
 * content for another system, and the files they sent. Secrets are not data of
 * the person: no password hash, no token.
 */
final class ExportCustomerData
{
    /** Path of a temporary ZIP; the caller deletes it after sending. */
    public function handle(Customer $customer): string
    {
        $subject = DataSubject::of($customer);
        $files = [];
        $data = $this->data($subject, $files);

        $path = (string) tempnam(sys_get_temp_dir(), 'export_');
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export file could not be created.');
        }
        foreach ($files as $name => [$disk, $file]) {
            if (Storage::disk($disk)->exists($file)) {
                $zip->addFile(Storage::disk($disk)->path($file), $name);
            }
        }
        $zip->addFromString('dati.json', (string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $zip->addFromString('dati.html', view('privacy.export', ['data' => $data, 'date' => now()])->render());
        if (! $zip->close()) {
            throw new RuntimeException('The export file could not be written.');
        }

        return $path;
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $files  filled with name in the ZIP => disk, path
     * @return array<string, list<array<string, mixed>>>
     */
    private function data(DataSubject $subject, array &$files): array
    {
        $user = $subject->user;

        return [
            'account' => $user === null ? [] : [[
                ...$this->only($user, ['name', 'email', 'email_verified_at', 'created_at', 'updated_at', 'stripe_id', 'pm_type', 'pm_last_four']),
                'roles' => $user->getRoleNames()->implode(', '),
                'open_access_keys' => $user->tokens()->count(),
            ]],
            'profile' => $this->rows($subject->customers()->get(), ['customer_type', 'name', 'surname', 'company', 'activity', 'email', 'phone', 'tax_code', 'vat_code', 'sdi_code', 'ipa_code', 'cig_code', 'pec', 'shared_notes', 'internal_notes', 'created_at', 'updated_at']),
            'addresses' => array_values($subject->addresses()->get()->map(fn (CustomerAddress $a): array => [
                'address_type' => $subject->customers()->where('billing_address_id', $a->id)->exists() ? __('admin.customer.billing_address') : __('admin.customer.shipping_address'),
                ...$this->only($a, ['address', 'zip_code', 'city', 'province', 'country', 'notes']),
            ])->all()),
            'orders' => array_values($subject->orders()->with(['items.articles', 'items.customizations', 'items.extras', 'media'])->orderBy('id')->get()
                ->map(function (Order $order) use (&$files): array {
                    return $this->order($order, $files);
                })->all()),
            'quotations' => array_values($subject->quotations()->with('items')->orderBy('id')->get()->map(fn (Model $q): array => [
                ...$this->only($q, ['id', 'created_at', 'customer_name', 'customer_surname', 'customer_company', 'customer_type', 'customer_activity', 'customer_email', 'customer_phone']),
                'items' => $this->rows($q->getRelation('items'), ['sku', 'name', 'quantity', 'color', 'size', 'customization', 'notes']),
            ])->all()),
            'messages' => array_values($subject->messages()->with('media')->orderBy('id')->get()->map(function (Message $m) use (&$files): array {
                $row = $this->only($m, ['id', 'created_at', 'name', 'surname', 'company', 'activity', 'email', 'phone', 'subject', 'message', 'page_url', 'consent_gdpr', 'consent_terms', 'subscribe_newsletter', 'screenshot_consent_at', 'forwarded_at']);
                $row['context'] = $m->context !== null ? json_encode($m->context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;
                $row['files'] = $this->media($m, 'messaggio-'.$m->id, $files);

                return $row;
            })->all()),
            'consents' => array_values($subject->consents()->orderBy('id')->get()->map(fn (Model $c): array => [
                'type' => $c->getAttribute('type')->getLabel(), 'version' => $c->getAttribute('version'), 'source' => $c->getAttribute('source')->getLabel(),
                ...$this->only($c, ['accepted_at', 'email', 'ip']),
            ])->all()),
            'subscriptions' => $user === null ? [] : $this->rows($user->subscriptions()->get(), ['type', 'stripe_status', 'quantity', 'created_at', 'ends_at']),
        ];
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $files
     * @return array<string, mixed>
     */
    private function order(Order $order, array &$files): array
    {
        $row = $this->only($order, ['id', 'created_at', 'items_price', 'delivery_cost', 'total_price', 'total_tax', 'total_taxed_price', 'address', 'zip_code', 'city', 'province', 'country', 'notes', 'tracking_code', 'payment_transaction']);
        $row['status'] = Order::$status_names[$order->status] ?? $order->status;
        $row['payment_method'] = Order::$payment_method_names[$order->payment_method] ?? $order->payment_method;
        $row['payment_status'] = Order::$payment_status_names[$order->payment_status] ?? $order->payment_status;
        $row['items'] = array_values($order->items->map(function (OrderItem $item) use ($order, &$files): array {
            return [
                ...$this->only($item, ['product_sku', 'product_name', 'quantity', 'unit_price', 'price', 'shipping_date']),
                'articles' => $this->rows($item->articles, ['article_sku', 'article_color_label', 'article_size_label', 'quantity', 'unit_price', 'price']),
                'customizations' => array_values($item->customizations->map(function (OrderItemCustomization $c) use ($order, &$files): array {
                    $row = $this->only($c, ['label', 'quantity', 'price']);
                    if (filled($c->file)) {
                        $row['file'] = 'file/ordine-'.$order->id.'/'.basename((string) $c->file);
                        $files[$row['file']] = [OrderItemCustomization::FILE_DISK, (string) $c->file];
                    }

                    return $row;
                })->all()),
                'extras' => $this->rows($item->extras, ['label', 'price']),
            ];
        })->all());
        $row['files'] = $this->media($order, 'ordine-'.$order->id, $files);

        return $row;
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $files
     * @return list<string>
     */
    private function media(Order|Message $model, string $folder, array &$files): array
    {
        $names = [];
        foreach ($model->media as $media) {
            $names[] = $name = 'file/'.$folder.'/'.$media->id.'-'.Str::slug(pathinfo((string) $media->file_name, PATHINFO_FILENAME)).'.'.pathinfo((string) $media->file_name, PATHINFO_EXTENSION);
            $files[$name] = [(string) $media->disk, $media->getPathRelativeToRoot()];
        }

        return $names;
    }

    /**
     * @param  iterable<Model>  $models
     * @param  list<string>  $fields
     * @return list<array<string, mixed>>
     */
    private function rows(iterable $models, array $fields): array
    {
        $rows = [];
        foreach ($models as $model) {
            $rows[] = $this->only($model, $fields);
        }

        return $rows;
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function only(Model $model, array $fields): array
    {
        $row = [];
        foreach ($fields as $field) {
            $value = $model->getAttribute($field);
            $row[$field] = $value instanceof \DateTimeInterface ? $value->format('d/m/Y H:i') : $value;
        }

        return $row;
    }
}
