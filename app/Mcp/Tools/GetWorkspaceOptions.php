<?php

namespace App\Mcp\Tools;

use App\Models\User;
use App\Services\WorkflowApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[Description('What a workspace has for node settings to name: its members (their id goes in people settings such as approvers and assignee), its authentication settings (their id goes in credential settings) and the keys of its secrets (read as secrets.KEY). It never returns a secret or authentication value. A list your role can\'t see is left out.')]
class GetWorkspaceOptions extends WorkflowApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
        ];
    }

    protected function call(Request $request, WorkflowApi $api, User $user): JsonResource
    {
        return new JsonResource($api->workspaceOptions($user, $this->workspace($request, $api, $user)));
    }
}
