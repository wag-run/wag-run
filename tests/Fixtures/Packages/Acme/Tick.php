<?php

namespace Tests\Fixtures\Packages\Acme;

use App\Engine\EventTrigger;
use App\Engine\Node;
use App\Engine\NodeContext;
use App\Engine\NodeResult;
use App\Enums\NodeKind;
use App\Models\Workspace;
use Illuminate\Http\Request;

/**
 * A polling trigger that finds one new event at every check.
 */
class Tick extends Node implements EventTrigger
{
    public static function type(): string
    {
        return 'acme.tick';
    }

    public function label(): string
    {
        return 'Tick';
    }

    public function kind(): NodeKind
    {
        return NodeKind::Trigger;
    }

    public function paletteGroup(): array
    {
        return [__('common.triggers'), __('common.other_apps'), 'Acme'];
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
        return 1;
    }

    public function poll(array $config, Workspace $workspace, ?array $state): array
    {
        return ['events' => [['tick' => true]], 'state' => ['seen' => true]];
    }

    public function subscribe(array $config, Workspace $workspace, string $url, string $secret): array
    {
        return [];
    }

    public function unsubscribe(array $config, Workspace $workspace, array $subscription): void {}

    public function receive(array $config, Request $request, string $secret): ?array
    {
        return null;
    }
}
