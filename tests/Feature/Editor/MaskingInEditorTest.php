<?php

namespace Tests\Feature\Editor;

use App\Engine\NodeRegistry;
use App\Engine\Redactor;
use App\Enums\WorkspaceRole;
use App\Http\Controllers\Workflows\InspectorProps;
use App\Models\AuditLog;
use App\Models\Secret;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\Workflows;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\EditsWorkflows;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class MaskingInEditorTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase, RunsWorkflows;

    private Workspace $workspace;

    private Workflow $workflow;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFixtureNodes();
        $this->workspace = Workspace::factory()->create();
        $this->workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.webhook_trigger', 'login' => ['capture', ['value' => '{{ trigger.body.next_page_token }}']]],
            ['start->login'],
        ), $this->workspace);
    }

    /**
     * Open the editor with a node selected.
     */
    private function editor(string $node, WorkspaceRole $role = WorkspaceRole::Editor): TestResponse
    {
        $user = User::factory()->memberOf($this->workspace, $role)->create();

        return $this->openEditor($user, $this->workflow, $node)->assertOk();
    }

    /**
     * What the selected node's masking tab shows now: what the last run
     * masked (ran, rows, count) and the node's always and never lists.
     *
     * @return array<string, mixed>
     */
    private function masking(): array
    {
        return $this->editorProps($this->workflow, 'inspector.masking');
    }

    /**
     * What the last run masked in a node's output, worked out as the
     * editor does, for a node whose panel has no masking tab to show it.
     *
     * @return array{ran: bool, rows: list<array<string, mixed>>, count: int}
     */
    private function lastRunMasking(string $nodeId): array
    {
        $node = $this->workflow->draft()->node($nodeId);

        return (new InspectorProps($this->workflow, $this->workspace))->lastRunMasking($node, app(NodeRegistry::class)->make($node->type));
    }

    private function dontMask(int $index): TestResponse
    {
        return $this->post($this->editorRoute('nodes.dont-mask', $this->workflow, ['node' => 'start']), ['index' => $index]);
    }

    private function addMaskPath(string $list, string $path): TestResponse
    {
        return $this->post($this->editorRoute('nodes.masking.add', $this->workflow, ['node' => 'start']), ['list' => $list, 'path' => $path]);
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array<string, mixed>
     */
    private function withNeverMask(array $graph, string $nodeId, string $path): array
    {
        foreach ($graph['nodes'] as $index => $node) {
            if ($node['id'] === $nodeId) {
                $graph['nodes'][$index]['masking'] = ['never' => [$path]];
            }
        }

        return $graph;
    }

    public function test_the_masking_tab_lists_what_the_last_run_masked_and_why_with_a_count(): void
    {
        $this->editor('start')->assertInertia(fn (Assert $page) => $page->where('inspector.masking.ran', false));

        $this->runWorkflow($this->workflow, ['body' => ['token' => 'tok-1', 'items' => [['api_key' => 'k-1'], ['api_key' => 'k-2']], 'next_page_token' => 'p-2'], 'headers' => ['Authorization' => 'Bearer abcdefghij']]);

        $masking = $this->editor('start')->inertiaProps('inspector');
        $this->assertSame([
            ['body.token', 'Built-in name: token', true],
            ['body.items[*].api_key', 'Built-in name: api_key', true],
            ['body.next_page_token', 'Built-in name: *_token', true],
            ['headers.Authorization', 'Built-in header: Authorization', true],
        ], array_map(fn (array $row) => [$row['path'], $row['reason'], $row['can_unmask']], $masking['masking']['rows']));
        $this->assertSame(4, $masking['masking']['count']);
        $this->assertContains('masking', $masking['tabs']);

        $login = $this->lastRunMasking('login');
        $this->assertSame('token', $login['rows'][0]['path']);
        $this->assertSame(1, $login['count']);
    }

    public function test_dont_mask_adds_the_path_to_never_mask_which_the_next_run_follows(): void
    {
        $input = ['body' => ['token' => 'tok-1', 'next_page_token' => 'cursor-2']];
        $this->runWorkflow($this->workflow, $input);

        $this->editor('start');
        $this->dontMask(1)->assertRedirect($this->editorUrl($this->workflow, 'start'));

        $this->assertSame(['never' => ['body.next_page_token']], $this->workflow->refresh()->draft()->node('start')->masking);
        $masking = $this->masking();
        $this->assertSame(1, $masking['count']);
        $this->assertSame([['body.token', false], ['body.next_page_token', true]], array_map(fn (array $row) => [$row['path'], $row['never']], $masking['rows']), 'the row now says Never mask turned it off');
        $this->assertSame(['node' => 'start', 'list' => 'never', 'path' => 'body.next_page_token'], AuditLog::query()->where('action', 'workflow.masking_added')->sole()->metadata);

        app(Workflows::class)->publish($this->workflow->refresh());
        $run = $this->runWorkflow($this->workflow->refresh(), $input);
        $this->assertSame(['body' => ['token' => Redactor::MASK, 'next_page_token' => 'cursor-2']], $run->input);
    }

    public function test_dont_mask_lets_a_value_that_looks_like_a_secret_through_but_a_known_secret_stays_masked(): void
    {
        Secret::factory()->for($this->workspace)->create(['key' => 'api', 'value' => 'workspace-secret-1']);
        $input = ['body' => ['note' => 'Bearer abcdefghijkl', 'copy' => 'Bearer workspace-secret-1']];
        $this->runWorkflow($this->workflow, $input);

        $this->editor('start')->assertInertia(fn (Assert $page) => $page
            ->where('inspector.masking.rows.0.path', 'body.note')->where('inspector.masking.rows.0.can_unmask', true)
            ->where('inspector.masking.rows.1.path', 'body.copy')->where('inspector.masking.rows.1.can_unmask', true));
        $this->dontMask(0);
        $this->dontMask(1);

        $this->assertSame(['never' => ['body.note', 'body.copy']], $this->workflow->refresh()->draft()->node('start')->masking);
        $this->assertSame(0, $this->masking()['count']);

        app(Workflows::class)->publish($this->workflow->refresh());
        $run = $this->runWorkflow($this->workflow->refresh(), $input);
        $this->assertSame(['body' => ['note' => 'Bearer abcdefghijkl', 'copy' => 'Bearer '.Redactor::MASK]], $run->input);

        $this->editor('start')->assertInertia(fn (Assert $page) => $page
            ->where('inspector.masking.rows', [['path' => 'body.copy', 'reason' => __('workflows.edit.masking.reason_known'), 'can_unmask' => false, 'never' => false]])
            ->where('inspector.masking.count', 1));

        $this->dontMask(0);
        $this->assertSame(['never' => ['body.note', 'body.copy']], $this->workflow->refresh()->draft()->node('start')->masking, 'a known secret cannot be let through');
    }

    public function test_what_never_mask_let_through_is_not_listed_or_masked_on_later_nodes(): void
    {
        $this->workflow = $this->publishedWorkflow($this->withNeverMask($this->workflow->draft()->toArray(), 'start', 'body.next_page_token'), $this->workspace);
        $this->runWorkflow($this->workflow, ['body' => ['next_page_token' => 'cursor-2', 'token' => 'tok-1']]);

        $this->editor('login');
        $this->assertSame(['ran' => true, 'rows' => [], 'count' => 0], $this->lastRunMasking('login'));

        $preview = $this->postJson($this->editorRoute('preview', $this->workflow), ['node' => 'login', 'text' => '{{ trigger.body }}'])->assertOk()->json();
        $this->assertSame(['next_page_token' => 'cursor-2', 'token' => Redactor::MASK], json_decode($preview['value'], true));
    }

    public function test_a_name_masked_inside_json_text_is_named(): void
    {
        $this->runWorkflow($this->workflow, ['body' => ['config' => '{"identity": "me", "secret": "hunter2-literal"}']]);

        $this->editor('start')->assertInertia(fn (Assert $page) => $page
            ->where('inspector.masking.rows', [[
                'path' => 'body.config',
                'reason' => __('workflows.edit.masking.reason_in_json', ['reason' => __('workflows.edit.masking.reason_field', ['name' => 'secret'])]),
                'can_unmask' => true,
                'never' => false,
            ]])
            ->where('inspector.masking.rows.0.reason', 'Built-in name: secret, inside JSON text'));
    }

    public function test_always_and_never_mask_paths_are_added_checked_and_removed(): void
    {
        $this->editor('start');
        $this->addMaskPath('always', 'body..token')->assertSessionHasErrors('newMaskPath.always');
        $this->addMaskPath('always', ' data[*]["license.key"] ')->assertSessionHasNoErrors()->assertInertiaFlash('maskPathAdded', 'always');
        $this->addMaskPath('never', 'cursor_token')->assertSessionHasNoErrors()->assertInertiaFlash('maskPathAdded', 'never');

        $this->reloadEditor($this->workflow)->assertInertia(fn (Assert $page) => $page
            ->where('inspector.masking.always', ['data[*]["license.key"]'])
            ->where('inspector.masking.never', ['cursor_token']));
        $this->assertSame(['always' => ['data[*]["license.key"]'], 'never' => ['cursor_token']], $this->workflow->refresh()->draft()->node('start')->masking);

        $this->delete($this->editorRoute('nodes.masking.remove', $this->workflow, ['node' => 'start']), ['list' => 'always', 'index' => 0]);
        $this->assertSame(['never' => ['cursor_token']], $this->workflow->refresh()->draft()->node('start')->masking);
        $this->assertSame(
            ['workflow.masking_added', 'workflow.masking_added', 'workflow.masking_removed'],
            AuditLog::query()->where('workspace_id', $this->workspace->id)->orderBy('id')->pluck('action')->filter(fn (string $action) => str_starts_with($action, 'workflow.masking'))->values()->all(),
        );
    }

    public function test_viewers_see_the_masking_tab_but_cannot_change_it(): void
    {
        $this->runWorkflow($this->workflow, ['body' => ['token' => 'tok-1']]);

        $this->editor('start', WorkspaceRole::Viewer)->assertInertia(fn (Assert $page) => $page
            ->where('can.edit', false)
            ->where('inspector.tabs', fn ($tabs) => collect($tabs)->contains('masking'))
            ->where('inspector.masking.rows.0.path', 'body.token'));

        $this->addMaskPath('always', 'body.token')->assertForbidden();
        $this->dontMask(0)->assertForbidden();
        $this->delete($this->editorRoute('nodes.masking.remove', $this->workflow, ['node' => 'start']), ['list' => 'always', 'index' => 0])->assertForbidden();
        $this->assertSame([], $this->workflow->refresh()->draft()->node('start')->masking);
    }
}
