<?php

namespace App\Engine\Nodes\Actions;

use App\Engine\Definitions\Field;
use App\Engine\Definitions\Output;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Engine\Resumption;
use App\Enums\NodeKind;
use App\Enums\ResumeReason;

/**
 * Repeats the steps connected to "each iteration" while a condition is true, one
 * iteration at a time, then continues down "done" with every iteration's results,
 * their count, and the last iteration on its own, the same outputs as a For
 * loop. The results are read from the step rows (LoopResults).
 *
 * The condition is one {{ }} placeholder and always means "keep going while
 * this is true". It is checked before each iteration, or after each iteration when
 * "check condition after each iteration" is on, so the loop then runs at least once.
 * A check that follows an iteration reads the run's data as a step inside that
 * iteration does, so nodes.<id> is that iteration's node; the check before the first
 * iteration sees no iteration at all, and loop.index and loop.previous are null. A loop whose condition is still true after its
 * maximum number of iterations fails.
 *
 * Inside an iteration, templates can read loop.index and loop.previous (the iteration
 * before, each node as in nodes.<id>). An iteration reads no iteration further back:
 * anything carried longer belongs in a workflow variable.
 */
class WhileLoop extends Node
{
    public const DEFAULT_MAX_ITERATIONS = 100;

    public const MAX_ITERATIONS = 10000;

    public static function type(): string
    {
        return 'core.while_loop';
    }

    public function label(): string
    {
        return __('nodes.while_loop.while_loop');
    }

    public function labelFor(array $config): string
    {
        return static::checksAfterIteration($config) ? __('nodes.while_loop.do_while_loop') : $this->label();
    }

    public function description(): string
    {
        return __('nodes.while_loop.repeats_part_of_the_flow');
    }

    public function kind(): NodeKind
    {
        return NodeKind::Action;
    }

    public function category(): string
    {
        return __('common.flow');
    }

    public function icon(): string
    {
        return 'arrow-path-rounded-square';
    }

    public function inputs(): array
    {
        return [
            new Field('condition', __('nodes.conditional.condition'), Field::TEXT, required: true, templated: true,
                description: __('nodes.while_loop.checked_before_each_iteration')),
            new Field('check_after', __('nodes.while_loop.check_condition_after_each_iteration'), Field::BOOLEAN, default: false),
            new Field('max_iterations', __('nodes.while_loop.maximum_iterations'), Field::NUMBER, required: true, default: self::DEFAULT_MAX_ITERATIONS,
                description: __('nodes.while_loop.the_loop_fails_if', ['max' => number_format(self::MAX_ITERATIONS)])),
        ];
    }

    public function fieldHelp(Field $field, array $config): ?string
    {
        if ($field->name === 'condition' && static::checksAfterIteration($config)) {
            return __('nodes.while_loop.checked_after_each_iteration');
        }

        return $field->description;
    }

    public function configProblems(array $config): array
    {
        $problems = [];
        $condition = trim((string) ($config['condition'] ?? ''));

        if ($condition !== '' && ! Conditional::isOnePlaceholder($condition)) {
            $problems[] = __('nodes.while_loop.condition_must_be_one_placeholder');
        }

        if (static::maxIterations($config) === null) {
            $problems[] = __('nodes.while_loop.maximum_iterations_must_be_between', ['max' => number_format(self::MAX_ITERATIONS)]);
        }

        return $problems;
    }

    public function outputs(array $config = []): array
    {
        return [
            new Output('results', __('nodes.for_loop.results'), 'array', __('nodes.while_loop.what_every_node_produced_in')),
            new Output('count', __('nodes.while_loop.iterations_run'), 'number'),
            new Output('last', __('nodes.while_loop.last_iteration'), 'object', __('nodes.while_loop.what_every_node_produced_in_the_last')),
        ];
    }

    public function ports(array $config = []): array
    {
        return ['iteration', 'done'];
    }

    public function portLabel(string $port, array $config = []): ?string
    {
        if ($port === 'iteration') {
            return __('nodes.while_loop.each_iteration');
        }

        return null;
    }

    public function repeats(): bool
    {
        return true;
    }

    public function execute(NodeContext $context): NodeResult
    {
        if (static::maxIterations($context->config()) === null) {
            return NodeResult::fail(__('nodes.while_loop.maximum_iterations_must_be_between', ['max' => number_format(self::MAX_ITERATIONS)]), retryable: false);
        }

        if (! static::checksAfterIteration($context->config()) && ! Conditional::isTrue($context->input('condition'))) {
            return NodeResult::complete(['results' => [], 'count' => 0, 'last' => null], 'done');
        }

        return NodeResult::repeat();
    }

    public function resume(NodeContext $context, Resumption $resumption): NodeResult
    {
        if ($resumption->reason !== ResumeReason::IterationFinished) {
            return parent::resume($context, $resumption);
        }

        $iterations = (int) ($context->state()['index'] ?? 0) + 1;

        if (! Conditional::isTrue($context->input('condition'))) {
            return NodeResult::complete(['count' => $iterations], 'done');
        }

        $max = static::maxIterations($context->config()) ?? self::DEFAULT_MAX_ITERATIONS;

        if ($iterations >= $max) {
            return NodeResult::fail(trans_choice('nodes.while_loop.condition_still_true_after', $max, ['max' => number_format($max)]), retryable: false, output: ['count' => $iterations]);
        }

        return NodeResult::repeat();
    }

    /**
     * Whether the condition is first checked after the first iteration, not
     * before it.
     *
     * @param  array<string, mixed>  $config
     */
    public static function checksAfterIteration(array $config): bool
    {
        return filter_var($config['check_after'] ?? false, FILTER_VALIDATE_BOOL);
    }

    /**
     * The most iterations the loop may run, or null when the setting is not a
     * whole number from 1 to MAX_ITERATIONS. Not set means the default.
     *
     * @param  array<string, mixed>  $config
     */
    public static function maxIterations(array $config): ?int
    {
        $value = $config['max_iterations'] ?? null;

        if ($value === null || $value === '') {
            return self::DEFAULT_MAX_ITERATIONS;
        }

        $max = filter_var($value, FILTER_VALIDATE_INT);

        return $max !== false && $max >= 1 && $max <= self::MAX_ITERATIONS ? $max : null;
    }
}
