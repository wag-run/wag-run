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
#[Description('The node types a workflow in the workspace can be built from. Without types, a short list of every one: its type, label, kind (trigger or action) and palette group. With types, everything about those: their settings (inputs), outputs and ports. Read the full entry of every type you use before writing its config.')]
class GetNodeCatalog extends WorkflowApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'types' => $schema->array()->items($schema->string())->description('Node types to describe in full, such as core.approval. Leave out to list every type briefly.'),
        ];
    }

    protected function call(Request $request, WorkflowApi $api, User $user): JsonResource
    {
        return new JsonResource($api->nodeCatalog($user, $this->workspace($request, $api, $user), array_map(strval(...), array_values((array) $request->get('types', [])))));
    }
}
