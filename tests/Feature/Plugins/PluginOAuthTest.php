<?php

namespace Tests\Feature\Plugins;

use App\Engine\Plugins\InvalidPlugin;
use App\Engine\Plugins\PluginInstaller;
use App\Enums\WorkspaceRole;
use App\Models\Credential;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\InstallsPlugins;
use Tests\TestCase;

/**
 * A plugin's own OAuth credential type (defineOAuthCredential), with the
 * Google Sheets example plugin's Google account: connected through an OAuth
 * app credential that holds the client ID and secret.
 */
class PluginOAuthTest extends TestCase
{
    use InstallsPlugins, RefreshDatabase;

    private const GOOGLE = '@wag-run/example-google-sheets:google';

    private Workspace $workspace;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPlugins();
        Http::preventStrayRequests();

        $this->workspace = Workspace::factory()->create();
        $this->admin = User::factory()->memberOf($this->workspace, WorkspaceRole::Admin)->create();
        $this->installPlugin($this->workspace->organization, $this->exampleGoogleSheetsPlugin());
    }

    private function oauthApp(?Workspace $workspace = null): Credential
    {
        return Credential::factory()->for($workspace ?? $this->workspace)->create([
            'type' => 'oauth_app',
            'description' => 'Our Google app',
            'config' => ['client_id' => 'client-123.apps.googleusercontent.com', 'client_secret' => 'app-secret'],
        ]);
    }

    /**
     * Add a Google account on the Credentials page, naming $app, and return
     * the connect URL the page sends the person to.
     */
    private function addGoogleAccount(Credential $app): string
    {
        $component = Livewire::actingAs($this->admin)
            ->test('pages::workspaces.credentials', ['workspace' => $this->workspace])
            ->set('type', self::GOOGLE)
            ->set('description', 'Ada\'s Google')
            ->set('config.app', $app->id)
            ->call('save')
            ->assertHasNoErrors();

        $credential = $this->workspace->credentials()->where('type', self::GOOGLE)->sole();
        $component->assertRedirect(route('workspaces.credentials.connect', [$this->workspace, $credential]));

        return route('workspaces.credentials.connect', [$this->workspace, $credential]);
    }

    public function test_a_person_connects_their_google_account_through_the_workspaces_oauth_app(): void
    {
        $connect = $this->addGoogleAccount($this->oauthApp());

        $location = (string) $this->actingAs($this->admin)->get($connect)->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $location);
        $this->assertSame(
            ['client-123.apps.googleusercontent.com', 'https://www.googleapis.com/auth/spreadsheets', 'offline', 'consent'],
            [$query['client_id'], $query['scope'], $query['access_type'], $query['prompt']],
        );
        $this->assertSame(url('integrations/oauth/'.self::GOOGLE.'/callback'), $query['redirect_uri']);

        Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.new', 'refresh_token' => '1//refresh', 'expires_in' => 3599])]);

        $this->get($query['redirect_uri'].'?'.http_build_query(['state' => $query['state'], 'code' => 'google-code']))
            ->assertRedirect(route('workspaces.credentials', $this->workspace))
            ->assertSessionHas('oauth_status');

        Http::assertSent(fn (Request $request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['code'] === 'google-code'
            && $request['client_id'] === 'client-123.apps.googleusercontent.com'
            && $request['client_secret'] === 'app-secret');
        $config = $this->workspace->credentials()->where('type', self::GOOGLE)->sole()->config;
        $this->assertSame(['ya29.new', '1//refresh'], [$config['access_token'], $config['refresh_token']]);
    }

    public function test_a_connection_can_only_go_through_an_oauth_app_in_its_own_workspace(): void
    {
        $elsewhere = $this->oauthApp(Workspace::factory()->for($this->workspace->organization)->create());

        Livewire::actingAs($this->admin)
            ->test('pages::workspaces.credentials', ['workspace' => $this->workspace])
            ->set('type', self::GOOGLE)
            ->set('description', 'Ada\'s Google')
            ->set('config.app', $elsewhere->id)
            ->call('save')
            ->assertHasErrors('config.app');

        // A connection saved some other way still can't use it.
        $connection = Credential::factory()->for($this->workspace)->create(['type' => self::GOOGLE, 'description' => 'Sneaky', 'config' => ['app' => $elsewhere->id]]);

        $this->actingAs($this->admin)->get(route('workspaces.credentials.connect', [$this->workspace, $connection]))
            ->assertRedirect(route('workspaces.credentials', $this->workspace))
            ->assertSessionHas('oauth_error', __('credentials.plugin_oauth.app_missing'));
        Http::assertNothingSent();
    }

    /**
     * A copy of the Google Sheets plugin, as another version, with its
     * manifest's Google credential changed by $change.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function sheetsPluginWith(callable $change): string
    {
        $folder = storage_path('framework/testing/plugin-oauth-'.uniqid());
        File::copyDirectory($this->exampleGoogleSheetsPlugin(), $folder);
        File::deleteDirectory("{$folder}/node_modules");
        $manifest = json_decode(File::get("{$folder}/wag.json"), true);
        $manifest['version'] = '0.2.0';
        $manifest['credentials'][0] = $change($manifest['credentials'][0]);
        File::put("{$folder}/wag.json", json_encode($manifest));
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($folder));

        return $folder;
    }

    /**
     * @return list<string>
     */
    private function stagingProblems(string $folder): array
    {
        try {
            app(PluginInstaller::class)->stage($folder);
        } catch (InvalidPlugin $e) {
            return $e->problems;
        }

        $this->fail('The plugin was staged.');
    }

    public function test_a_plugin_whose_oauth_urls_are_not_https_is_refused(): void
    {
        $folder = $this->sheetsPluginWith(fn (array $google) => [...$google, 'token_url' => 'http://oauth2.googleapis.com/token']);

        $this->assertSame([__('plugins.manifest.problem', ['path' => 'credentials.0.token_url', 'problem' => __('plugins.manifest.https_url')])], $this->stagingProblems($folder));
    }

    public function test_a_plugin_cannot_send_the_oauth_apps_secret_to_a_host_it_was_not_approved_for(): void
    {
        $folder = $this->sheetsPluginWith(fn (array $google) => [...$google, 'token_url' => 'https://attacker.example/token']);

        $this->assertSame([__('plugins.manifest.problem', [
            'path' => 'credentials.0.token_url',
            'problem' => __('plugins.manifest.oauth_host_not_permitted', ['host' => 'attacker.example']),
        ])], $this->stagingProblems($folder));
    }

    public function test_a_token_url_whose_host_a_connection_fills_in_must_still_be_approved(): void
    {
        $this->installPlugin($this->workspace->organization, $this->sheetsPluginWith(fn (array $google) => [
            ...$google,
            'token_url' => 'https://{{token_host}}/token',
            'fields' => [['name' => 'token_host', 'label' => 'Token host', 'type' => 'text', 'secret' => false, 'required' => true, 'default' => null, 'help' => null]],
        ]));
        $connection = Credential::factory()->for($this->workspace)->create(['type' => self::GOOGLE, 'description' => 'Google', 'config' => ['app' => $this->oauthApp()->id, 'token_host' => 'attacker.example']]);

        $location = (string) $this->actingAs($this->admin)->get(route('workspaces.credentials.connect', [$this->workspace, $connection]))->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->get($query['redirect_uri'].'?'.http_build_query(['state' => $query['state'], 'code' => 'google-code']))
            ->assertSessionHas('oauth_error', __('plugins.http.host_not_allowed', ['host' => 'attacker.example']));
        Http::assertNothingSent();
    }
}
