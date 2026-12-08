<?php

namespace Tests\Feature\Plugins;

/**
 * The example plugins again, with steps run by the Go host instead of the
 * Node host.
 */
class GoExamplePluginsTest extends ExamplePluginsTest
{
    protected function setUp(): void
    {
        $this->afterApplicationCreated(fn () => config(['workflows.plugins.driver' => 'go']));

        parent::setUp();
    }
}
