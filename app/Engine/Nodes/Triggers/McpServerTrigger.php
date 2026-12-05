<?php

namespace App\Engine\Nodes\Triggers;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Models\Organization;

/**
 * Publishes the workflow as an MCP server that AI assistants and other MCP
 * clients connect to. The server offers what the trigger lists:
 *
 * - Tools. Each has its own output, and a call starts a run down it with
 *   the call's arguments.
 * - Resources. One answered by the workflow has its own output, and reading
 *   it starts a run down it; one with fixed text is answered as is.
 * - Prompts: messages a person picks in their client, such as a slash
 *   command, with the arguments they type filled in. No run starts.
 * - Skills: instructions an assistant loads when it needs them, as is.
 *
 * The caller gets back what a Respond to MCP call node sends, or else what
 * the run's path ends with (McpToolResponses). The requests are handled by
 * McpServerController, and the server is built by WorkflowMcpServer.
 *
 * A workflow has at most one of these, so it is one server at one address.
 */
class McpServerTrigger extends Node
{
    public const MEMBERS = 'members';

    public const TOKEN = 'token';

    public const ANYONE = 'anyone';

    /**
     * What "Who can connect" holds, before a sign-in provider's id, for a
     * server only members who sign in with that provider may call. Steps
     * that act as the caller need it, so their sign-in can be swapped for
     * tokens through the provider's delegated access.
     */
    public const SIGN_IN_PREFIX = 'oidc:';

    public const MAX_TOOLS = 30;

    public const MAX_RESOURCES = 30;

    public const MAX_PROMPTS = 20;

    public const MAX_SKILLS = 20;

    /**
     * What a tool may be called.
     */
    protected const NAME_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/';

