<?php

declare(strict_types=1);

namespace App\Actions\Privacy;

use App\Enums\ConsentSource;
use App\Enums\ConsentType;
use App\Models\Consent;
use Illuminate\Support\Str;

/** Stores the consents given with a form, with the version of the text in force. Only what was accepted is recorded. */
final class RecordConsents
{
    /** @param  array<string, bool>  $given  ConsentType value => accepted */
    public function handle(ConsentSource $source, string $email, ?int $userId, array $given): void
    {
        foreach (ConsentType::cases() as $type) {
            if (! ($given[$type->value] ?? false)) {
                continue;
            }
            Consent::query()->create([
                'user_id' => $userId,
                'email' => Str::lower(trim($email)),
                'type' => $type,
                'version' => $type->version(),
                'source' => $source,
                'ip' => request()->ip(),
                'accepted_at' => now(),
            ]);
        }
    }
}
