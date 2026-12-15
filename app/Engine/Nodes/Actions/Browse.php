<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Services\Browser;
use App\Support\NetworkGuard;
use DOMException;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use RuntimeException;

/**
 * Opens a page in Chrome, runs steps on it such as clicking a button or
 * typing into a field, then picks values out of the page it ends on with
 * CSS selectors, as Extract from HTML does. For pages that need a browser:
 * ones that build their content with JavaScript, or that are reached by
 * clicking through.
 *
 * Every step waits for its element to appear, and after each step the page
 * is given a moment to finish loading. The browser's requests follow the
 * same internal-address rule as the HTTP call. See {@see Browser}.
 */
class Browse extends Node
{
    /**
     * The actions a step can take, in the order the menu offers them.
     */
    public const ACTIONS_IN_MENU = ['click', 'type', 'select', 'press', 'wait_for', 'scroll', 'wait', 'go_to'];

    /**
     * What each action needs, by the step's field name.
     */
    public const NEEDS = [
        'go_to' => 'url', 'click' => 'selector', 'type' => 'selector', 'select' => 'selector', 'press' => 'key', 'wait_for' => 'selector', 'wait' => 'seconds',
    ];

    public const DEFAULT_TIMEOUT = 60;

    /** The longest a Wait a few seconds step waits, as the driver caps it. */
    public const MAX_WAIT_SECONDS = 60;

    public const MAX_TIMEOUT = 300;

    public static function type(): string
    {
        return 'core.browse';
    }

    public function label(): string
    {
        return __('nodes.browse.browse');
    }

    public function description(): string
    {
        return __('nodes.browse.opens_a_page_in_a_browser');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('nodes.http_request.integrations');
    }

    public function icon(): string
    {
        return 'cursor-arrow-rays';
    }

    public function timeout(): int
    {
        return self::MAX_TIMEOUT + Browser::GRACE_SECONDS + 40;
    }

    public function inputs(): array
    {
        return [
            new Field('url', __('nodes.http_request.url'), Field::TEXT, required: true, templated: true, description: __('nodes.browse.url_help')),
            new Field('steps', __('nodes.browse.steps'), Field::LIST, templated: true, description: __('nodes.browse.steps_help'), addLabel: __('nodes.browse.add_step'), fields: [
                new Field('action', __('nodes.browse.action'), Field::SELECT, default: 'click', options: array_combine(self::ACTIONS_IN_MENU, array_map(fn (string $action) => __("nodes.browse.actions.{$action}"), self::ACTIONS_IN_MENU))),
                new Field('selector', __('nodes.extract_html.selector'), Field::TEXT, visibleWhen: ['action' => ['click', 'type', 'select', 'wait_for']]),
                new Field('text', __('nodes.browse.text_to_type'), Field::TEXT, visibleWhen: ['action' => 'type']),
                new Field('value', __('nodes.browse.option_value'), Field::TEXT, description: __('nodes.browse.option_value_help'), visibleWhen: ['action' => 'select']),
                new Field('key', __('nodes.browse.key'), Field::TEXT, description: __('nodes.browse.key_help'), visibleWhen: ['action' => 'press']),
                new Field('seconds', __('nodes.browse.seconds'), Field::NUMBER, description: __('nodes.browse.seconds_help', ['max' => self::MAX_WAIT_SECONDS]), visibleWhen: ['action' => 'wait']),
                new Field('url', __('nodes.http_request.url'), Field::TEXT, visibleWhen: ['action' => 'go_to']),
            ]),
            ...ExtractFromHtml::extractionInputs(fieldsRequired: false),
            new Field('screenshot', __('nodes.browse.take_a_screenshot'), Field::BOOLEAN, default: false, description: __('nodes.browse.take_a_screenshot_help')),
            new Field('timeout', __('common.timeout_seconds'), Field::NUMBER, default: self::DEFAULT_TIMEOUT, description: __('nodes.browse.timeout_help', ['max' => self::MAX_TIMEOUT])),
        ];
    }

