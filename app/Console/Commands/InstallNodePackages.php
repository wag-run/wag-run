<?php

namespace App\Console\Commands;

use App\Support\NodePackageInstaller;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Throwable;

#[Signature('node-packages:install')]
#[Description('Install the node packages listed in WAG_CUSTOM_NODES into the storage volume (self-hosted only)')]
class InstallNodePackages extends Command
{
    public function handle(NodePackageInstaller $installer): int
    {
        if (! config('app.self_hosted')) {
            if (config('workflows.node_packages.install') !== '') {
                $this->components->warn('WAG_CUSTOM_NODES is ignored: node packages can only be installed this way on a self-hosted install.');
            }

            return self::SUCCESS;
        }

        try {
            $outcome = $installer->install();
        } catch (Throwable $e) {
            $this->components->error("The node packages could not be installed, so the app keeps the ones it had. {$e->getMessage()}");

            return self::FAILURE;
        }

        match ($outcome) {
            'installed' => $this->components->info('Installed node packages: '.implode(', ', $installer->installed).'.'),
            'removed' => $this->components->info('Removed the node packages installed from WAG_CUSTOM_NODES.'),
            default => null,
        };

        return self::SUCCESS;
    }
}
