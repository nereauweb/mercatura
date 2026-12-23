<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** consents.source: the form the consent was given in. */
enum ConsentSource: string implements HasLabel
{
    case Registration = 'registration';
    case CheckoutRegistration = 'checkout_registration';
    case Order = 'order';
    case Quotation = 'quotation';
    case QuickQuote = 'quick_quote';

    public function getLabel(): string
    {
        return __('admin.privacy.consent_sources.'.$this->value);
    }
}
