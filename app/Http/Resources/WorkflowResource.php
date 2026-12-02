<?php

namespace App\Http\Resources;

use App\Engine\Editor\WorkflowExport;
use App\Models\Workflow;
use App\Services\ManualRuns;
use App\Services\WorkflowApi;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A workflow, with the inputs a run of it takes: the fields of its Manual
 * trigger, if it has one. With its definition when asked for: the draft, in
 * the format workflows export and import in. With the draft's problems,
 * what stops it from being published or tested, after a change to it.
 *
 * @mixin Workflow
 */
class WorkflowResource extends JsonResource
{
    protected bool $withDefinition = false;

    protected bool $withProblems = false;

    public function withDefinition(bool $withDefinition = true): static
    {
        $this->withDefinition = $withDefinition;

        return $this;
    }

    public function withProblems(bool $withProblems = true): static
    {
        $this->withProblems = $withProblems;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'enabled' => $this->is_enabled,
            'published_version' => $this->publishedVersion?->number,
            'draft_revision' => $this->draft_revision,
            'inputs' => array_map(fn (array $field) => [
                'name' => $field['name'],
                'label' => $field['label'] ?? $field['name'],
                'type' => $field['type'] ?? 'text',
                'required' => (bool) ($field['required'] ?? false),
                'options' => ($field['type'] ?? 'text') === 'select' ? (array) ($field['options'] ?? []) : null,
            ], app(ManualRuns::class)->fields($this->resource)),
            'url' => route('workspaces.workflows.edit', [$this->workspace, $this->resource]),
            'definition' => $this->when($this->withDefinition, fn () => WorkflowExport::export($this->resource)),
            'problems' => $this->when($this->withProblems, fn () => app(WorkflowApi::class)->draftProblems($this->resource)),
        ];
    }
}
