<?php

namespace App\Http\Controllers\Dev;

use App\Engine\Templates\HelperFunctions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * TEMPORARY, local only: a gallery of the React code widgets
 * (resources/js/inertia/components/code) with realistic data, for
 * comparing them with the Blade partials on /dev/code-flux during the
 * move to React. Remove with the Livewire pages.
 */
class CodeGalleryController extends Controller
{
    public function preview(Request $request): JsonResponse
    {
        return response()->json(self::previewOf((string) $request->input('text', '')));
    }

    public function show(): Response
    {
        Inertia::setRootView('dev.code-gallery');

        return Inertia::render('dev/code-gallery', [
            ...self::fixtures(),
            'translations' => collect(['common', 'workflows', 'workspaces', 'prototype'])
                ->mapWithKeys(fn (string $group): array => [$group => trans($group)])
                ->all(),
        ]);
    }

    /**
     * The same data for both galleries.
     *
     * @return array{picker: list<array{label: string, items: list<array{label: string, path: string, type: string}>}>, functions: list<array{label: string, items: list<array{name: string, signature: string, on_value: bool, takes_arguments: bool, description: string}>}>, sample: array<string, mixed>, json: string}
     */
    public static function fixtures(): array
    {
        $sample = [
            'trigger' => ['body' => ['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'plan' => 'pro', 'seats' => 5]],
            'steps' => ['fetch_order' => ['status' => 200, 'body' => ['id' => 'ord_1042', 'total' => 129.5, 'items' => [['sku' => 'TEE-01', 'qty' => 2], ['sku' => 'MUG-07', 'qty' => 1]]]]],
            'store' => ['support_email' => 'help@example.com'],
        ];

        return [
            'picker' => [
                ['label' => __('workflows.editor.trigger_name', ['name' => 'Webhook']), 'items' => [
                    ['label' => 'Body', 'path' => 'trigger.body', 'type' => 'object'],
                    ['label' => 'Name', 'path' => 'trigger.body.name', 'type' => 'string'],
                    ['label' => 'Email', 'path' => 'trigger.body.email', 'type' => 'string'],
                    ['label' => 'Plan', 'path' => 'trigger.body.plan', 'type' => 'string'],
                    ['label' => 'Seats', 'path' => 'trigger.body.seats', 'type' => 'number'],
                ]],
                ['label' => 'Fetch order', 'items' => [
                    ['label' => 'Status', 'path' => 'steps.fetch_order.status', 'type' => 'number'],
                    ['label' => 'Body', 'path' => 'steps.fetch_order.body', 'type' => 'object'],
                    ['label' => 'Items', 'path' => 'steps.fetch_order.body.items', 'type' => 'array'],
                ]],
                ['label' => __('common.data_store'), 'items' => [
                    ['label' => 'support_email', 'path' => 'store.support_email', 'type' => 'string'],
                ]],
                ['label' => __('common.run'), 'items' => [
                    ['label' => __('common.run_id'), 'path' => 'execution.id', 'type' => 'string'],
                    ['label' => __('workflows.editor.workflow_name'), 'path' => 'execution.workflow', 'type' => 'string'],
                    ['label' => __('workflows.editor.started_at'), 'path' => 'execution.started_at', 'type' => 'string'],
                ]],
            ],
            'functions' => HelperFunctions::catalog(),
            'sample' => $sample,
            'json' => (string) json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];
    }

    /**
     * A stand-in for ExpressionPreview: each placeholder that is a plain
     * path is swapped for its sample value.
     *
     * @return array{status: 'value'|'empty'|'error', value: string, type: string, source: string}|null
     */
    public static function previewOf(string $template): ?array
    {
        if (! str_contains($template, '{{')) {
            return null;
        }

        $source = 'With data from run 01JF8Z3, 5 minutes ago';
        $sample = self::fixtures()['sample'];
        $missing = null;

        $value = preg_replace_callback('/\{\{\s*(.*?)\s*\}\}/s', function (array $match) use ($sample, &$missing): string {
            $found = data_get($sample, $match[1]);

            if ($found === null) {
                $missing ??= $match[1];

                return '';
            }

            return is_scalar($found) ? (string) $found : (string) json_encode($found);
        }, $template);

        if ($missing !== null) {
            return ['status' => 'error', 'value' => "Unknown data: {$missing}", 'type' => '', 'source' => $source];
        }

        return $value === ''
            ? ['status' => 'empty', 'value' => '', 'type' => 'string', 'source' => $source]
            : ['status' => 'value', 'value' => (string) $value, 'type' => 'string', 'source' => $source];
    }
}