    public function configProblems(array $config): array
    {
        $problems = app(ExtractFromHtml::class)->configProblems($config);

        foreach (array_values(array_filter((array) ($config['steps'] ?? []), 'is_array')) as $index => $step) {
            $action = (string) ($step['action'] ?? 'click');
            $needs = self::NEEDS[$action] ?? null;

            if ($needs !== null && trim((string) ($step[$needs] ?? '')) === '') {
                $problems[] = __("nodes.browse.step_needs_{$needs}", ['number' => $index + 1]);
            }
        }

        return $problems;
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('url', __('nodes.browse.final_address'), 'string', __('nodes.browse.final_address_help')),
            new Output('title', __('nodes.browse.page_title'), 'string'),
            new Output('html', __('nodes.extract_html.html'), 'string', __('nodes.browse.html_help')),
            ...ExtractFromHtml::extractionOutputs($config),
            ...(($config['screenshot'] ?? false) ? [new Output('screenshot', __('nodes.browse.screenshot'), 'file')] : []),
        ];
    }

    public function execute(NodeContext $context): NodeResult
    {
        $url = trim((string) $context->input('url'));

        try {
            app(NetworkGuard::class)->check($url, $context->workspace()->addressAllowlist());
        } catch (RuntimeException $error) {
            return NodeResult::fail($error->getMessage(), retryable: false);
        }

        $steps = $this->steps((array) $context->input('steps', []));
        $timeout = max(5, min(self::MAX_TIMEOUT, (int) $context->input('timeout', self::DEFAULT_TIMEOUT)));
        $screenshot = (bool) $context->input('screenshot', false);

        try {
            $page = app(Browser::class)->run($context->workspace(), $url, $steps, $timeout, $screenshot);
        } catch (ProcessTimedOutException) {
            return NodeResult::fail(__('nodes.browse.took_too_long', ['seconds' => $timeout]));
        } catch (RuntimeException $error) {
            return NodeResult::fail($error->getMessage(), retryable: false);
        }

        $output = [
            'url' => $page['url'] ?? null,
            'title' => $page['title'] ?? null,
            ...($screenshot && filled($page['screenshot'] ?? null) ? ['screenshot' => $context->storeFile((string) base64_decode((string) $page['screenshot']), 'screenshot.png', 'image/png')] : []),
        ];

        if (! $page['ok']) {
            $step = (int) ($page['step'] ?? 0);
            $message = (string) ($page['error'] ?? '');

            return NodeResult::fail($step > 0
                ? __('nodes.browse.step_failed', ['number' => $step, 'action' => __('nodes.browse.actions.'.($steps[$step - 1]['action'] ?? 'click')), 'message' => $message])
                : __('nodes.browse.could_not_open', ['url' => $url, 'message' => $message]), output: $output);
        }

        $html = (string) ($page['html'] ?? '');

        try {
            $extracted = app(ExtractFromHtml::class)->extractFrom(
                $html,
                array_values(array_filter((array) $context->input('fields', []), 'is_array')),
                trim((string) $context->input('each', '')),
                (string) ($page['url'] ?? $url),
            );
        } catch (DOMException $error) {
            return NodeResult::fail($error->getMessage(), retryable: false, output: $output);
        }

        return NodeResult::complete([
            ...$output,
            'html' => strlen($html) <= HttpRequest::MAX_BODY_BYTES ? $html : null,
            ...$extracted,
        ]);
    }

    /**
     * The steps as the driver takes them: known actions, with only what each
     * one reads.
     *
     * @param  array<mixed>  $steps
     * @return list<array<string, mixed>>
     */
    protected function steps(array $steps): array
    {
        $clean = [];

        foreach (array_filter($steps, 'is_array') as $step) {
            $action = in_array($step['action'] ?? 'click', self::ACTIONS_IN_MENU, true) ? (string) ($step['action'] ?? 'click') : 'click';
            $clean[] = array_filter([
                'action' => $action,
                'selector' => in_array($action, ['click', 'type', 'select', 'wait_for'], true) ? trim((string) ($step['selector'] ?? '')) : null,
                'text' => $action === 'type' ? (string) ($step['text'] ?? '') : null,
                'value' => $action === 'select' ? (string) ($step['value'] ?? '') : null,
                'key' => $action === 'press' ? trim((string) ($step['key'] ?? '')) : null,
                'seconds' => $action === 'wait' ? (float) ($step['seconds'] ?? 0) : null,
                'url' => $action === 'go_to' ? trim((string) ($step['url'] ?? '')) : null,
            ], fn (mixed $value) => $value !== null);
        }

        return $clean;
    }
}
