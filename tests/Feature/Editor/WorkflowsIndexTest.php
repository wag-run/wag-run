<?php

namespace Tests\Feature\Editor;

use App\Engine\Editor\WorkflowExport;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class WorkflowsIndexTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    public function test_creating_a_workflow_starts_it_with_a_manual_trigger_and_opens_the_editor(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $response = $this->actingAs($editor)->post(route('workspaces.workflows.store', $workspace), ['name' => 'Onboarding']);

        $workflow = Workflow::sole();
        $response->assertRedirect(route('workspaces.workflows.edit', [$workspace, $workflow]));
        $this->assertSame('Onboarding', $workflow->name);
        $this->assertSame($editor->id, $workflow->owner_id);
        $this->assertSame(['manual'], array_keys($workflow->draft()->nodes));
        $this->assertNull($workflow->published_version_id);
    }

    public function test_viewers_cannot_create_import_or_delete_workflows(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $workflow = Workflow::factory()->for($workspace)->create();

        $this->actingAs($viewer)->post(route('workspaces.workflows.store', $workspace), ['name' => 'Nope'])->assertForbidden();

        $this->post(route('workspaces.workflows.import', $workspace), [
            'import' => UploadedFile::fake()->createWithContent('nope.workflow.json', json_encode(WorkflowExport::export($workflow))),
        ])->assertForbidden();

        $this->delete(route('workspaces.workflows.destroy', [$workspace, $workflow]))->assertForbidden();

        $this->get(route('workspaces.workflows', $workspace))->assertInertia(fn (Assert $page) => $page->where('canEdit', false));

        $this->assertSame([$workflow->id], Workflow::pluck('id')->all());
    }

    public function test_export_and_import_round_trip_the_draft_and_settings(): void
    {
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->create(['id' => $this->settingId('shop'), 'description' => 'shop']);
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();
        $source = Workflow::factory()->for($workspace)->create([
            'name' => 'Nightly sync',
            'concurrency' => 'skip',
            'retention_days' => 14,
            'draft_graph' => [
                ...$this->graph(['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['url' => 'https://x.test', 'credential' => $this->settingId('shop')]]], ['start->call']),
                'variables' => [['name' => 'attempts', 'type' => 'number', 'value' => '{{ store.attempts }}']],
            ],
        ]);

        $response = $this->actingAs($editor)->get(route('workspaces.workflows.export', [$workspace, $source]));
        $response->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="nightly-sync.workflow.json"');
        $json = $response->getContent();
        $this->assertSame(WorkflowExport::FORMAT, json_decode($json, true)['format']);

        $response = $this->post(route('workspaces.workflows.import', $workspace), [
            'import' => UploadedFile::fake()->createWithContent('nightly.workflow.json', $json),
        ])->assertSessionHasNoErrors();

        $imported = Workflow::latest('id')->first();
        $response->assertRedirect(route('workspaces.workflows.edit', [$workspace, $imported]));
        $this->assertNotSame($source->id, $imported->id);
        $this->assertSame('Nightly sync', $imported->name);
        $this->assertSame('skip', $imported->concurrency->value);
        $this->assertSame(14, $imported->retention_days);
        $this->assertEquals($source->draft()->toArray(), $imported->draft()->toArray());
        $this->assertSame([['name' => 'attempts', 'type' => 'number', 'value' => '{{ store.attempts }}']], json_decode($json, true)['graph']['variables']);
        $this->assertSame('{{ store.attempts }}', $imported->draft()->variables['attempts']->value);
        $this->assertNull($imported->published_version_id, 'imports arrive as drafts');
        $this->assertDatabaseHas('audit_logs', ['action' => 'workflow.imported', 'subject_id' => $imported->id]);

        $elsewhere = Workspace::factory()->create();
        $this->actingAs(User::factory()->memberOf($elsewhere, WorkspaceRole::Editor)->create())->post(route('workspaces.workflows.import', $elsewhere), [
            'import' => UploadedFile::fake()->createWithContent('nightly.workflow.json', $json),
        ]);

        $this->assertSame(['url' => 'https://x.test'], $elsewhere->workflows()->sole()->draft()->node('call')->config, 'a setting from another workspace is left to choose again');
    }

    public function test_rejects_files_that_are_not_workflow_exports(): void
    {
        $workspace = Workspace::factory()->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($editor)->post(route('workspaces.workflows.import', $workspace), [
            'import' => UploadedFile::fake()->createWithContent('x.json', '{"nodes": []}'),
        ])->assertSessionHasErrors(['file' => 'This is not a workflow export file.']);

        $this->assertSame(0, Workflow::count());
    }

    public function test_cannot_export_another_workspaces_workflow(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->actingAs($viewer)->get(route('workspaces.workflows.export', [$workspace, Workflow::factory()->create()]))->assertNotFound();
    }

    public function test_list_shows_status_and_trigger_names(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        $this->publishedWorkflow($this->graph(['hook' => ['core.webhook_trigger', ['method' => 'POST', 'verification' => 'none']]]), $workspace)->update(['name' => 'Inbound orders']);

        $this->actingAs($viewer)->get(route('workspaces.workflows', $workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('workflows/index')
                ->where('workflows.0.name', 'Inbound orders')
                ->where('workflows.0.publishedVersion', 1)
                ->where('workflows.0.triggers', 'Webhook'));
    }

    public function test_list_marks_disabled_workflows(): void
    {
        $workspace = Workspace::factory()->create();
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();
        Workflow::factory()->for($workspace)->create(['name' => 'Running fine']);
        $list = fn () => $this->actingAs($viewer)->get(route('workspaces.workflows', $workspace))->assertOk();

        $list()->assertInertia(fn (Assert $page) => $page->where('workflows.0.name', 'Running fine')->where('workflows.0.isEnabled', true));

        Workflow::factory()->for($workspace)->disabled()->create(['name' => 'Switched off']);
        $list()->assertInertia(fn (Assert $page) => $page
            ->where('workflows.0.name', 'Running fine')->where('workflows.0.isEnabled', true)
            ->where('workflows.1.name', 'Switched off')->where('workflows.1.isEnabled', false));
    }

    public function test_admins_delete_a_workflow_by_its_uuid(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        $workflow = Workflow::factory()->for($workspace)->create(['name' => 'Old flow']);

        $this->actingAs($admin)->get(route('workspaces.workflows', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('workflows.0.urls.destroy', route('workspaces.workflows.destroy', [$workspace, $workflow->id])));

        $this->delete(route('workspaces.workflows.destroy', [$workspace, $workflow->id]))
            ->assertInertiaFlash('toast.text', __('workflows.index.workflow_deleted'));

        $this->assertModelMissing($workflow);
    }
}
