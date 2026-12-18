<?php

namespace App\Models;

use App\Enums\ExecutionStatus;
use App\Enums\StepStatus;
use App\Events\ExecutionsChanged;
use Carbon\CarbonInterval;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One persisted run of a workflow, pinned to the version it started on.
 *
 * @property string $id a UUID
 * @property int $workspace_id
 * @property string $workflow_id
 * @property int $workflow_version_id
 * @property ExecutionStatus $status
 * @property string $trigger_type
 * @property string|null $trigger_node_id
 * @property array<string, mixed>|null $input
 * @property array<string, mixed>|null $output
 * @property array<string, mixed>|null $error
 * @property list<string>|null $let_through values a node's "Never mask" let through, which the rest of the run doesn't mask by name or shape; never a known secret
 * @property string|null $triggered_by
 * @property string|null $acts_as the person whose delegated access the run uses: who started it, or who started the run that started it
 * @property string|null $cancelled_by
 * @property int|null $parent_step_id
 * @property int $chain_depth 1 for a run nothing else started; one more than its parent's for a run another workflow started
 * @property bool $is_test a test run of the draft, started from the editor
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $real_values_until until when a failed run keeps the real values behind its masks, for a re-run; null when it masked nothing, in the past once they are gone
 * @property-read Workflow $workflow
 * @property-read WorkflowVersion $version
 * @property-read Workspace $workspace
 * @property-read ExecutionStep|null $parentStep
 */
#[Fillable(['workspace_id', 'workflow_id', 'workflow_version_id', 'status', 'trigger_type', 'trigger_node_id', 'input', 'output', 'error', 'let_through', 'triggered_by', 'acts_as', 'cancelled_by', 'parent_step_id', 'chain_depth', 'is_test', 'started_at', 'finished_at', 'real_values_until'])]
class Execution extends Model
{
    use HasUuids;

