<?php

namespace App\Mcp\Tools;

use App\Http\Resources\WorkflowResource;
use App\Models\User;
use App\Services\WorkflowApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Replace a workflow\'s draft with a new graph. Nothing is published: the published version keeps running until a person publishes the draft in the editor. Give the draft_revision you read the draft at; if someone changed the draft since, nothing is saved and you should get the workflow again. The answer lists the draft\'s problems, which stop it from being published or tested.')]
class UpdateDraft extends WorkflowApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'workflow' => $schema->string()->description('The workflow id.')->required(),
            'revision' => $schema->integer()->description('The draft_revision of the workflow when you last got it.')->required(),
            'graph' => $schema->object()->description('The whole new graph, as in a definition\'s graph: {"nodes": [...], "edges": [...], "variables": [...]}. It replaces the draft, so include what should stay.')->required(),
        ];
    }

    protected function call(Request $request, WorkflowApi $api, User $user): JsonResource
    {
        $request->validate(['revision' => ['required', 'integer']]);

        return (new WorkflowResource($api->updateDraft($user, $this->workspace($request, $api, $user), (string) $request->get('workflow'), (int) $request->get('revision'), (array) $request->get('graph'))))
            ->withDefinition()->withProblems();
    }
}
