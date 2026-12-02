# Node packages

A node package is a Composer package that adds nodes, triggers, and credential types to wag.run. This page is for people who write one, and for maintainers deciding whether wag.run should approve one.

[Creating nodes](custom-nodes.md) covers writing the node classes. [Custom nodes as Composer packages](development.md#custom-nodes-as-composer-packages) covers setting up a package in a checkout. The Investbrain nodes, in [investbrainapp/investbrain-wag-nodes](https://github.com/investbrainapp/investbrain-wag-nodes), are a complete package to copy from.

## How a package reaches an install

| Route | How | On the [Third-party nodes](administration.md#third-party-nodes) screen |
|---|---|---|
| Approved | wag.run's own `composer.json` requires it, so it ships in every image | Disabled until an admin enables it |
| Installed by a self-hoster | Listed in [`WAG_CUSTOM_NODES`](self-hosting.md#installing-node-packages) | **Manually installed**, always enabled |
| In development | Installed from a folder through `composer.local.json` | **In development** |

The hosted version of wag.run offers only approved packages.

## What every package needs

- **The package type.** `"type": "wag-node-package"` in its `composer.json`. `WAG_CUSTOM_NODES` refuses a package without it.
- **A service provider that extends `App\Engine\NodePackage`**, named under `extra.laravel.providers`. Its `name()` is the package's Composer name, and its `label()` and `description()` are what the Third-party nodes screen shows.
- **Its own language strings**, loaded in the provider's `boot()` under a namespace of its own, such as `__('acme::nodes.create_ticket')`, before `parent::boot()`.
- **Tests** in its `tests` folder. They run inside a wag.run checkout, against wag.run's own `Tests\TestCase`. An approved package is disabled until enabled, so a test enables it first:

  ```php
  $this->workspace->organization->update(['enabled_node_packages' => ['acme/wag-nodes']]);
  ```

- **A README** that says what the nodes do and lists what each outputs. wag.run's own docs don't describe a package's nodes.
- **Nothing in `require` that wag.run already ships at a different version.** The package is installed beside the app and can't bring its own copy of Laravel or any other package the app uses.

## Versions

- **Tag releases** with semantic versions, such as `v1.2.0`. `WAG_CUSTOM_NODES` takes the newest release unless the entry names a version.
- **Never rename a node type or a credential key** once a release is out. Workflows save them, so a renamed one stops publishing and its steps fail. The same goes for field, output, and port names: see [Changing a node later](custom-nodes.md#changing-a-node-later).
- **Breaking changes need a new major version** (a new minor version before 1.0), so installs that pinned the old one keep working.

## Getting a package approved

Approval is for packages wag.run's maintainers write or adopt. Open an issue first: say what the package connects to and who maintains it.

A maintainer approving a package checks:

- [ ] It meets everything under [What every package needs](#what-every-package-needs).
- [ ] It calls only the services it says it does. An address that comes from a setting is checked with `App\Support\NetworkGuard`, or sent with `Http::guarded($workspace)`.
- [ ] It works only through the node contract: no routes, migrations, console commands, event listeners, or writes outside what `NodeContext` offers.
- [ ] Failures are returned as `NodeResult::fail()` with a message a person can act on, not thrown.
- [ ] Secrets reach it only through credential types or workspace secrets, and outputs that hold one are named so masking catches them.
- [ ] Its tests pass in a checkout of the wag.run version that will ship it.
- [ ] Its dependencies are ones wag.run is willing to ship to every install.

Then the approval is one pull request to wag.run:

1. Require the package in `composer.json` at an exact version, such as `"acme/wag-nodes": "1.2.0"`. wag.run keeps no lock file, so each image build takes the newest version a constraint allows; an exact version means each new release is reviewed before it ships.
2. Run its tests in that checkout.
3. Mention it in the [Third-party nodes](administration.md#third-party-nodes) docs, linking to its README.

Updating an approved package is the same pull request with the new version, after the same checks on what changed.