    /**
     * Tell open Runs lists when a run is added or changes status.
     */
    protected static function booted(): void
    {
        static::created(fn (Execution $execution) => ExecutionsChanged::for($execution));

        static::updated(function (Execution $execution): void {
            if ($execution->wasChanged('status')) {
                ExecutionsChanged::for($execution);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => ExecutionStatus::class,
            'input' => 'array',
            'output' => 'array',
            'error' => 'array',
            'let_through' => 'array',
            'chain_depth' => 'integer',
            'is_test' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'real_values_until' => 'datetime',
        ];
    }

    /**
     * Runs whose reference or ID starts or ends with the search (a leading #
     * is ignored), or whose input, output, or error contains it, ignoring
     * case. Those columns only ever hold masked values, so a search can't
     * find a run by a secret it used.
     *
     * @param  Builder<self>  $query
     */
    public function scopeSearch(Builder $query, string $search): void
    {
        $search = trim($search);

        if ($search === '') {
            return;
        }

        $reference = ltrim($search, '#');
        $mysql = in_array($this->getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
        $contains = $mysql ? [
            "lower(cast(executions.input as char)) like ? escape '!'",
            "lower(cast(executions.output as char)) like ? escape '!'",
            "lower(cast(executions.error as char)) like ? escape '!'",
        ] : [
            "lower(cast(executions.input as text)) like ? escape '!'",
            "lower(cast(executions.output as text)) like ? escape '!'",
            "lower(cast(executions.error as text)) like ? escape '!'",
        ];

        // JSON writes non-ASCII characters as \u codes, whose case lower() can't fold, and escapes
        // slashes, so look for the search as JSON writes it too, in lower and in upper case.
        $asJson = fn (string $text): string => substr((string) json_encode($text), 1, -1);
        $patterns = collect([$search, $asJson(mb_strtolower($search)), $asJson(mb_strtoupper($search))])
            ->map(fn (string $text): string => '%'.preg_replace('/[!%_]/', '!$0', mb_strtolower($text)).'%')
            ->unique();

        $query->where(function (Builder $query) use ($reference, $contains, $patterns): void {
            if (preg_match('/^[0-9a-f-]{4,36}$/i', $reference)) {
                $query->orWhereRaw("lower(cast(executions.id as char(36))) like ? escape '!'", ['%'.strtolower($reference)]);
                $query->orWhereRaw("lower(cast(executions.id as char(36))) like ? escape '!'", [strtolower($reference).'%']);
            }

            foreach ($contains as $sql) {
                foreach ($patterns as $pattern) {
                    $query->orWhereRaw($sql, [$pattern]);
                }
            }
        });
    }

    /**
     * Runs created on or after the first day and on or before the last, each
     * a Y-m-d date in the app's timezone. Either can be left out.
     *
     * @param  Builder<self>  $query
     */
    public function scopeCreatedBetween(Builder $query, ?string $from, ?string $until): void
    {
        $query
            ->when($from, fn (Builder $query, string $from) => $query->where('executions.created_at', '>=', Carbon::parse($from)->startOfDay()))
            ->when($until, fn (Builder $query, string $until) => $query->where('executions.created_at', '<=', Carbon::parse($until)->endOfDay()));
    }

    /**
     * A short reference for people to read and quote: the last eight
     * characters of a run's UUID. The leading characters are a timestamp, so
     * runs started close together share them.
     */
    public static function reference(string $id): string
    {
        return substr(str_replace('-', '', $id), -8);
    }

    /**
     * The trigger node that started the run, as the run's version has it:
     * its id, its node type (such as core.form_trigger), and its settings.
     *
     * @return array{id: string|null, type: string|null, config: array<string, mixed>}
     */
    public function triggerDetails(): array
    {
        $graph = $this->version->toGraph();
        $node = $this->trigger_node_id !== null && $graph->has($this->trigger_node_id) ? $graph->node($this->trigger_node_id) : null;

        return [
            'id' => $this->trigger_node_id,
            'type' => $node?->type,
            'config' => $node->config ?? [],
        ];
    }

    public function isInProgress(): bool
    {
        return in_array($this->status, ExecutionStatus::inProgress(), true);
    }

    /**
     * Whether the run hasn't finished: queued, running, or waiting. Such a
     * run can still be cancelled.
     */
    public function isUnfinished(): bool
    {
        return in_array($this->status, ExecutionStatus::unfinished(), true);
    }

    /**
     * How long the run took, or has taken so far, as "2m 5s".
     */
    public function durationForHumans(): ?string
    {
        if (! $this->started_at) {
            return null;
        }

        $seconds = (int) $this->started_at->diffInSeconds($this->finished_at ?? now());

        return $seconds < 1 ? __('runs.1s') : CarbonInterval::seconds($seconds)->cascade()->forHumans(short: true, parts: 2);
    }

    /**
     * @return BelongsTo<Workflow, $this>
     */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(Workflow::class);
    }

    /**
     * @return BelongsTo<WorkflowVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(WorkflowVersion::class, 'workflow_version_id');
    }

    /**
     * @return BelongsTo<Workspace, $this>
     */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @return HasMany<ExecutionStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(ExecutionStep::class);
    }

    /**
     * The current values of the workflow's variables in this run.
     *
     * @return HasMany<ExecutionVariable, $this>
     */
    public function variables(): HasMany
    {
        return $this->hasMany(ExecutionVariable::class);
    }

    /**
     * @return HasMany<ExecutionStep, $this>
     */
    public function openSteps(): HasMany
    {
        return $this->steps()->whereIn('status', StepStatus::open());
    }

    /**
     * @return BelongsTo<ExecutionStep, $this>
     */
    public function parentStep(): BelongsTo
    {
        return $this->belongsTo(ExecutionStep::class, 'parent_step_id');
    }

    /**
     * @return HasMany<Execution, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(Execution::class, 'parent_step_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by');
    }

    /**
     * The person the run acts as when a step uses delegated access.
     *
     * @return BelongsTo<User, $this>
     */
    public function actsAs(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acts_as');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Files this run made or received.
     *
     * @return HasMany<WorkflowFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(WorkflowFile::class);
    }
}
