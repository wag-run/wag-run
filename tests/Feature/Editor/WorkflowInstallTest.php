<?php

namespace Tests\Feature\Editor;

use App\Engine\Editor\WorkflowExport;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\WorkflowInstalls;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class WorkflowInstallTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    public function test_a_posted_workflow_installs_as_a_draft_once_the_user_confirms_after_sign_in(): void
    {
        $workspace = Workspace::factory()->create(['name' => 'Alpha']);
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $installUrl = $this->post(route('workflow-installs.store'), ['workflow' => json_encode($this->definition())])
            ->assertStatus(303)
            ->headers->get('Location');

        $this->get($installUrl)->assertRedirect(route('login'));
        $this->assertSame(0, Workflow::count());

        $this->actingAs($editor)->get($installUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('public/workflow-install')
                ->where('workflowName', 'Welcome email')
                ->where('workspaces', [['id' => $workspace->id, 'name' => 'Alpha']]));
        $this->assertSame(0, Workflow::count(), 'opening the link, which any site can send the browser to, installs nothing');

        $this->actingAs($editor)->post(route('workflow-installs.show.install', basename($installUrl)), ['workspaceId' => (string) $workspace->id])
            ->assertRedirect(route('workspaces.workflows.edit', [$workspace, $workflow = Workflow::sole()]));

        $this->assertTrue($workflow->workspace->is($workspace));
        $this->assertSame('Welcome email', $workflow->name);
        $this->assertSame($editor->id, $workflow->owner_id);
        $this->assertNull($workflow->published_version_id);
        $this->assertSame(['start', 'call'], array_keys($workflow->draft()->nodes));

        $this->actingAs($editor)->get($installUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('public/workflow-install')->where('workflowName', null));
        $this->assertSame(1, Workflow::count(), 'an install link installs once');
    }

    public function test_users_with_several_workspaces_choose_one_starting_from_the_current_one(): void
    {
        $alpha = Workspace::factory()->create(['name' => 'Alpha']);
        $beta = Workspace::factory()->for($alpha->organization)->create(['name' => 'Beta']);
        $viewOnly = Workspace::factory()->for($alpha->organization)->create(['name' => 'Gamma']);
        $editor = User::factory()
            ->memberOf($alpha, WorkspaceRole::Editor)
            ->memberOf($beta, WorkspaceRole::Editor)
            ->memberOf($viewOnly, WorkspaceRole::Viewer)
            ->create(['current_workspace_id' => $beta->id]);

        $installUrl = $this->post(route('workflow-installs.store'), ['workflow' => json_encode($this->definition())])->headers->get('Location');

        $this->actingAs($editor)->get($installUrl)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('public/workflow-install')
                ->where('workflowName', 'Welcome email')
                ->where('workspaces', [['id' => $beta->id, 'name' => 'Beta'], ['id' => $alpha->id, 'name' => 'Alpha']]));
        $this->assertSame(0, Workflow::count(), 'nothing installs until a workspace is chosen');

        $token = basename($installUrl);

        $this->actingAs($editor)->post(route('workflow-installs.show.install', $token), ['workspaceId' => (string) $viewOnly->id])
            ->assertForbidden();

        $this->actingAs($editor)->post(route('workflow-installs.show.install', $token), ['workspaceId' => ''])
            ->assertSessionHasErrors('workspaceId');

        $this->actingAs($editor)->post(route('workflow-installs.show.install', $token), ['workspaceId' => (string) $alpha->id])
            ->assertRedirect(route('workspaces.workflows.edit', [$alpha, $workflow = Workflow::sole()]));

        $this->assertTrue($workflow->workspace->is($alpha));
    }

    public function test_a_definition_posted_as_fields_installs_too(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $installUrl = $this->post(route('workflow-installs.store'), ['workflow' => $this->definition()])->headers->get('Location');
        $this->confirmInstall($editor, $workspace, $installUrl);

        $this->assertSame('Welcome email', Workflow::sole()->name);
    }

    public function test_a_definition_posted_as_the_request_body_installs_too(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $json = json_encode($this->definition());

        foreach (['application/json', 'text/plain'] as $contentType) {
            $installUrl = $this->call('POST', route('workflow-installs.store'), server: ['CONTENT_TYPE' => $contentType], content: $json)
                ->assertStatus(303)
                ->headers->get('Location');
            $this->confirmInstall($editor, $workspace, $installUrl);
        }

        $this->assertSame(['Welcome email', 'Welcome email'], Workflow::pluck('name')->all());
    }

    public function test_posting_a_workflow_leaves_the_session_cookie_alone(): void
    {
        $response = $this->post(route('workflow-installs.store'), ['workflow' => json_encode($this->definition())])->assertStatus(303);

        $this->assertSame([], $response->headers->getCookies(), 'a cross-site post arrives without the session cookie, so a new one would sign the user out');
    }

    public function test_posts_without_a_workflow_definition_are_refused(): void
    {
        $this->post(route('workflow-installs.store'))->assertStatus(422);
        $this->post(route('workflow-installs.store'), ['workflow' => '{"name": "Not an export"}'])->assertStatus(422);
        $this->post(route('workflow-installs.store'), ['workflow' => str_repeat('x', WorkflowInstalls::MAX_BYTES + 1)])->assertStatus(413);
    }

    public function test_users_who_cannot_edit_workflows_cannot_install_one(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $installUrl = $this->post(route('workflow-installs.store'), ['workflow' => json_encode($this->definition())])->headers->get('Location');

        $this->actingAs($viewer)->get($installUrl)->assertForbidden();
        $this->assertSame(0, Workflow::count());
    }

    public function test_the_editor_asks_to_keep_an_installed_workflow_until_kept(): void
    {
        [$editor, $workspace, $workflow] = $this->install();

        $this->openEditor($editor, $workflow)->assertInertia(fn (Assert $page) => $page->component('workflows/edit')->where('pendingInstall', true));

        $this->post($this->editorRoute('install.keep', $workflow))
            ->assertRedirect($this->editorUrl($workflow))
            ->assertInertiaFlash('toast.variant', 'success');

        $this->openEditor($editor, $workflow)->assertInertia(fn (Assert $page) => $page->where('pendingInstall', false));

        $this->assertModelExists($workflow);
    }

    public function test_cancelling_an_install_deletes_the_workflow(): void
    {
        [$editor, $workspace, $workflow] = $this->install();

        $this->openEditor($editor, $workflow);

        $this->post($this->editorRoute('install.cancel', $workflow))->assertRedirect(route('workspaces.workflows', $workspace));

        $this->assertModelMissing($workflow);
    }

    public function test_workflows_that_were_not_just_installed_cannot_be_cancelled(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $workflow = Workflow::factory()->for($workspace)->create();

        $this->openEditor($editor, $workflow)->assertInertia(fn (Assert $page) => $page->where('pendingInstall', false));

        $this->post($this->editorRoute('install.cancel', $workflow))->assertRedirect($this->editorUrl($workflow));

        $this->assertModelExists($workflow);
    }

    /**
     * @return array{User, Workspace, Workflow}
     */
    protected function install(): array
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $installUrl = $this->post(route('workflow-installs.store'), ['workflow' => json_encode($this->definition())])->headers->get('Location');
        $this->confirmInstall($editor, $workspace, $installUrl);

        return [$editor, $workspace, Workflow::sole()];
    }

    /**
     * Press Install on the install link's page, for a workspace.
     */
    protected function confirmInstall(User $editor, Workspace $workspace, string $installUrl): void
    {
        $this->actingAs($editor)->post(route('workflow-installs.show.install', basename($installUrl)), ['workspaceId' => (string) $workspace->id]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function definition(): array
    {
        return [
            'format' => WorkflowExport::FORMAT,
            'version' => WorkflowExport::VERSION,
            'name' => 'Welcome email',
            'graph' => $this->graph(['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['url' => 'https://x.test']]], ['start->call']),
        ];
    }
}
