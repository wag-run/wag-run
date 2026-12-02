<?php

namespace App\Mcp\Tools;

use App\Http\Resources\WorkflowResource;
use App\Models\User;
use App\Services\WorkflowApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Create a workflow from a definition, as an unpublished draft: nothing runs until a person publishes it in the editor, at the url returned. The definition is in the format get-workflow returns one in. The answer lists the draft\'s problems, which stop it from being published or tested; fix them with update-draft.')]
class CreateWorkflow extends WorkflowApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'definition' => $schema->object()->description('The workflow: {"format": "wag.run/workflow", "version": 1, "name", "description", "concurrency", "retention_days", "graph": {"nodes": [...], "edges": [...], "variables": [...]}}.')->required(),
        ];
    }

    protected function call(Request $request, WorkflowApi $api, User $user): JsonResource
    {
        return (new WorkflowResource($api->createWorkflow($user, $this->workspace($request, $api, $user), (array) $request->get('definition'))))
            ->withDefinition()->withProblems();
    }
}
