<?php

namespace App\Engine\Plugins;

use InvalidArgumentException;

/**
 * A plugin that can't be installed: its manifest is wrong, its archive
 * doesn't hold what the manifest says, or it asks for something this
 * install doesn't offer.
 */
class InvalidPlugin extends InvalidArgumentException
{
    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly array $problems)
    {
        parent::__construct(implode(' ', $problems));
    }
}
