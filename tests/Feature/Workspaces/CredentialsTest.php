<?php

namespace Tests\Feature\Workspaces;

use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class CredentialsTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    public function test_admin_creates_an_ai_provider_key_encrypted_at_rest(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->post(route('workspaces.credentials.store', $workspace), ['type' => 'ai_provider', 'description' => 'Anthropic production', 'config' => ['provider' => 'anthropic', 'api_key' => 'sk-ant-plaintext']])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('toast.variant', 'success');

        $credential = Credential::firstWhere('description', 'Anthropic production');

        $this->assertSame('ai_provider', $credential->type);
        $this->assertTrue(Str::isUuid($credential->id));
        $this->assertSame('sk-ant-plaintext', $credential->config['api_key']);
        $this->assertStringNotContainsString('sk-ant-plaintext', DB::table('credentials')->value('config'));
        $this->assertSame(['sk-ant-plaintext'], $credential->secretValues());
    }

    public function test_requires_each_field_of_the_chosen_type(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->post(route('workspaces.credentials.store', $workspace), ['type' => 'http_basic', 'description' => 'Intranet', 'config' => ['username' => '', 'password' => '']])
            ->assertSessionHasErrors(['config.username' => 'The Username field is required.', 'config.password' => 'The Password field is required.']);
    }

    public function test_each_credential_shows_how_many_workspace_workflows_use_it_and_which(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        Credential::factory()->for($workspace)->create(['id' => $this->settingId('billing'), 'description' => 'Billing API']);
        $usesBilling = $this->graph(['start' => 'core.manual_trigger', 'call' => ['core.http_request', ['credential' => $this->settingId('billing')]], 'again' => ['core.http_request', ['credential' => $this->settingId('billing')]]]);
        $this->publishedWorkflow($usesBilling, $workspace)->update(['name' => 'Invoice sync']);
        $this->publishedWorkflow($usesBilling, $workspace)->update(['name' => 'Nightly report', 'draft_graph' => $this->graph(['start' => 'core.manual_trigger'])]);
        Workflow::factory()->for($workspace)->create(['name' => 'Refunds <b>draft</b>', 'draft_graph' => $usesBilling]);
        $this->publishedWorkflow($usesBilling)->update(['name' => 'Another workspace']);

        $this->actingAs($admin)
            ->get(route('workspaces.credentials', $workspace))
            ->assertDontSee('Another workspace')
            ->assertInertia(fn (Assert $page) => $page->component('workspaces/credentials')
                ->where('credentials.0.description', 'Billing API')
                ->where('credentials.0.usedBy', fn ($usedBy) => collect($usedBy)->pluck('name')->all() === ['Invoice sync', 'Nightly report', 'Refunds <b>draft</b>']));
    }

    public function test_a_credential_no_workflow_selects_is_listed_as_unused(): void
    {
        $workspace = Workspace::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();
        Credential::factory()->for($workspace)->create(['id' => $this->settingId('billing'), 'description' => 'Billing API']);
        Workflow::factory()->for($workspace)->create(['name' => 'Mentions it', 'draft_graph' => $this->graph(['call' => ['core.http_request', ['url' => $this->settingId('billing')]]])]);

        $this->actingAs($admin)
            ->get(route('workspaces.credentials', $workspace))
            ->assertDontSee('Mentions it')
            ->assertInertia(fn (Assert $page) => $page->where('credentials.0.usedBy', []));
    }

    public function test_the_description_is_required_and_unique_in_the_workspace(): void
    {
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->create(['description' => 'Billing API']);
        Credential::factory()->create(['description' => 'Shop API']);
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin);
        $store = fn (string $description) => $this->post(route('workspaces.credentials.store', $workspace), ['type' => 'api_token', 'description' => $description, 'config' => ['header' => 'Authorization', 'token' => 'tok']]);

        $store('')->assertSessionHasErrors(['description' => 'The description field is required.']);
        $store('Billing API')->assertSessionHasErrors(['description' => __('workspaces.credentials.another_setting_has_this_description')]);
        $store('Shop API')->assertSessionHasNoErrors();

        $this->assertSame(['Billing API', 'Shop API'], $workspace->credentials()->orderBy('description')->pluck('description')->all(), 'another workspace may use the same description');
    }

    public function test_editing_without_new_secret_values_keeps_them(): void
    {
        $workspace = Workspace::factory()->create();
        $credential = Credential::factory()->for($workspace)->httpBasic()->create(['id' => $this->settingId('intranet'), 'description' => 'intranet']);
        $originalPassword = $credential->config['password'];
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin)
            ->get(route('workspaces.credentials', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('credentials.0.editConfig.password', '')->where('credentials.0.editConfig.username', $credential->config['username']));

        $this->put(route('workspaces.credentials.update', [$workspace, $credential->id]), ['type' => 'http_basic', 'description' => 'intranet', 'config' => ['username' => 'svc-workflows', 'password' => '']])
            ->assertSessionHasNoErrors();

        $credential->refresh();
        $this->assertSame('svc-workflows', $credential->config['username']);
        $this->assertSame($originalPassword, $credential->config['password']);
    }

    public function test_reveal_is_limited_to_secret_fields_and_audited(): void
    {
        $workspace = Workspace::factory()->create();
        $credential = Credential::factory()->for($workspace)->create();
        $elsewhere = Credential::factory()->create();
        $admin = User::factory()->memberOf($workspace, WorkspaceRole::Admin)->create();

        $this->actingAs($admin);

        $this->postJson(route('workspaces.credentials.reveal', [$workspace, $credential->id, 'token']))->assertExactJson(['value' => $credential->config['token']]);
        $this->postJson(route('workspaces.credentials.reveal', [$workspace, $credential->id, 'header']))->assertNotFound();
        $this->postJson(route('workspaces.credentials.reveal', [$workspace, $elsewhere->id, 'token']))->assertNotFound();

        $this->assertDatabaseHas('audit_logs', ['action' => 'credential.revealed', 'subject_id' => $credential->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'credential.revealed', 'subject_id' => $elsewhere->id]);
    }

    public function test_editor_cannot_manage_authentication_settings(): void
    {
        $workspace = Workspace::factory()->create();
        $credential = Credential::factory()->for($workspace)->create();
        $editor = User::factory()->memberOf($workspace, WorkspaceRole::Editor)->create();

        $this->actingAs($editor)
            ->get(route('workspaces.credentials', $workspace))
            ->assertInertia(fn (Assert $page) => $page->where('canManage', false)->where('credentials.0.editConfig', null));

        $this->actingAs($editor)
            ->post(route('workspaces.credentials.store', $workspace), ['type' => 'api_token', 'description' => 'nope', 'config' => ['token' => 'x']])
            ->assertForbidden();

        $this->actingAs($editor)
            ->put(route('workspaces.credentials.update', [$workspace, $credential->id]), ['type' => $credential->type, 'description' => 'nope', 'config' => ['token' => 'x']])
            ->assertForbidden();

        $this->actingAs($editor)
            ->postJson(route('workspaces.credentials.reveal', [$workspace, $credential->id, 'token']))
            ->assertForbidden();

        $this->actingAs($editor)
            ->delete(route('workspaces.credentials.destroy', [$workspace, $credential->id]))
            ->assertForbidden();

        $this->assertSame([$credential->id], $workspace->credentials()->pluck('id')->all());
        $this->assertDatabaseMissing('audit_logs', ['action' => 'credential.revealed']);
    }

    public function test_page_shows_setting_names_but_not_secret_values(): void
    {
        $workspace = Workspace::factory()->create();
        Credential::factory()->for($workspace)->create(['id' => $this->settingId('github_api'), 'description' => 'github_api', 'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'ghp_plaintext']]);
        $viewer = User::factory()->memberOf($workspace, WorkspaceRole::Viewer)->create();

        $this->actingAs($viewer)
            ->get(route('workspaces.credentials', $workspace))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('credentials.0.description', 'github_api')->where('credentials.0.fields.2.secret', true)->where('credentials.0.fields.2.value', null))
            ->assertDontSee('ghp_plaintext');
    }
}
