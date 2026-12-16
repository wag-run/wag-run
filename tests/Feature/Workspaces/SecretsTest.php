<?php

namespace Tests\Feature\Workspaces;

use App\Enums\WorkspaceRole;
use App\Models\Secret;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SecretsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_creates_a_secret_that_is_encrypted_at_rest(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->post(route('workspaces.secrets.store', $workspace), ['key' => 'stripe_key', 'value' => 'sk_live_plaintext'])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $stored = DB::table('secrets')->where('key', 'stripe_key')->value('value');

        $this->assertNotSame('sk_live_plaintext', $stored);
        $this->assertSame('sk_live_plaintext', Crypt::decryptString($stored));
        $this->assertDatabaseHas('audit_logs', ['action' => 'secret.created', 'subject_label' => 'stripe_key']);
    }

    public function test_a_secret_keeps_its_spaces(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->post(route('workspaces.secrets.store', $workspace), ['key' => 'padded', 'value' => '  two spaces each side  '])
            ->assertSessionHasNoErrors();

        $this->assertSame('  two spaces each side  ', Secret::query()->where('key', 'padded')->sole()->value);
    }

    public function test_page_never_renders_secret_values(): void
    {
        $workspace = Workspace::factory()->create();
        Secret::factory()->for($workspace)->create(['key' => 'db_password', 'value' => 'hunter2-plaintext']);
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->get(route('workspaces.secrets', $workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('workspaces/secrets')->where('secrets.0.key', 'db_password'))
            ->assertDontSee('hunter2-plaintext');
    }

    public function test_admin_reveal_returns_the_value_and_is_audited(): void
    {
        $workspace = Workspace::factory()->create();
        $secret = Secret::factory()->for($workspace)->create(['value' => 'revealed-value']);
        $elsewhere = Secret::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->postJson(route('workspaces.secrets.reveal', [$workspace, $secret->id]))
            ->assertOk()
            ->assertExactJson(['value' => 'revealed-value']);

        $this->actingAs($admin)
            ->postJson(route('workspaces.secrets.reveal', [$workspace, $elsewhere->id]))
            ->assertNotFound();

        $this->assertDatabaseHas('audit_logs', [
            'workspace_id' => $workspace->id,
            'user_id' => $admin->id,
            'action' => 'secret.revealed',
            'subject_id' => $secret->id,
        ]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'secret.revealed', 'subject_id' => $elsewhere->id]);
    }

    public function test_org_admin_reveal_is_audited_against_the_workspace(): void
    {
        $workspace = Workspace::factory()->create();
        $secret = Secret::factory()->for($workspace)->create();
        $orgAdmin = User::factory()->orgAdmin()->create();

        $this->actingAs($orgAdmin)
            ->postJson(route('workspaces.secrets.reveal', [$workspace, $secret->id]))
            ->assertExactJson(['value' => $secret->value]);

        $this->assertDatabaseHas('audit_logs', ['workspace_id' => $workspace->id, 'user_id' => $orgAdmin->id, 'action' => 'secret.revealed']);
    }

    public function test_editor_cannot_reveal_or_manage_secrets(): void
    {
        $workspace = Workspace::factory()->create();
        $secret = Secret::factory()->for($workspace)->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($editor)
            ->get(route('workspaces.secrets', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('canReveal', false));

        $this->actingAs($editor)
            ->postJson(route('workspaces.secrets.reveal', [$workspace, $secret->id]))
            ->assertForbidden();

        $this->actingAs($editor)
            ->delete(route('workspaces.secrets.destroy', [$workspace, $secret->id]))
            ->assertForbidden();

        $this->actingAs($editor)
            ->put(route('workspaces.secrets.update', [$workspace, $secret->id]), ['key' => 'renamed', 'value' => 'changed-by-an-editor'])
            ->assertForbidden();

        $this->actingAs($editor)
            ->post(route('workspaces.secrets.store', $workspace), ['key' => 'sneaky', 'value' => 'added-by-an-editor'])
            ->assertForbidden();

        $this->assertDatabaseMissing('audit_logs', ['action' => 'secret.revealed']);
        $this->assertModelExists($secret);
        $this->assertSame([$secret->key], $workspace->secrets()->pluck('key')->all());
    }

    public function test_editing_without_a_new_value_keeps_the_current_value(): void
    {
        $workspace = Workspace::factory()->create();
        $secret = Secret::factory()->for($workspace)->create(['key' => 'token', 'value' => 'original']);
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->put(route('workspaces.secrets.update', [$workspace, $secret->id]), ['key' => 'token', 'value' => '', 'description' => 'Rotated quarterly'])
            ->assertSessionHasNoErrors();

        $secret->refresh();
        $this->assertSame('original', $secret->value);
        $this->assertSame('Rotated quarterly', $secret->description);
    }

    public function test_secret_values_are_hidden_from_serialization(): void
    {
        $secret = Secret::factory()->create(['value' => 'never-serialized']);

        $this->assertArrayNotHasKey('value', $secret->toArray());
    }
}
