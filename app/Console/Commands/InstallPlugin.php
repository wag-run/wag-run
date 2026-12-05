<?php

namespace App\Console\Commands;

use App\Engine\Plugins\InvalidPlugin;
use App\Engine\Plugins\PluginInstaller;
use App\Models\Organization;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('plugins:install {source : An npm package such as "@acme/wag-nodes@^1.0", an https archive address, or a plugin folder or archive on this machine} {--organization= : The id of the organization to install it for (default: the only one)} {--yes : Approve the permissions it asks for without asking}')]
#[Description('Install a TypeScript plugin for an organization (prototype; the Available nodes page will do this)')]
class InstallPlugin extends Command
{
    public function handle(PluginInstaller $installer): int
    {
        $organization = $this->option('organization')
            ? Organization::query()->find($this->option('organization'))
            : (Organization::query()->count() === 1 ? Organization::query()->first() : null);

        if (! $organization) {
            $this->components->error(__('plugins.cli.which_organization'));

            return self::FAILURE;
        }

        try {
            $staged = $installer->stage((string) $this->argument('source'));
        } catch (InvalidPlugin $e) {
            foreach ($e->problems as $problem) {
                $this->components->error($problem);
            }

            return self::FAILURE;
        }

        $manifest = $staged->manifest;
        $new = $installer->newPermissions($organization, $staged);

        $this->components->info(__('plugins.cli.found', ['name' => $manifest->name(), 'version' => $manifest->version(), 'nodes' => count($manifest->nodes()), 'triggers' => count($manifest->triggers())]));
        $this->components->twoColumnDetail(__('plugins.cli.hosts'), implode(', ', $manifest->permissions()['hosts']) ?: '—');
        $this->components->twoColumnDetail(__('plugins.cli.credential_types'), implode(', ', $manifest->permissions()['credential_types']) ?: '—');

        if (($new['hosts'] !== [] || $new['credential_types'] !== []) && ! $this->option('yes') && ! $this->confirm(__('plugins.cli.approve', ['organization' => $organization->name]))) {
            return self::FAILURE;
        }

        try {
            $version = $installer->install($organization, $staged);
        } catch (InvalidPlugin $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(__('plugins.cli.installed', ['name' => $manifest->name(), 'version' => $version->version, 'organization' => $organization->name]));

        return self::SUCCESS;
    }
}
