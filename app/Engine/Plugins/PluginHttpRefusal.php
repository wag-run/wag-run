<?php

namespace App\Engine\Plugins;

use RuntimeException;

/**
 * A ctx.http request PHP won't send, with the kind the plugin sees as the
 * error's code, such as "host_not_allowed".
 */
class PluginHttpRefusal extends RuntimeException
{
    public function __construct(public readonly string $kind, string $message)
    {
        parent::__construct($message);
    }
}
