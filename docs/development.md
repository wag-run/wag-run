# Local development

This page covers running wag.run from a checkout on your own machine, for working on the code. To run it for a team, see [Self-hosting](self-hosting.md) instead.

## Prerequisites

- **PHP 8.4 or newer**, with the `pdo_sqlite` extension.
- **[Composer](https://getcomposer.org)**
- **Node.js** and npm. The Docker image builds assets with Node 26.
- **Git**

On macOS, [Herd](https://herd.laravel.com) installs PHP, Composer, and Node for you.

## 1. Clone the repository

```bash
git clone https://github.com/wag-run/wag-run.git
cd wag-run
```

## 2. Install and set up the app

```bash
composer run setup
```

This installs the PHP and npm dependencies, creates `.env` from `.env.example`, generates an `APP_KEY`, runs the migrations, and builds the front-end assets. Local development uses SQLite (`database/database.sqlite`) and the database queue and cache, so there's nothing else to start.

## 3. Install the AI agent skills and guidelines

```bash
php artisan boost:update
```

**Run this as part of every new setup.** wag.run uses [Laravel Boost](https://github.com/laravel/boost) to give AI coding agents its guidelines and skills. The setup is committed in `boost.json`, `AGENTS.md`, `.mcp.json` and `.ai/rules`, but the skills themselves are not: `boost:update` generates them into `.claude/skills` from the packages installed in `vendor/`, so they always match the versions you have. `.claude` is ignored by Git.

Run it again after `composer update`, or whenever you pull changes to `composer.lock` or `boost.json`, so the skills and `AGENTS.md` stay current.

The `.ai/skills` folder is for overrides only. Boost treats anything in it as a project-specific skill and copies it over the generated one with the same name, so don't move or copy Boost's generated skills into it. Add a folder there only when you want to replace or add a skill on purpose.

## 4. Start the app

```bash
composer run dev
```

This runs `php artisan dev`, which starts the local web server and the other processes the app needs while you work. Open the address on the `server` line, <http://127.0.0.1:8000> by default, and register. The `vite` lines print other addresses, which serve only the front-end assets. The first account becomes the organization admin.

### Working on the hosted version

wag.run also runs as a hosted service. The parts only it needs are behind the `SELF_HOSTED` setting, which is `true` by default. To work on them, add `SELF_HOSTED=false` to your `.env`.

## Tests and checks

```bash
php artisan test --compact   # the test suite
vendor/bin/pint              # code style
composer run types:check     # static analysis (Larastan)
```

`composer test` runs all three. CI runs the same three on every pull request with `composer ci:check`, which runs the test suite in parallel.

## Custom nodes as Composer packages

Your own nodes don't have to live in `app/`. Put them in a Composer package and the checkout stays as it is in Git, so you can keep pulling new versions of wag.run. [Creating nodes](custom-nodes.md) covers how to write the node classes themselves; this section covers packaging and installing them.

A node package is written against the app's own classes, such as `App\Engine\Node`, so it is installed into a wag.run checkout and can't run on its own.

### How local packages are installed

The checkout's `composer.json` and `composer.lock` belong to wag.run, so don't run `composer require` for your package: every update would then conflict with your edits. List it in a `composer.local.json` file in the project root instead. Git ignores that file, and the [Composer merge plugin](https://github.com/wikimedia/composer-merge-plugin), a development dependency, merges it into `composer.json` each time Composer runs.

### Writing a package

Create the package in the `packages/` folder. Git ignores everything in it, so give the package a repository of its own:

```bash
mkdir -p packages/acme-nodes/src
```

Give it a `packages/acme-nodes/composer.json` that names its service provider, so Laravel finds it without any change to `bootstrap/providers.php`:

```json
{
    "name": "acme/wag-nodes",
    "description": "Acme helpdesk nodes for wag.run.",
    "type": "library",
    "require": {
        "php": "^8.4"
    },
    "autoload": {
        "psr-4": {
            "Acme\\WagNodes\\": "src/"
        }
    },
    "extra": {
        "laravel": {
            "providers": [
                "Acme\\WagNodes\\AcmeServiceProvider"
            ]
        }
    }
}
```

The provider, `packages/acme-nodes/src/AcmeServiceProvider.php`, registers the package's nodes and credential types the same way a provider in `app/` does:

```php
<?php

namespace Acme\WagNodes;

use App\Credentials\CredentialTypeRegistry;
use App\Engine\NodeRegistry;
use Illuminate\Support\ServiceProvider;

class AcmeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(NodeRegistry::class)->register(CreateTicket::class);
        $this->app->make(CredentialTypeRegistry::class)->register(new AcmeAccount);
    }
}
```

The node and credential classes go beside it in `src/`, in the package's namespace. They are otherwise the classes shown in [Creating nodes](custom-nodes.md).

Then create `composer.local.json` in the project root. It tells Composer to look for packages in `packages/` and to install yours:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "packages/*",
            "options": { "symlink": true }
        }
    ],
    "require": {
        "acme/wag-nodes": "@dev"
    }
}
```

Install it:

```bash
composer update acme/wag-nodes
```

Composer symlinks `packages/acme-nodes` into `vendor/`, so your edits take effect straight away. Reload the editor and the package's nodes are in the palette.

### Testing a package

Keep the package's tests in `packages/acme-nodes/tests`. They can extend `Tests\TestCase` and use `Tests\Concerns\RunsWorkflows`, as in [Testing a node](custom-nodes.md#testing-a-node). Run them from the project root by path:

```bash
php artisan test --compact packages/acme-nodes/tests
```

### Installing a package someone else wrote

A package on [Packagist](https://packagist.org) only needs the `require` entry in `composer.local.json`:

```json
{
    "require": {
        "acme/wag-nodes": "^1.0"
    }
}
```

For one that is only in a Git repository, add the repository too:

```json
{
    "repositories": [
        {
            "type": "vcs",
            "url": "https://github.com/acme/wag-nodes"
        }
    ],
    "require": {
        "acme/wag-nodes": "^1.0"
    }
}
```

Either way, install it with `composer update acme/wag-nodes`. Only install packages you trust: a node package is PHP code that runs with the app's full access to its database, credentials, and secrets.

### Updating wag.run with packages installed

Installing a package adds it to your copy of `composer.lock`. Don't commit that change to a branch you mean to contribute. Before you pull a new version of wag.run, put the lock file back, then install your packages again:

```bash
git checkout composer.lock
```

```bash
git pull
```

```bash
composer update acme/wag-nodes
```

The last command also installs whatever the new version of wag.run changed. Running `composer install` instead stops with "Required package is not present in the lock file", because the lock file from Git doesn't know your package.

To remove a package, delete it from `composer.local.json` and run the same `composer update` command once more.

### Running your packages in production

The published images contain only the nodes that ship with wag.run. To run your own, build the image from this checkout once the package is installed, as in [Building the image yourself](self-hosting.md#building-the-image-yourself). The build installs what `composer.lock` lists and copies `packages/` into the image, so a package installed from that folder needs no access to a private repository during the build.

### Working on one of wag.run's dependencies

The same file lets you change a package wag.run depends on alongside the app, such as a fix to WireFlow. Clone it into `packages/`:

```bash
git clone https://github.com/getartisanflow/wireflow.git packages/wireflow
```

Then add the `path` repository to `composer.local.json`, with the version `composer.json` asks for. Composer would otherwise take the version from the clone's branch name, which doesn't satisfy a requirement such as `^0.2.4@alpha`:

```json
{
    "repositories": [
        {
            "type": "path",
            "url": "packages/*",
            "options": {
                "symlink": true,
                "versions": { "getartisanflow/wireflow": "0.2.4-alpha" }
            }
        }
    ]
}
```

```bash
composer update getartisanflow/wireflow
```

The package is already required, so `composer.local.json` needs no `require` entry. When you're done, delete `composer.local.json` and run that `composer update` command again to go back to the published version.
