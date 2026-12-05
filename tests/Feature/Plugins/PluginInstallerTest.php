<?php

namespace Tests\Feature\Plugins;

use App\Engine\Plugins\InvalidPlugin;
use App\Engine\Plugins\PluginInstaller;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PharData;
use Tests\Concerns\InstallsPlugins;
use Tests\TestCase;

class PluginInstallerTest extends TestCase
{
    use InstallsPlugins, RefreshDatabase;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpPlugins();
        Http::preventStrayRequests();
        $this->workspace = Workspace::factory()->create();
    }

    /**
     * The example plugin packed as npm packs it, under package/.
     *
     * @param  array<string, mixed>  $changes  manifest keys to change
     */
    private function tarball(array $changes = []): string
    {
        $manifest = [...json_decode(File::get($this->exampleGitHubPlugin().'/wag.json'), true), ...$changes];
        $tar = storage_path('framework/testing/plugin-'.uniqid().'.tar');
        $phar = new PharData($tar);
        $phar->addFromString('package/package.json', json_encode(['name' => $manifest['name'], 'version' => $manifest['version']]));
        $phar->addFromString('package/wag.json', json_encode($manifest));
        $phar->addFromString('package/dist/index.mjs', File::get($this->exampleGitHubPlugin().'/dist/index.mjs'));
        $phar->compress(\Phar::GZ);
        unset($phar);

        $bytes = File::get("{$tar}.gz");
        File::delete([$tar, "{$tar}.gz"]);

        return $bytes;
    }

    private function fakeRegistry(string $tarball, ?string $integrity = null): void
    {
        $versions = fn (string $version) => ['dist' => [
            'tarball' => "https://registry.npmjs.org/@wag-run/example-github/-/example-github-{$version}.tgz",
            'integrity' => $integrity ?? 'sha512-'.base64_encode(hash('sha512', $tarball, true)),
        ]];

        Http::fake([
            'registry.npmjs.org/@wag-run%2Fexample-github' => Http::response([
                'name' => '@wag-run/example-github',
                'dist-tags' => ['latest' => '0.1.0'],
                'versions' => ['0.0.9' => $versions('0.0.9'), '0.1.0' => $versions('0.1.0'), '1.0.0-beta.1' => $versions('1.0.0-beta.1')],
            ]),
            'registry.npmjs.org/@wag-run/example-github/-/*' => Http::response($tarball),
        ]);
    }

    public function test_installs_the_newest_matching_npm_version_after_checking_the_archive_hash(): void
    {
        $this->fakeRegistry($this->tarball());
        $installer = app(PluginInstaller::class);

        $version = $installer->install($this->workspace->organization, $installer->stage('@wag-run/example-github@^0.1'));

        $this->assertSame('0.1.0', $version->version);
        $this->assertSame(['hosts' => ['api.github.com'], 'credential_types' => ['token']], $version->approved_permissions);
        $this->assertSame($version->id, $version->plugin->active_version_id);
        $this->assertSame('npm', $version->plugin->source);
        $this->assertFileExists($this->pluginStorage.'/'.$version->path.'/dist/index.mjs');
    }

    public function test_refuses_an_npm_archive_that_does_not_match_its_hash(): void
    {
        $this->fakeRegistry($this->tarball(), 'sha512-'.base64_encode(hash('sha512', 'something else', true)));

        $this->expectExceptionObject(new InvalidPlugin([__('plugins.errors.integrity')]));

        app(PluginInstaller::class)->stage('@wag-run/example-github');
    }

    public function test_a_new_version_that_asks_for_more_needs_approval_again(): void
    {
        $installer = app(PluginInstaller::class);
        $installer->install($this->workspace->organization, $installer->stage($this->exampleGitHubPlugin()));

        $this->fakeRegistry($this->tarball(['version' => '0.1.0', 'permissions' => ['hosts' => ['api.github.com', 'uploads.github.com'], 'credential_types' => ['token']]]));
        $same = $installer->stage($this->exampleGitHubPlugin());
        $more = $installer->stage('@wag-run/example-github@0.1.0');

        $this->assertSame(['hosts' => [], 'credential_types' => []], $installer->newPermissions($this->workspace->organization, $same));
        $this->assertSame(['hosts' => ['uploads.github.com'], 'credential_types' => []], $installer->newPermissions($this->workspace->organization, $more));
    }

    public function test_refuses_a_version_number_reused_for_different_code(): void
    {
        $installer = app(PluginInstaller::class);
        $installer->install($this->workspace->organization, $installer->stage($this->exampleGitHubPlugin()));

        $changed = storage_path('framework/testing/plugin-changed-'.uniqid());
        File::ensureDirectoryExists("{$changed}/dist");
        File::copy($this->exampleGitHubPlugin().'/wag.json', "{$changed}/wag.json");
        File::put("{$changed}/dist/index.mjs", File::get($this->exampleGitHubPlugin().'/dist/index.mjs')."\n// changed\n");

        try {
            $this->expectException(InvalidPlugin::class);
            $installer->install($this->workspace->organization, $installer->stage($changed));
        } finally {
            File::deleteDirectory($changed);
        }
    }

    public function test_refuses_a_manifest_with_problems_and_lists_them_all(): void
    {
        $this->fakeRegistry($this->tarball(['sdk' => '2', 'permissions' => ['hosts' => ['*'], 'credential_types' => ['token']]]));

        try {
            app(PluginInstaller::class)->stage('@wag-run/example-github');
            $this->fail('The plugin was staged.');
        } catch (InvalidPlugin $e) {
            $this->assertCount(2, $e->problems);
            $this->assertStringContainsString('SDK 2', $e->problems[0]);
            $this->assertStringContainsString('permissions.hosts', $e->problems[1]);
        }
    }
}
