<?php

namespace Tests\Feature\Plugins;

/**
 * Every plugin node test again, with steps run by the Go host instead of
 * the Node host: the two must behave the same.
 */
class GoPluginNodeTest extends PluginNodeTest
{
    protected function setUp(): void
    {
        $this->afterApplicationCreated(fn () => config(['workflows.plugins.driver' => 'go']));

        parent::setUp();
    }
}
