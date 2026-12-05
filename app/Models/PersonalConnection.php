<?php

namespace App\Models;

use Database\Factories\PersonalConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's token for a credential that acts as a person, such as
 * OIDC token exchange, encrypted at rest and kept until shortly before it
 * expires. A run uses the token of the person it acts as, and nobody else's.
 *
 * The config holds access_token, expires_at (a Unix time), and "for": a
 * fingerprint of the credential's settings when the token was issued
 * (see App\Services\OidcTokenExchange).
 *
 * @property string $id a UUID
 * @property string $credential_id
 * @property string $user_id
 * @property array<string, mixed> $config
 * @property-read Credential $credential
 * @property-read User $user
 */
#[Fillable(['credential_id', 'user_id', 'config'])]
#[Hidden(['config'])]
class PersonalConnection extends Model
{
    /** @use HasFactory<PersonalConnectionFactory> */
    use HasFactory, HasUuids;

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
        ];
    }

    /**
     * The tokens in the config, for redaction.
     *
     * @return list<string>
     */
    public function secretValues(): array
    {
        return array_values(array_filter(
            [$this->config['access_token'] ?? null, $this->config['refresh_token'] ?? null],
            fn (mixed $value) => is_string($value) && $value !== '',
        ));
    }

    /**
     * @return BelongsTo<Credential, $this>
     */
    public function credential(): BelongsTo
    {
        return $this->belongsTo(Credential::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
