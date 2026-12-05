<?php

namespace Tests\Concerns;

use App\Engine\Plugins\NodeProcessHost;
use App\Engine\Plugins\PluginInstaller;
use App\Models\Organization;
use App\Models\PluginVersion;
use App\Support\HostResolver;
use Illuminate\Support\Facades\File;

/**
 * Installs TypeScript plugins into a storage folder of the test's own, and
 * answers DNS for the hosts plugin tests call.
 */
trait InstallsPlugins
{
    protected string $pluginStorage;

    protected function setUpPlugins(): void
    {
        $this->pluginStorage = storage_path('framework/testing/plugins-'.uniqid());
        config(['workflows.plugins.storage' => $this->pluginStorage]);

        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->pluginStorage));

        $this->app->instance(HostResolver::class, new class extends HostResolver
        {
            public function resolve(string $host): array
            {
                return in_array($host, ['api.github.com', 'api.example.com', 'elsewhere.example.net'], true) ? ['93.184.215.14'] : parent::resolve($host);
            }
        });
    }

    protected function installPlugin(Organization $organization, string $folder): PluginVersion
    {
        $installer = $this->app->make(PluginInstaller::class);

        return $installer->install($organization, $installer->stage($folder));
    }

    protected function exampleGitHubPlugin(): string
    {
        return base_path('plugins/examples/github');
    }

    protected function probePlugin(): string
    {
        return base_path('tests/Fixtures/plugins/probe');
    }

    /**
     * Skip a test that runs plugin code when this machine has no Node 24
     * or no isolated-vm in plugins/host (npm ci --prefix plugins/host).
     */
    protected function requirePluginHost(): void
    {
        if (! NodeProcessHost::available()) {
            $this->markTestSkipped('Running plugins needs Node 24 or newer and `npm ci --prefix plugins/host`.');
        }
    }
}
