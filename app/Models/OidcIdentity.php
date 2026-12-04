<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Links a user to the subject an OIDC provider knows them by.
 *
 * @property string $id a UUID
 * @property string $oidc_provider_id
 * @property string $user_id
 * @property string $subject
 * @property string|null $email
 * @property string|null $refresh_token the provider's refresh token from the last sign-in, kept only while a credential exchanges this provider's sign-in (see App\Services\OidcTokenExchange)
 * @property Carbon|null $last_signed_in_at
 * @property-read User $user
 * @property-read OidcProvider $provider
 */
#[Fillable(['oidc_provider_id', 'user_id', 'subject', 'email', 'refresh_token', 'last_signed_in_at'])]
#[Hidden(['refresh_token'])]
class OidcIdentity extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'last_signed_in_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<OidcProvider, $this>
     */
    public function provider(): BelongsTo
    {
        return $this->belongsTo(OidcProvider::class, 'oidc_provider_id');
    }
}
