<?php

namespace Tests\Feature\Editor;

use App\Engine\Graph\GraphNode;
use App\Enums\WorkspaceRole;
use App\Events\EditorFocusChanged;
use App\Exceptions\DraftChanged;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ConcurrentEditingTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private Workflow $workflow;

    private User $user;

    private User $dana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create();
        $this->user = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
        $this->dana = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create(['name' => 'Dana Kim']);
        $this->workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => $this->graph(
            ['start' => 'core.manual_trigger', 'fetch' => ['core.http_request', ['url' => 'https://api.example.com']], 'check' => ['core.conditional', ['condition' => '{{ true }}']]],
            ['start->fetch', 'fetch->check'],
        )]);
    }

    private function editor(?User $user = null, ?string $node = null): void
    {
        $this->openEditor($user ?? $this->user, $this->workflow, $node)->assertOk();
    }

    private function moveCheck(): void
    {
        $this->patch($this->editorRoute('move', $this->workflow), ['positions' => [['id' => 'check', 'x' => 400, 'y' => 80]]])->assertSessionHasNoErrors();
    }

    /**
     * Someone else saves a new URL on a node, from their own editor.
     */
    private function danaChangesUrlOf(string $nodeId, string $url = 'https://dana.example.com'): void
    {
        $workflow = $this->workflow->fresh();
        $node = $workflow->draft()->node($nodeId);

        app(Workflows::class)->saveDraft($workflow, $workflow->draft()->withNode(
            new GraphNode($node->id, $node->type, $node->name, ['url' => $url] + $node->config, $node->retry, $node->position, $node->errorPath, $node->waitForAll, $node->masking),
        ), $this->dana);
    }

    public function test_a_change_from_an_editor_that_is_behind_merges_and_the_toolbar_names_who_changed_the_draft(): void
    {
        $this->editor();
        $this->assertNull($this->editorProps($this->workflow, 'workflow.draftChangedLabel'));

        $this->danaChangesUrlOf('fetch');

        $this->moveCheck();
        $this->assertNull($this->flashed('draftChanged'));
        $this->assertSame('Changed by Dana Kim · Reload', $this->editorProps($this->workflow, 'workflow.draftChangedLabel'));

        $draft = $this->workflow->fresh()->draft();
        $this->assertSame('https://dana.example.com', $draft->node('fetch')->config['url']);
        $this->assertEquals(['x' => 400, 'y' => 80], $draft->node('check')->position);
    }

    public function test_undo_is_refused_while_the_editor_is_behind(): void
    {
        $this->editor();
        $this->moveCheck();

        $this->danaChangesUrlOf('fetch');

        $this->post($this->editorRoute('undo', $this->workflow))->assertInertiaFlash('draftChanged.title', 'Dana Kim changed this draft');

        $draft = $this->workflow->fresh()->draft();
        $this->assertSame('https://dana.example.com', $draft->node('fetch')->config['url']);
        $this->assertEquals(['x' => 400, 'y' => 80], $draft->node('check')->position);
    }

    public function test_publishing_is_refused_while_the_editor_is_behind(): void
    {
        $this->editor();

        $this->danaChangesUrlOf('fetch');

        $this->post($this->editorRoute('publish', $this->workflow))->assertInertiaFlash('draftChanged');

        $this->assertNull($this->workflow->fresh()->publishedVersion);
    }

    public function test_node_settings_are_not_saved_over_someone_elses_change_to_that_node(): void
    {
        $this->editor(node: 'fetch');

        $this->danaChangesUrlOf('fetch');

        $this->updateNode($this->workflow, 'fetch', ['form' => ['url' => 'https://mine.example.com']])->assertInertiaFlash('draftChanged');

        $this->assertSame('https://dana.example.com', $this->workflow->fresh()->draft()->node('fetch')->config['url']);
    }

    public function test_node_settings_still_save_when_someone_else_changed_a_different_node(): void
    {
        $this->editor(node: 'check');

        $this->danaChangesUrlOf('fetch');

        $this->updateNode($this->workflow, 'check', ['form' => ['condition' => '{{ false }}']])->assertInertiaFlashMissing('draftChanged');

        $draft = $this->workflow->fresh()->draft();
        $this->assertSame('{{ false }}', $draft->node('check')->config['condition']);
        $this->assertSame('https://dana.example.com', $draft->node('fetch')->config['url']);
    }

    public function test_reloading_shows_the_other_persons_settings_for_a_node_they_changed(): void
    {
        $this->editor(node: 'fetch');

        $this->danaChangesUrlOf('fetch');

        $this->post($this->editorRoute('reload', $this->workflow))->assertRedirect($this->editorUrl($this->workflow, 'fetch'));
        $this->reloadEditor($this->workflow)->assertInertia(fn (Assert $page) => $page
            ->where('inspector.form.url', 'https://dana.example.com')
            ->where('workflow.draftChangedLabel', null));

        $this->updateNode($this->workflow, 'fetch', ['form' => ['url' => 'https://mine.example.com']])->assertInertiaFlashMissing('draftChanged');

        $this->assertSame('https://mine.example.com', $this->workflow->fresh()->draft()->node('fetch')->config['url']);
    }

    public function test_reloading_clears_undo_so_it_cannot_remove_the_other_persons_changes(): void
    {
        $this->editor();
        $this->moveCheck();
        $this->assertTrue($this->editorProps($this->workflow, 'history.canUndo'));

        $this->danaChangesUrlOf('fetch');

        $this->post($this->editorRoute('reload', $this->workflow));
        $this->assertFalse($this->editorProps($this->workflow, 'history.canUndo'));
    }

    public function test_workflow_settings_are_not_saved_over_someone_elses_change(): void
    {
        $this->editor();
        $settings = fn (string $name) => ['name' => $name, 'description' => '', 'concurrency' => 'allow', 'enabled' => true, 'customRetention' => false, 'customRunLimit' => false];

        $this->workflow->fresh()->update(['name' => 'Renamed by Dana']);

        $this->put($this->editorRoute('settings', $this->workflow), $settings('Renamed by me'))->assertInertiaFlash('settingsChanged');
        $this->assertSame('Renamed by Dana', $this->workflow->fresh()->name);

        $this->post($this->editorRoute('settings.reload', $this->workflow));
        $this->assertSame('Renamed by Dana', $this->editorProps($this->workflow, 'settings.values.name'));

        $this->put($this->editorRoute('settings', $this->workflow), $settings('Renamed by me'))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlashMissing('settingsChanged');
        $this->assertSame('Renamed by me', $this->workflow->fresh()->name);
    }

    public function test_a_draft_loaded_before_someone_elses_save_cannot_be_saved_over_it(): void
    {
        $stale = $this->workflow->fresh();

        $this->danaChangesUrlOf('fetch');

        $this->expectException(DraftChanged::class);

        app(Workflows::class)->saveDraft($stale, $stale->draft(), $this->user);
    }

    public function test_the_editor_catches_up_when_it_hears_the_draft_changed(): void
    {
        $this->editor();
        $this->moveCheck();
        $this->selectNode($this->workflow, 'check');

        $this->danaChangesUrlOf('fetch');

        $this->post($this->editorRoute('sync', $this->workflow))->assertRedirect($this->editorUrl($this->workflow, 'check'));

        $this->reloadEditor($this->workflow)->assertInertia(fn (Assert $page) => $page
            ->where('workflow.revision', $this->workflow->fresh()->draft_revision)
            ->where('selected', 'check')
            ->where('history.canUndo', false)
            ->where('workflow.draftChangedLabel', null));
    }

    public function test_opening_and_closing_a_nodes_settings_tells_the_others_which_node_it_is(): void
    {
        Event::fake([EditorFocusChanged::class]);

        $this->editor();
        $this->selectNode($this->workflow, 'fetch');
        Event::assertDispatched(fn (EditorFocusChanged $event) => $event->user === $this->user->id && $event->node === 'fetch');

        $this->selectNode($this->workflow, null);
        Event::assertDispatched(fn (EditorFocusChanged $event) => $event->user === $this->user->id && $event->node === null);
    }

    public function test_a_viewer_opening_a_node_is_not_announced(): void
    {
        Event::fake([EditorFocusChanged::class]);
        $viewer = User::factory()->memberOf($this->workspace, WorkspaceRole::Viewer)->create();

        $this->editor($viewer);
        $this->selectNode($this->workflow, 'fetch')->assertOk();

        Event::assertNotDispatched(EditorFocusChanged::class);
    }
}
