<?php

namespace Tests\Feature\Support;

use App\Engine\NodePackages;
use App\Engine\NodeRegistry;
use App\Support\InstalledNodePackages;
use App\Support\NodePackageInstaller;
use Composer\Autoload\ClassLoader;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\Packages\Acme\AcmeServiceProvider;
use Tests\TestCase;

class NodePackagesFromEnvironmentTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = storage_path('framework/testing/node-packages-'.uniqid());
        config(['workflows.node_packages.path' => $this->path, 'workflows.node_packages.install' => '']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);
        File::deleteDirectory("{$this->path}-next");

        parent::tearDown();
    }

    /**
     * Stand in for Composer: asked what a repository holds, it names
     * $inRepository; an update that succeeds leaves behind an autoloader
     * and a record of every package asked for, of the given type.
     *
     * @param  list<string>  $inRepository
     */
    private function fakeComposer(bool $succeeds = true, array $inRepository = ['acme/wag-nodes'], string $type = NodePackageInstaller::PACKAGE_TYPE): void
    {
        Process::fake(function (PendingProcess $process) use ($succeeds, $inRepository, $type) {
            if (! $succeeds) {
                return Process::result(errorOutput: 'Could not find package.', exitCode: 2);
            }

            if (in_array('show', (array) $process->command, true)) {
                return Process::result((string) json_encode(['available' => array_map(fn (string $name) => ['name' => $name], $inRepository)]));
            }

            $asked = array_keys(json_decode(File::get("{$process->path}/composer.json"), true)['require']);

            File::ensureDirectoryExists("{$process->path}/vendor/composer");
            File::put("{$process->path}/vendor/autoload.php", '<?php');
            File::put("{$process->path}/vendor/composer/installed.json", (string) json_encode([
                'packages' => array_map(fn (string $name) => ['name' => $name, 'type' => $type], $asked),
            ]));

            return Process::result();
        });
    }

    public function test_the_list_is_read_as_package_names_and_git_addresses_with_optional_constraints(): void
    {
        config(['workflows.node_packages.install' => "zeta/nodes:^2.1  acme/wag-nodes,\nhttps://github.com/beta/pkg https://git.example.com/team/nodes.git#^1.0"]);

        $this->assertSame([
            ['name' => 'acme/wag-nodes', 'repository' => null, 'constraint' => '*'],
            ['name' => null, 'repository' => 'https://git.example.com/team/nodes.git', 'constraint' => '^1.0'],
            ['name' => null, 'repository' => 'https://github.com/beta/pkg', 'constraint' => '*'],
            ['name' => 'zeta/nodes', 'repository' => null, 'constraint' => '^2.1'],
        ], app(NodePackageInstaller::class)->wanted());
    }

    #[DataProvider('badEntries')]
    public function test_an_entry_that_is_not_a_package_name_is_refused(string $entry): void
    {
        config(['workflows.node_packages.install' => $entry]);

        $this->expectException(InvalidArgumentException::class);

        app(NodePackageInstaller::class)->wanted();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badEntries(): array
    {
        return [
            'a Composer option' => ['--working-dir=/etc'],
            'no vendor' => ['wag-nodes'],
            'a path' => ['../../etc/passwd'],
            'a constraint with shell characters' => ['acme/wag-nodes:1.0;rm'],
            'an address that is not https' => ['ssh://git@example.com/acme/wag-nodes'],
            'an address with a query' => ['https://example.com/acme/wag-nodes?x=1'],
        ];
    }

    public function test_the_project_treats_what_the_app_ships_as_provided_and_adds_git_repositories(): void
    {
        $manifest = app(NodePackageInstaller::class)->manifest(
            ['acme/wag-nodes' => '^1.0'],
            ['https://github.com/acme/wag-nodes'],
            ['laravel/framework' => 'v13.0.0', 'acme/wag-nodes' => '0.9.0'],
        );

        $this->assertSame(['acme/wag-nodes' => '^1.0'], $manifest['require']);
        $this->assertSame(['laravel/framework' => 'v13.0.0'], $manifest['replace']);
        $this->assertSame([['type' => 'vcs', 'url' => 'https://github.com/acme/wag-nodes', 'no-api' => true]], $manifest['repositories']);
        $this->assertFalse($manifest['config']['allow-plugins']);
    }

    public function test_the_app_ships_its_own_packages_and_the_ones_they_stand_in_for(): void
    {
        $shipped = app(NodePackageInstaller::class)->shipped();

        $this->assertArrayHasKey('laravel/framework', $shipped);
        $this->assertSame($shipped['laravel/framework'], $shipped['illuminate/contracts']);
    }

    public function test_it_installs_once_and_leaves_an_unchanged_list_alone(): void
    {
        $this->fakeComposer();
        config(['workflows.node_packages.install' => 'acme/wag-nodes:^1.0']);
        $installer = app(NodePackageInstaller::class);

        $this->assertSame('installed', $installer->install());
        $this->assertSame(['acme/wag-nodes' => '^1.0'], json_decode(File::get("{$this->path}/composer.json"), true)['require']);
        $this->assertDirectoryDoesNotExist("{$this->path}-next");
        Process::assertRan(fn (PendingProcess $process) => $process->command === ['composer', 'update', '--no-dev', '--no-scripts', '--no-progress', '--optimize-autoloader', '--no-plugins', '--no-interaction']);

        $this->assertSame('unchanged', $installer->install());
        Process::assertRanTimes(fn () => true, 1);

        config(['workflows.node_packages.install' => 'acme/wag-nodes:^2.0']);
        $this->assertSame('installed', $installer->install());
    }

    public function test_a_git_address_is_installed_under_the_package_name_its_repository_holds(): void
    {
        $this->fakeComposer(inRepository: ['acme/wag-nodes']);
        config(['workflows.node_packages.install' => 'https://github.com/acme/nodes-for-wag#^1.0']);

        $this->artisan('node-packages:install')->assertSuccessful()->expectsOutputToContain('acme/wag-nodes');

        $manifest = json_decode(File::get("{$this->path}/composer.json"), true);
        $this->assertSame(['acme/wag-nodes' => '^1.0'], $manifest['require']);
        $this->assertSame('https://github.com/acme/nodes-for-wag', $manifest['repositories'][0]['url']);
        $this->assertDirectoryDoesNotExist("{$this->path}/probe");

        // An unchanged list asks Composer nothing more, so a restart needs no network.
        Process::assertRanTimes(fn () => true, 2);
        $this->assertSame('unchanged', app(NodePackageInstaller::class)->install());
        Process::assertRanTimes(fn () => true, 2);
    }

    public function test_an_address_that_holds_no_single_package_is_refused(): void
    {
        $this->fakeComposer(inRepository: []);
        config(['workflows.node_packages.install' => 'https://github.com/acme/not-a-package']);

        $this->artisan('node-packages:install')->assertFailed()->expectsOutputToContain('holds one Composer package');

        $this->assertDirectoryDoesNotExist($this->path);
        $this->assertDirectoryDoesNotExist("{$this->path}-next");
    }

    public function test_a_package_that_is_not_a_node_package_is_refused(): void
    {
        $this->fakeComposer();
        config(['workflows.node_packages.install' => 'acme/wag-nodes']);
        app(NodePackageInstaller::class)->install();

        $this->fakeComposer(type: 'library');
        config(['workflows.node_packages.install' => 'acme/wag-nodes laravel/telescope']);

        $this->artisan('node-packages:install')->assertFailed()->expectsOutputToContain('is not a node package');

        $this->assertSame(['acme/wag-nodes' => '*'], json_decode(File::get("{$this->path}/composer.json"), true)['require']);
        $this->assertDirectoryDoesNotExist("{$this->path}-next");
    }

    public function test_a_failed_install_keeps_what_was_installed_before(): void
    {
        $this->fakeComposer();
        config(['workflows.node_packages.install' => 'acme/wag-nodes']);
        app(NodePackageInstaller::class)->install();

        $this->fakeComposer(succeeds: false);
        config(['workflows.node_packages.install' => 'acme/wag-nodes other/missing']);

        $this->artisan('node-packages:install')->assertFailed()->expectsOutputToContain('keeps the ones it had');

        $this->assertSame(['acme/wag-nodes' => '*'], json_decode(File::get("{$this->path}/composer.json"), true)['require']);
        $this->assertFileExists("{$this->path}/vendor/autoload.php");
        $this->assertDirectoryDoesNotExist("{$this->path}-next");
    }

    public function test_an_empty_list_removes_what_was_installed(): void
    {
        $this->fakeComposer();
        config(['workflows.node_packages.install' => 'acme/wag-nodes']);
        app(NodePackageInstaller::class)->install();

        config(['workflows.node_packages.install' => '']);

        $this->artisan('node-packages:install')->assertSuccessful();
        $this->assertDirectoryDoesNotExist($this->path);
    }

    public function test_the_setting_is_ignored_on_a_hosted_install(): void
    {
        $this->fakeComposer();
        config(['app.self_hosted' => false, 'workflows.node_packages.install' => 'acme/wag-nodes']);

        $this->artisan('node-packages:install')->assertSuccessful()->expectsOutputToContain('ignored');

        Process::assertNothingRan();
        $this->assertDirectoryDoesNotExist($this->path);
    }

    /**
     * Lay out the folder as an install leaves it, with one package that
     * names the fixture provider.
     */
    private function installedFolder(string $autoloader = '<?php'): void
    {
        File::ensureDirectoryExists("{$this->path}/vendor/composer");
        File::put("{$this->path}/vendor/autoload.php", $autoloader);
        File::put("{$this->path}/vendor/composer/installed.json", (string) json_encode(['packages' => [
            ['name' => 'acme/wag-nodes', 'extra' => ['laravel' => ['providers' => [AcmeServiceProvider::class]]]],
        ]]));
    }

    public function test_installed_packages_are_loaded_and_count_as_manually_installed(): void
    {
        $this->installedFolder();

        InstalledNodePackages::load($this->app);

        $packages = $this->app->make(NodePackages::class);
        $this->assertTrue($this->app->make(NodeRegistry::class)->has('acme.ping'));
        $this->assertArrayHasKey('acme/wag-nodes', $packages->manuallyInstalled());
        $this->assertFalse($packages->isInDevelopment('acme/wag-nodes'));
    }

    public function test_the_packages_autoloader_does_not_come_ahead_of_the_apps_own(): void
    {
        $this->installedFolder('<?php $loader = new Composer\Autoload\ClassLoader(__DIR__); $loader->register(true); return $loader;');

        InstalledNodePackages::load($this->app);

        $registered = ClassLoader::getRegisteredLoaders();
        $ours = $registered["{$this->path}/vendor"];
        $ours->unregister();

        $this->assertSame(base_path('vendor'), array_key_first($registered));
        $this->assertSame(base_path(), Application::inferBasePath());
    }

    public function test_a_broken_folder_is_logged_and_does_not_stop_the_app(): void
    {
        Log::spy();
        $this->installedFolder('<?php throw new RuntimeException("corrupt");');

        InstalledNodePackages::load($this->app);

        Log::shouldHaveReceived('error')->once();
        $this->assertFalse($this->app->make(NodeRegistry::class)->has('acme.ping'));
    }

    public function test_installed_packages_are_not_loaded_on_a_hosted_install(): void
    {
        config(['app.self_hosted' => false]);
        $this->installedFolder();

        InstalledNodePackages::load($this->app);

        $this->assertFalse($this->app->make(NodeRegistry::class)->has('acme.ping'));
    }
}
