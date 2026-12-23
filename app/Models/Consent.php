<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ConsentSource;
use App\Enums\ConsentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One consent as given: rows are added, never changed (except by an erasure).
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $email
 * @property string|null $email_hash
 * @property ConsentType $type
 * @property string|null $version
 * @property ConsentSource $source
 * @property string|null $ip
 * @property Carbon $accepted_at
 * @property Carbon|null $erased_at
 */
class Consent extends Model
{
    public $timestamps = false;

    protected $table = 'consents';

    protected $fillable = ['user_id', 'email', 'email_hash', 'type', 'version', 'source', 'ip', 'accepted_at', 'erased_at'];

    protected $casts = ['type' => ConsentType::class, 'source' => ConsentSource::class, 'accepted_at' => 'datetime', 'erased_at' => 'datetime'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The trace left by an erasure: keyed with APP_KEY, so a leaked table cannot be matched against a list of addresses. */
    public static function hashEmail(string $email): string
    {
        return hash_hmac('sha256', Str::lower(trim($email)), (string) config('app.key'));
    }
}
