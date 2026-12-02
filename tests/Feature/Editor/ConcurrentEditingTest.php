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
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class ConcurrentEditingTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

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

    private function editor(?User $user = null): Testable
    {
        return Livewire::actingAs($user ?? $this->user)->test('pages::workflows.edit', ['workspace' => $this->workspace, 'workflow' => $this->workflow]);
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
        $editor = $this->editor()->assertDontSee('data-test="draft-changed-badge"', false);

        $this->danaChangesUrlOf('fetch');

        $editor->call('moveNode', 'check', ['x' => 400, 'y' => 80])
            ->assertNotDispatched('wag-draft-changed')
            ->assertSee('data-test="draft-changed-badge"', false)
            ->assertSee('Changed by Dana Kim · Reload');

        $draft = $this->workflow->fresh()->draft();
        $this->assertSame('https://dana.example.com', $draft->node('fetch')->config['url']);
        $this->assertEquals(['x' => 400, 'y' => 80], $draft->node('check')->position);
    }

    public function test_undo_is_refused_while_the_editor_is_behind(): void
    {
        $editor = $this->editor()->call('moveNode', 'check', ['x' => 400, 'y' => 80]);

        $this->danaChangesUrlOf('fetch');

        $editor->call('undo')->assertDispatched('wag-draft-changed', title: 'Dana Kim changed this draft');

        $draft = $this->workflow->fresh()->draft();
        $this->assertSame('https://dana.example.com', $draft->node('fetch')->config['url']);
        $this->assertEquals(['x' => 400, 'y' => 80], $draft->node('check')->position);
    }

    public function test_publishing_is_refused_while_the_editor_is_behind(): void
    {
        $editor = $this->editor();

        $this->danaChangesUrlOf('fetch');

        $editor->call('publish')->assertDispatched('wag-draft-changed');

        $this->assertNull($this->workflow->fresh()->publishedVersion);
    }

    public function test_node_settings_are_not_saved_over_someone_elses_change_to_that_node(): void
    {
        $editor = $this->editor()->call('selectNode', 'fetch');

        $this->danaChangesUrlOf('fetch');

        $editor->set('form.url', 'https://mine.example.com')->assertDispatched('wag-draft-changed');

        $this->assertSame('https://dana.example.com', $this->workflow->fresh()->draft()->node('fetch')->config['url']);
    }

    public function test_node_settings_still_save_when_someone_else_changed_a_different_node(): void
    {
        $editor = $this->editor()->call('selectNode', 'check');

        $this->danaChangesUrlOf('fetch');

        $editor->set('form.condition', '{{ false }}')->assertNotDispatched('wag-draft-changed');

        $draft = $this->workflow->fresh()->draft();
        $this->assertSame('{{ false }}', $draft->node('check')->config['condition']);
        $this->assertSame('https://dana.example.com', $draft->node('fetch')->config['url']);
    }

    public function test_reloading_shows_the_other_persons_settings_for_a_node_they_changed(): void
    {
        $editor = $this->editor()->call('selectNode', 'fetch');

        $this->danaChangesUrlOf('fetch');

        $editor->call('reloadDraft')
            ->assertSet('form.url', 'https://dana.example.com')
            ->assertDontSee('data-test="draft-changed-badge"', false)
            ->set('form.url', 'https://mine.example.com')
            ->assertNotDispatched('wag-draft-changed');

        $this->assertSame('https://mine.example.com', $this->workflow->fresh()->draft()->node('fetch')->config['url']);
    }

    public function test_reloading_clears_undo_so_it_cannot_remove_the_other_persons_changes(): void
    {
        $editor = $this->editor()->call('moveNode', 'check', ['x' => 400, 'y' => 80])->assertSet('canUndo', true);

        $this->danaChangesUrlOf('fetch');

        $editor->call('reloadDraft')->assertSet('canUndo', false);
    }

    public function test_workflow_settings_are_not_saved_over_someone_elses_change(): void
    {
        $editor = $this->editor();

        $this->workflow->fresh()->update(['name' => 'Renamed by Dana']);

        $editor->set('name', 'Renamed by me')->call('saveSettings')->assertDispatched('wag-settings-changed');
        $this->assertSame('Renamed by Dana', $this->workflow->fresh()->name);

        $editor->call('reloadSettings')->assertSet('name', 'Renamed by Dana')
            ->set('name', 'Renamed by me')->call('saveSettings')->assertNotDispatched('wag-settings-changed');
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
        $editor = $this->editor()->call('moveNode', 'check', ['x' => 400, 'y' => 80])->call('selectNode', 'check');

        $this->danaChangesUrlOf('fetch');

        $editor->call('syncDraft')
            ->assertSet('seenRevision', $this->workflow->fresh()->draft_revision)
            ->assertSet('selected', 'check')
            ->assertSet('canUndo', false)
            ->assertDontSee('data-test="draft-changed-badge"', false);
    }

    public function test_opening_and_closing_a_nodes_settings_tells_the_others_which_node_it_is(): void
    {
        Event::fake([EditorFocusChanged::class]);

        $editor = $this->editor()->call('selectNode', 'fetch');
        Event::assertDispatched(fn (EditorFocusChanged $event) => $event->user === $this->user->id && $event->node === 'fetch');

        $editor->call('deselect');
        Event::assertDispatched(fn (EditorFocusChanged $event) => $event->user === $this->user->id && $event->node === null);
    }

    public function test_a_viewer_opening_a_node_is_not_announced(): void
    {
        Event::fake([EditorFocusChanged::class]);
        $viewer = User::factory()->memberOf($this->workspace, WorkspaceRole::Viewer)->create();

        $this->editor($viewer)->call('selectNode', 'fetch');

        Event::assertNotDispatched(EditorFocusChanged::class);
    }
}