    /**
     * What an argument may be called: a name a placeholder can read, such
     * as trigger.arguments.order_id, so no dots or dashes.
     */
    protected const ARGUMENT_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,63}$/';

    /**
     * What a server or skill may be called: lowercase words joined by dashes.
     */
    protected const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public static function type(): string
    {
        return 'core.mcp_server_trigger';
    }

    /**
     * The sign-in provider a server's callers must sign in with, by id, or
     * null when "Who can connect" names none.
     *
     * @param  array<string, mixed>  $config
     */
    public static function signInProvider(array $config): ?string
    {
        $access = $config['access'] ?? null;

        return is_string($access) && str_starts_with($access, self::SIGN_IN_PREFIX) ? substr($access, strlen(self::SIGN_IN_PREFIX)) : null;
    }

    /**
     * Whether a server with these settings has callers who are people, so
     * a run they start can act as them.
     *
     * @param  array<string, mixed>  $config
     */
    public static function callersArePeople(array $config): bool
    {
        return ! in_array($config['access'] ?? self::MEMBERS, [self::TOKEN, self::ANYONE], true);
    }

    /**
     * A "Members who sign in with <provider>" choice for each of the
     * organization's turned-on sign-in providers that has delegated access.
     *
     * @return array<string, string>
     */
    protected static function signInChoices(): array
    {
        return Organization::current()?->oidcProviders()
            ->where('enabled', true)
            ->whereHas('delegatedAccesses')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn ($provider) => [self::SIGN_IN_PREFIX.$provider->id => __('nodes.mcp_server.members_who_sign_in_with', ['provider' => $provider->name])])
            ->all() ?? [];
    }

    public function label(): string
    {
        return __('nodes.mcp_server.label');
    }

    public function description(): string
    {
        return __('nodes.mcp_server.description');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function icon(): string
    {
        return 'server-stack';
    }

    public function inputs(): array
    {
        return [
            new Field('server_name', __('nodes.mcp_server.server_name'), Field::TEXT, required: true, description: __('nodes.mcp_server.server_name_help')),
            new Field('instructions', __('nodes.mcp_server.instructions'), Field::TEXTAREA, description: __('nodes.mcp_server.instructions_help')),
            new Field('access', __('nodes.mcp_server.who_can_connect'), Field::SELECT, required: true, default: self::MEMBERS, options: [
                self::MEMBERS => __('nodes.mcp_server.members_of_this_workspace'),
                ...self::signInChoices(),
                self::TOKEN => __('nodes.mcp_server.anyone_with_the_token'),
                self::ANYONE => __('nodes.mcp_server.anyone_with_the_address'),
            ], description: __('nodes.mcp_server.who_can_connect_help')),
            new Field('secret', __('nodes.mcp_server.token'), Field::SECRET, required: true, description: __('nodes.mcp_server.token_help'), visibleWhen: ['access' => self::TOKEN]),
            new Field('tools', __('nodes.mcp_server.tools'), Field::LIST, description: __('nodes.mcp_server.tools_help'), foldRows: true, addLabel: __('nodes.mcp_server.add_tool'), fields: [
                new Field('name', __('common.name'), Field::TEXT, required: true),
                new Field('description', __('common.description'), Field::TEXTAREA, description: __('nodes.mcp_server.tool_description_help')),
                new Field('effect', __('nodes.mcp_server.what_it_does'), Field::SELECT, default: 'read', options: [
                    'read' => __('nodes.mcp_server.only_reads_data'),
                    'write' => __('nodes.mcp_server.changes_data'),
                    'destructive' => __('nodes.mcp_server.deletes_or_overwrites_data'),
                ]),
                new Field('arguments', __('nodes.mcp_server.arguments'), Field::LIST, addLabel: __('nodes.mcp_server.add_argument'), fields: [
                    new Field('name', __('common.name'), Field::TEXT, required: true),
                    new Field('type', __('common.type'), Field::SELECT, default: 'string', options: self::argumentTypes()),
                    new Field('description', __('common.description'), Field::TEXT),
                    new Field('required', __('common.required'), Field::BOOLEAN, default: false),
                ]),
            ]),
            new Field('resources', __('nodes.mcp_server.resources'), Field::LIST, description: __('nodes.mcp_server.resources_help'), foldRows: true, addLabel: __('nodes.mcp_server.add_resource'), fields: [
                new Field('name', __('common.name'), Field::TEXT, required: true),
                new Field('uri', __('nodes.mcp_server.uri'), Field::TEXT, required: true),
                new Field('description', __('common.description'), Field::TEXT),
                new Field('mime_type', __('nodes.mcp_server.content_type'), Field::TEXT, default: 'text/plain'),
                new Field('source', __('nodes.mcp_server.answered_by'), Field::SELECT, default: 'workflow', options: [
                    'workflow' => __('nodes.mcp_server.the_workflow'),
                    'text' => __('nodes.mcp_server.fixed_text'),
                ]),
                new Field('text', __('nodes.mcp_server.text'), Field::TEXTAREA, visibleWhen: ['source' => 'text']),
            ]),
            new Field('prompts', __('nodes.mcp_server.prompts'), Field::LIST, description: __('nodes.mcp_server.prompts_help'), foldRows: true, addLabel: __('nodes.mcp_server.add_prompt'), fields: [
                new Field('name', __('common.name'), Field::TEXT, required: true),
                new Field('description', __('common.description'), Field::TEXT),
                new Field('arguments', __('nodes.mcp_server.arguments'), Field::LIST, addLabel: __('nodes.mcp_server.add_argument'), fields: [
                    new Field('name', __('common.name'), Field::TEXT, required: true),
                    new Field('description', __('common.description'), Field::TEXT),
                    new Field('required', __('common.required'), Field::BOOLEAN, default: false),
                ]),
                new Field('message', __('nodes.mcp_server.message'), Field::TEXTAREA, required: true, description: __('nodes.mcp_server.message_help')),
            ]),
            new Field('skills', __('nodes.mcp_server.skills'), Field::LIST, description: __('nodes.mcp_server.skills_help'), foldRows: true, addLabel: __('nodes.mcp_server.add_skill'), fields: [
                new Field('name', __('common.name'), Field::TEXT, required: true),
                new Field('description', __('common.description'), Field::TEXT, required: true),
                new Field('instructions', __('common.instructions'), Field::TEXTAREA, required: true),
            ]),
        ];
    }

    public function outputs(array $config = []): array
    {
        $arguments = [];

        foreach (self::tools($config) as $tool) {
            foreach ($tool['arguments'] as $argument) {
                $arguments[$argument['name']] ??= new Output($argument['name'], $argument['description'] ?: $argument['name'], match ($argument['type']) {
                    'number', 'integer' => 'number',
                    'boolean' => 'boolean',
                    'array' => 'array',
                    'object' => 'object',
                    default => 'string',
                });
            }
        }

        foreach (self::resources($config) as $resource) {
            foreach (self::uriVariables($resource['uri']) as $variable) {
                $arguments[$variable] ??= new Output($variable, $variable, 'string');
            }
        }

        return [
            new Output('kind', __('nodes.mcp_server.kind'), 'string', __('nodes.mcp_server.kind_help')),
            new Output('name', __('common.name'), 'string', __('nodes.mcp_server.name_help')),
            new Output('arguments', __('nodes.mcp_server.arguments'), 'object', __('nodes.mcp_server.arguments_help'), children: array_values($arguments)),
            new Output('uri', __('nodes.mcp_server.uri'), 'string', __('nodes.mcp_server.uri_help')),
            new Output('caller', __('nodes.mcp_server.caller'), 'object', __('nodes.mcp_server.caller_help'), children: [
                new Output('user_id', __('nodes.mcp_server.caller_user_id'), 'string'),
                new Output('name', __('common.name'), 'string'),
                new Output('email', __('common.email'), 'string'),
            ]),
        ];
    }

    /**
     * A tool folds to what it does and how many arguments it takes, a
     * resource to its address and what answers it, a prompt to its
     * description and how many arguments it takes, and a skill to its
     * description.
     */
    public function rowSummary(string $field, array $row): string
    {
        if ($field === 'tools') {
            $tool = self::tools(['tools' => [$row]])[1];
            $effect = match ($tool['effect']) {
                'write' => __('nodes.mcp_server.changes_data'),
                'destructive' => __('nodes.mcp_server.deletes_or_overwrites_data'),
                default => __('nodes.mcp_server.only_reads_data'),
            };

            return $effect.' · '.trans_choice('nodes.mcp_server.n_arguments', count($tool['arguments']));
        }

        if ($field === 'resources') {
            $resource = self::resources(['resources' => [$row]])[1];
            $answeredBy = $resource['source'] === 'text' ? __('nodes.mcp_server.fixed_text') : __('nodes.mcp_server.the_workflow');

            return $resource['uri'] === '' ? $answeredBy : $resource['uri'].' · '.$answeredBy;
        }

        if ($field === 'prompts') {
            $prompt = self::prompts(['prompts' => [$row]])[1];

            return $prompt['description'] === ''
                ? trans_choice('nodes.mcp_server.n_arguments', count($prompt['arguments']))
                : $prompt['description'].' · '.trans_choice('nodes.mcp_server.n_arguments', count($prompt['arguments']));
        }

        return $field === 'skills' ? self::skills(['skills' => [$row]])[1]['description'] : '';
    }

    /**
     * One output per tool, then one per resource the workflow answers,
     * numbered by their rows.
     */
    public function ports(array $config = []): array
    {
        $ports = array_map(fn (int $row) => "tool_{$row}", array_keys(self::tools($config)));

        foreach (self::resources($config) as $row => $resource) {
            if ($resource['source'] === 'workflow') {
                $ports[] = "resource_{$row}";
            }
        }

        return $ports;
    }

    public function portLabel(string $port, array $config = []): ?string
    {
        [$kind, $row] = array_pad(explode('_', $port, 2), 2, '');

        if ($kind === 'tool') {
            $tool = self::tools($config)[(int) $row] ?? null;

            if ($tool === null) {
                return null;
            }

            return $tool['name'] === '' ? __('nodes.mcp_server.tool_n', ['n' => $row]) : $tool['name'];
        }

        $resource = self::resources($config)[(int) $row] ?? null;

        if ($resource === null) {
            return null;
        }

        return $resource['uri'] === '' ? __('nodes.mcp_server.resource_n', ['n' => $row]) : $resource['uri'];
    }

    public function portsAfterRowRemoved(string $field, int $index, array $config = []): array
    {
        $kind = match ($field) {
            'tools' => 'tool',
            'resources' => 'resource',
            default => null,
        };

        if ($kind === null) {
            return [];
        }

        $count = count(array_filter((array) ($config[$field] ?? []), 'is_array'));
        $moves = [$kind.'_'.($index + 1) => null];

        for ($row = $index + 2; $row <= $count; $row++) {
            $moves["{$kind}_{$row}"] = $kind.'_'.($row - 1);
        }

        return $moves;
    }

    public function configProblems(array $config): array
    {
        $problems = [];
        $tools = self::tools($config);
        $resources = self::resources($config);
        $skills = self::skills($config);
        $prompts = self::prompts($config);

        if (filled($config['server_name'] ?? null) && ! preg_match(self::SLUG_PATTERN, (string) $config['server_name'])) {
            $problems[] = __('nodes.mcp_server.server_name_must_be_a_slug');
        }

        if ($tools === [] && $resources === [] && $prompts === [] && $skills === []) {
            $problems[] = __('nodes.mcp_server.needs_something_to_offer');
        }

        foreach ([[$tools, 'name', self::MAX_TOOLS, 'tool'], [$resources, 'uri', self::MAX_RESOURCES, 'resource'], [$prompts, 'name', self::MAX_PROMPTS, 'prompt'], [$skills, 'name', self::MAX_SKILLS, 'skill']] as [$rows, $key, $max, $what]) {
            if (count($rows) > $max) {
                $problems[] = __("nodes.mcp_server.too_many_{$what}s", ['max' => $max]);
            }

            $taken = array_count_values(array_filter(array_column($rows, $key), fn (string $value) => $value !== ''));

            foreach (array_keys(array_filter($taken, fn (int $times) => $times > 1)) as $duplicate) {
                $problems[] = __("nodes.mcp_server.two_{$what}s_are_called", ['name' => $duplicate]);
            }
        }

        foreach ($tools as $row => $tool) {
            if (! preg_match(self::NAME_PATTERN, $tool['name'])) {
                $problems[] = __('nodes.mcp_server.tool_name_is_not_valid', ['n' => $row]);
            }

            $names = array_column($tool['arguments'], 'name');

            if (array_any($names, fn (string $name) => ! preg_match(self::ARGUMENT_PATTERN, $name)) || count($names) !== count(array_unique($names))) {
                $problems[] = __('nodes.mcp_server.argument_names_are_not_valid', ['tool' => $tool['name'] !== '' ? $tool['name'] : $row]);
            }
        }

        // A read is sent down its resource's output by the resource's name.
        $resourceNames = array_count_values(array_filter(array_column($resources, 'name'), fn (string $name) => $name !== ''));

        foreach (array_keys(array_filter($resourceNames, fn (int $times) => $times > 1)) as $duplicate) {
            $problems[] = __('nodes.mcp_server.two_resources_share_the_name', ['name' => $duplicate]);
        }

        foreach ($resources as $row => $resource) {
            $label = $resource['name'] !== '' ? $resource['name'] : $row;

            if ($resource['name'] === '' || ! preg_match('/^[a-z][a-z0-9+.-]*:.+/i', $resource['uri'])) {
                $problems[] = __('nodes.mcp_server.resource_needs_a_name_and_uri', ['resource' => $label]);
            } elseif ($resource['source'] === 'text' && (self::uriVariables($resource['uri']) !== [] || $resource['text'] === '')) {
                $problems[] = __('nodes.mcp_server.fixed_resource_needs_text', ['resource' => $label]);
            }
        }

        foreach ($prompts as $row => $prompt) {
            $names = array_column($prompt['arguments'], 'name');

            if (! preg_match(self::NAME_PATTERN, $prompt['name']) || $prompt['message'] === '') {
                $problems[] = __('nodes.mcp_server.prompt_is_not_valid', ['n' => $row]);
            } elseif (array_any($names, fn (string $name) => ! preg_match(self::ARGUMENT_PATTERN, $name)) || count($names) !== count(array_unique($names))) {
                $problems[] = __('nodes.mcp_server.prompt_argument_names_are_not_valid', ['prompt' => $prompt['name']]);
            }
        }

        foreach ($skills as $row => $skill) {
            if (! preg_match(self::SLUG_PATTERN, $skill['name']) || strlen($skill['name']) > 64 || $skill['description'] === '' || strlen($skill['description']) > 1024 || $skill['instructions'] === '') {
                $problems[] = __('nodes.mcp_server.skill_is_not_valid', ['n' => $row]);
            }
        }

        return $problems;
    }

    /**
     * A tool call must give every argument the tool requires. A call
     * through the server is checked before a run starts; this catches a
     * run another workflow starts.
     */
    public function missingInputs(array $config, array $input): array
    {
        if (($input['kind'] ?? null) !== 'tool') {
            return [];
        }

        $tool = array_find(self::tools($config), fn (array $tool) => $tool['name'] === ($input['name'] ?? null));
        $arguments = (array) ($input['arguments'] ?? []);

        return array_values(array_map(
            fn (array $argument) => $argument['name'],
            array_filter($tool['arguments'] ?? [], fn (array $argument) => $argument['required'] && ! isset($arguments[$argument['name']])),
        ));
    }

    public function execute(NodeContext $context): NodeResult
    {
        $input = $context->triggerInput();
        $port = self::portFor($context->config(), (string) ($input['kind'] ?? ''), (string) ($input['name'] ?? ''));

        if ($port === null) {
            return NodeResult::fail(__('nodes.mcp_server.nothing_by_that_name', ['name' => (string) ($input['name'] ?? '')]), retryable: false);
        }

        return NodeResult::complete($input, $port);
    }

    /**
     * The output a call to a tool, or a read of a resource the workflow
     * answers, starts down. Null when the trigger offers nothing by that name.
     *
     * @param  array<string, mixed>  $config
     */
    public static function portFor(array $config, string $kind, string $name): ?string
    {
        $rows = match ($kind) {
            'tool' => self::tools($config),
            'resource' => array_filter(self::resources($config), fn (array $resource) => $resource['source'] === 'workflow'),
            default => [],
        };

        foreach ($rows as $row => $entry) {
            if ($entry['name'] === $name) {
                return "{$kind}_{$row}";
            }
        }

        return null;
    }

    /**
     * The trigger's tools by row, from 1, with every setting filled in.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, array{name: string, description: string, effect: string, arguments: list<array{name: string, type: string, description: string, required: bool}>}>
     */
    public static function tools(array $config): array
    {
        return self::rows($config['tools'] ?? [], fn (array $tool) => [
            'name' => trim((string) ($tool['name'] ?? '')),
            'description' => trim((string) ($tool['description'] ?? '')),
            'effect' => in_array($tool['effect'] ?? 'read', ['read', 'write', 'destructive'], true) ? (string) ($tool['effect'] ?? 'read') : 'read',
            'arguments' => array_values(self::rows($tool['arguments'] ?? [], fn (array $argument) => [
                'name' => trim((string) ($argument['name'] ?? '')),
                'type' => isset(self::argumentTypes()[$argument['type'] ?? '']) ? (string) $argument['type'] : 'string',
                'description' => trim((string) ($argument['description'] ?? '')),
                'required' => (bool) ($argument['required'] ?? false),
            ])),
        ]);
    }

    /**
     * The trigger's resources by row, from 1.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, array{name: string, uri: string, description: string, mime_type: string, source: string, text: string}>
     */
    public static function resources(array $config): array
    {
        return self::rows($config['resources'] ?? [], fn (array $resource) => [
            'name' => trim((string) ($resource['name'] ?? '')),
            'uri' => trim((string) ($resource['uri'] ?? '')),
            'description' => trim((string) ($resource['description'] ?? '')),
            'mime_type' => trim((string) ($resource['mime_type'] ?? '')) ?: 'text/plain',
            'source' => ($resource['source'] ?? 'workflow') === 'text' ? 'text' : 'workflow',
            'text' => (string) ($resource['text'] ?? ''),
        ]);
    }

    /**
     * The trigger's prompts by row, from 1.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, array{name: string, description: string, arguments: list<array{name: string, description: string, required: bool}>, message: string}>
     */
    public static function prompts(array $config): array
    {
        return self::rows($config['prompts'] ?? [], fn (array $prompt) => [
            'name' => trim((string) ($prompt['name'] ?? '')),
            'description' => trim((string) ($prompt['description'] ?? '')),
            'arguments' => array_values(self::rows($prompt['arguments'] ?? [], fn (array $argument) => [
                'name' => trim((string) ($argument['name'] ?? '')),
                'description' => trim((string) ($argument['description'] ?? '')),
                'required' => (bool) ($argument['required'] ?? false),
            ])),
            'message' => trim((string) ($prompt['message'] ?? '')),
        ]);
    }

    /**
     * The trigger's skills by row, from 1.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, array{name: string, description: string, instructions: string}>
     */
    public static function skills(array $config): array
    {
        return self::rows($config['skills'] ?? [], fn (array $skill) => [
            'name' => trim((string) ($skill['name'] ?? '')),
            'description' => trim((string) ($skill['description'] ?? '')),
            'instructions' => trim((string) ($skill['instructions'] ?? '')),
        ]);
    }

    /**
     * The names in a resource URI's {placeholders}, which a read fills in.
     *
     * @return list<string>
     */
    public static function uriVariables(string $uri): array
    {
        preg_match_all('/\{([A-Za-z0-9_]+)\}/', $uri, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * @return array<string, string>
     */
    public static function argumentTypes(): array
    {
        return [
            'string' => __('nodes.mcp_server.type_text'),
            'number' => __('nodes.mcp_server.type_number'),
            'integer' => __('nodes.mcp_server.type_whole_number'),
            'boolean' => __('nodes.mcp_server.type_true_or_false'),
            'array' => __('nodes.mcp_server.type_list'),
            'object' => __('nodes.mcp_server.type_object'),
        ];
    }

    /**
     * A list field's rows, numbered from 1 as their outputs are.
     *
     * @template T
     *
     * @param  callable(array<string, mixed>): T  $shape
     * @return array<int, T>
     */
    protected static function rows(mixed $rows, callable $shape): array
    {
        $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));

        return $rows === [] ? [] : array_combine(range(1, count($rows)), array_map($shape, $rows));
    }
}
