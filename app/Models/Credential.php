<?php

namespace App\Models;

use App\Credentials\CredentialType;
use App\Credentials\CredentialTypeRegistry;
use Database\Factories\CredentialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A reusable workspace authentication setting (HTTP Basic, API token, AI
 * provider key, OAuth connection). The whole config is encrypted at rest.
 *
 * Nodes refer to a setting by its UUID, and people know it by its
 * description, which is unique in the workspace.
 *
 * A setting each person connects for themselves (per_person, or a type
 * that always is) holds the app's details only. Each person's tokens are
 * in their own {@see PersonalConnection}, and a run uses the connection of
 * the person it acts as (see App\Services\PersonalConnections).
 *
 * @property string $id a UUID
 * @property int $workspace_id
 * @property string $type
 * @property array<string, mixed> $config
 * @property string $description
 * @property bool $per_person each person connects their own account
 * @property-read Workspace $workspace
 */
#[Fillable(['type', 'config', 'description', 'per_person'])]
#[Hidden(['config'])]
class Credential extends Model
{
    /** @use HasFactory<CredentialFactory> */
    use HasFactory, HasUuids;

    /**
     * The person's connection this copy of the setting acts with, when a
     * run uses it as that person. Such a copy carries their tokens in its
     * config, so it is never saved.
     */
    public ?PersonalConnection $person = null;

    protected static function booted(): void
    {
        static::saving(function (Credential $credential): void {
            if ($credential->person !== null) {
                throw new LogicException('A credential acting as a person holds that person\'s tokens and cannot be saved.');
            }
        });
    }

    protected function casts(): array
    {
        return [
            'config' => 'encrypted:array',
            'per_person' => 'boolean',
        ];
    }

    /**
     * Whether each person connects their own account, so a run uses the
     * connection of the person it acts as.
     */
    public function isPerPerson(): bool
    {
        return $this->per_person || $this->credentialType()->alwaysPerPerson();
    }

    /**
     * A copy of this setting that acts with one person's connection: the
     * setting's own details with that person's tokens on top.
     */
    public function actingWith(PersonalConnection $connection): static
    {
        $copy = clone $this;
        $copy->config = [...$this->config, ...$connection->config];
        $copy->person = $connection;

        return $copy;
    }

    public function credentialType(): CredentialType
    {
        return app(CredentialTypeRegistry::class)->get($this->type);
    }

    /**
     * The secret values in the config, for redaction.
     *
     * @return list<string>
     */
    public function secretValues(): array
    {
        return $this->credentialType()->secretValues($this->config);
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * Each person's own connection, for a setting people connect themselves.
     *
     * @return HasMany<PersonalConnection, $this>
     */
    public function personalConnections(): HasMany
    {
        return $this->hasMany(PersonalConnection::class);
    }
}
