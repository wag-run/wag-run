<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The token a sign-in provider last issued one person for a delegated access
 * entry, kept, encrypted, until shortly before it expires. Runs that act as
 * that person reuse it, and mask it in what they record.
 *
 * @property string $id a UUID
 * @property string $delegated_access_id
 * @property string $user_id
 * @property string $access_token
 * @property string|null $scope the scopes the provider granted, separated by spaces
 * @property string $fingerprint what the entry asked for when the token was issued; a token for other settings isn't used
 * @property Carbon $expires_at
 * @property-read DelegatedAccess $delegatedAccess
 */
#[Fillable(['delegated_access_id', 'user_id', 'access_token', 'scope', 'fingerprint', 'expires_at'])]
#[Hidden(['access_token'])]
class DelegatedAccessToken extends Model
{
    use HasUuids;

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<DelegatedAccess, $this>
     */
    public function delegatedAccess(): BelongsTo
    {
        return $this->belongsTo(DelegatedAccess::class);
    }
}
