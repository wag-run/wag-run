<?php

namespace Tests\Feature\Engine;

use App\Engine\NodeRegistry;
use App\Engine\Nodes\Triggers\FeedTrigger;
use App\Engine\Nodes\Triggers\S3Trigger;
use Tests\TestCase;

class PollIntervalTest extends TestCase
{
    public function test_a_polling_trigger_saved_without_an_interval_checks_as_often_as_the_editor_shows(): void
    {
        foreach ([FeedTrigger::type(), S3Trigger::type()] as $type) {
            $node = app(NodeRegistry::class)->make($type);
            $field = collect($node->inputs())->firstWhere('name', 'poll_minutes');

            $this->assertSame(15, $field->default, $type);
            $this->assertSame(15, $node->pollEvery([]), $type);
        }
    }
}
