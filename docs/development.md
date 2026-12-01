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

To work on a Composer package alongside the app, such as a fix to one of wag.run's dependencies, install it from a folder on your machine without touching the checkout's `composer.json`.

Two things make this work, and Git ignores both:

- **`packages/`** is where you clone the package.
- **`composer.local.json`**, in the project root, tells Composer to use it. The [Composer merge plugin](https://github.com/wikimedia/composer-merge-plugin), a development dependency, merges that file into `composer.json` each time Composer runs.

For example, to work on WireFlow, clone it into `packages/`:

```bash
git clone https://github.com/getartisanflow/wireflow.git packages/wireflow
```

Then create `composer.local.json` with a `path` repository and the version `composer.json` asks for. Composer would otherwise take the version from the clone's branch name, which doesn't satisfy a requirement such as `^0.2.4@alpha`:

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

Update the package so Composer symlinks your clone into `vendor/`:

```bash
composer update getartisanflow/wireflow
```

Changes you make in `packages/wireflow` now take effect straight away.

A package wag.run doesn't already depend on also needs a `require` entry in `composer.local.json`, such as `"acme/example": "@dev"`, and no `versions` option.

### Pulling changes while a local package is installed

Installing a local package changes your copy of `composer.lock`. Don't commit that change. Before you pull, put the lock file back, then install your package again:

```bash
git checkout composer.lock
```

```bash
git pull
```

```bash
composer update getartisanflow/wireflow
```

The last command also installs whatever the pull changed. Running `composer install` instead stops with "Required package is not present in the lock file" for a package that only `composer.local.json` requires.

### Going back to the published package

Delete `composer.local.json` and run the same `composer update` command again.
