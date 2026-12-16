<?php

namespace Tests\Feature\Admin;

use App\Enums\DelegatedAccessMethod;
use App\Enums\WorkspaceRole;
use App\Models\DelegatedAccess;
use App\Models\DelegatedAccessToken;
use App\Models\OidcIdentity;
use App\Models\OidcProvider;
use App\Models\User;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\HostResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Concerns\EditsWorkflows;
use Tests\TestCase;

class DelegatedAccessTest extends TestCase
{
    use EditsWorkflows, RefreshDatabase;

    private const ISSUER = 'https://id.example.com';

    private Workspace $workspace;

    private OidcProvider $provider;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create();
        $this->admin = User::factory()->orgAdmin()->create();
        $this->provider = OidcProvider::factory()->for($this->workspace->organization)->create(['name' => 'Contoso ID', 'issuer' => self::ISSUER]);
    }

    /**
     * What the delegated access form sends.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function form(array $changes = []): array
    {
        return [
            'name' => 'Orders API',
            'description' => '',
            'method' => DelegatedAccessMethod::RefreshToken->value,
            'scopes' => '',
            'audience' => '',
            'resource' => '',
            'addresses' => '',
            'allWorkspaces' => true,
            'workspaceIds' => [],
            ...$changes,
        ];
    }

    public function test_org_admins_add_delegated_access_that_editors_then_choose_in_a_node(): void
    {
        $this->actingAs($this->admin)->post(route('admin.delegated-access.store', $this->provider), $this->form([
            'method' => DelegatedAccessMethod::TokenExchange->value,
            'audience' => 'api://orders',
            'scopes' => "orders:read \n orders:refund",
            'addresses' => 'https://orders.example.com/v1',
        ]))->assertSessionHasNoErrors();

        $entry = DelegatedAccess::sole();
        $this->assertSame(['Orders API', DelegatedAccessMethod::TokenExchange, 'api://orders', 'orders:read orders:refund', ['https://orders.example.com/v1'], null], [$entry->name, $entry->method, $entry->audience, $entry->scopes, $entry->addressList(), $entry->workspace_ids]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'delegated_access.created', 'subject_id' => $entry->id]);

        $editor = User::factory()->memberOf($this->workspace, WorkspaceRole::Editor)->create();
        $workflow = Workflow::factory()->for($this->workspace)->create(['draft_graph' => ['nodes' => [['id' => 'call', 'type' => 'core.http_request', 'name' => 'Call', 'config' => []]], 'edges' => []]]);

        $this->openEditor($editor, $workflow, 'call')->assertOk();
        $credential = collect($this->editorProps($workflow, 'inspector.fields'))->firstWhere('name', 'credential');

        $this->assertContains('Orders API (as the caller)', array_column($credential['options'], 1));
    }

    public function test_an_entry_offered_to_some_workspaces_only_needs_one_and_is_not_offered_elsewhere(): void
    {
        $other = Workspace::factory()->create();

        $form = $this->form(['scopes' => 'api://orders/Orders.Read', 'addresses' => 'https://orders.example.com', 'allWorkspaces' => false]);

        $this->actingAs($this->admin)->post(route('admin.delegated-access.store', $this->provider), $form)
            ->assertSessionHasErrors('workspaceIds');

        $this->actingAs($this->admin)->post(route('admin.delegated-access.store', $this->provider), [...$form, 'workspaceIds' => [(string) $other->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame([$other->id], DelegatedAccess::sole()->workspace_ids);
        $this->assertCount(0, DelegatedAccess::availableTo($this->workspace));
        $this->assertCount(1, DelegatedAccess::availableTo($other));
    }

    public function test_an_entry_needs_addresses_that_are_web_addresses(): void
    {
        $store = fn (array $changes) => $this->actingAs($this->admin)->post(route('admin.delegated-access.store', $this->provider), $this->form(['scopes' => 'x', ...$changes]));

        $store(['scopes' => 'api://orders/Orders.Read'])
            ->assertSessionHasErrors('addresses');
        $store(['addresses' => "https://orders.example.com\norders.example.com"])
            ->assertSessionHasErrors('addresses');

        foreach (['https://*.com', 'https://api*.example.com', 'https://example.com/*/orders', 'https://*'] as $address) {
            $store(['addresses' => $address])->assertSessionHasErrors('addresses');
        }

        $store(['addresses' => "https://*.example.com\nhttp://example.com/api/*"])->assertSessionHasNoErrors();
        $this->assertSame(['https://*.example.com', 'http://example.com/api/*'], DelegatedAccess::sole()->addressList());
    }

    public function test_try_it_as_me_gets_a_token_for_the_form_as_it_stands_without_keeping_anything(): void
    {
        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return ['93.184.215.14'];
            }
        });
        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response(['issuer' => self::ISSUER, 'authorization_endpoint' => self::ISSUER.'/authorize', 'token_endpoint' => self::ISSUER.'/token']),
            self::ISSUER.'/token' => Http::response(['access_token' => 'try-token', 'expires_in' => 3540, 'scope' => 'api://orders/Orders.Read']),
        ]);
        OidcIdentity::query()->create(['oidc_provider_id' => $this->provider->id, 'user_id' => $this->admin->id, 'subject' => 'admin', 'refresh_token' => 'admin-refresh']);

        $this->actingAs($this->admin)->post(route('admin.delegated-access.try', $this->provider), $this->form([
            'scopes' => 'api://orders/Orders.Read',
            'addresses' => 'https://orders.example.com',
        ]))
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('tried.ok', true);
        $this->assertStringContainsString('Got a token as you, valid for 59 minutes.', session(SessionKey::FLASH_DATA)['tried']['message']);

        $this->assertSame(0, DelegatedAccess::count());
        $this->assertSame(0, DelegatedAccessToken::count());
    }

    public function test_deleting_the_last_entry_forgets_members_kept_sign_ins(): void
    {
        $first = DelegatedAccess::factory()->for($this->provider, 'provider')->create(['name' => 'Orders API']);
        $second = DelegatedAccess::factory()->for($this->provider, 'provider')->create(['name' => 'Graph']);
        $identity = OidcIdentity::query()->create(['oidc_provider_id' => $this->provider->id, 'user_id' => $this->admin->id, 'subject' => 'admin', 'refresh_token' => 'admin-refresh']);
        OidcIdentity::query()->create(['oidc_provider_id' => $this->provider->id, 'user_id' => User::factory()->orgMember()->create()->id, 'subject' => 'not-yet']);

        $this->actingAs($this->admin)->get(route('admin.sign-in-provider', $this->provider))->assertInertia(fn (Assert $page) => $page
            ->where('delegatedAccess.readiness.ready', 1)
            ->where('delegatedAccess.readiness.total', 2));

        $this->actingAs($this->admin)->delete(route('admin.delegated-access.destroy', [$this->provider, $first->id]));
        $this->assertSame('admin-refresh', $identity->fresh()->refresh_token);

        $this->actingAs($this->admin)->delete(route('admin.delegated-access.destroy', [$this->provider, $second->id]));
        $this->assertNull($identity->fresh()->refresh_token);
        $this->assertDatabaseHas('audit_logs', ['action' => 'delegated_access.deleted', 'subject_id' => $second->id]);
    }

    public function test_members_cannot_manage_delegated_access_and_the_credentials_page_does_not_offer_it(): void
    {
        $member = User::factory()->orgMember()->create();

        $this->actingAs($member)->get(route('admin.delegated-access', $this->provider))->assertForbidden();

        $admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
        $this->actingAs($admin)->get(route('workspaces.credentials', $this->workspace))
            ->assertInertia(fn (Assert $page) => $page
                ->where('creatableTypes', fn ($types) => ! in_array(DelegatedAccess::CREDENTIAL_TYPE, collect($types)->all(), true))
                ->where('types', fn ($types) => ! collect($types)->pluck('label')->contains(__('delegated_access.title'))));
    }
}
