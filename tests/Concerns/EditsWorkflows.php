<?php

namespace Tests\Concerns;

use App\Models\User;
use App\Models\Workflow;
use Illuminate\Testing\TestResponse;
use Inertia\Support\SessionKey;

/**
 * Drive the workflow editor over HTTP. The editor keeps its state (the
 * selected node's panel, undo and redo, the draft revision it shows) in the
 * session per workflow: a page load from elsewhere starts it afresh, and
 * every request after openEditor() comes from the editor, as the page's own
 * visits do, so that state carries on from one request to the next.
 */
trait EditsWorkflows
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $editorSessions = [];

    private string $editorSession = 'default';

    /**
     * @param  array<string, mixed>  $query
     */
    protected function editorUrl(Workflow $workflow, ?string $node = null, array $query = []): string
    {
        return route('workspaces.workflows.edit', [$workflow->workspace, $workflow, ...($node !== null ? ['node' => $node] : []), ...$query]);
    }

    /**
     * The URL of one of the editor's actions, such as "add" or "nodes.update".
     *
     * @param  array<string, mixed>  $parameters
     */
    protected function editorRoute(string $name, Workflow $workflow, array $parameters = []): string
    {
        return route("workspaces.workflows.edit.{$name}", [$workflow->workspace, $workflow, ...$parameters]);
    }

    /**
     * Arrive at the editor from elsewhere, as $user, which starts it afresh,
     * optionally with a node selected. Later requests come from the editor.
     */
    protected function openEditor(User $user, Workflow $workflow, ?string $node = null): TestResponse
    {
        $this->actingAs($user)->withoutHeader('referer');

        $response = $this->get($this->editorUrl($workflow, $node));

        $this->from($this->editorUrl($workflow));

        return $response;
    }

    /**
     * Select a node in the editor (null to select none), as clicking it does.
     */
    protected function selectNode(Workflow $workflow, ?string $node): TestResponse
    {
        return $this->get($this->editorUrl($workflow, $node));
    }

    /**
     * The node whose settings the editor has open.
     */
    protected function selectedNode(Workflow $workflow): ?string
    {
        return session("workflow_editor.{$workflow->id}.panel")['node'] ?? null;
    }

    /**
     * Look at the editor again without starting it afresh, keeping the
     * selected node open.
     */
    protected function reloadEditor(Workflow $workflow): TestResponse
    {
        return $this->get($this->editorUrl($workflow, $this->selectedNode($workflow)));
    }

    /**
     * The editor's props as it shows them now, or one of them by dot path.
     */
    protected function editorProps(Workflow $workflow, ?string $prop = null): mixed
    {
        return $this->reloadEditor($workflow)->assertOk()->inertiaProps($prop);
    }

    /**
     * Change the selected node's settings panel, as typing into it does.
     *
     * @param  array<string, mixed>  $data  any of form (merged key by key), nodeName, retry, retryEnabled, errorPath, waitForAll
     */
    protected function updateNode(Workflow $workflow, string $node, array $data): TestResponse
    {
        return $this->put($this->editorRoute('nodes.update', $workflow, ['node' => $node]), $data);
    }

    /**
     * What the last request flashed to the page, or one flash by key.
     */
    protected function flashed(?string $key = null): mixed
    {
        $flash = session(SessionKey::FLASH_DATA, []);

        return $key === null ? $flash : data_get($flash, $key);
    }

    /**
     * Switch to another browser's session, keeping this one's for later, so
     * two people (or two tabs) can have the same workflow open at once.
     */
    protected function useSession(string $name): void
    {
        $this->editorSessions[$this->editorSession] = session()->all();
        session()->flush();
        session()->put($this->editorSessions[$name] ?? []);
        $this->editorSession = $name;
    }
}
