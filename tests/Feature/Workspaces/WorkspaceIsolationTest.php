<?php

namespace Tests\Feature\Workspaces;

use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\Credential;
use App\Models\Secret;
use App\Models\StoreEntry;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Services\DataStore;
use App\Services\Invitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

class WorkspaceIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    private Workspace $elsewhere;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create();
        $this->elsewhere = Workspace::factory()->create();
        $this->admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
    }

    /**
     * A page of the admin's own workspace. Each refused call needs a new one,
     * since a 404 leaves the component unusable. $locked starts the page with
     * ids that are #[Locked], so only its own actions can set them, to reach
     * the lookups that saving repeats.
     *
     * @param  array<string, int|string>  $locked
     */
    private function page(string $name, array $locked = []): Testable
    {
        return Livewire::actingAs($this->admin)->test("pages::{$name}", ['workspace' => $this->workspace, ...$locked]);
    }

    /**
     * The props of one of the admin's own workspace's pages.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function props(string $route, array $query = []): array
    {
        $props = [];
        $this->actingAs($this->admin)->get(route($route, [$this->workspace, ...$query]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    public function test_the_secrets_page_cannot_see_or_change_another_workspaces_secrets(): void
    {
        Secret::factory()->for($this->workspace)->create(['key' => 'own_key']);
        $secret = Secret::factory()->for($this->elsewhere)->create(['key' => 'elsewhere_key', 'value' => 'elsewhere-value', 'description' => 'Theirs']);

        $this->assertSame(['own_key'], array_column($this->props('workspaces.secrets')['secrets'], 'key'));
        $this->postJson(route('workspaces.secrets.reveal', [$this->workspace, $secret->id]))->assertNotFound();
        $this->delete(route('workspaces.secrets.destroy', [$this->workspace, $secret->id]))->assertNotFound();
        $this->put(route('workspaces.secrets.update', [$this->workspace, $secret->id]), ['key' => 'elsewhere_key', 'value' => 'taken'])->assertNotFound();
        $this->post(route('workspaces.secrets.store', $this->workspace), ['key' => 'elsewhere_key', 'value' => 'own-value'])->assertSessionHasNoErrors();

        $secret->refresh();
        $this->assertSame([$this->elsewhere->id, 'elsewhere_key', 'elsewhere-value', 'Theirs'], [$secret->workspace_id, $secret->key, $secret->value, $secret->description]);
        $this->assertSame('own-value', $this->workspace->secrets()->where('key', 'elsewhere_key')->sole()->value);
        $this->assertSame(['secret.created'], AuditLog::pluck('action')->all());
    }

    public function test_the_authentication_page_cannot_see_or_change_another_workspaces_settings(): void
    {
        Credential::factory()->for($this->workspace)->create(['description' => 'Own API']);
        $credential = Credential::factory()->for($this->elsewhere)->create(['description' => 'Elsewhere API']);
        $config = $credential->config;

        $this->assertSame(['Own API'], array_column($this->props('workspaces.credentials')['credentials'], 'description'));
        $this->postJson(route('workspaces.credentials.reveal', [$this->workspace, $credential->id, 'token']))->assertNotFound();
        $this->delete(route('workspaces.credentials.destroy', [$this->workspace, $credential->id]))->assertNotFound();
        $this->put(route('workspaces.credentials.update', [$this->workspace, $credential->id]), ['type' => $credential->type, 'description' => 'Taken', 'config' => ['token' => 'taken']])->assertNotFound();

        $credential->refresh();
        $this->assertSame([$this->elsewhere->id, 'Elsewhere API', $config], [$credential->workspace_id, $credential->description, $credential->config]);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_the_data_store_page_cannot_see_or_change_another_workspaces_entries(): void
    {
        $own = StoreEntry::factory()->for($this->workspace)->collection()->holding(['T-1' => 'ours'])->create(['key' => 'own_items']);
        $entry = StoreEntry::factory()->for($this->elsewhere)->holding('theirs')->create(['key' => 'elsewhere_entry']);
        $items = StoreEntry::factory()->for($this->elsewhere)->collection()->holding(['T-9' => 'theirs'])->create(['key' => 'elsewhere_items']);
        $item = $items->values()->sole();

        $this->assertSame(['own_items'], array_column($this->props('workspaces.data-store')['entries'], 'key'));
        $this->get(route('workspaces.data-store', [$this->workspace, 'browse' => $items->id]))->assertNotFound();

        $this->get(route('workspaces.data-store', [$this->workspace, 'browse' => $own->id, 'edit' => $entry->id, 'edit_item' => $item->id]))
            ->assertInertia(fn (Assert $page) => $page->reloadOnly(['editing', 'editingItem'], fn (Assert $reloaded) => $reloaded->where('editing', null)->where('editingItem', null)));

        $this->put(route('workspaces.data-store.update', [$this->workspace, $entry->id]), ['value' => 'taken'])->assertNotFound();
        $this->patch(route('workspaces.data-store.read-only', [$this->workspace, $entry->id]))->assertNotFound();
        $this->delete(route('workspaces.data-store.destroy', [$this->workspace, $entry->id]))->assertNotFound();
        $this->post(route('workspaces.data-store.items.store', [$this->workspace, $items->id]), ['itemKey' => 'T-2', 'itemValue' => 'taken'])->assertNotFound();
        $this->put(route('workspaces.data-store.items.update', [$this->workspace, $own->id, $item->id]), ['itemValue' => 'taken'])->assertNotFound();
        $this->delete(route('workspaces.data-store.items.destroy', [$this->workspace, $own->id, $item->id]))->assertNotFound();

        $this->assertFalse($entry->refresh()->read_only);
        $this->assertSame('theirs', app(DataStore::class)->read($entry));
        $this->assertSame(['T-9' => 'theirs'], app(DataStore::class)->read($items->refresh()));
        $this->assertSame(['T-1' => 'ours'], app(DataStore::class)->read($own->refresh()));
        $this->assertSame(0, AuditLog::count());
    }

    public function test_the_members_page_cannot_see_or_change_another_workspaces_members_and_invitations(): void
    {
        $outsider = User::factory()->memberOf($this->elsewhere, WorkspaceRole::Viewer)->create(['email' => 'outsider@example.com']);
        Notification::fake();
        app(Invitations::class)->invite($this->workspace->organization, 'invited-here@example.com', $this->admin, workspace: $this->workspace);
        [$invitation] = app(Invitations::class)->invite($this->elsewhere->organization, 'invited-elsewhere@example.com', $outsider, workspace: $this->elsewhere);

        $props = $this->props('workspaces.members');
        $this->assertSame([$this->admin->email], array_column($props['members'], 'email'));
        $this->assertSame(['invited-here@example.com'], array_column($props['invitations'], 'email'));
        $this->patch(route('workspaces.members.update', [$this->workspace, $outsider->id]), ['role' => 'admin'])->assertNotFound();
        $this->delete(route('workspaces.members.destroy', [$this->workspace, $outsider->id]))->assertNotFound();
        $this->delete(route('workspaces.members.invitations.destroy', [$this->workspace, $invitation->id]))->assertNotFound();

        $this->assertSame(WorkspaceRole::Viewer, $outsider->roleIn($this->elsewhere));
        $this->assertNull($outsider->roleIn($this->workspace));
        $this->assertModelExists($invitation);
        $this->assertSame(['invitation.sent', 'invitation.sent'], AuditLog::pluck('action')->all());
    }

    public function test_the_workflows_page_cannot_see_or_delete_another_workspaces_workflows(): void
    {
        Workflow::factory()->for($this->workspace)->create(['name' => 'Own flow']);
        $workflow = Workflow::factory()->for($this->elsewhere)->create(['name' => 'Elsewhere flow']);

        $this->actingAs($this->admin)->get(route('workspaces.workflows', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page->has('workflows', 1)->where('workflows.0.name', 'Own flow'));
        $this->delete(route('workspaces.workflows.destroy', [$this->workspace, $workflow]))->assertNotFound();

        $this->assertModelExists($workflow);
        $this->assertSame(0, AuditLog::count());
    }
}
