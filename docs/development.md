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

## Developing a package locally

To work on a Composer package alongside the app, such as a package of your own nodes, install it from a folder on your machine without touching the checkout's `composer.json`.

Two things make this work, and Git ignores both:

- **`packages/`** is where the package lives.
- **`composer.local.json`**, in the project root, tells Composer to use it. The [Composer merge plugin](https://github.com/wikimedia/composer-merge-plugin), a development dependency, merges that file into `composer.json` each time Composer runs.

For example, to work on a package named `acme/wag-nodes`, clone it into `packages/`:

```bash
git clone https://github.com/acme/wag-nodes.git packages/acme-nodes
```

Then create `composer.local.json` with a `path` repository and the package itself:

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

Update the package so Composer symlinks your clone into `vendor/`:

```bash
composer update acme/wag-nodes
```

Changes you make in `packages/acme-nodes` now take effect straight away.

### Working on a package wag.run already requires

For a package that is already in `composer.json`, leave out the `require` entry and give the `path` repository the version `composer.json` asks for. Composer would otherwise take the version from the clone's branch name, which doesn't satisfy a requirement such as `^1.2`:

```json
"options": {
    "symlink": true,
    "versions": { "acme/example": "1.2.0" }
}
```

### Pulling changes while a local package is installed

Installing a local package changes your copy of `composer.lock`. Don't commit that change. Before you pull, put the lock file back, then install your package again:

```bash
git checkout composer.lock
```

```bash
git pull
```

```bash
composer update acme/wag-nodes
```

The last command also installs whatever the pull changed. Running `composer install` instead stops with "Required package is not present in the lock file".

### Removing a local package

Delete `composer.local.json` and run the same `composer update` command again.

## Custom nodes as Composer packages

Your own nodes don't have to live in `app/`. Put them in a Composer package and the checkout stays as it is in Git, so you can keep pulling new versions of wag.run. [Creating nodes](custom-nodes.md) covers how to write the node classes themselves; this section covers packaging and installing them.

A node package is written against the app's own classes, such as `App\Engine\Node`, so it is installed into a wag.run checkout and can't run on its own.

### Writing a package

Create the package in `packages/`, as in [Developing a package locally](#developing-a-package-locally):

```bash
mkdir -p packages/acme-nodes/src
```

Give it a `packages/acme-nodes/composer.json` with the type `wag-node-package`, which a self-hosted install checks for before it installs a package. It also names the package's service provider, so Laravel finds it without any change to `bootstrap/providers.php`:

```json
{
    "name": "acme/wag-nodes",
    "description": "Acme helpdesk nodes for wag.run.",
    "type": "wag-node-package",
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

The provider, `packages/acme-nodes/src/AcmeServiceProvider.php`, extends `App\Engine\NodePackage` and lists what the package adds. The app registers each under the package's name:

```php
<?php

namespace Acme\WagNodes;

use App\Engine\NodePackage;

class AcmeServiceProvider extends NodePackage
{
    public function name(): string
    {
        return 'acme/wag-nodes';
    }

    public function nodes(): array
    {
        return [CreateTicket::class, NewTicket::class];
    }

    public function credentialTypes(): array
    {
        return [new AcmeAccount];
    }
}
```

`name()` is the package's Composer name. Override `label()` and `description()` to say what the package is on the [Third-party nodes](administration.md#third-party-nodes) screen, where a package you install this way is marked **In development** and is always enabled. A provider that has its own `boot()` method must call `parent::boot()` in it.

The node and credential classes go beside the provider in `src/`, in the package's namespace. They are otherwise the classes shown in [Creating nodes](custom-nodes.md).

Then list the package in `composer.local.json` and install it:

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

```bash
composer update acme/wag-nodes
```

Reload the editor and the package's nodes are in the palette.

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

### Running a package on a self-hosted install

See [Node packages](node-packages.md) for what a published package needs and how one gets approved.


Publish the package to Packagist or a Git repository and tag a release. A self-hosted install then lists its name or its repository's address in `WAG_CUSTOM_NODES` and restarts: see [Installing node packages](self-hosting.md#installing-node-packages). Its `composer.json` should require only what it needs beyond wag.run itself, at versions that fit the ones wag.run ships.
