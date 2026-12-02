<?php

namespace App\Support;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Loads the node packages {@see NodePackageInstaller} put in the storage
 * volume: their classes, and the service providers they name for Laravel.
 */
class InstalledNodePackages
{
    /**
     * A missing folder is the usual case and a broken one must not stop
     * the app, so a failure is logged and the app starts without them.
     */
    public static function load(Application $app): void
    {
        $config = $app->make(Repository::class);
        $path = (string) $config->get('workflows.node_packages.path');

        if (! $config->get('app.self_hosted') || ! is_file("{$path}/vendor/autoload.php")) {
            return;
        }

        try {
            require_once "{$path}/vendor/autoload.php";

            $installed = json_decode((string) file_get_contents("{$path}/vendor/composer/installed.json"), true)['packages'] ?? [];

            foreach ($installed as $package) {
                foreach ((array) ($package['extra']['laravel']['providers'] ?? []) as $provider) {
                    $app->register($provider);
                }
            }
        } catch (Throwable $e) {
            Log::error("The node packages in [{$path}] could not be loaded: {$e->getMessage()}");
        }
    }
}
