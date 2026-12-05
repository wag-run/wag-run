<?php

namespace App\Models;

use Database\Factories\PluginVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One installed version of a plugin: its manifest, where its files are, and
 * the permissions an admin approved for it. Kept until no published
 * workflow uses it.
 *
 * @property int $id
 * @property int $plugin_id
 * @property string $version
 * @property array<string, mixed> $manifest
 * @property string $path the folder with wag.json and the bundle, under the plugin storage folder
 * @property string $sha256 of the bundle
 * @property string|null $integrity the registry's integrity string for the archive, for npm installs
 * @property array{hosts: list<string>, credential_types: list<string>} $approved_permissions
 * @property string|null $approved_by
 * @property Carbon $created_at
 * @property-read Plugin $plugin
 */
#[Fillable(['plugin_id', 'version', 'manifest', 'path', 'sha256', 'integrity', 'approved_permissions', 'approved_by'])]
class PluginVersion extends Model
{
    /** @use HasFactory<PluginVersionFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'manifest' => 'array',
            'approved_permissions' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Plugin, $this>
     */
    public function plugin(): BelongsTo
    {
        return $this->belongsTo(Plugin::class);
    }
}
