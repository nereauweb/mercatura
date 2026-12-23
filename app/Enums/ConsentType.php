<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** consents.type: what the person agreed to. */
enum ConsentType: string implements HasLabel
{
    case Privacy = 'privacy';
    case Terms = 'terms';
    case Newsletter = 'newsletter';

    public function getLabel(): string
    {
        return __('admin.privacy.consent_types.'.$this->value);
    }

    /** The version of the text in force (config mercatura.privacy.versions); null until the installation declares one. */
    public function version(): ?string
    {
        // The newsletter is described in the privacy notice: it has no text of its own.
        $version = trim((string) config('mercatura.privacy.versions.'.($this === self::Terms ? 'terms' : 'privacy')));

        return $version !== '' ? mb_substr($version, 0, 32) : null;
    }
}
