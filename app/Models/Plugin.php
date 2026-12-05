<?php

namespace App\Models;

use Database\Factories\PluginFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A TypeScript plugin an organization installed. Its nodes are offered in
 * every workspace of the organization. New runs of drafts use the active
 * version; a published workflow keeps the version it was published with
 * ({@see WorkflowVersion::$plugin_versions}).
 *
 * @property int $id
 * @property string $organization_id
 * @property string $name the package name, such as "@acme/wag-nodes"
 * @property string $label
 * @property 'npm'|'directory'|'url'|'upload'|'path' $source
 * @property string $source_ref what was installed from: a version range, an address, or a file name
 * @property int|null $active_version_id
 * @property string|null $installed_by
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read PluginVersion|null $activeVersion
 */
#[Fillable(['organization_id', 'name', 'label', 'source', 'source_ref', 'active_version_id', 'installed_by'])]
class Plugin extends Model
{
    /** @use HasFactory<PluginFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<PluginVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(PluginVersion::class);
    }

    /**
     * @return BelongsTo<PluginVersion, $this>
     */
    public function activeVersion(): BelongsTo
    {
        return $this->belongsTo(PluginVersion::class, 'active_version_id');
    }
}
