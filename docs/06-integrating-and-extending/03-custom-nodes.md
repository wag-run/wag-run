# Creating nodes

Every trigger and action in wag.run is a PHP class that extends `App\Engine\Node`. The nodes that ship with the app are written against the same class, so anything they can do, yours can do too. This page shows how to write an action, a trigger, and a credential type to go with them.

Custom nodes are PHP code that runs in the app. Write them as a package in a [development checkout](#setting-up-a-checkout). The published Docker image runs only the packages wag.run ships, so a package has to be approved to run on other installs. See [Publishing a node package](#publishing-a-node-package).

## Setting up a checkout

Nodes are written and tested in a checkout of wag.run on your own machine, which is also how you work on the app's own code. To run wag.run for a team, see [Self-hosting](../05-self-hosting/01-self-hosting.md) instead.

### Prerequisites

- **PHP 8.4 or newer**, with the `pdo_sqlite` extension.
- **[Composer](https://getcomposer.org)**
- **Node.js** and npm. The Docker image builds assets with Node 26.
- **Git**

On macOS, [Herd](https://herd.laravel.com) installs PHP, Composer, and Node for you.

### 1. Clone the repository

```bash
git clone https://github.com/wag-run/wag-run.git
cd wag-run
```

### 2. Install and set up the app

```bash
composer run setup
```

This installs the PHP and npm dependencies, creates `.env` from `.env.example`, generates an `APP_KEY` and the keys that sign API tokens, runs the migrations, and builds the front-end assets. Local development uses SQLite (`database/database.sqlite`) and the database queue and cache, so there's nothing else to start.

### 3. Install the AI agent skills and guidelines

```bash
php artisan boost:update
```

**Run this as part of every new setup.** wag.run uses [Laravel Boost](https://github.com/laravel/boost) to give AI coding agents its guidelines and skills. The setup is committed in `boost.json`, `AGENTS.md`, `.mcp.json` and `.ai/rules`, but the skills themselves are not: `boost:update` generates them into `.claude/skills` from the packages installed in `vendor/`, so they always match the versions you have. `.claude` is ignored by Git.

Run it again after `composer update`, or whenever you pull changes to `composer.json` or `boost.json`, so the skills and `AGENTS.md` stay current.

The `.ai/skills` folder is for overrides only. Boost treats anything in it as a project-specific skill and copies it over the generated one with the same name, so don't move or copy Boost's generated skills into it. Add a folder there only when you want to replace or add a skill on purpose.

### 4. Start the app

```bash
composer run dev
```

This runs `php artisan dev`, which starts the local web server and the other processes the app needs while you work. Open the address on the `server` line, <http://127.0.0.1:8000> by default, and register. The `vite` lines print other addresses, which serve only the front-end assets. The first account becomes the organization admin.

### Tests and checks

```bash
php artisan test --compact   # the test suite
vendor/bin/pint              # code style
composer run types:check     # static analysis (Larastan)
```

`composer test` runs all three. CI runs the same three on every pull request with `composer ci:check`, which runs the test suite in parallel.

## How a node fits in

A node class tells the app four things:

| The class declares | What the app uses it for |
|---|---|
| A **type**, such as `acme.create_ticket` | Saving the node in a workflow. It must be unique and must never change once workflows use it. |
| Its **inputs** | The fields in the editor's settings panel, and the values the node receives when it runs |
| Its **outputs** | What the data picker offers to later nodes |
| `execute()` | The work itself, which returns a result: complete, fail, wait, and so on |

You then register the class, and it appears in the palette.

## Where the code goes

Nodes of your own are best kept in a Composer package, which leaves the checkout unchanged so you can keep updating wag.run. [Custom nodes as Composer packages](#custom-nodes-as-composer-packages) shows how to set one up and install it. The classes on this page are the same there, in the package's namespace instead of `App\`.

The examples on this page put the code in the app itself, which is where a node [contributed to wag.run](#contributing-a-node-to-wagrun) goes. They follow the layout the built-in nodes use:

| What | Where |
|---|---|
| Node classes | `app/Engine/Nodes/<App>/`, such as `app/Engine/Nodes/Acme/CreateTicket.php` |
| Credential types | `app/Credentials/Types/` |
| Registration | A service provider of your own, such as `app/Providers/AcmeServiceProvider.php`, listed in `bootstrap/providers.php` |
| Tests | `tests/Feature/Nodes/` or `tests/Feature/Integrations/` |

Create the files with Artisan:

```bash
php artisan make:class Engine/Nodes/Acme/CreateTicket
```

```bash
php artisan make:provider AcmeServiceProvider
```

`make:provider` adds the provider to `bootstrap/providers.php` for you.

## An action

This action creates a ticket in a made-up helpdesk, using an **API token** credential from the workspace.

```php
<?php

namespace App\Engine\Nodes\Acme;

use App\Credentials\HttpAuthenticator;
use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\RetryPolicy;
use App\Enums\NodeKind;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class CreateTicket extends Node
{
    public static function type(): string
    {
        return 'acme.create_ticket';
    }

    public function label(): string
    {
        return 'Create ticket';
    }

    public function description(): string
    {
        return 'Opens a ticket in the Acme helpdesk.';
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return 'Acme';
    }

    public function icon(): string
    {
        return 'ticket';
    }

    public function inputs(): array
    {
        return [
            new Field('credential', 'Acme API token', Field::CREDENTIAL, required: true, credentialTypes: ['api_token']),
            new Field('subject', 'Subject', Field::TEXT, required: true, templated: true),
            new Field('body', 'Body', Field::TEXTAREA, templated: true),
            new Field('priority', 'Priority', Field::SELECT, default: 'normal', options: ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High']),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('id', 'Ticket ID', 'number'),
            new Output('url', 'URL', 'string'),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $credential = $context->credential($context->input('credential'));
        $type = $credential?->credentialType();

        if (! $credential || ! $type instanceof HttpAuthenticator) {
            return NodeResult::fail('Choose an API token for Acme.', retryable: false);
        }

        try {
            $response = $type->authenticate(Http::timeout(30)->acceptJson(), $credential->config)
                ->post('https://helpdesk.example.com/api/tickets', [
                    'subject' => (string) $context->input('subject'),
                    'body' => (string) $context->input('body', ''),
                    'priority' => $context->input('priority', 'normal'),
                ]);
        } catch (ConnectionException $e) {
            return NodeResult::fail("Could not reach Acme: {$e->getMessage()}");
        }

        if (! $response->successful()) {
            return NodeResult::fail(
                "Acme answered {$response->status()}.",
                retryable: RetryPolicy::isRetryableStatus($response->status()),
            );
        }

        return NodeResult::complete([
            'id' => $response->json('id'),
            'url' => $response->json('url'),
        ]);
    }
}
```

Notes on this example:

- **`templated: true`** lets people use `{{ }}` placeholders in the field. `$context->input('subject')` gives you the value with placeholders already filled in. A field that is one placeholder keeps the value's type, so it may be a number or a list, not text.
- **The output is an array keyed by your `Output` names.** A later node reads it as `{{ nodes.<id>.output.url }}`, and the data picker lists `id` and `url` because you declared them.
- **Failures are returned, not thrown.** `retryable: false` is for problems a retry won't fix, such as a missing credential or a 4xx answer. For an answer from another service, `RetryPolicy::isRetryableStatus()` says whether asking again may help: it is true for a server error, `408`, and `429`, as in the built-in nodes. Everything else follows the retry setting on the node. An exception you don't catch fails the step as retryable, with the exception's message.
- **The step's input is recorded.** Every declared input is saved on the step row for the run page.
- **Masking is automatic.** Your node's input, output, error, and the state it saves while it waits are masked like any built-in node's (see [Secrets in logs](../02-building-workflows/04-data-and-placeholders.md#secrets-in-logs)): known secrets, values under secret-sounding names, and values that look like secrets. Later steps, and your node's own `resume()`, still get the real values while the run is going. Give an output field that holds a secret a name that says so, such as `token` or `api_key`, and it's masked by name.

### Registering it

```php
<?php

namespace App\Providers;

use App\Engine\NodeRegistry;
use App\Engine\Nodes\Acme\CreateTicket;
use Illuminate\Support\ServiceProvider;

class AcmeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->make(NodeRegistry::class)->register(CreateTicket::class);
    }
}
```

Reload the editor and the node is in the palette under **Acme**.

## Fields

`new Field(name, label, type, ...)` describes one setting. The name is the key the value is saved under and the one you pass to `$context->input()`.

| Type | The editor shows | Your node receives |
|---|---|---|
| `Field::TEXT`, `Field::TEXTAREA` | A one-line or multi-line text box | Text, or any type when templated and the field is a single placeholder |
| `Field::NUMBER` | A number box | A number |
| `Field::BOOLEAN` | A switch | `true` or `false` |
| `Field::SELECT` | A list of the `options` you give, as value => label | The chosen value |
| `Field::JSON` | A JSON editor | The JSON as text, with placeholders filled in when templated. Decode it yourself with `json_decode()`. |
| `Field::KEY_VALUE` | Rows of name and value | An array of name => value |
| `Field::LIST` | Rows, each with the sub-fields you give in `fields` | A list of arrays, one per row |
| `Field::CREDENTIAL` | The workspace's credentials of the types in `credentialTypes` | The credential's ID. Load it with `$context->credential($id)`. |
| `Field::SECRET` | The workspace's secrets | The secret's key. Read the value with `$context->secret($key)`. |
| `Field::WORKFLOW` | The workspace's workflows | The workflow's ID |
| `Field::STORE_ENTRY` | The workspace's data store entries | The entry's name. Read its value with `$context->store($key)`. |
| `Field::VARIABLE` | The workflow's variables | The variable's name. Read its value with `$context->variable($name)`. |
| `Field::USER`, `Field::USERS` | A person, or several | A user ID, or a list of them |
| `Field::CRON`, `Field::TIMEZONE` | A cron expression put into words, and a time zone list | Text |
| `Field::SCHEMA` | Used by the LLM call's structured output | See `LlmCall` for how it is read |
| `Field::MCP_TOOL` | A tool on an MCP server, picked from the tools the server lists. The sibling fields `server_url` and `credential` name the server | The tool's name. See `McpToolCall` |
| `Field::AI_MODEL` | A model name, typed or picked from the models the AI provider key in the sibling field `credential` can use | The model's name. See `LlmCall` |

Other arguments:

| Argument | What it does |
|---|---|
| `required: true` | Publishing and test runs refuse the workflow while the field is empty |
| `default:` | The value a new node starts with |
| `description:` | Help text under the field |
| `templated: true` | Accepts `{{ }}` placeholders and shows the **Insert data** picker |
| `eachItemOf: 'items'` | For a field your node works out once for each item of the list in the sibling field `items`, as Filter's condition and Map's fields are. The value reaches your node as saved, for you to render per item with `$context->render($template, ['item' => $item, 'index' => $index])`. The picker offers **Current item**, and the preview uses the list's first item. |
| `visibleWhen: ['mode' => 'advanced']` | Shows and saves the field only while the sibling field `mode` has that value (or one of a list of values) |
| `jsonWhen: ['body_type' => 'json']` | Edits the field as JSON while a sibling field has that value |
| `optionsWhen: ['append' => ['entry.type' => ['string', 'array']]]` | For a select, offers that option only while the sibling field has one of those values. A `Field::STORE_ENTRY` field named `entry` adds `entry.type` and `entry.collection` (`yes` or `no`) to what `visibleWhen` and `optionsWhen` can test, and a `Field::VARIABLE` field named `variable` adds `variable.type`. |

To check settings beyond "required", override `configProblems(array $config): array` and return a list of messages. They are reported when someone publishes or tests the workflow.

## Outputs

`new Output(name, label, type)` describes one value your node returns. The type is one of `string`, `number`, `boolean`, `object`, `array`, `file`, or `any`. Give an object or an array `children` to let people pick its properties:

```php
new Output('customer', 'Customer', 'object', children: [
    new Output('name', 'Name', 'string'),
    new Output('email', 'Email', 'string'),
]),
```

`outputs()` receives the node's settings, so the list can depend on them. The LLM call node does this: its outputs are the structured fields configured on the node.

Outputs are a description for the editor. Nothing checks that `execute()` returns exactly those keys, so keep the two in step.

## What `execute()` can use

`NodeContext` gives a node everything it needs for one run:

| Call | Returns |
|---|---|
| `$context->input('name', $default)` | One input, with placeholders filled in |
| `$context->inputs()` | Every declared input |
| `$context->config('name')` | The setting exactly as saved, placeholders untouched |
| `$context->render($template, $extra)` | A template rendered against the run's data, with `$extra` added on top. Filter and Map use this to work out each item. |
| `$context->credential($id)` | The workspace credential with that ID, or null. Its `config` is the decrypted values. |
| `$context->secret($key)` | A workspace secret |
| `$context->variable($name)` | One of the workflow's variables, as it is in this run. Null when the workflow declares none by that name. |
| `$context->store($key)`, `$context->store($key, $itemKey)` | A data store entry's value as it is now, or one item of a collection. Null when there is none. |
| `$context->workspace()` | The workspace the run belongs to |
| `$context->triggerInput()` | What the trigger received |
| `$context->file($reference)`, `$context->files($value)` | Files an input points to |
| `$context->storeFile($contents, $name, $mime)` | Saves a file for this run and returns a reference to put in your output |
| `$context->storeFilePath($path, $name, $mime)` | The same for a file already on disk, such as a download |
| `$context->heartbeat()` | Tells the app a long step is still alive |
| `$context->step`, `$context->execution`, `$context->node` | The step row, the run, and the node as saved in the graph |

Node classes are built by Laravel's container, so a constructor can ask for services:

```php
public function __construct(protected OAuthConnections $connections) {}
```

### Calling addresses people type in

If the address your node calls comes from a setting, send the request with `Http::guarded()`, as the HTTP call and Chat message nodes do:

```php
$response = Http::guarded($context->workspace())->post($url, $payload);
```

It blocks private, loopback, and link-local addresses unless the workspace's allowlist permits them, and connects to the address it checked, so DNS can't send the request somewhere else. A blocked address throws a `RuntimeException` when the request is sent. A fixed public address, as in the example above, doesn't need it.

## What `execute()` can return

| Result | What happens |
|---|---|
| `NodeResult::complete($output)` | The step completes and the flow continues from the `main` output |
| `NodeResult::complete($output, 'approved')` | Continues from a named output. Pass a list of names to run several branches at once. |
| `NodeResult::fail($message, retryable: false, output: $output)` | The attempt fails. Retryable failures are retried by the node's retry setting; after that the flow follows the node's **on error** connection, or the run fails. |
| `NodeResult::waitUntil($time, $state)` | Parks the step with no worker held, and resumes it at `$time` |
| `NodeResult::waitForResponse($timeout, $state)` | Parks the step until something answers it, or until the timeout |
| `NodeResult::iterate($items)` | Runs the part of the flow on the `item` output once per item, then continues from `done`. The step's output is `results`, with every node of each iteration, `count`, and `last`, as for a [For loop](../02-building-workflows/03-actions.md#for-loop). |
| `NodeResult::repeat()` | Runs the part of the flow on the `iteration` output once, then calls the node's `resume()` so it can decide whether to run it again. See [Repeating](#repeating). |
| `NodeResult::runChild($workflow, $input)` | Starts another workflow and waits for it |
| `NodeResult::updateVariable($name, $operation, $operand)` | Changes one of the workflow's variables and completes the step. The engine applies the change, so parallel branches can't lose each other's, and the step's output is the value before and after. `$operation` is an `App\Enums\ValueOperation`. |
| `NodeResult::terminate($status, $output)` | Ends the whole run with that status |

### More than one output

A node with several outputs lists them in `ports()` and names the one to take when it completes:

```php
public function ports(array $config = []): array
{
    return ['found', 'missing'];
}

public function execute(NodeContext $context): NodeResult
{
    // ...
    return NodeResult::complete(['customer' => $customer], $customer ? 'found' : 'missing');
}
```

Override `portLabel()` to give an output a friendlier label in the editor. Every action also has an **on error** output unless `hasErrorPort()` returns false.

### Waiting

A node that waits returns `waitUntil()` or `waitForResponse()` with any `$state` it will need later, and the step is parked. When it resumes, the app calls `resume()` instead of `execute()`, and `$context->state()` returns what you saved:

```php
public function resume(NodeContext $context, Resumption $resumption): NodeResult
{
    if ($resumption->reason === ResumeReason::TimerElapsed) {
        return NodeResult::fail('Nobody answered in time.', retryable: false);
    }

    return NodeResult::complete($resumption->payload);
}
```

The default `resume()` completes the step when a timer passes or an answer arrives, so a simple timer needs no override. To answer a step that is waiting for a response, call `app(App\Engine\Engine::class)->respond($step, $payload)` from wherever the answer arrives, such as a controller. The Approval and Task nodes work this way.

### Repeating

A node that repeats part of the flow without knowing how often, as the [While loop](../02-building-workflows/03-actions.md#while-loop) does, returns `NodeResult::repeat()` from `execute()` and declares `repeats()` as true. The steps connected to its `iteration` output run once. When they have all finished, the app calls `resume()` with `ResumeReason::IterationFinished`, and the node returns `repeat()` for another iteration or `complete()` to stop:

```php
public function repeats(): bool
{
    return true;
}

public function resume(NodeContext $context, Resumption $resumption): NodeResult
{
    if ($resumption->reason !== ResumeReason::IterationFinished) {
        return parent::resume($context, $resumption);
    }

    $iterations = $context->state()['index'] + 1;

    if ($iterations < 50 && $context->input('keep_going')) {
        return NodeResult::repeat();
    }

    return NodeResult::complete(['count' => $iterations], 'done');
}
```

In that call, placeholders in the node's inputs see the run's data as a node inside the iteration that just finished would, so a placeholder such as `{{ nodes.fetch.output.done }}` refers to that iteration. `$context->state()['index']` is the position of the iteration that just finished, from 0.

Complete with the number of iterations as `count`, and the app adds `results` and `last` to the step's output, as for a While loop. Always limit the iterations yourself: nothing else stops a node that keeps returning `repeat()`. The default `resume()` stops after one iteration.

### Other things to override

| Method | Default | Override to |
|---|---|---|
| `defaultRetryPolicy()` | No retries | Retry by default: `new RetryPolicy(maxRetries: 3, backoffSeconds: 30)`. People can still change it on the node. |
| `timeout()` | 300 seconds | Allow a longer attempt before the app treats the worker as dead. Call `$context->heartbeat()` during long work. |
| `paletteGroup()` | The node's category | Nest the node in the palette, such as `['Triggers', 'Acme']` for a trigger on Acme's events |
| `joinsBranches()` | `false` | Wait for every incoming branch before running, as Merge does |
| `labelFor(array $config)` | `label()` | Change the node's label with its settings, as a While loop that checks after each iteration is labelled "Do while loop". A node still called by its label is renamed with it. |
| `fieldHelp(Field $field, array $config)` | The field's description | Change the help text under a field with the node's other settings |

## A trigger

A trigger is a node whose `kind()` is `NodeKind::Trigger`. Its `execute()` almost always passes on what started the run:

```php
public function execute(NodeContext $context): NodeResult
{
    return NodeResult::complete($context->triggerInput());
}
```

Its outputs describe that data, which later nodes read as `{{ trigger.<name> }}`.

A trigger that needs input from whoever starts the run, as the manual trigger does with its fields, can override `missingInputs(array $config, array $input): array` and return the labels of what is missing. A run started without them fails before its first step.

What makes a trigger fire is separate from the node contract. A trigger on **another app's events** implements `App\Engine\EventTrigger`, and the app does the rest: when the workflow is published it starts polling or registers a webhook, and each event starts a run. A trigger that doesn't implement it can only be started by hand or from the API.

### Polling

This trigger starts a run for each new ticket in the same made-up helpdesk.

```php
<?php

namespace App\Engine\Nodes\Acme;

use App\Credentials\HttpAuthenticator;
use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\EventTrigger;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Models\Workspace;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class NewTicket extends Node implements EventTrigger
{
    public static function type(): string
    {
        return 'acme.new_ticket';
    }

    public function label(): string
    {
        return 'New ticket';
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function paletteGroup(): array
    {
        return [__('common.triggers'), 'Acme'];
    }

    public function inputs(): array
    {
        return [
            new Field('credential', 'Acme API token', Field::CREDENTIAL, required: true, credentialTypes: ['api_token']),
            new Field('poll_minutes', 'Check every (minutes)', Field::NUMBER, default: 5),
        ];
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('id', 'Ticket ID', 'number'),
            new Output('subject', 'Subject', 'string'),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::complete($context->triggerInput());
    }

    public function listensBy(array $config): string
    {
        return EventTrigger::POLL;
    }

    public function pollEvery(array $config): int
    {
        return max(1, (int) ($config['poll_minutes'] ?? 5));
    }

    public function poll(array $config, Workspace $workspace, ?array $state): array
    {
        $credential = $workspace->credentials()->whereKey($config['credential'] ?? null)->first();
        $type = $credential?->credentialType();

        if (! $credential || ! $type instanceof HttpAuthenticator) {
            throw new RuntimeException('Choose an API token for Acme.');
        }

        $response = $type->authenticate(Http::timeout(30)->acceptJson(), $credential->config)
            ->get('https://helpdesk.example.com/api/tickets', ['sort' => 'newest']);

        if (! $response->successful()) {
            throw new RuntimeException("Acme answered {$response->status()}.");
        }

        $tickets = (array) $response->json('tickets');
        $newestId = (int) ($tickets[0]['id'] ?? 0);

        // The first poll after publishing only records where things stand.
        if ($state === null) {
            return ['events' => [], 'state' => ['last_id' => $newestId]];
        }

        $new = array_filter($tickets, fn (array $ticket) => $ticket['id'] > $state['last_id']);

        return [
            'events' => array_map(
                fn (array $ticket) => ['id' => $ticket['id'], 'subject' => $ticket['subject']],
                array_reverse(array_values($new)),
            ),
            'state' => ['last_id' => max($newestId, $state['last_id'])],
        ];
    }

    public function subscribe(array $config, Workspace $workspace, string $url, string $secret): array
    {
        throw new RuntimeException('This trigger polls.');
    }

    public function unsubscribe(array $config, Workspace $workspace, array $subscription): void {}

    public function receive(array $config, Request $request, string $secret): ?array
    {
        return null;
    }
}
```

How polling works:

- **`poll()` receives the trigger's settings, the workspace, and whatever `state` the last poll returned.** There is no `NodeContext` here: no run exists yet.
- **`state` is yours.** Return whatever you need to tell new from old next time: a last ID, a timestamp, a list of IDs seen. It is `null` on the first poll after publishing.
- **The first poll should start nothing.** Record what already exists and return no events, or publishing a workflow would start a run for every old item.
- **Each event is one run's trigger input**, oldest first. Its keys should match the trigger's outputs.
- **Throw to report a problem.** The message is saved on the trigger and the next poll tries again.
- **Polls are checked once a minute**, so `pollEvery()` can't go lower than one minute.

Register it the same way as an action.

### Webhooks

To be told about events instead of asking, return `EventTrigger::WEBHOOK` from `listensBy()` and fill in the other three methods:

| Method | When it is called | What it does |
|---|---|---|
| `subscribe($config, $workspace, $url, $secret)` | When the workflow is published, or the trigger's settings change | Registers a webhook with the other app that sends events to `$url`, signed with `$secret`. Returns whatever `unsubscribe()` will need, such as the webhook's ID. |
| `unsubscribe($config, $workspace, $subscription)` | When the trigger changes or the workflow is unpublished | Removes that webhook |
| `receive($config, $request, $secret)` | For each request to the trigger's address | Returns a list of events (each one starts a run), an empty list to ignore the request, or `null` when the signature is wrong |

```php
public function receive(array $config, Request $request, string $secret): ?array
{
    $expected = hash_hmac('sha256', $request->getContent(), $secret);

    if (! hash_equals($expected, (string) $request->header('X-Acme-Signature', ''))) {
        return null;
    }

    if ($request->json('event') !== 'ticket.created') {
        return [];
    }

    return [['id' => $request->json('ticket.id'), 'subject' => $request->json('ticket.subject')]];
}
```

Always verify the signature with `hash_equals()`. The address is public, and anyone who learns it can otherwise start runs.

To offer both, add a setting that picks one and return it from `listensBy()`. The GitHub triggers do this: `GitHubTrigger` in [wag-run/managed-nodes](https://github.com/wag-run/managed-nodes) is the fullest example, with polling that sends ETags and remembers the items it has seen.

One limit: `subscribe()` is called once per trigger with that trigger's own address. An app that sends every event to one address for the whole install (Slack's Events API, for example) does not fit this contract yet.

## A credential type

If the built-in **API token**, **HTTP Basic**, or **OAuth 2.0** types don't fit, add your own. A credential type declares its fields, and the app handles the form, encryption, masking, and the audit log.

```php
<?php

namespace App\Credentials\Types;

use App\Credentials\CredentialField;
use App\Credentials\CredentialType;
use App\Credentials\HttpAuthenticator;
use Illuminate\Http\Client\PendingRequest;

class AcmeAccount extends CredentialType implements HttpAuthenticator
{
    public function key(): string
    {
        return 'acme_account';
    }

    public function label(): string
    {
        return 'Acme account';
    }

    public function description(): string
    {
        return 'A subdomain and API key for the Acme helpdesk.';
    }

    public function fields(): array
    {
        return [
            CredentialField::text('subdomain', 'Subdomain', help: 'The part before .acme.example'),
            CredentialField::secret('api_key', 'API key'),
        ];
    }

    public function authenticate(PendingRequest $request, array $config): PendingRequest
    {
        return $request->withHeaders(['X-Acme-Key' => (string) ($config['api_key'] ?? '')]);
    }
}
```

Register it in the same provider:

```php
$this->app->make(CredentialTypeRegistry::class)->register(new AcmeAccount);
```

- **`key()`** is saved on each credential, so treat it like a node type: unique, and never changed.
- **`CredentialField::secret()`** fields are masked in the UI and in run logs.
- **`HttpAuthenticator`** is optional. Implementing it lets the HTTP call node use the credential too.
- **`MailSender`** is optional too. Implementing it lists the credential under **Send through** on the Send email node, which then sends through the Symfony Mailer transport that `mailTransport()` returns, from the address `mailFrom()` returns. Throw a `RuntimeException` for a failure that retrying won't fix, such as an account without permission to send. `GoogleOAuth` in [wag-run/managed-nodes](https://github.com/wag-run/managed-nodes) sends with Gmail this way.
- **On a node**, accept it with `credentialTypes: ['acme_account']`.
- **For OAuth**, extend `App\Credentials\OAuthCredentialType` instead. It handles the authorization code flow with PKCE and refreshes tokens before use. `GoogleOAuth` in [wag-run/managed-nodes](https://github.com/wag-run/managed-nodes) is a short example.

## Text and translations

The examples use plain English text to stay short. The app's own nodes take every label from `lang/en/nodes.php` with `__('nodes.acme.create_ticket')`, and credential types from `lang/en/credentials.php`. Do the same for anything you contribute to wag.run.

## Testing a node

The `Tests\Concerns\RunsWorkflows` trait builds a workflow from a short description, runs it, and lets you read each step. Runs go through the real engine, with the queue running inline.

```php
<?php

namespace Tests\Feature\Nodes;

use App\Enums\ExecutionStatus;
use App\Models\Credential;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RunsWorkflows;
use Tests\TestCase;

class AcmeCreateTicketTest extends TestCase
{
    use RefreshDatabase, RunsWorkflows;

    public function test_it_creates_a_ticket_with_the_rendered_subject(): void
    {
        Http::fake(['helpdesk.example.com/*' => Http::response(['id' => 42, 'url' => 'https://helpdesk.example.com/tickets/42'])]);

        $workspace = Workspace::factory()->create();
        $credential = Credential::factory()->for($workspace)->create([
            'type' => 'api_token',
            'config' => ['header' => 'Authorization', 'prefix' => 'Bearer', 'token' => 'secret-token'],
        ]);

        $workflow = $this->publishedWorkflow($this->graph(
            ['start' => 'core.manual_trigger', 'ticket' => ['acme.create_ticket', [
                'credential' => $credential->id,
                'subject' => 'Refund for {{ trigger.values.customer }}',
            ]]],
            ['start->ticket'],
        ), $workspace);

        $execution = $this->runWorkflow($workflow, ['values' => ['customer' => 'Ada']]);

        $this->assertSame(ExecutionStatus::Complete, $execution->status);
        $this->assertSame(42, $this->stepFor($execution, 'ticket')->output['id']);
        Http::assertSent(fn ($request) => $request['subject'] === 'Refund for Ada' && $request->hasHeader('Authorization', 'Bearer secret-token'));
    }
}
```

`graph()` takes nodes as `id => type` or `id => [type, settings]`, and connections as `'a->b'` or `'a:port->b'` for a named output.

Worth testing for every node: the successful path, a failure the node should not retry, and anything it does with credentials. For a polling trigger, call `poll()` directly: once with `null` state to check it starts nothing, then again with the returned state and a newer item.

Run the test with:

```bash
php artisan test --compact --filter=AcmeCreateTicketTest
```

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

#### Working on a package wag.run already requires

For a package that is already in `composer.json`, leave out the `require` entry and give the `path` repository the version `composer.json` asks for. Composer would otherwise take the version from the clone's branch name, which doesn't satisfy a requirement such as `^1.2`:

```json
"options": {
    "symlink": true,
    "versions": { "acme/example": "1.2.0" }
}
```

#### Pulling changes while a local package is installed

wag.run doesn't keep a `composer.lock` in Git, so pulling changes never conflicts with your local package. After you pull, update everything so you get what the pull changed and keep your package installed:

```bash
composer update
```

#### Removing a local package

Delete `composer.local.json` and run the same `composer update` command again.

## Custom nodes as Composer packages

Your own nodes don't have to live in `app/`. Put them in a Composer package and the checkout stays as it is in Git, so you can keep pulling new versions of wag.run.

A node package is written against the app's own classes, such as `App\Engine\Node`, so it is installed into a wag.run checkout and can't run on its own.

#### Writing a package

Create the package in `packages/`, as in [Developing a package locally](#developing-a-package-locally):

```bash
mkdir -p packages/acme-nodes/src
```

Give it a `packages/acme-nodes/composer.json` with the type `wag-node-package`. It also names the package's service provider, so Laravel finds it without any change to `bootstrap/providers.php`:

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

`name()` is the package's Composer name. Override `label()` and `description()` to name and describe the package. Its nodes are on for every organization as soon as it's installed. A provider that has its own `boot()` method must call `parent::boot()` in it.

The node and credential classes go beside the provider in `src/`, in the package's namespace. They are otherwise the classes shown above.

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

#### Testing a package

Keep the package's tests in `packages/acme-nodes/tests`. They can extend `Tests\TestCase` and use `Tests\Concerns\RunsWorkflows`, as in [Testing a node](#testing-a-node). Run them from the project root by path:

```bash
php artisan test --compact packages/acme-nodes/tests
```

#### Installing a package someone else wrote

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

#### Running a package on a self-hosted install

The published Docker image can't install packages of its own: it runs the ones wag.run ships. To run your package there, get it approved, as [Publishing a node package](#publishing-a-node-package) describes.

## Publishing a node package

A node package is a Composer package that adds nodes, triggers, and credential types to wag.run. This section is for people who publish one, and for maintainers deciding whether wag.run should approve one. The Investbrain nodes, in [investbrainapp/investbrain-wag-nodes](https://github.com/investbrainapp/investbrain-wag-nodes), are a complete package to copy from.

### How a package reaches an install

| Route | How |
|---|---|
| Approved | wag.run's own `composer.json` requires it, so it ships in every image |
| Installed in a checkout | Required in `composer.local.json` from Packagist or a Git repository |
| In development | Installed from a folder through `composer.local.json` |

Whichever way a package arrives, its nodes and credential types are on for every organization.

The hosted version of wag.run offers only approved packages.

### What every package needs

- **The package type.** `"type": "wag-node-package"` in its `composer.json`.
- **A service provider that extends `App\Engine\NodePackage`**, named under `extra.laravel.providers`. Its `name()` is the package's Composer name, and its `label()` and `description()` name and describe it.
- **Its own language strings**, loaded in the provider's `boot()` under a namespace of its own, such as `__('acme::nodes.create_ticket')`, before `parent::boot()`.
- **Tests** in its `tests` folder. They run inside a wag.run checkout, against wag.run's own `Tests\TestCase`.

- **A README** that says what the nodes do and lists what each outputs. wag.run's own docs don't describe a package's nodes.
- **Nothing in `require` that wag.run already ships at a different version.** The package is installed beside the app and can't bring its own copy of Laravel or any other package the app uses.

### Versions

- **Tag releases** with semantic versions, such as `v1.2.0`.
- **Never rename a node type or a credential key** once a release is out. Workflows save them, so a renamed one stops publishing and its steps fail. The same goes for field, output, and port names: see [Changing a node later](#changing-a-node-later).
- **Breaking changes need a new major version** (a new minor version before 1.0), so installs that pinned the old one keep working.

### Getting a package approved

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
3. Mention it in the [Custom nodes](../04-administration/02-administration.md#custom-nodes) docs, linking to its README.

Updating an approved package is the same pull request with the new version, after the same checks on what changed.

## Contributing a node to wag.run

A node for another app's service, such as a helpdesk or a CRM, belongs in its own package: see [Publishing a node package](#publishing-a-node-package). A node meant for everyone that isn't tied to one service goes in with the built-in ones:

1. Add the class under `app/Engine/Nodes/` and list it in `WorkflowServiceProvider::BUILT_IN_NODES`. Credential types are registered in `AppServiceProvider`.
2. Put every label in `lang/en/nodes.php` or `lang/en/credentials.php`.
3. Add tests.
4. Describe it in [Actions](../02-building-workflows/03-actions.md) or [Triggers](../02-building-workflows/02-triggers.md), and credential types in [Workspaces](../04-administration/01-workspaces.md).

## Changing a node later

Workflows save a node's type and its settings by field name, and runs in progress keep using the version they started on. So:

- **Never rename a type or a credential key.** Workflows that use it would no longer publish, and steps would fail.
- **Renaming or removing a field** loses that setting in existing workflows. Add a new field and keep reading the old name instead.
- **Renaming or removing an output or a port** breaks placeholders and connections that use it.
- **Adding** fields (with a default), outputs, and ports is safe.
