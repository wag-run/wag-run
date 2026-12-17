<?php

namespace Tests\Feature\Api;

use App\Models\AuditLog;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Token;
use Tests\TestCase;

class ApiTokensTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! is_file(storage_path('oauth-private.key'))) {
            Artisan::call('passport:keys');
        }
    }

    public function test_a_person_creates_a_token_that_works_with_its_scopes_and_revokes_it(): void
    {
        $user = User::factory()->orgAdmin()->create();
        $workspace = Workspace::factory()->create();

        $this->actingAs($user)
            ->post(route('api-tokens.store'), ['name' => 'Deploy script', 'scopes' => ['workflows:read', 'mcp:use']])
            ->assertSessionHasErrors('scopes.1');

        $this->post(route('api-tokens.store'), ['name' => 'Deploy script', 'scopes' => ['workflows:read']])
            ->assertSessionHasNoErrors()
            ->assertInertiaFlash('plainToken');
        $plain = session(SessionKey::FLASH_DATA)['plainToken'];
        $token = Token::sole();
        $this->assertSame(['workflows:read'], $token->scopes);
        $this->assertSame('api_token.created', AuditLog::sole()->action);
        $this->get(route('api-tokens.edit'))->assertInertia(fn (Assert $page) => $page->where('tokens.0.name', 'Deploy script'));

        $theirs = User::factory()->create()->createToken('Theirs')->getToken();
        $this->delete(route('api-tokens.destroy', $theirs->id))->assertNotFound();
        $this->assertFalse($theirs->refresh()->revoked);

        $this->withToken($plain)->getJson('/api/v1/workspaces')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson("/api/v1/workspaces/{$workspace->slug}/runs")->assertForbidden();

        $this->actingAs($user)->delete(route('api-tokens.destroy', $token->id));
        $this->assertTrue($token->refresh()->revoked);
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/workspaces')->assertUnauthorized();
    }

    public function test_a_token_cannot_have_the_mcp_scopes_that_assistants_get_by_signing_in(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('api-tokens.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('scopes', fn ($scopes) => ! collect($scopes)->pluck('value')->intersect(['mcp:use', 'mcp:servers'])->count()));

        $this->post(route('api-tokens.store'), ['name' => 'Assistant', 'scopes' => ['mcp:servers']])
            ->assertSessionHasErrors('scopes.0');
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_people_see_and_disconnect_apps_they_connected_through_oauth(): void
    {
        $user = User::factory()->orgAdmin()->create();
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);
        $token = $user->tokens()->forceCreate(['id' => str_repeat('a', 80), 'user_id' => $user->id, 'client_id' => $client->id, 'scopes' => ['mcp:use'], 'revoked' => false, 'expires_at' => now()->addDay()]);
        $refreshToken = $token->refreshToken()->forceCreate(['id' => str_repeat('b', 80), 'revoked' => false, 'expires_at' => now()->addMonth()]);
        $theirs = User::factory()->create()->tokens()->forceCreate(['id' => str_repeat('c', 80), 'client_id' => $client->id, 'scopes' => ['mcp:use'], 'revoked' => false, 'expires_at' => now()->addDay()]);

        $this->actingAs($user)->get(route('mcp-servers.edit'))->assertInertia(fn (Assert $page) => $page
            ->has('apps', 1)
            ->where('apps.0.access', __('settings.mcp_servers.access_full')));
        $this->delete(route('connected-apps.destroy', $client->id));
        $this->get(route('mcp-servers.edit'))->assertInertia(fn (Assert $page) => $page->has('apps', 0));

        $this->assertTrue($token->refresh()->revoked);
        $this->assertTrue($refreshToken->refresh()->revoked);
        $this->assertFalse($theirs->refresh()->revoked, 'someone else\'s connection to the same app stays');
    }

    public function test_an_app_signed_in_to_workflows_servers_alone_shows_it_can_only_call_their_tools(): void
    {
        $user = User::factory()->create();
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/api/mcp/auth_callback'], confidential: false);
        $user->tokens()->forceCreate(['id' => str_repeat('d', 80), 'client_id' => $client->id, 'scopes' => ['mcp:servers'], 'revoked' => false, 'expires_at' => now()->addDay()]);

        $this->actingAs($user)->get(route('mcp-servers.edit'))
            ->assertInertia(fn (Assert $page) => $page->where('apps.0.access', __('settings.mcp_servers.access_workflow_tools')));

        $user->tokens()->forceCreate(['id' => str_repeat('e', 80), 'client_id' => $client->id, 'scopes' => ['mcp:use'], 'revoked' => false, 'expires_at' => now()->addDay()]);

        $this->get(route('mcp-servers.edit'))->assertInertia(fn (Assert $page) => $page
            ->has('apps', 1)
            ->where('apps.0.access', __('settings.mcp_servers.access_full')));
    }

    public function test_the_consent_screen_names_the_app_and_what_it_can_do(): void
    {
        $user = User::factory()->create();
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://claude.ai/callback'], confidential: false);

        $this->actingAs($user)->get('/oauth/authorize?'.http_build_query([
            'client_id' => $client->id,
            'redirect_uri' => 'https://claude.ai/callback',
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'xyz',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('public/authorize')
                ->where('title', 'Connect Claude to wag.run?')
                ->where('clientName', 'Claude')
                ->where('scopes', [__('api.scopes.mcp_use')])
                ->where('redirectUri', 'https://claude.ai/callback')
                ->where('email', $user->email));
    }
}
