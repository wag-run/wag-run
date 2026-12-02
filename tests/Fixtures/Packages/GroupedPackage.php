<?php

namespace Tests\Fixtures\Packages;

use App\Engine\NodePackage;
use Illuminate\Contracts\Foundation\Application;

/**
 * One of several groups of nodes in one Composer package, each enabled on
 * its own.
 */
class GroupedPackage extends NodePackage
{
    public function __construct(Application $app, protected string $group, protected string $label)
    {
        parent::__construct($app);
    }

    public function name(): string
    {
        return "acme/suite/{$this->group}";
    }

    public function composerPackage(): string
    {
        return 'acme/suite';
    }

    public function label(): string
    {
        return $this->label;
    }
}
