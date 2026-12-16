<?php

namespace Tests\Feature\Runs;

use App\Enums\ExecutionStatus;
use App\Enums\WorkspaceRole;
use App\Models\Execution;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ManualRunTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    /**
     * @return array{Workspace, Workflow, User}
     */
    private function setUpWorkflow(WorkspaceRole $role = WorkspaceRole::Editor): array
    {
        $workspace = Workspace::factory()->create();
        $user = User::factory()->memberOf($workspace, $role)->create();
        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => ['core.manual_trigger', ['fields' => [['name' => 'amount', 'label' => 'Amount', 'type' => 'number', 'required' => true]]]],
                'say' => ['core.compose', ['template' => 'Refund {{ trigger.values.amount }}']]],
            ['start->say'],
        ), $workspace);

        return [$workspace, $workflow, $user];
    }

    public function test_run_asks_for_the_manual_triggers_inputs_then_opens_the_run(): void
    {
        [$workspace, $workflow, $user] = $this->setUpWorkflow();

        $this->openEditor($user, $workflow)->assertInertia(fn (Assert $page) => $page
            ->component('workflows/edit')
            ->where('can.run', true)
            ->where('run.fields.0.name', 'amount')
            ->where('run.fields.0.required', true));

        $this->assertSame(0, Execution::count());

        $response = $this->post($this->editorRoute('run', $workflow), ['runValues' => ['amount' => '120']]);

        $execution = Execution::sole();
        $response->assertRedirect(route('workspaces.executions.show', [$workspace, $execution]));
        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame($user->id, $execution->triggered_by);
        $this->assertSame(['values' => ['amount' => 120]], $execution->input);
        $this->assertSame(['value' => 'Refund 120'], $this->stepFor($execution, 'say')->output);
    }

    public function test_an_inertia_visit_that_starts_a_run_leaves_for_the_run_page(): void
    {
        [$workspace, $workflow, $user] = $this->setUpWorkflow();
        $this->openEditor($user, $workflow);

        $response = $this->withHeader('X-Inertia', 'true')->post($this->editorRoute('run', $workflow), ['runValues' => ['amount' => '5']]);

        $response->assertStatus(409)->assertHeader('X-Inertia-Location', route('workspaces.executions.show', [$workspace, Execution::sole()]));
    }

    public function test_missing_required_inputs_are_reported_on_the_form(): void
    {
        [, $workflow, $user] = $this->setUpWorkflow();

        $this->openEditor($user, $workflow);
        $this->post($this->editorRoute('run', $workflow), ['runValues' => ['amount' => null]])
            ->assertRedirect($this->editorUrl($workflow))
            ->assertSessionHasErrors('runValues.amount');

        $this->assertSame(0, Execution::count());
    }

    public function test_a_workflow_without_inputs_runs_straight_away_from_its_first_trigger(): void
    {
        $workspace = Workspace::factory()->create();
        $user = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $workflow = $this->publishedWorkflow($this->graph(
            ['hook' => 'core.webhook_trigger', 'say' => ['core.compose', ['template' => 'hi']]],
            ['hook->say'],
        ), $workspace);

        $this->openEditor($user, $workflow)->assertInertia(fn (Assert $page) => $page->where('can.run', true)->where('run.fields', []));

        $this->post($this->editorRoute('run', $workflow))->assertRedirect();

        $execution = Execution::sole();
        $this->assertSame('hook', $execution->trigger_node_id);
        $this->assertSame('manual', $execution->trigger_type);
    }

    public function test_viewers_cannot_run_and_unpublished_workflows_cannot_be_run(): void
    {
        [$workspace, $workflow] = $this->setUpWorkflow();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->openEditor($viewer, $workflow)->assertInertia(fn (Assert $page) => $page->where('can.run', false));
        $this->post($this->editorRoute('run', $workflow), ['runValues' => ['amount' => '120']])->assertForbidden();

        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $draft = Workflow::factory()->for($workspace)->create();

        $this->openEditor($editor, $draft)->assertInertia(fn (Assert $page) => $page->where('can.run', false));
        $this->post($this->editorRoute('run', $draft))->assertSessionHasErrors('run');

        $this->assertSame(0, Execution::count());
    }
}
