<?php

declare(strict_types=1);

namespace App\Filament\Resources\Customers\Pages;

use App\Actions\Privacy\EraseCustomerData;
use App\Filament\Resources\Customers\CustomerResource;
use App\Models\Customer;
use App\Models\User;
use App\Support\Privacy\DataSubject;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\HtmlString;

final class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
            Action::make('exportData')->label(__('admin.privacy.export.action'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->authorize('exportData')
                ->url(fn (Customer $record): string => route('admin.customers.export', $record)),
            Action::make('eraseData')->label(__('admin.privacy.erase.action'))->icon('heroicon-o-trash')->color('danger')
                ->authorize('eraseData')
                ->visible(fn (Customer $record): bool => $record->erased_at === null)
                ->requiresConfirmation()
                ->modalHeading(__('admin.privacy.erase.heading'))
                ->modalDescription(fn (Customer $record): HtmlString => self::summary($record))
                ->modalSubmitActionLabel(__('admin.privacy.erase.submit'))
                // Nothing to confirm while something prevents it: the reason is in the description.
                ->modalSubmitAction(fn (Customer $record): ?bool => app(EraseCustomerData::class)->obstacle($record) === null ? null : false)
                ->schema(fn (Customer $record): array => app(EraseCustomerData::class)->obstacle($record) !== null ? [] : [
                    TextInput::make('confirmation')->label(__('admin.privacy.erase.confirmation', ['word' => __('admin.privacy.erase.word')]))
                        ->required()->in([__('admin.privacy.erase.word')])->autocomplete(false),
                ])
                ->action(fn (Customer $record) => $this->erase($record)),
        ];
    }

    private function erase(Customer $customer): void
    {
        $admin = auth()->user();
        try {
            abort_unless($admin instanceof User, 403);
            $left = app(EraseCustomerData::class)->handle($customer, $admin);
        } catch (DomainException $e) {
            Notification::make()->title($e->getMessage())->danger()->persistent()->send();

            return;
        }
        $notification = Notification::make()->title(__('admin.privacy.erase.done'));
        $left === [] ? $notification->success()->send() : $notification->body(implode(' ', $left))->warning()->persistent()->send();
        $this->redirect(CustomerResource::getUrl('index'));
    }

    /** What goes and what stays, counted now. */
    private static function summary(Customer $customer): HtmlString
    {
        $erase = app(EraseCustomerData::class);
        if (($obstacle = $erase->obstacle($customer)) !== null) {
            return new HtmlString(e($obstacle));
        }
        $counts = $erase->preview($customer);
        $removed = '';
        foreach (['account', 'addresses', 'messages', 'quotations', 'files'] as $key) {
            $removed .= '<li>'.e(__('admin.privacy.erase.counts.'.$key, ['count' => $counts[$key]])).'</li>';
        }

        return new HtmlString(
            // Inline styles: the panel's stylesheet has no utilities for lists.
            '<div style="text-align: start"><p>'.e(__('admin.privacy.erase.removed')).'</p><ul style="margin: .5rem 0; padding-inline-start: 1.5rem; list-style: disc">'.$removed.'</ul>'
            .'<p>'.e(__($counts['orders'] > 0 ? 'admin.privacy.erase.kept' : 'admin.privacy.erase.nothing_kept', ['count' => $counts['orders']])).'</p>'
            .'<p style="margin-top: .5rem">'.e(__('admin.privacy.erase.emails', ['emails' => implode(', ', DataSubject::of($customer)->emails) ?: '-'])).'</p>'
            .'<p style="margin-top: .5rem">'.e(__('admin.privacy.erase.warning')).'</p></div>'
        );
    }
}
