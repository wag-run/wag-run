<?php

namespace App\Mcp\Tools;

use App\Http\Resources\ExecutionResource;
use App\Models\User;
use App\Services\WorkflowApi;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;

#[Description('Start a test run of a workflow\'s draft, without publishing it. A test run is real: it sends the emails and messages, calls the other systems, and asks the people its steps name. Tell the person what it will do, and get their go-ahead, before you start one. A draft with problems can\'t be tested. The run continues in the background: use get-run to follow it.')]
class TestDraft extends WorkflowApiTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'workspace' => $schema->string()->description('The workspace slug.')->required(),
            'workflow' => $schema->string()->description('The workflow id.')->required(),
            'input' => $schema->object()->description('For a draft with a Manual trigger: values for its inputs, keyed by input name.'),
            'payload' => $schema->object()->description('For a draft without a Manual trigger: sample data for its first trigger, as that trigger would receive it, such as {"body": {...}} for a Webhook.'),
        ];
    }

    protected function call(Request $request, WorkflowApi $api, User $user): JsonResource
    {
        return new ExecutionResource($api->testDraft($user, $this->workspace($request, $api, $user), (string) $request->get('workflow'), (array) $request->get('input', []), (array) $request->get('payload', [])));
    }
}
